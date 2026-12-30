<?php

use Automattic\WooCommerce\Utilities\OrderUtil;
use Dropday\WooCommerce\Order\Plugin;
use Dropday\WooCommerce\Order\ProductImport;

/**
 * Imports products from a mocked Dropday API into a real WooCommerce.
 */
class ProductImportTest extends WP_UnitTestCase
{
    const FIELDS = array('name', 'selling_price', 'stock_quantity', 'description', 'images');

    /** @var ProductImport */
    private $import;

    // What the mocked API answers
    private $rows = array();
    private $create = self::FIELDS;
    private $update = self::FIELDS;
    private $is_down = false;
    private $broken_images = array();
    private $can_report = true;
    // What the plugin told Dropday about its imports
    private $reports = array();
    // How often the plugin asked WooCommerce to run the tasks
    private $queue_runs = 0;

    public function set_up()
    {
        parent::set_up();

        add_filter('pre_http_request', array($this, 'answer'), 10, 3);
        update_option('wp_dropday', array('apiKey' => 'test', 'accountId' => '1'));
        $plugin = new Plugin(dirname(__DIR__) . '/wp_dropday.php', 'DropdayOrder');
        $plugin->onInit();
        $this->import = new ProductImport($plugin);
        $this->import->deactivate();
    }

    public function test_orders_are_stored_where_this_run_expects_them()
    {
        $this->assertSame(getenv('ORDER_TABLES') !== 'no', OrderUtil::custom_orders_table_usage_is_enabled());
    }

    public function test_a_new_product_gets_the_values_of_dropday()
    {
        $this->rows = array($this->row(1, 'CHAIR', array('description' => 'Wood', 'custom' => array('uom' => 'FP'), 'purchase_price' => 4)));
        $this->import();

        $product = $this->product('CHAIR');
        $this->assertSame('Test CHAIR', $product->get_name());
        $this->assertSame('publish', $product->get_status());
        $this->assertEquals(10, $product->get_regular_price());
        $this->assertEquals(5, $product->get_stock_quantity());
        $this->assertSame('Wood', $product->get_description());
        $this->assertSame('FP', $product->get_meta('uom'));
        $this->assertSame('4', $product->get_meta('_purchase_price'));
    }

    public function test_only_sync_all_overwrites_a_change_of_the_merchant()
    {
        $this->rows = array($this->row(1, 'CHAIR'));
        $this->import();
        $this->change('CHAIR', array('name' => 'Mine'));

        $this->import();
        $this->assertSame('Mine', $this->product('CHAIR')->get_name());

        $this->import(ProductImport::START_OVER);
        $this->assertSame('Test CHAIR', $this->product('CHAIR')->get_name());
    }

    public function test_the_value_of_the_merchant_is_back_when_the_attribute_is_gone()
    {
        $this->rows = array($this->row(1, 'CHAIR'));
        $this->import();
        $product = $this->product('CHAIR');
        $product->update_meta_data('uom', 'Mine');
        $product->save();

        $this->rows[0]['custom'] = array('uom' => 'FP', 'back\\slash' => '1');
        $this->import();
        $this->assertSame('FP', $this->product('CHAIR')->get_meta('uom'));

        $this->rows[0]['custom'] = array();
        $this->import();
        $this->assertSame('Mine', $this->product('CHAIR')->get_meta('uom'));
        $this->assertFalse($this->product('CHAIR')->meta_exists('back\\slash'));
    }

    public function test_stock_is_back_when_the_supplier_had_time_to_process_the_sale()
    {
        $this->rows = array($this->row(1, 'CHAIR'));
        $this->import();
        $this->gotStockDaysAgo('CHAIR', 10);
        $this->sell('CHAIR', 5, 5);
        $this->assertFalse($this->product('CHAIR')->is_in_stock());

        $this->import();

        $this->assertEquals(5, $this->product('CHAIR')->get_stock_quantity());
        $this->assertTrue($this->product('CHAIR')->is_in_stock());
    }

