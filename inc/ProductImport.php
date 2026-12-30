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
     * in the shop stay. Stock is the exception: orders lower it, so at night it is compared with the
     * shop itself.
     *
     * Every step tells Dropday how the import goes, so the merchant can follow it there.
     *
     * What a merchant notices:
     * - A product needs a SKU, and a name and a selling price to be added.
     * - When Dropday has no value (no more price rule, an empty description), the shop keeps its own.
     *   So deleting a price rule does not change or remove a price in the shop.
     * - "Sync all" in Dropday compares with the shop itself: it overwrites changes the merchant made,
     *   for the fields that are kept up to date.
     * - The price is the regular price. A sale price the merchant set stays.
     * - A night after an order, the stock of Dropday minus the sales of the last days is what the
     *   shop gets: the supplier may not have processed those yet.
     * - When most products are gone from Dropday at once, they are only taken off sale if they are
     *   still gone the next night: it can also be a mistake.
     * - A product that was taken off sale and that the merchant published again stays published.
     * - A deleted product comes back while Dropday still has it; one in the trash does not.
     * - The purchase price and custom attributes are saved whichever fields are chosen: orders
     *   need them.
     * - A custom attribute with the name of an existing custom field fills in that field. Without the
     *   product rule, the merchant's own value is back.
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
        const MAX_EVENTS = 100;
        const HIDE_BATCH = 100;
        // Once it is known which product stops a step, it gets this many attempts before it is skipped.
        const MAX_CRASHES = 2;
        // More products than this, and more than half of them, are not hidden at once: see canHide()
        const MAX_HIDE_AT_ONCE = 10;
        const CONFIRM_HIDE_AFTER = 12 * HOUR_IN_SECONDS;
        // How long a supplier can take to process a sale in its stock
        const SALES_WINDOW = 3 * DAY_IN_SECONDS;
        // Hours to wait before downloading images again that failed
        const IMAGE_RETRIES = array(1, 6, 24);
        // After the products: new products matter more than their images.
        const IMAGES_PRIORITY = 20;

        // Only what changed, all products, or all products as if it is the first import
        const CHANGES = 'changes';
        const ALL = 'full';
        const START_OVER = 'start_over';

        const META_SYNCED = '_dropday_synced';
        const META_IMAGES = '_dropday_images';
        const META_IMAGE_TRIES = '_dropday_image_tries';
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
        // Save progress before every product, because the last attempt was stopped
        protected $isCareful = false;
        protected $firstRecentOrder = null;

        public function __construct(Plugin $plugin)
        {
            $this->plugin = $plugin;
        }

        public function register()
        {
            add_action(self::STEP_HOOK, array($this, 'runStep'), 10, 2);
            add_action(self::NIGHTLY_HOOK, array($this, 'startNightly'));
            add_action(self::IMAGES_HOOK, array($this, 'importImages'));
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
         * @param string $event The ID of the webhook event that asks for it, for the report to Dropday.
         * @return bool Whether products are going to be imported.
         */
        public function start($type = self::CHANGES, $event = '')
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
            if ($event !== '') {
                $events = $this->getOption('events');
                $events = is_array($events) ? $events : array();
                $events[] = $event;
                $this->setOption('events', array_slice($events, -self::MAX_EVENTS));
            }
            $this->request($type);
            $state = $this->getOption('state');
            if ($state && $state['updated'] < time() - 2 * self::STEP_TIMEOUT) {
                // Nothing is going to continue this one, for example because the task was deleted
                $this->requestAgain($state);
                $this->deleteOption('state');
                $state = null;
            }
            if (!$state) {
                $this->scheduleStep('', 0);
                $this->runQueueNow();
            }
            return true;
        }

        /**
         * WP-Cron runs the tasks once a minute, and only when somebody visits the shop. WooCommerce can
         * also start them with a request to itself, but only does so in the admin and not for a webhook.
         * Where that request does not work, WP-Cron still runs them.
         */
        protected function runQueueNow()
        {
            if (class_exists('ActionScheduler_AsyncRequest_QueueRunner')) {
                $request = new \ActionScheduler_AsyncRequest_QueueRunner(\ActionScheduler::store());
                $request->maybe_dispatch();
            }
        }

        /**
         * Only one import can wait: the most thorough one.
         */
        protected function request($type)
        {
            $types = array(self::CHANGES, self::ALL, self::START_OVER);
            $requested = $this->getOption('requested');
            if (!$requested || array_search($type, $types, true) > array_search($requested, $types, true)) {
                $this->setOption('requested', $type);
            }
        }

        /**
         * An import of all products that did not finish is still to be done. One of the changes is
         * not: the next one starts at the same point.
         */
        protected function requestAgain($state)
        {
            if ($state['full']) {
                $this->request($state['start_over'] ? self::START_OVER : self::ALL);
            }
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
            foreach (array('state', 'requested', 'events', 'last', 'missing') as $name) {
                $this->deleteOption($name);
            }
            if (function_exists('as_unschedule_all_actions')) {
                as_unschedule_all_actions(self::STEP_HOOK);
                as_unschedule_all_actions(self::NIGHTLY_HOOK);
            }
        }

        /**
         * Without the plugin, these tasks would fail. The products keep the images to download, so
         * the first import after activation continues with them.
         */
        public function deactivate()
        {
            $this->stop();
            if (function_exists('as_unschedule_all_actions')) {
                as_unschedule_all_actions(self::IMAGES_HOOK);
            }
        }

        /**
         * `state` is the running import, `requested` the next one, `events` who asked for it, `last` is what the shop is up to
         * date with, and `missing` is since when most products are gone from Dropday. Another process can have changed them since this request began.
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
                $this->report($state, 'running');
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

            $this->isCareful = $state['attempt'] > 1 || !empty($state['trying']);
            $this->firstRecentOrder = null;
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
            } catch (\Throwable $e) {
                if (!$this->isRunning($state)) {
                    return;
                }
                $this->log('warning', sprintf('product import, attempt %d failed: %s', $state['attempt'], $e->getMessage()));
                $state['error'] = $e->getMessage();
                $this->saveState($state);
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
            $this->report($state, 'running');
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

            // After the request: an event that comes in right now is in this import, and starts the next one
            $events = $this->getOption('events');
            $this->deleteOption('events');

            $last = $this->getOption('last');
            $is_full = $requested !== self::CHANGES || empty($last['since']);
            return array(
                'run' => wp_generate_uuid4(),
                'events' => is_array($events) ? $events : array(),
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
                'hidden' => 0,
                'failed' => 0,
                // What to tell the merchant when it failed, and when it is done
                'error' => '',
                'message' => '',
                // The product that may have stopped the last attempt, and how often
                'trying' => 0,
                'crashes' => 0,
                'can_hide' => false,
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

            $this->report($state, $is_complete ? 'completed' : 'failed');

            // First the end, then the check: see start()
            $this->deleteOption('state');
            as_unschedule_all_actions(self::STEP_HOOK);
            $is_requested = (bool) $this->getOption('requested');
            if (!$is_complete) {
                // Not right away: Dropday or the shop has a problem now. The next webhook or night starts it.
                $this->requestAgain($state);
            }
            if ($is_requested) {
                $this->scheduleStep('', 0, self::MIN_PAUSE);
            }
        }

        /**
         * Tells Dropday how the import goes. Not being able to is no reason to stop: the next report
         * has the same numbers.
         *
         * @param string $status running, completed or failed
         */
        protected function report($state, $status)
        {
            $messages = array('failed' => $state['error'], 'completed' => $state['message']);
            $response = $this->plugin->apiRequest('PUT', 'product-syncs/' . $state['run'], array(
                'webhook_id' => $this->plugin->getWebhookId(),
                'event_ids' => $state['events'],
                'type' => $state['start_over'] ? self::START_OVER : ($state['full'] ? self::ALL : self::CHANGES),
                'status' => $status,
                'read' => $state['read'],
                'changed' => $state['changed'],
                'hidden' => $state['hidden'],
                'failed' => $state['failed'],
                'message' => empty($messages[$status]) ? null : wp_html_excerpt($messages[$status], 500),
            ));
            if (is_wp_error($response)) {
                $this->log('debug', 'product import: could not tell Dropday how it goes: ' . $response->get_error_message());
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
                $row = (array) $row;
                $sku = isset($row['sku']) ? trim((string) $row['sku']) : '';
                $run = $state['full'] ? $state['run'] : '';
                if ($this->canTry((int) $row['id'], $state)) {
                    try {
                        $state['changed'] += $this->importProduct($row, $run, !empty($state['start_over'])) ? 1 : 0;
                    } catch (\Throwable $e) {
                        $state['failed']++;
                        $this->log('warning', sprintf('could not import product "%s": %s', $sku, $e->getMessage()));
                    }
                } else {
                    $state['failed']++;
                    $this->log('error', sprintf('product "%s" skipped: the import keeps stopping at it, for example because the server runs out of memory.', $sku));
                    $this->markAsRead($sku, $run);
                }
                $state['trying'] = 0;
                $state['crashes'] = 0;
                $state['after'] = (int) $row['id'];
                $state['read']++;

                $is_last = $i === count($rows) - 1;
                if ($is_last || $this->isCareful || $i % self::SAVE_PROGRESS_EVERY === self::SAVE_PROGRESS_EVERY - 1) {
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
         * Running out of memory can't be caught. After an attempt that was stopped, this remembers
         * which product is next, so the attempt after it knows where it went wrong.
         *
         * @return bool Whether to import this product, or skip it.
         */
        protected function canTry($id, &$state)
        {
            if (!$this->isCareful) {
                return true;
            }
            $crashes = !empty($state['trying']) && $state['trying'] === $id ? $state['crashes'] : 0;
            if ($crashes >= self::MAX_CRASHES) {
                return false;
            }
            $state['trying'] = $id;
            $state['crashes'] = $crashes + 1;
            $this->saveState($state);
            return true;
        }

        /**
         * Dropday still has this product, so hideMissing() leaves it alone.
         *
         * @return int The ID of the product in the shop, or 0.
         */
        protected function markAsRead($sku, $run)
        {
            $product_id = $sku === '' ? 0 : (int) wc_get_product_id_by_sku($sku);
            if ($product_id && $run !== '') {
                update_post_meta($product_id, self::META_RUN, $run);
            }
            return $product_id;
        }

        /**
         * Takes products off sale that are no longer in Dropday, for example because their feed was
         * switched off. Only the ones this plugin added or keeps up to date. One that the merchant
         * published again after that stays, until it has been back in Dropday.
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

            if (empty($state['can_hide'])) {
                if (!$this->canHide($state)) {
                    return true;
                }
                $state['can_hide'] = true;
                $this->saveState($state);
            }

            do {
                $product_ids = $this->queryMissing($state, self::HIDE_BATCH)->posts;

                $hidden = 0;
                foreach ($product_ids as $product_id) {
                    if (!$this->hasTime()) {
                        return false;
                    }

                    // Done with this one, also when it stays as it is or can't be saved
                    update_post_meta($product_id, self::META_RUN, $state['run']);
                    try {
                        $product = wc_get_product($product_id);
                        $synced = $product ? $product->get_meta(self::META_SYNCED) : array();
                        if ($product && ($updates || !empty($synced['added']))) {
                            $product->set_status($this->getHiddenStatus($product));
                            $product->update_meta_data(self::META_HIDDEN, '1');
                            $product->save();
                            $hidden++;
                            $state['hidden']++;
                        }
                    } catch (\Throwable $e) {
                        $state['failed']++;
                        $this->log('warning', sprintf('could not hide product %d: %s', $product_id, $e->getMessage()));
                    }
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
         * The published products that this import did not find in Dropday.
         *
         * @return \WP_Query With product IDs.
         */
        protected function queryMissing($state, $limit)
        {
            return $this->queryPublished($limit, array(
                array('key' => self::META_HIDDEN, 'compare' => 'NOT EXISTS'),
                array(
                    'relation' => 'OR',
                    array('key' => self::META_RUN, 'value' => $state['run'], 'compare' => '!='),
                    array('key' => self::META_RUN, 'compare' => 'NOT EXISTS'),
                ),
            ));
        }

        protected function queryPublished($limit, $meta_query = array())
        {
            return new \WP_Query(array(
                'post_type' => array('product', 'product_variation'),
                'post_status' => 'publish',
                'fields' => 'ids',
                'posts_per_page' => $limit,
                'suppress_filters' => true,
                'meta_query' => array_merge(array(array('key' => self::META_SYNCED, 'compare' => 'EXISTS')), $meta_query),
            ));
        }

        /**
         * Nothing or little from Dropday can be a mistake, and would take the shop offline. It can
         * also be right, when the merchant switched off a feed. So many products are only hidden
         * when they are still gone the next night, or when the merchant clicks "Sync all" after that.
         *
         * @return bool
         */
        protected function canHide(&$state)
        {
            $missing = $this->queryMissing($state, 1)->found_posts;
            $is_most = $missing > self::MAX_HIDE_AT_ONCE && $missing > $this->queryPublished(1)->found_posts / 2;
            if (!$missing || ($state['read'] > 0 && !$is_most)) {
                $this->deleteOption('missing');
                return true;
            }

            $since = (int) $this->getOption('missing');
            if ($since && $since <= time() - self::CONFIRM_HIDE_AFTER) {
                $this->deleteOption('missing');
                return true;
            }
            if (!$since) {
                $this->setOption('missing', time());
            }
            $state['message'] = sprintf('Dropday sent %d products, and %d products of the shop are not among them. They stay on sale for now, and are hidden if they are still missing the next night.', $state['read'], $missing);
            $this->log('warning', 'product import: ' . $state['message']);
            return false;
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

            $product_id = $this->markAsRead($sku, $run);
            $product = $product_id ? wc_get_product($product_id) : null;
            $is_new = !$product;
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
                $is_same = isset($synced[$field]) && $synced[$field] === $hash;
                if ($field === 'stock' && $is_same && $run !== '' && !$this->hasValue($product, $field, $value)) {
                    // Orders lowered it
                    $value = $this->subtractSales($value, $product, isset($synced['stock_at']) ? $synced['stock_at'] : 0);
                }
                $is_done = $is_same && ((!$start_over && ($field !== 'stock' || $run === '')) || $this->hasValue($product, $field, $value));
                if ($is_done || !$this->shouldWrite($field, $product, $is_new, $synced)) {
                    continue;
                }
                $this->setValue($product, $field, $value);
                $is_changed = true;
                if ($field === 'stock' && !$is_same) {
                    $synced['stock_at'] = time();
                }
                $synced[$field] = $hash;
            }

            if ($synced === $before && !$is_changed) {
                if ($run !== '') {
                    // Images that are still to be downloaded, but whose task is gone
                    $this->queueImages($product, false);
                }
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

            $this->queueImages($product);
            return true;
        }

        /**
         * @param bool $is_changed Whether new images can't wait for a retry of the ones before them.
         */
        protected function queueImages($product, $is_changed = true)
        {
            if (!$product->get_meta(self::META_IMAGES)) {
                return;
            }
            $is_new = $is_changed && !$product->get_meta(self::META_IMAGE_TRIES);
            if ($is_new || !as_next_scheduled_action(self::IMAGES_HOOK, array($product->get_id()))) {
                as_enqueue_async_action(self::IMAGES_HOOK, array($product->get_id()), 'dropday', false, self::IMAGES_PRIORITY);
            }
        }

        /**
         * What the supplier has left when it has not processed the sales of the last days yet. Sales
         * from before Dropday got this stock are in it already.
         *
         * @param int $stock    The stock in Dropday.
         * @param int $stock_at When the shop got this stock from Dropday.
         * @return int|float
         */
        protected function subtractSales($stock, $product, $stock_at)
        {
            global $wpdb;

            $has_order_tables = class_exists('\\Automattic\\WooCommerce\\Utilities\\OrderUtil') && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
            $orders = $has_order_tables ? "{$wpdb->prefix}wc_orders" : $wpdb->posts;
            $id = $has_order_tables ? 'id' : 'ID';
            $date = $has_order_tables ? 'date_created_gmt' : 'post_date_gmt';
            $type = $has_order_tables ? 'type' : 'post_type';
            $window = time() - self::SALES_WINDOW;

            if ($this->firstRecentOrder === null) {
                // Once per step, so a shop with many orders stays fast
                $this->firstRecentOrder = (int) $wpdb->get_var($wpdb->prepare("SELECT MIN($id) FROM $orders WHERE $type = 'shop_order' AND $date >= %s", gmdate('Y-m-d H:i:s', $window)));
            }
            if (!$this->firstRecentOrder) {
                return $stock;
            }

            // WooCommerce keeps how much an order lowered the stock, and removes it after a cancellation
            $sold = (float) $wpdb->get_var($wpdb->prepare(
                "SELECT SUM(reduced.meta_value) FROM {$wpdb->prefix}woocommerce_order_items item
                JOIN $orders shop_order ON shop_order.$id = item.order_id
                JOIN {$wpdb->prefix}woocommerce_order_itemmeta product ON product.order_item_id = item.order_item_id AND product.meta_key = %s AND product.meta_value = %s
                JOIN {$wpdb->prefix}woocommerce_order_itemmeta reduced ON reduced.order_item_id = item.order_item_id AND reduced.meta_key = '_reduced_stock'
                WHERE item.order_id >= %d AND shop_order.$date >= %s",
                $product->is_type('variation') ? '_variation_id' : '_product_id',
                (string) $product->get_id(),
                $this->firstRecentOrder,
                gmdate('Y-m-d H:i:s', max($window, (int) $stock_at))
            ));

            // Below zero only when the shop sells more than there is
            return $product->backorders_allowed() ? $stock - $sold : max(0, $stock - $sold);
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
            if (array_diff(array('name', 'price'), $this->creates) || empty($row['name']) || !$this->hasPrice($row) || !empty($row['removed_from_feed_at'])) {
                return false;
            }
            // Without its stock, a product is for sale. So wait until the supplier has it.
            if (!in_array('stock', $this->creates, true) && isset($row['stock_quantity']) && (int) $row['stock_quantity'] <= 0) {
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
         * A price of 0 counts as no price: the shop would give the product away.
         */
        protected function hasPrice($row)
        {
            return isset($row['selling_price']) && (float) wc_format_decimal($row['selling_price'], wc_get_price_decimals()) > 0;
        }

        /**
         * The values Dropday has for this product. Without a value, the shop keeps its own.
         */
        protected function getValues($row, $product)
        {
            $values = array();

            if ($product->is_type('external')) {
                // Sold on another site: WooCommerce refuses a stock for it
            } elseif (!empty($row['removed_from_feed_at'])) {
                // The supplier no longer has it. Dropday keeps the last known stock.
                $values['stock'] = 0;
            } elseif (isset($row['stock_quantity'])) {
                $values['stock'] = max(0, (int) $row['stock_quantity']);
            }
            if ($this->hasPrice($row) && !$product->is_type(array('variable', 'grouped'))) {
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
         * or an image could not be downloaded. Only asked by "Sync all", and at night for stock.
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
                    $product->delete_meta_data(self::META_IMAGE_TRIES);
                    break;
                case 'purchase_price':
                    $product->update_meta_data(self::META_PURCHASE_PRICE, $value);
                    break;
                case 'attributes':
                    $this->setAttributes($product, $value);
                    break;
            }
        }

        /**
         * A custom attribute can use a field the shop already has. What the merchant entered is
         * recognized because it is not the value Dropday wrote: it is kept, and comes back when the
         * product rule is gone. Only values of Dropday are removed.
         *
         * @param array $attributes The attributes in Dropday, by name.
         */
        protected function setAttributes($product, $attributes)
        {
            $written = self::readAttributes($product->get_meta(self::META_ATTRIBUTES));

            foreach (array_diff_key($written, $attributes) as $name => $attribute) {
                if ($this->isWritten($product, $name, $attribute)) {
                    if (isset($attribute['own'])) {
                        $product->update_meta_data($name, $attribute['own']);
                    } else {
                        $product->delete_meta_data($name);
                    }
                }
                unset($written[$name]);
            }

            foreach ($attributes as $name => $value) {
                $attribute = isset($written[$name]) ? $written[$name] : array();
                if ($product->meta_exists($name) && !$this->isWritten($product, $name, $attribute)) {
                    $attribute['own'] = $product->get_meta($name);
                }
                $attribute['value'] = $value;
                $product->update_meta_data($name, $value);
                $written[$name] = $attribute;
            }

            // As text: WordPress removes backslashes from the values in an array
            $product->update_meta_data(self::META_ATTRIBUTES, $written ? wp_json_encode($written) : '');
        }

        /**
         * @return array By name: the `value` Dropday wrote, and the merchant's `own` value if there was one.
         */
        public static function readAttributes($meta)
        {
            $attributes = is_string($meta) ? json_decode($meta, true) : null;
            return is_array($attributes) ? $attributes : array();
        }

        /**
         * Whether the field still has the value Dropday wrote.
         */
        protected function isWritten($product, $name, $attribute)
        {
            return isset($attribute['value']) && $product->meta_exists($name) && $product->get_meta($name) === $attribute['value'];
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
         * When one fails, the product has the others until a next try.
         */
        public function importImages($product_id)
        {
            $product = wc_get_product($product_id);
            $urls = $product ? $product->get_meta(self::META_IMAGES) : array();
            if (empty($urls)) {
                return;
            }

            $image_ids = array();
            $has_failed = false;
            foreach ((array) $urls as $url) {
                $image_id = $this->getImage($url, $product->get_id());
                if (is_wp_error($image_id)) {
                    $has_failed = true;
                    $this->log('warning', sprintf('image of product "%s" not imported: %s', $product->get_sku(), $image_id->get_error_message()));
                } elseif ($image_id) {
                    $image_ids[] = $image_id;
                }
            }

            if ($image_ids) {
                $product->set_image_id(array_shift($image_ids));
                if (!$product->is_type('variation')) {
                    $product->set_gallery_image_ids($image_ids);
                }
            }

            $tries = (int) $product->get_meta(self::META_IMAGE_TRIES);
            $retries = self::IMAGE_RETRIES;
            if ($has_failed && isset($retries[$tries])) {
                $product->update_meta_data(self::META_IMAGE_TRIES, $tries + 1);
                as_schedule_single_action(time() + $retries[$tries] * HOUR_IN_SECONDS, self::IMAGES_HOOK, array($product->get_id()), 'dropday-retry');
            } else {
                $product->delete_meta_data(self::META_IMAGES);
                $product->delete_meta_data(self::META_IMAGE_TRIES);
                if (!$image_ids && !$product->get_image_id()) {
                    // Forget the images, so the next import tries again
                    $synced = (array) $product->get_meta(self::META_SYNCED);
                    unset($synced['images']);
                    $product->update_meta_data(self::META_SYNCED, $synced);
                }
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
