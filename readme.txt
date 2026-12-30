=== Dropday - Dropship Order Automation ===
Contributors: dropday
Tags: dropshipping, automation, order automation, email to suppliers
Requires at least: 5.0
Tested up to: 7.1
WC requires at least: 3.2
WC tested up to: 11.2
Requires PHP: 7.0
Requires Plugins: woocommerce
Stable tag: 1.1.2
License: GNU General Public License v3.0
License URI: http://www.gnu.org/licenses/gpl-3.0.html

Automatically sync your WooCommerce orders to Dropday for dropship order automation.

== Description ==

Dropday - Automatically synchronizes your WooCommerce orders to the Dropday platform, enabling seamless dropship order processing and automation.

= Features =

* Automatic order synchronization when orders are paid
* Choose the order status that sends orders to Dropday (e.g. Completed)
* Support for various cost-of-goods plugins
* Configurable product meta data whitelist
* Delivery date support from popular delivery date plugins
* Product taxonomy terms (tags, categories, brands, attributes) sent as order line labels
* Configurable order meta data whitelist, sent as custom order data (e.g. extra checkout fields)
* Track and trace added to the order as WooCommerce fulfillments, one per shipment with the products in it, also when an order is split across suppliers
* Import products from Dropday: create new products and keep stock, prices, names, descriptions or images up to date. You choose this in Dropday (off by default)
* Live/Test mode toggle

== Installation ==

1. Download the Dropday plugin
2. Go to the admin area of your store
3. In the admin area, go to 'Plugins' and then 'Add New' and choose 'Upload Plugin'
4. Click on 'select file', upload the .zip file and click on 'Install Now'
5. Click on 'Activate Plugin'

== Configuration ==

Go to Settings → Dropday

1. Enter your API Key and Account ID from your Dropday Dashboard
2. Optionally choose the order status that sends orders to Dropday under 'Send orders on status', in the section about orders (default: any paid status)
3. Check 'Live mode' when you are ready to process real orders

When you save the settings, the plugin adds a webhook to your Dropday account, so Dropday can send track and trace back to your store. You can see it under Webhooks in your Dropday settings. Use the 'Install webhook' button under 'Track and trace' to install it again, for example after rotating its secret in Dropday.

= Importing products =

The section about products in the settings links to the choices in Dropday. Products are matched on SKU. In Dropday, under Products → Settings, you choose which fields a new product gets and which fields to update. You can follow the import there, under Sync. The import runs in the background after you save that choice, after Dropday updates a product feed, and when you change the settings of this plugin. It works in short steps with a pause in between, so a large feed does not slow down your store. It only reads what changed; once a night it compares all products.

* A new product is published in your store once it has a name and a selling price in Dropday. You set selling prices with product rules in Dropday.
* A selling price of 0 counts as no price.
* If you leave out stock for new products, a product is added once the supplier has it in stock.
* A product without a SKU in Dropday is not imported.
* Only values that changed in Dropday are written, so your own changes stay until Dropday has a new value for that field. Stock is different, if you keep it up to date: orders lower it, so every night it is set to the stock in Dropday, minus what you sold in the last three days since Dropday got that stock. The supplier may not have processed those orders yet.
* 'Sync all' in Dropday (Products → Settings) starts over: it adds missing products again and overwrites your own changes, for the fields you keep up to date.
* When Dropday has no value for a field, your store keeps its own. For example, after you delete a price rule, products keep their last price until another rule sets a new one.
* Dropday sets the regular price. A sale price you set in your store stays.
* Prices in Dropday are without VAT. If your store enters prices with VAT, the plugin adds it.
* A product the supplier removed from the feed gets a stock of 0, if you keep stock up to date.
* A product that is no longer in Dropday, for example because you switched off its feed, becomes a draft. It is published again when it returns. This only happens to products the plugin added or keeps up to date. If you publish it again yourself, it stays published.
* When Dropday has no products at all, or more than half of them are gone at once, they stay in your store until the next night. If they are still gone then, they become drafts. This protects your store against a mistake. The WooCommerce log says so when it happens.
* The plugin never deletes products. A product you delete yourself comes back as long as Dropday has it, though not while it is in the trash. Turn it off in Dropday to keep it out of your store.
* Images are downloaded once. If a download fails, it is tried three more times in the next 31 hours. A supplier that changes a picture has to give it a new address.
* Custom attributes and purchase prices from Dropday are saved as product meta data, whichever fields you choose, and sent back with the order.
* A custom attribute with the name of a custom field you already use fills in that field. After you remove the product rule, your own value is back. Values that came from Dropday are removed.