    public function test_a_recent_sale_is_subtracted_from_the_stock_unless_it_was_cancelled()
    {
        $this->rows = array($this->row(1, 'CHAIR'));
        $this->import();
        $this->gotStockDaysAgo('CHAIR', 10);
        $this->sell('CHAIR', 2, 1);
        $this->sell('CHAIR', 1, 1)->update_status('cancelled');
        $this->change('CHAIR', array('stock_quantity' => 0));

        $this->import();

        $this->assertEquals(3, $this->product('CHAIR')->get_stock_quantity());
    }

    public function test_a_sale_from_before_the_stock_of_dropday_is_not_subtracted_again()
    {
        $this->rows = array($this->row(1, 'CHAIR'));
        $this->import();
        $this->gotStockDaysAgo('CHAIR', 1);
        $this->sell('CHAIR', 2, 2);

        $this->import();

        $this->assertEquals(5, $this->product('CHAIR')->get_stock_quantity());
    }

    public function test_an_error_in_another_plugin_only_skips_that_product()
    {
        $this->rows = array($this->row(1, 'CHAIR'), $this->row(2, 'BAD'), $this->row(3, 'TABLE'));
        add_action('woocommerce_before_product_object_save', function ($product) {
            if ($product->get_sku() === 'BAD') {
                throw new TypeError('Not of this plugin');
            }
        });

        $this->import();

        $this->assertNotNull($this->product('CHAIR'));
        $this->assertNull($this->product('BAD'));
        $this->assertNotNull($this->product('TABLE'));
        $this->assertFalse($this->option('state'));
    }

    public function test_a_product_that_keeps_stopping_the_server_is_skipped()
    {
        $this->rows = $this->manyRows(15);
        // Running out of memory leaves the state of that moment, and nothing after it.
        $crashes = 0;
        $state = null;
        add_action('woocommerce_before_product_object_save', function ($product) use (&$crashes, &$state) {
            if ($product->get_sku() === 'P13') {
                $crashes++;
                $state = $this->option('state');
                throw new Error('Out of memory');
            }
        });

        $this->import->start(ProductImport::ALL);
        for ($step = 0; $step < 10 && ($this->option('state') || $this->option('requested')); $step++) {
            $state = null;
            $this->runStep();
            if ($state) {
                foreach (array('P14', 'P15') as $sku) {
                    $this->product($sku) && $this->product($sku)->delete(true);
                }
                update_option('wp_dropday_import_state', $state);
            }
        }

        // Twice before the import saves progress per product, and twice after that.
        $this->assertSame(4, $crashes);
        $this->assertFalse($this->option('state'));
        $this->assertNull($this->product('P13'));
        $this->assertNotNull($this->product('P12'));
        $this->assertNotNull($this->product('P15'));
    }

    public function test_a_few_missing_products_are_hidden_and_come_back()
    {
        $this->rows = $this->manyRows(15);
        $this->import();

        $this->rows = $this->manyRows(13);
        $this->import();
        $this->assertSame(13, $this->countPublished());

        $this->rows = $this->manyRows(15);
        $this->import();
        $this->assertSame(15, $this->countPublished());
    }

    /**
     * @dataProvider few_products
     */
    public function test_most_products_are_only_hidden_when_they_are_still_gone_the_next_night($left)
    {
        $this->rows = $this->manyRows(15);
        $this->import();

        $this->rows = $this->manyRows($left);
        $this->import();
        $this->import();
        $this->assertSame(15, $this->countPublished());

        update_option('wp_dropday_import_missing', time() - DAY_IN_SECONDS);
        $this->import();
        $this->assertSame($left, $this->countPublished());
    }

    public static function few_products()
    {
        return array('an empty answer' => array(0), 'a part' => array(3));
    }

    public function test_products_that_are_back_the_next_night_are_not_hidden_later()
    {
        $this->rows = $this->manyRows(15);
        $this->import();
        $this->rows = array();
        $this->import();
        $this->assertNotFalse($this->option('missing'));

        $this->rows = $this->manyRows(15);
        $this->import();
        $this->assertFalse($this->option('missing'));
    }

