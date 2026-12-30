<?php

use Automattic\WooCommerce\Admin\Features\Fulfillments\Fulfillment;
use Automattic\WooCommerce\Admin\Features\Fulfillments\FulfillmentsController;
use Dropday\WooCommerce\Order\Plugin;

/**
 * Adds the shipments of a Dropday webhook to a real WooCommerce order.
 */
class ShipmentTest extends WP_UnitTestCase
{
    const SECRET = 'test-secret';

    /** @var Plugin */
    private $plugin;

    /** @var WC_Order */
    private $order;

    // Order item ID per product
    private $items = array();
    // Fulfillment ID of every email WooCommerce was asked to send the customer
    private $created = array();
    private $updated = array();

    public function set_up()
    {
        parent::set_up();

        // The plugin adds no fulfillments either in a WooCommerce version without this class.
        if (!class_exists(Fulfillment::class)) {
            $this->markTestSkipped('This WooCommerce version has no fulfillments the plugin can use.');
        }

        update_option('wp_dropday', array('apiKey' => 'test', 'accountId' => '1'));
        update_option('wp_dropday_webhook', array('id' => 1, 'secret' => self::SECRET));
        $this->plugin = new Plugin(dirname(__DIR__) . '/wp_dropday.php', 'DropdayOrder');
        $this->plugin->enableFulfillments();
        // WooCommerce makes the tables while it starts, which was before the feature was on.
        wc_get_container()->get(FulfillmentsController::class)->initialize_fulfillments();

        $this->order = wc_create_order();
        foreach (array('PEN' => 2, 'BOOK' => 3) as $sku => $quantity) {
            $product = new WC_Product_Simple();
            $product->set_props(array('name' => $sku, 'sku' => $sku, 'regular_price' => '10'));
            $product->save();
            $this->items[$sku] = $this->order->add_product($product, $quantity);
        }
        $this->order->save();

        add_action('woocommerce_fulfillment_created_notification', function ($order_id, $fulfillment) {
            $this->created[] = $fulfillment->get_id();
        }, 10, 2);
        add_action('woocommerce_fulfillment_updated_notification', function ($order_id, $fulfillment) {
            $this->updated[] = $fulfillment->get_id();
        }, 10, 2);
    }

    public function test_every_shipment_gets_its_own_fulfillment_and_email()
    {
        $this->assertSame('Shipment added.', $this->receive(array('PEN' => 2), '3SFIRST', 11, 'S1'));
        $this->assertSame('Shipment added.', $this->receive(array('BOOK' => 3), '3SSECOND', 12, 'S2'));

        $fulfillments = $this->fulfillments();
        $this->assertSame(array(
            array('S1', '3SFIRST', array($this->items['PEN'] => 2)),
            array('S2', '3SSECOND', array($this->items['BOOK'] => 3)),
        ), array_map(array($this, 'summary'), $fulfillments));
        $this->assertSame(array_map(function ($fulfillment) {
            return $fulfillment->get_id();
        }, $fulfillments), $this->created);
        $this->assertSame(array(), $this->updated);
    }

    public function test_the_same_shipment_is_added_once()
    {
        $this->receive(array('PEN' => 2), '3SFIRST', 11, 'S1');
        $this->receive(array('BOOK' => 3), '3SSECOND', 12, 'S2');

        $this->assertSame('Shipment already added.', $this->receive(array('PEN' => 2), '3SFIRST', 11, 'S1'));
        $this->assertCount(2, $this->fulfillments());
        $this->assertCount(2, $this->created);
    }

    public function test_a_shipment_without_a_number_is_still_told_apart()
    {
        $this->receive(array('PEN' => 2), '3SFIRST', 11, 'S1');
        $this->receive(array('BOOK' => 3), '3SREST', 12, null);

        $this->assertSame(array('S1', ''), array_map(function ($fulfillment) {
            return $this->summary($fulfillment)[0];
        }, $this->fulfillments()));
    }

    public function test_a_webhook_without_a_shipment_updates_the_fulfillment_of_the_supplier_order()
    {
        $products = array('PEN' => 2, 'BOOK' => 3);
        $this->assertSame('Shipment added.', $this->receive($products, '3SOLD'));
        $this->assertSame('Shipment already added.', $this->receive($products, '3SOLD'));
        $this->assertSame('Shipment updated.', $this->receive($products, '3SNEW'));

        $fulfillments = $this->fulfillments();
        $this->assertCount(1, $fulfillments);
        $this->assertSame(array('', '3SNEW', array($this->items['PEN'] => 2, $this->items['BOOK'] => 3)), $this->summary($fulfillments[0]));
        $this->assertCount(1, $this->created);
        $this->assertCount(1, $this->updated);
    }

    private function receive($products, $tracking_code, $shipment_id = 0, $shipment_number = null)
    {
        $data = array(
            'supplier_order_id' => 7,
            'tracking_code' => $tracking_code,
            'tracking_url' => 'https://example.test/' . $tracking_code,
            'order' => array('external_id' => (string) $this->order->get_id(), 'order_lines' => array()),
        );
        foreach ($products as $sku => $quantity) {
            $data['order']['order_lines'][] = array('external_id' => (string) $this->items[$sku], 'quantity' => $quantity);
        }
        if ($shipment_id) {
            $data += array('shipment_id' => $shipment_id, 'shipment_number' => $shipment_number);
        }

        $request = new WP_REST_Request('POST', '/dropday/v1/webhook');
        $request->set_body(wp_json_encode(array('event' => 'supplier_order.shipped', 'data' => $data)));
        $request->set_header('X-Dropday-Signature', hash_hmac('sha256', $request->get_body(), self::SECRET));
        $response = $this->plugin->onWebhook($request);
        $this->assertSame(200, $response->get_status(), $response->get_data()['message']);

        return $response->get_data()['message'];
    }

    /** @return Fulfillment[] in the order they were added */
    private function fulfillments()
    {
        $fulfillments = array_values(WC_Data_Store::load('order-fulfillment')->read_fulfillments(WC_Order::class, (string) $this->order->get_id()));
        usort($fulfillments, function ($a, $b) {
            return $a->get_id() - $b->get_id();
        });

        return $fulfillments;
    }

    /** @return array Shipment number, tracking number and quantity per order item */
    private function summary($fulfillment)
    {
        return array(
            (string) $fulfillment->get_meta('_dropday_shipment_number'),
            $fulfillment->get_meta('_tracking_number'),
            array_map('intval', array_column($fulfillment->get_items(), 'qty', 'item_id')),
        );
    }
}