== External Services ==

This plugin connects to the Dropday API to synchronize your WooCommerce orders for dropship order automation.
Endpoint: https://dropday.io/api/v1
Documentation: https://docs.dropday.io/

= What data is sent =

When an order is sent to Dropday (see "When data is sent"), the following data is sent to the Dropday API:

* Order ID and total amount
* Customer shipping address (name, company, address, city, postcode, country, phone)
* Customer email address
* Shipping method and cost
* Customer notes
* Delivery date (if available from delivery date plugins)
* Product information (name, SKU, quantity, price, image, brand, category)
* Product purchase price (if available from cost-of-goods plugins)
* Product taxonomy terms (tags, categories, brands, attributes) as order line labels
* Custom product attributes that were imported from Dropday
* Order meta fields chosen under "Order Meta Data Whitelist" (none by default)

To receive track and trace and product updates, the plugin registers a webhook in your Dropday account with your store's webhook URL (https://your-store.com/wp-json/dropday/v1/webhook) and the version of this plugin.

While it imports products, the plugin tells Dropday how that goes: how many products it checked, changed, hid and could not import, and the error if it failed.

= When data is sent =

Order data is sent automatically when:

* An order status changes to a paid status in WooCommerce (default)
* Or, if a status is chosen under 'Send orders on status', an order changes to that status

By default an order can be sent again at the next paid status, for example 'Processing' and then 'Completed'. Dropday refuses the second one, so it does not become a double order, and you see a note on the order. Choose one status to avoid this.

The product price that is sent is the current price in your store. Discounts on the order are not part of it.

The webhook is registered when the settings are saved, when you click 'Install webhook' (or on the first visit to the admin after updating the plugin), and removed when the plugin is deactivated.

= What data is received =

The plugin gets the products of your Dropday account when they change, and uses them if you turned this on in Dropday: SKU, EAN, name, description, images, prices, stock and custom attributes. Images are downloaded from the address in the supplier's feed.

When a supplier ships its part of an order, Dropday sends the tracking code, the tracking link, the carrier and the products in that shipment to your store. The plugin adds these to the WooCommerce order as a fulfillment, which WooCommerce shows on the order and emails to the customer. When an order is split across suppliers, each shipment gets its own fulfillment.

This uses WooCommerce Order Fulfillments (WooCommerce 10.7 or newer), which the plugin turns on, as WooCommerce has no setting for it yet.

= Service Provider =

This service is provided by Dropday.

* Service website: https://get.dropday.io
* Terms of Service: https://get.dropday.io/terms-of-service
* Privacy Policy: https://get.dropday.io/terms-of-service

== Frequently Asked Questions ==

= Where do I find my API Key and Account ID? =

You can find your API Key and Account ID in your Dropday Dashboard at https://dropday.io

= Does this plugin require WooCommerce? =

Yes, this plugin requires WooCommerce to be installed and activated.

== Changelog ==

= 1.1.0 =
* Updated plugin name for compliance
* Added Requires Plugins header for WooCommerce dependency
* Improved internationalization with proper text domain
* Security improvements with proper escaping
* Updated compatibility to WordPress 6.9 and WooCommerce 9.4

= 1.0.3 =
* Added configurable delivery date meta fields
* Added configurable purchase price meta fields
* Added product meta data whitelist feature

= 1.0.2 =
* Initial public release

== Upgrade Notice ==

= 1.1.0 =
This version includes important security and compliance updates. Please update immediately.
