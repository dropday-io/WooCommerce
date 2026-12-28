<?php

/**
 * Plugin Name: Dropday - Dropship Order Automation
 * Plugin URI: https://get.dropday.io/
 * Description: Order synchronisation with Dropday drop-shipping automation.
 * Version: 2.1.0
 * Tested up to: 7.1
 * WC requires at least: 3.2
 * WC tested up to: 11.2
 * Requires Plugins: woocommerce
 * Author: Contact Dropday Support
 * Author URI: https://get.dropday.io/contact
 * Developer: Sergio Talom
 * Developer URI: https://get.dropday.io/
 * Text Domain: dropday-for-woocommerce
 *
 * Copyright: © 2024 Dropday, Nl.
 * License: GNU General Public License v3.0
 * License URI: http://www.gnu.org/licenses/gpl-3.0.html
 */

namespace Dropday\WooCommerce\Order;

defined('ABSPATH') || exit;
require_once(__DIR__ . '/inc/ProductImport.php');
require_once(__DIR__ . '/inc/Plugin.php');
	
(new Plugin(
        __FILE__, 
        'DropdayOrder', 
        '',
        '2.1.0'
    )
)->register();