    public function test_a_hidden_product_the_merchant_published_again_stays()
    {
        $this->rows = array($this->row(1, 'CHAIR'), $this->row(2, 'TABLE'));
        $this->import();
        $this->rows = array($this->row(1, 'CHAIR'));
        $this->import();
        $this->assertSame('draft', $this->product('TABLE')->get_status());

        $this->change('TABLE', array('status' => 'publish'));
        $this->import();
        $this->assertSame('publish', $this->product('TABLE')->get_status());

        // Back in Dropday and gone again: that is new.
        $this->rows[] = $this->row(2, 'TABLE');
        $this->import();
        array_pop($this->rows);
        $this->import();
        $this->assertSame('draft', $this->product('TABLE')->get_status());
    }

    public function test_sync_all_that_failed_is_done_by_the_next_import()
    {
        $this->rows = array($this->row(1, 'CHAIR'));
        $this->import();
        $this->change('CHAIR', array('name' => 'Mine'));

        $this->is_down = true;
        $this->import(ProductImport::START_OVER);
        $this->assertFalse($this->option('state'));
        $this->assertFalse(as_next_scheduled_action(ProductImport::STEP_HOOK), 'It should not keep trying during an outage.');

        $this->is_down = false;
        $this->import(ProductImport::CHANGES);
        $this->assertSame('Test CHAIR', $this->product('CHAIR')->get_name());
    }

    public function test_sync_all_that_nothing_continues_is_done_by_the_next_import()
    {
        $this->is_down = true;
        $this->import->start(ProductImport::START_OVER);
        $this->runStep();
        update_option('wp_dropday_import_state', array('updated' => time() - HOUR_IN_SECONDS) + $this->option('state'));

        $this->import->start(ProductImport::CHANGES);

        $this->assertFalse($this->option('state'));
        $this->assertSame(ProductImport::START_OVER, $this->option('requested'));
    }

    /**
     * @dataProvider products_not_for_sale
     */
    public function test_a_product_that_can_not_be_sold_is_not_added($create, $values)
    {
        $this->create = $create;
        $this->rows = array($this->row(1, 'CHAIR', $values));
        $this->import();

        $this->assertNull($this->product('CHAIR'));
    }

    public static function products_not_for_sale()
    {
        return array(
            'price not chosen' => array(array('name'), array()),
            'stock not chosen and sold out' => array(array('name', 'selling_price'), array('stock_quantity' => 0)),
            'price of 0' => array(self::FIELDS, array('selling_price' => 0)),
            'no price' => array(self::FIELDS, array('selling_price' => null)),
            'no name' => array(self::FIELDS, array('name' => '')),
            'no SKU' => array(self::FIELDS, array('sku' => '')),
        );
    }

    public function test_a_price_of_0_keeps_the_price_of_the_shop()
    {
        $this->rows = array($this->row(1, 'CHAIR'));
        $this->import();
        $this->rows[0]['selling_price'] = 0;
        $this->import();

        $this->assertEquals(10, $this->product('CHAIR')->get_regular_price());
    }

    public function test_an_external_product_gets_its_price()
    {
        $product = new WC_Product_External();
        $product->set_props(array('name' => 'Elsewhere', 'sku' => 'CHAIR', 'regular_price' => 1));
        $product->save();
        $this->rows = array($this->row(1, 'CHAIR'));
        $this->import();

        $this->assertEquals(10, $this->product('CHAIR')->get_regular_price());
    }

    public function test_an_image_that_failed_is_tried_again()
    {
        $this->broken_images = array('front.png');
        $this->rows = array($this->row(1, 'CHAIR', array('images' => array('http://images.test/front.png', 'http://images.test/side.png'))));
        $this->import();
        $id = $this->product('CHAIR')->get_id();

        $this->downloadImages($id);
        $this->assertSame(array('side.png'), $this->images('CHAIR'));
        $this->assertGreaterThan(time() + 3000, as_next_scheduled_action(ProductImport::IMAGES_HOOK, array($id)));

        $this->broken_images = array();
        $this->downloadImages($id);
        $this->assertSame(array('front.png', 'side.png'), $this->images('CHAIR'));
        $this->assertFalse(as_next_scheduled_action(ProductImport::IMAGES_HOOK, array($id)));
    }

