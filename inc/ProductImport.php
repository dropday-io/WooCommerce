<?php

namespace Dropday\WooCommerce\Order;

defined('ABSPATH') || exit;

if (!class_exists('\\Dropday\\WooCommerce\\Order\\ProductImport')):

    /**
     * Imports the products of Dropday into the shop, matched on SKU.
     *
     * Runs in the background with Action Scheduler, in short steps with a pause in between, so the
     * shop stays fast with a large feed. A step that the server stops halfway is tried again. An
     * import reads what changed in Dropday since the last one; all products are only compared once
     * a night, and when a part of them can't tell what to do. The hash of every value is stored with
     * the product, so only values that changed in Dropday are written and changes the merchant makes
     * in the shop stay.
     *
     * What a merchant notices:
     * - A product needs a SKU, and a name and a selling price to be added.
     * - When Dropday has no value (no more price rule, an empty description), the shop keeps its own.
     *   So deleting a price rule does not change or remove a price in the shop.
     * - "Sync all" in Dropday compares with the shop itself: it overwrites changes the merchant made,
     *   for the fields that are kept up to date.
     * - The price is the regular price. A sale price the merchant set stays.
     * - A deleted product comes back while Dropday still has it; one in the trash does not.
     * - The purchase price and custom attributes are saved whichever fields are chosen: orders
     *   need them.
     * - An image is downloaded once per address: a new picture at the same address is not noticed.
     */
    class ProductImport
    {
        const STEP_HOOK = 'dropday_import_products';
        const NIGHTLY_HOOK = 'dropday_compare_products';
        const IMAGES_HOOK = 'dropday_import_product_images';

        // A step ends after this time or number of pages, whichever comes first.
        const SECONDS_PER_STEP = 20;
        const PAGES_PER_STEP = 10;
        // Orders share the limit of 60 API requests per minute, so leave room for them.
        const PAUSE_PER_PAGE = 2;
        const MIN_PAUSE = 5;
        // A step that is not done by then was stopped by the server.
        const STEP_TIMEOUT = 300;
        const MAX_ATTEMPTS = 5;
        const SAVE_PROGRESS_EVERY = 10;
        const HIDE_BATCH = 100;
        // After the products: new products matter more than their images.
        const IMAGES_PRIORITY = 20;

        // Only what changed, all products, or all products as if it is the first import
        const CHANGES = 'changes';
        const ALL = 'full';
        const START_OVER = 'start_over';

        const META_SYNCED = '_dropday_synced';
        const META_IMAGES = '_dropday_images';
        const META_ATTRIBUTES = '_dropday_attributes';
        // The last import that had the product, and whether we took it off sale since
        const META_RUN = '_dropday_run';
        const META_HIDDEN = '_dropday_hidden';
        // One of the default purchase price meta keys, so orders send it back to Dropday.
        const META_PURCHASE_PRICE = '_purchase_price';

        // The fields of a product in the shop and their names in the API.
        const API_FIELDS = array(
            'stock' => 'stock_quantity',
            'price' => 'selling_price',
            'name' => 'name',
            'description' => 'description',
            'images' => 'images',
        );

        protected $plugin;
        protected $creates = array();
        protected $updates = array();
        protected $stepEnd = 0;

        public function __construct(Plugin $plugin)
        {
            $this->plugin = $plugin;
        }

        public function register()
        {
            add_action(self::STEP_HOOK, array($this, 'runStep'), 10, 2);
            add_action(self::NIGHTLY_HOOK, array($this, 'startNightly'));
            add_action(self::IMAGES_HOOK, array($this, 'importImages'));
            add_filter('woocommerce_product_data_tabs', array($this, 'addAttributesTab'));
            add_action('woocommerce_product_data_panels', array($this, 'showAttributesPanel'));
            add_action('woocommerce_product_after_variable_attributes', array($this, 'showVariationAttributes'), 10, 3);
        }

        /**
         * What the merchant chose in Dropday. It comes with every page of products. Without it,
         * nothing in the shop changes.
         */
        protected function readSync($response)
        {
            $sync = isset($response['sync']) && is_array($response['sync']) ? $response['sync'] : array();
            $this->creates = $this->getShopFields($sync, 'create');
            $this->updates = $this->getShopFields($sync, 'update');
        }

        /**
         * @return array Fields of the product in the shop, see API_FIELDS.
         */
        protected function getShopFields($sync, $key)
        {
            $names = isset($sync[$key]) && is_array($sync[$key]) ? $sync[$key] : array();
            return array_keys(array_intersect(self::API_FIELDS, $names));
        }

        public function isEnabled()
        {
            return $this->plugin->hasApiCredentials() && function_exists('as_schedule_single_action');
        }

        /**
         * Asks for an import in the background. One that is already running is finished first, and
         * then a new one gets what changed meanwhile.
         *
         * @param string $type One of the constants above: which products to compare, and how.
         * @return bool Whether products are going to be imported.
         */
        public function start($type = self::CHANGES)
        {
            if (!$this->isEnabled()) {
                $this->stop();
                return false;
            }

            if (!as_next_scheduled_action(self::NIGHTLY_HOOK)) {
                // At night, and not in all shops at the same time
                $time = strtotime('tomorrow 03:00') - (int) (get_option('gmt_offset') * HOUR_IN_SECONDS) + wp_rand(0, 2 * HOUR_IN_SECONDS);
                as_schedule_recurring_action($time, DAY_IN_SECONDS, self::NIGHTLY_HOOK, array(), 'dropday-nightly');
            }

            // First the request, then the check: an import that ends right now sees the request itself
            $types = array(self::CHANGES, self::ALL, self::START_OVER);
            // The most thorough one counts
            if (array_search($type, $types, true) > (int) array_search($this->getOption('requested'), $types, true) || !$this->getOption('requested')) {
                $this->setOption('requested', $type);
            }
            $state = $this->getOption('state');
            if ($state && $state['updated'] < time() - 2 * self::STEP_TIMEOUT) {
                // Nothing is going to continue this one, for example because the task was deleted
                $this->deleteOption('state');
                $state = null;
            }
            if (!$state) {
                $this->scheduleStep('', 0);
            }
            return true;
        }

        /**
         * Starts over with all products, for example for another Dropday account.
         */
        public function restart()
        {
            $this->stop();
            return $this->start(self::ALL);
        }

        public function startNightly()
        {
            $this->start(self::ALL);
        }

        public function stop()
        {
            foreach (array('state', 'requested', 'last') as $name) {
                $this->deleteOption($name);
            }
            if (function_exists('as_unschedule_all_actions')) {
                as_unschedule_all_actions(self::STEP_HOOK);
                as_unschedule_all_actions(self::NIGHTLY_HOOK);
            }
        }

        /**
         * `state` is the running import, `requested` the next one, and `last` is what the shop is up
         * to date with. Another process can have changed them since this request began.
         */
        protected function getOption($name)
        {
            $option = $this->plugin->getId() . '_import_' . $name;
            wp_cache_delete($option, 'options');
            wp_cache_delete('notoptions', 'options');
            return get_option($option);
        }

        protected function setOption($name, $value)
        {
            update_option($this->plugin->getId() . '_import_' . $name, $value, false);
        }

        protected function deleteOption($name)
        {
            delete_option($this->plugin->getId() . '_import_' . $name);
        }

        protected function scheduleStep($run, $step, $delay = 0)
        {
            as_schedule_single_action(time() + $delay, self::STEP_HOOK, array($run, $step), 'dropday');
        }

        /**
         * @param string $run  Empty to start the import that was asked for.
         * @param int    $step
         */
        public function runStep($run = '', $step = 0)
        {
            if (!$this->isEnabled()) {
                return;
            }

            $state = $this->getOption('state');
            if ($state) {
                if ($state['run'] !== $run || $state['step'] !== (int) $step) {
                    return;
                }
            } else {
                $state = $run === '' ? $this->createState() : null;
                if (!$state) {
                    return;
                }
                $this->setOption('state', $state);
            }

            $state['attempt']++;
            if ($state['attempt'] > self::MAX_ATTEMPTS) {
                $this->log('error', 'product import: stopped after ' . self::MAX_ATTEMPTS . ' attempts. The next import continues with the same products.');
                $this->finish($state, false);
                return;
            }
            $this->saveState($state);
            // Only runs when the server stops this step halfway
            $this->scheduleStep($state['run'], $state['step'], self::STEP_TIMEOUT);

            $this->stepEnd = microtime(true) + self::SECONDS_PER_STEP;
            $pages = 0;
            $is_done = false;
            try {
                if ($state['phase'] === 'import') {
                    $is_done = $this->importPages($state, $pages);
                }
                if ($state['phase'] === 'hide' && $this->hasTime()) {
                    $is_done = $this->hideMissing($state);
                }
            } catch (\Exception $e) {
                if (!$this->isRunning($state)) {
                    return;
                }
                $this->log('warning', sprintf('product import, attempt %d failed: %s', $state['attempt'], $e->getMessage()));
                as_unschedule_all_actions(self::STEP_HOOK);
                $this->scheduleStep($state['run'], $state['step'], $state['attempt'] * MINUTE_IN_SECONDS);
                return;
            }

            // The settings were saved meanwhile: that import takes over
            if (!$this->isRunning($state)) {
                return;
            }

            if ($is_done) {
                $this->finish($state, true);
                return;
            }
            $state['step']++;
            $state['attempt'] = 0;
            $this->saveState($state);
            as_unschedule_all_actions(self::STEP_HOOK);
            $this->scheduleStep($state['run'], $state['step'], max(self::MIN_PAUSE, $pages * self::PAUSE_PER_PAGE));
        }

        /**
         * @return array|null
         */
        protected function createState()
        {
            $requested = $this->getOption('requested');
            $this->deleteOption('requested');
            if (!$requested) {
                return null;
            }

            $last = $this->getOption('last');
            $is_full = $requested !== self::CHANGES || empty($last['since']);
            return array(
                'run' => uniqid(),
                'step' => 0,
                'attempt' => 0,
                'phase' => 'import',
                'full' => $is_full,
                'start_over' => $requested === self::START_OVER,
                // Where to read on: the products that changed since, after this ID
                'since' => $is_full ? '' : $last['since'],
                'after' => 0,
                // What becomes `last` when this import is done
                'next_since' => '',
                'sync' => '',
                'read' => 0,
                'changed' => 0,
                'updated' => time(),
            );
        }

        /**
         * @throws \Exception When another import took over, because the settings were saved meanwhile.
         */
        protected function saveState(&$state)
        {
            if (!$this->isRunning($state)) {
                throw new \Exception('Another import took over.');
            }
            $state['updated'] = time();
            $this->setOption('state', $state);
        }

        protected function isRunning($state)
        {
            $current = $this->getOption('state');
            return $current && $current['run'] === $state['run'];
        }

        protected function hasTime()
        {
            return microtime(true) < $this->stepEnd;
        }

        protected function finish($state, $is_complete)
        {
            if ($is_complete) {
                $this->setOption('last', array('since' => $state['next_since'], 'sync' => $state['sync']));
                $this->log('info', sprintf('product import done (%s): %d products read, %d changed', $state['full'] ? 'all products' : 'changes', $state['read'], $state['changed']));
            }

            // First the end, then the check: see start()
            $this->deleteOption('state');
            as_unschedule_all_actions(self::STEP_HOOK);
            if ($this->getOption('requested')) {
                $this->scheduleStep('', 0, self::MIN_PAUSE);
            }
        }

        /**
         * @param array $state
         * @param int   $pages The number of pages this step has read.
         * @return bool Whether the import is done.
         * @throws \Exception When the API does not answer.
         */
        protected function importPages(&$state, &$pages)
        {
            while ($pages < self::PAGES_PER_STEP && $this->hasTime()) {
                $response = $this->readPage($state);
                $pages++;

                $this->readSync($response);
                if (!$this->creates && !$this->updates) {
                    $this->log('info', 'product import: creating and updating products is off in Dropday.');
                    return true;
                }

                if ($state['next_since'] === '') {
                    $state['next_since'] = isset($response['next_changed_since']) ? (string) $response['next_changed_since'] : '';
                    $state['sync'] = md5(wp_json_encode($response['sync']));
                    $last = $this->getOption('last');
                    if (!$state['full'] && (!empty($response['has_removed_products']) || $state['sync'] !== $last['sync'])) {
                        // Products to hide, or other fields to write: that takes all of them
                        $state['full'] = true;
                        $state['since'] = '';
                        $this->saveState($state);
                        continue;
                    }
                }

                if (!$this->importRows($response['data'], $state)) {
                    return false;
                }

                if (count($response['data']) < (int) $response['per_page']) {
                    if (!$state['full']) {
                        return true;
                    }
                    // Only now it is known which products of the shop are not in Dropday
                    $state['phase'] = 'hide';
                    $state['attempt'] = 0;
                    $this->saveState($state);
                    return false;
                }
            }
            return false;
        }

        /**
         * @return array
         * @throws \Exception
         */
        protected function readPage($state)
        {
            $query = array('after' => $state['after']);
            if ($state['since'] !== '') {
                $query['changed_since'] = $state['since'];
            }
            $response = $this->plugin->apiRequest('GET', 'products?' . http_build_query($query), null, 30);
            if (is_wp_error($response)) {
                throw new \Exception($response->get_error_message());
            }
            if (!isset($response['data'], $response['per_page']) || !is_array($response['data'])) {
                throw new \Exception('No products in the response.');
            }
            // Without this, an API that ignores `after` would never end
            if ($response['data'] && (int) $response['data'][0]['id'] <= $state['after']) {
                throw new \Exception('The same products again in the response.');
            }
            return $response;
        }

        /**
         * @return bool Whether all of them were done before the time was up.
         */
        protected function importRows($rows, &$state)
        {
            foreach (array_values($rows) as $i => $row) {
                try {
                    $state['changed'] += $this->importProduct((array) $row, $state['full'] ? $state['run'] : '', !empty($state['start_over'])) ? 1 : 0;
                } catch (\Exception $e) {
                    $this->log('warning', sprintf('could not import product "%s": %s', isset($row['sku']) ? $row['sku'] : '', $e->getMessage()));
                }
                $state['after'] = (int) $row['id'];
                $state['read']++;

                $is_last = $i === count($rows) - 1;
                if ($is_last || $i % self::SAVE_PROGRESS_EVERY === self::SAVE_PROGRESS_EVERY - 1) {
                    // There is progress, so the next attempt is a first one again
                    $state['attempt'] = 0;
                    $this->saveState($state);
                }
                if (!$is_last && !$this->hasTime()) {
                    return false;
                }
            }

            // WordPress keeps every product it reads in memory
            if (function_exists('wp_cache_flush_runtime')) {
                wp_cache_flush_runtime();
            }
            return true;
        }

        /**
         * Takes products off sale that are no longer in Dropday, for example because their feed was
         * switched off. Only the ones this plugin added or keeps up to date.
         *
         * @return bool Whether all of them are hidden.
         */
        protected function hideMissing(&$state)
        {
            // Not known yet when the import ended in an earlier step
            $updates = $this->updates;
            if (!$this->creates && !$updates) {
                $this->readSync($this->readPage($state));
                $updates = $this->updates;
            }

            do {
                $product_ids = get_posts(array(
                    'post_type' => array('product', 'product_variation'),
                    'post_status' => 'publish',
                    'fields' => 'ids',
                    'numberposts' => self::HIDE_BATCH,
                    'meta_query' => array(
                        array('key' => self::META_SYNCED, 'compare' => 'EXISTS'),
                        array(
                            'relation' => 'OR',
                            array('key' => self::META_RUN, 'value' => $state['run'], 'compare' => '!='),
                            array('key' => self::META_RUN, 'compare' => 'NOT EXISTS'),
                        ),
                    ),
                ));

                $hidden = 0;
                foreach ($product_ids as $product_id) {
                    if (!$this->hasTime()) {
                        return false;
                    }

                    $product = wc_get_product($product_id);
                    $synced = $product ? $product->get_meta(self::META_SYNCED) : array();
                    if ($product && ($updates || !empty($synced['added']))) {
                        $product->set_status($this->getHiddenStatus($product));
                        $product->update_meta_data(self::META_HIDDEN, '1');
                        $product->save();
                        $hidden++;
                    }
                    // Done with this one, also when it stays as it is
                    update_post_meta($product_id, self::META_RUN, $state['run']);
                }
                $state['attempt'] = 0;
                $this->saveState($state);
                if ($hidden) {
                    $this->log('info', sprintf('product import: %d products hidden that are no longer in Dropday', $hidden));
                }
            } while (count($product_ids) === self::HIDE_BATCH);

            return true;
        }

        /**
         * WooCommerce has no draft variations: one that is turned off is private.
         */
        protected function getHiddenStatus($product)
        {
            return $product->is_type('variation') ? 'private' : 'draft';
        }

        /**
         * Publishes a product again that hideMissing() took off sale. When the merchant changed its
         * status since, that stays.
         *
         * @return bool Whether the product needs to be saved.
         */
        protected function unhide($product)
        {
            if (!$product->get_meta(self::META_HIDDEN)) {
                return false;
            }
            if ($product->get_status() === $this->getHiddenStatus($product)) {
                $product->set_status('publish');
            }
            $product->delete_meta_data(self::META_HIDDEN);
            return true;
        }

        /**
         * @param array  $row A product of the Dropday API.
         * @param string $run The import that compares all products, or empty.
         * @param bool   $start_over Compare with the shop itself, instead of with the last import.
         * @return bool Whether a product was added or changed.
         * @throws \Exception When the product can't be saved.
         */
        protected function importProduct($row, $run, $start_over = false)
        {
            $sku = isset($row['sku']) ? trim((string) $row['sku']) : '';
            if ($sku === '') {
                return false;
            }

            $product_id = wc_get_product_id_by_sku($sku);
            $product = $product_id ? wc_get_product($product_id) : null;
            $is_new = !$product;
            if ($product && $run !== '') {
                update_post_meta($product_id, self::META_RUN, $run);
            }
            if ($is_new) {
                if (!$this->canAdd($row, $sku)) {
                    return false;
                }
                $product = new \WC_Product_Simple();
                $product->set_sku($sku);
                $this->setEan($product, $row);
            }

            $synced = $product->get_meta(self::META_SYNCED);
            $synced = is_array($synced) ? $synced : array();
            if ($is_new) {
                $synced['added'] = '1';
            }
            $before = $synced;
            $is_changed = $this->unhide($product) || $is_new;

            foreach ($this->getValues($row, $product) as $field => $value) {
                $hash = md5(wp_json_encode($value));
                $is_done = isset($synced[$field]) && $synced[$field] === $hash && (!$start_over || $this->hasValue($product, $field, $value));
                if ($is_done || !$this->shouldWrite($field, $product, $is_new, $synced)) {
                    continue;
                }
                $this->setValue($product, $field, $value);
                $is_changed = true;
                $synced[$field] = $hash;
            }

            if ($synced === $before && !$is_changed) {
                return false;
            }

            $product->update_meta_data(self::META_SYNCED, $synced);
            if ($run !== '') {
                $product->update_meta_data(self::META_RUN, $run);
            }
            if ($is_new) {
                $this->saveNew($product);
            } else {
                $product->save();
            }

            if ($product->get_meta(self::META_IMAGES)) {
                as_enqueue_async_action(self::IMAGES_HOOK, array($product->get_id()), 'dropday', false, self::IMAGES_PRIORITY);
            }
            return true;
        }

        /**
         * All or nothing: WooCommerce does not find a half saved product by its SKU, so the next
         * attempt would add it a second time.
         *
         * @throws \Throwable When the product can't be saved.
         */
        protected function saveNew($product)
        {
            wc_transaction_query('start');
            try {
                $product->save();
                wc_transaction_query('commit');
            } catch (\Throwable $e) {
                wc_transaction_query('rollback');
                throw $e;
            }
        }

        /**
         * A product is added once it has a name and a selling price, so the shop never shows
         * a product nobody can buy. One in the trash is not added again.
         */
        protected function canAdd($row, $sku)
        {
            if (!$this->creates || empty($row['name']) || !isset($row['selling_price']) || !empty($row['removed_from_feed_at'])) {
                return false;
            }

            return !get_posts(array(
                'post_type' => array('product', 'product_variation'),
                'post_status' => 'trash',
                'meta_key' => '_sku',
                'meta_value' => $sku,
                'fields' => 'ids',
                'numberposts' => 1,
            ));
        }

        /**
         * The values Dropday has for this product. Without a value, the shop keeps its own.
         */
        protected function getValues($row, $product)
        {
            $values = array();

            if (!empty($row['removed_from_feed_at'])) {
                // The supplier no longer has it. Dropday keeps the last known stock.
                $values['stock'] = 0;
            } elseif (isset($row['stock_quantity'])) {
                $values['stock'] = max(0, (int) $row['stock_quantity']);
            }
            if (isset($row['selling_price']) && !$product->is_type(array('variable', 'grouped'))) {
                $values['price'] = $this->getShopPrice((float) $row['selling_price'], $product);
            }
            if (!$product->is_type('variation')) {
                if (!empty($row['name'])) {
                    $values['name'] = sanitize_text_field($row['name']);
                }
                if (!empty($row['description'])) {
                    $values['description'] = wp_kses_post($row['description']);
                }
            }
            if (!empty($row['images']) && is_array($row['images'])) {
                $values['images'] = array_values(array_filter(array_map('esc_url_raw', array_filter($row['images'], 'is_string'))));
            }
            if (isset($row['purchase_price'])) {
                $values['purchase_price'] = (string) (float) $row['purchase_price'];
            }

            $attributes = array();
            foreach (isset($row['custom']) ? (array) $row['custom'] : array() as $name => $value) {
                // Meta keys with an underscore belong to WordPress and plugins
                if (is_scalar($value) && $name !== '' && substr((string) $name, 0, 1) !== '_') {
                    $attributes[(string) $name] = sanitize_textarea_field((string) $value);
                }
            }
            if ($attributes || $product->get_meta(self::META_ATTRIBUTES)) {
                $values['attributes'] = $attributes;
            }

            return $values;
        }

        protected function shouldWrite($field, $product, $is_new, $synced)
        {
            // Not visible in the shop, and orders need them
            if (in_array($field, array('purchase_price', 'attributes'), true)) {
                return true;
            }
            if ($is_new) {
                return in_array($field, $this->creates, true);
            }
            // Try again when the images of a product we added could not be downloaded
            if ($field === 'images' && in_array($field, $this->creates, true) && !empty($synced['added']) && !$product->get_image_id()) {
                return true;
            }
            return in_array($field, $this->updates, true);
        }

        /**
         * Whether the shop still has the value of the last import: the merchant can have changed it,
         * or an image could not be downloaded. Only asked by "Sync all".
         */
        protected function hasValue($product, $field, $value)
        {
            switch ($field) {
                case 'stock':
                    return $product->get_manage_stock('edit') === true && (float) $product->get_stock_quantity('edit') === (float) $value;
                case 'price':
                    return $product->get_regular_price('edit') !== '' && (float) $product->get_regular_price('edit') === (float) $value;
                case 'name':
                    return $product->get_name('edit') === $value;
                case 'description':
                    return $product->get_description('edit') === $value;
                case 'images':
                    $image_ids = array($product->get_image_id('edit'));
                    if ($product->is_type('variation')) {
                        $value = array_slice($value, 0, 1);
                    } else {
                        $image_ids = array_merge($image_ids, $product->get_gallery_image_ids('edit'));
                    }
                    $urls = array();
                    foreach (array_filter($image_ids) as $image_id) {
                        $urls[] = get_post_meta($image_id, '_dropday_image_url', true);
                    }
                    return $urls === $value;
            }
            // Not visible in the shop, so nobody changed it
            return true;
        }

        protected function setValue($product, $field, $value)
        {
            switch ($field) {
                case 'stock':
                    $product->set_manage_stock(true);
                    $product->set_stock_quantity($value);
                    break;
                case 'price':
                    $product->set_regular_price($value);
                    break;
                case 'name':
                    $product->set_name($value);
                    break;
                case 'description':
                    $product->set_description($value);
                    break;
                case 'images':
                    $product->update_meta_data(self::META_IMAGES, $value);
                    break;
                case 'purchase_price':
                    $product->update_meta_data(self::META_PURCHASE_PRICE, $value);
                    break;
                case 'attributes':
                    foreach (array_diff(array_filter((array) $product->get_meta(self::META_ATTRIBUTES)), array_keys($value)) as $name) {
                        $product->delete_meta_data($name);
                    }
                    foreach ($value as $name => $text) {
                        $product->update_meta_data($name, $text);
                    }
                    $product->update_meta_data(self::META_ATTRIBUTES, array_keys($value));
                    break;
            }
        }

        /**
         * The custom attributes of Dropday by name, for the merchant only: customers don't see them,
         * because they can hold internal information.
         *
         * @return array
         */
        protected function getAttributes($product_id)
        {
            $attributes = array();
            foreach (array_filter((array) get_post_meta($product_id, self::META_ATTRIBUTES, true)) as $name) {
                $attributes[$name] = (string) get_post_meta($product_id, $name, true);
            }
            return $attributes;
        }

        public function addAttributesTab($tabs)
        {
            if ($this->getAttributes(get_the_ID())) {
                $tabs['dropday'] = array(
                    'label' => 'Dropday',
                    'target' => 'dropday_product_data',
                    'class' => array(),
                    'priority' => 75,
                );
            }
            return $tabs;
        }

        public function showAttributesPanel()
        {
            $attributes = $this->getAttributes(get_the_ID());
            if ($attributes) {
                echo '<div id="dropday_product_data" class="panel woocommerce_options_panel hidden"><div class="options_group">';
                $this->showAttributes($attributes);
                echo '</div></div>';
            }
        }

        public function showVariationAttributes($loop, $variation_data, $variation)
        {
            $attributes = $this->getAttributes($variation->ID);
            if ($attributes) {
                echo '<div>';
                $this->showAttributes($attributes);
                echo '</div>';
            }
        }

        /**
         * Read only: the next import would overwrite a change.
         */
        protected function showAttributes($attributes)
        {
            foreach ($attributes as $name => $value) {
                printf('<p><strong>%s</strong>: %s</p>', esc_html($name), nl2br(esc_html($value)));
            }
            echo '<p>' . esc_html__('Set by product rules in Dropday. Only visible here, not to customers.', 'dropday-for-woocommerce') . '</p>';
        }

        /**
         * Dropday prices don't include VAT. Shops that enter prices with VAT get it added.
         */
        protected function getShopPrice($price, $product)
        {
            if (wc_prices_include_tax() && $product->is_taxable()) {
                $rates = \WC_Tax::get_base_tax_rates($product->get_tax_class('unfiltered'));
                $price += array_sum(\WC_Tax::calc_exclusive_tax($price, $rates));
            }
            return wc_format_decimal($price, wc_get_price_decimals());
        }

        protected function setEan($product, $row)
        {
            if (empty($row['ean13']) || !method_exists($product, 'set_global_unique_id')) {
                return;
            }
            try {
                $product->set_global_unique_id((string) $row['ean13']);
            } catch (\Exception $e) {
                // An EAN that another product already has should not keep this one out of the shop
                $this->log('warning', sprintf('EAN of product "%s" not used: %s', $row['sku'], $e->getMessage()));
            }
        }

        /**
         * Download the images of a product. The first one becomes the product image, the others the gallery.
         */
        public function importImages($product_id)
        {
            $product = wc_get_product($product_id);
            $urls = $product ? $product->get_meta(self::META_IMAGES) : array();
            if (empty($urls)) {
                return;
            }

            $image_ids = array();
            foreach ((array) $urls as $url) {
                $image_id = $this->getImage($url, $product->get_id());
                if (is_wp_error($image_id)) {
                    $this->log('warning', sprintf('image of product "%s" not imported: %s', $product->get_sku(), $image_id->get_error_message()));
                } elseif ($image_id) {
                    $image_ids[] = $image_id;
                }
            }

            // Done, also when a download failed
            $product->delete_meta_data(self::META_IMAGES);
            if ($image_ids) {
                $product->set_image_id(array_shift($image_ids));
                if (!$product->is_type('variation')) {
                    $product->set_gallery_image_ids($image_ids);
                }
            } else {
                // Forget the images, so the next import tries again
                $synced = (array) $product->get_meta(self::META_SYNCED);
                unset($synced['images']);
                $product->update_meta_data(self::META_SYNCED, $synced);
            }
            $product->save();
        }

        /**
         * @return int|\WP_Error Attachment ID, of an earlier download when there is one.
         */
        protected function getImage($url, $product_id)
        {
            $existing = get_posts(array(
                'post_type' => 'attachment',
                'post_status' => 'inherit',
                'meta_key' => '_dropday_image_url',
                'meta_value' => $url,
                'fields' => 'ids',
                'numberposts' => 1,
            ));
            if ($existing) {
                return (int) $existing[0];
            }

            add_filter('wp_handle_sideload_prefilter', array($this, 'addImageExtension'));
            $upload = wc_rest_upload_image_from_url($url);
            remove_filter('wp_handle_sideload_prefilter', array($this, 'addImageExtension'));
            if (is_wp_error($upload)) {
                return $upload;
            }
            $image_id = wc_rest_set_uploaded_image_as_attachment($upload, $product_id);
            if ($image_id && !is_wp_error($image_id)) {
                update_post_meta($image_id, '_dropday_image_url', $url);
            }
            return $image_id;
        }

        /**
         * WooCommerce recognizes an image by the extension in its URL. Without one, such as in
         * /media/123 or image.php?id=123, the downloaded file tells which it is.
         *
         * @param array $file Name and temporary path of the download.
         * @return array
         */
        public function addImageExtension($file)
        {
            $types = wc_rest_allowed_image_mime_types();
            $by_name = wp_check_filetype($file['name'], $types);
            if ($by_name['type']) {
                return $file;
            }

            $image = @getimagesize($file['tmp_name']);
            $extensions = $image ? array_search($image['mime'], $types, true) : false;
            if ($extensions) {
                $file['name'] = str_replace('.', '-', $file['name']) . '.' . current(explode('|', $extensions));
            }
            return $file;
        }

        protected function log($level, $message)
        {
            wc_get_logger()->log($level, '[dropday] ' . $message, array('source' => $this->plugin->getId()));
        }
    }

endif;
