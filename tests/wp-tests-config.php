<?php

define('ABSPATH', '/wordpress/');
define('DB_NAME', 'tests');
define('DB_USER', 'root');
define('DB_PASSWORD', 'tests');
define('DB_HOST', 'db');
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');
define('WP_TESTS_DOMAIN', 'example.test');
define('WP_TESTS_EMAIL', 'admin@example.test');
define('WP_TESTS_TITLE', 'Tests');
define('WP_PHP_BINARY', 'php');
define('WP_DEBUG', true);
// WordPress undoes every test with a transaction, which one of WooCommerce would end.
define('WC_USE_TRANSACTIONS', false);

$table_prefix = 'tests_';