    public function test_an_image_that_keeps_failing_is_tried_three_more_times()
    {
        $this->broken_images = array('front.png');
        $this->rows = array($this->row(1, 'CHAIR', array('images' => array('http://images.test/front.png', 'http://images.test/side.png'))));
        $this->import();
        $id = $this->product('CHAIR')->get_id();

        for ($tries = 0; as_next_scheduled_action(ProductImport::IMAGES_HOOK, array($id)) && $tries < 10; $tries++) {
            $this->downloadImages($id);
        }

        $this->assertSame(4, $tries);
    }

    public function test_deactivation_removes_the_tasks_and_activation_continues()
    {
        $this->rows = array($this->row(1, 'CHAIR', array('images' => array('http://images.test/front.png'))));
        $this->import();
        $this->assertNotFalse(as_next_scheduled_action(ProductImport::IMAGES_HOOK));

        $this->import->deactivate();
        foreach (array(ProductImport::IMAGES_HOOK, ProductImport::STEP_HOOK, ProductImport::NIGHTLY_HOOK) as $hook) {
            $this->assertFalse(as_next_scheduled_action($hook), $hook);
        }

        $this->import();
        $this->assertNotFalse(as_next_scheduled_action(ProductImport::IMAGES_HOOK));
    }

    public function test_dropday_can_follow_the_import()
    {
        $this->rows = array($this->row(1, 'CHAIR'), $this->row(2, 'BAD'), $this->row(3, 'TABLE'));
        $this->import();
        $this->reports = array();
        array_pop($this->rows);
        $this->rows[0]['selling_price'] = 20;
        $this->rows[1]['selling_price'] = 20;
        add_action('woocommerce_before_product_object_save', function ($product) {
            if ($product->get_sku() === 'BAD') {
                throw new TypeError('Not of this plugin');
            }
        });

        $this->import->start(ProductImport::CHANGES, 'event-1');
        $this->import(ProductImport::START_OVER, 'event-2');

        $first = $this->reports[0];
        $last = end($this->reports);
        $this->assertTrue(wp_is_uuid($first['id']));
        $this->assertCount(1, array_unique(array_column($this->reports, 'id')));
        $this->assertSame(array('running', 'start_over', array('event-1', 'event-2'), 0), array($first['status'], $first['type'], $first['event_ids'], $first['read']));
        $this->assertSame(array('completed', 2, 1, 1, 1, null), array($last['status'], $last['read'], $last['changed'], $last['hidden'], $last['failed'], $last['message']));

        $this->import();
        $this->assertSame(array(), end($this->reports)['event_ids'], 'The next import has events of its own.');
    }

    public function test_dropday_is_told_why_an_import_failed_or_hid_nothing()
    {
        $this->rows = $this->manyRows(15);
        $this->import();

        $this->is_down = true;
        $this->import();
        $this->assertSame('failed', end($this->reports)['status']);
        $this->assertStringContainsString('Not available', end($this->reports)['message']);

        // Works again at the second attempt.
        $this->import->start(ProductImport::ALL);
        $this->runStep();
        $this->is_down = false;
        $this->import();
        $this->assertSame(array('completed', null), array(end($this->reports)['status'], end($this->reports)['message']));

        $this->rows = array();
        $this->import();
        $this->assertSame('completed', end($this->reports)['status']);
        $this->assertStringContainsString('15 products of the shop are not among them', end($this->reports)['message']);
    }

    public function test_an_import_does_not_wait_for_wp_cron()
    {
        $this->import->start(ProductImport::CHANGES, 'event-1');
        $this->assertSame(1, $this->queue_runs);

        // One that is already running continues by itself.
        $this->is_down = true;
        $this->runStep();
        $this->assertNotFalse($this->option('state'));
        $this->import->start(ProductImport::CHANGES, 'event-2');
        $this->assertSame(1, $this->queue_runs);
    }

    public function test_the_import_does_not_need_the_report()
    {
        $this->can_report = false;
        $this->rows = array($this->row(1, 'CHAIR'));
        $this->import();

        $this->assertNotNull($this->product('CHAIR'));
        $this->assertFalse($this->option('state'));
    }

