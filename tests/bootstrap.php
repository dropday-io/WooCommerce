<?php

define('WP_TESTS_PHPUNIT_POLYFILLS_PATH', '/tools/vendor/yoast/phpunit-polyfills');
$library = '/tools/vendor/wp-phpunit/wp-phpunit';
require '/tools/vendor/autoload.php';
require_once $library . '/includes/functions.php';

tests_add_filter('muplugins_loaded', function () {
    require WP_PLUGIN_DIR . '/woocommerce/woocommerce.php';
    require dirname(__DIR__) . '/wp_dropday.php';
});

tests_add_filter('setup_theme', function () {
    WC_Install::install();
    // Newer shops keep orders in their own tables, older ones in the posts table.
    wc_get_container()->get(Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class)->create_database_tables();
    update_option('woocommerce_custom_orders_table_enabled', getenv('ORDER_TABLES') === 'no' ? 'no' : 'yes');
});

require $library . '/includes/bootstrap.php';