    /** Runs the import until it ends or waits for the next one. */
    private function import($type = ProductImport::ALL, $event = '')
    {
        $this->import->start($type, $event);
        for ($step = 0; $step < 30; $step++) {
            $this->runStep();
            if (!$this->option('state')) {
                return;
            }
        }
        $this->fail('The import does not end.');
    }

    private function runStep()
    {
        $state = $this->option('state');
        $this->import->runStep($state ? $state['run'] : '', $state ? $state['step'] : 0);
    }

    private function downloadImages($product_id)
    {
        as_unschedule_all_actions(ProductImport::IMAGES_HOOK);
        $this->import->importImages($product_id);
    }

    private function option($name)
    {
        return get_option('wp_dropday_import_' . $name);
    }

    private function row($id, $sku, $values = array())
    {
        return $values + array('id' => $id, 'sku' => $sku, 'name' => "Test $sku", 'selling_price' => 10, 'stock_quantity' => 5);
    }

    private function manyRows($count)
    {
        return array_map(function ($id) {
            return $this->row($id, "P$id");
        }, $count ? range(1, $count) : array());
    }

    private function product($sku)
    {
        $id = wc_get_product_id_by_sku($sku);
        return $id ? wc_get_product($id) : null;
    }

    private function change($sku, $props)
    {
        $product = $this->product($sku);
        $product->set_props($props);
        $product->save();
    }

    private function countPublished()
    {
        return count(wc_get_products(array('limit' => -1, 'status' => 'publish', 'return' => 'ids')));
    }

    /** The file names of the images in the shop, the main one first. */
    private function images($sku)
    {
        $product = $this->product($sku);
        return array_map(function ($id) {
            return basename(get_post_meta($id, '_dropday_image_url', true));
        }, array_merge(array($product->get_image_id()), $product->get_gallery_image_ids()));
    }

    private function sell($sku, $quantity, $days_ago)
    {
        $order = wc_create_order();
        $order->add_product($this->product($sku), $quantity);
        $order->set_date_created(time() - $days_ago * DAY_IN_SECONDS);
        $order->save();
        $order->update_status('processing');
        return wc_get_order($order->get_id());
    }

    private function gotStockDaysAgo($sku, $days)
    {
        $product = $this->product($sku);
        $product->update_meta_data(ProductImport::META_SYNCED, array('stock_at' => time() - $days * DAY_IN_SECONDS) + $product->get_meta(ProductImport::META_SYNCED));
        $product->save();
    }

    /** Every request of the plugin ends here; nothing goes outside. */
    public function answer($response, $args, $url)
    {
        if (strpos($url, 'http://images.test/') === 0) {
            if (in_array(basename($url), $this->broken_images, true)) {
                return new WP_Error('http_request_failed', 'Image not available');
            }
            // The smallest PNG
            file_put_contents($args['filename'], base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
            return $this->response('', $args['filename']);
        }
        if (strpos($url, 'action=as_async_request_queue_runner') !== false) {
            $this->queue_runs++;
            return $this->response('');
        }
        if (strpos($url, 'https://dropday.io/api/v1/product-syncs/') === 0 && $this->can_report) {
            $this->assertSame('PUT', $args['method']);
            $this->reports[] = array('id' => basename($url)) + json_decode($args['body'], true);
            return $this->response('{}');
        }
        if (strpos($url, 'https://dropday.io/api/v1/products') !== 0 || $this->is_down) {
            return new WP_Error('http_request_failed', 'Not available: ' . $url);
        }

        parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $query);
        $rows = array_filter($this->rows, function ($row) use ($query) {
            return $row['id'] > $query['after'];
        });
        return $this->response(wp_json_encode(array(
            'data' => array_slice($rows, 0, 100),
            'per_page' => 100,
            'next_changed_since' => gmdate('c'),
            'has_removed_products' => false,
            'sync' => array('create' => $this->create, 'update' => $this->update),
        )));
    }

    private function response($body, $filename = null)
    {
        return array('headers' => array(), 'body' => $body, 'response' => array('code' => 200, 'message' => 'OK'), 'cookies' => array(), 'filename' => $filename);
    }
}
