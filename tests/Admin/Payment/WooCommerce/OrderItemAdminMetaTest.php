<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\WooCommerce;

use MHMRentiva\Admin\Payment\WooCommerce\OrderItemAdminMeta;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * The rental line on WooCommerce's admin order screen shows no raw internal
 * keys and links its booking; nothing else that reads the line changes.
 *
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\OrderItemAdminMeta
 */
final class OrderItemAdminMetaTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;

	private int $booking_id = 0;

	private ?\WC_Order $order = null;

	private ?\WC_Order_Item_Product $item = null;

	public function setUp(): void
	{
		parent::setUp();

		$this->require_woocommerce();
		if (false === has_filter('woocommerce_hidden_order_itemmeta', array( OrderItemAdminMeta::class, 'hide' ))) {
			OrderItemAdminMeta::register();
		}

		$this->booking_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		$order            = wc_create_order(array( 'status' => 'on-hold' ));
		$item             = new \WC_Order_Item_Product();
		$item->set_product($this->ensure_booking_product('482.5'));
		$item->set_quantity(1);
		$item->set_total(482.5);
		$item->add_meta_data('_mhmrentiva_booking_id', $this->booking_id, true);
		$item->add_meta_data('_mhmrentiva_booking_data', array( 'vehicle_id' => 1 ), true);
		$item->add_meta_data('_mhmrentiva_booking_pending', false, true);
		$item->add_meta_data('_mhmrentiva_booking_price', 482.5, true);
		$item->add_meta_data('_mhmrentiva_rules_validated', '{"min_days":2}', true);
		$item->add_meta_data('Vehicle', 'Fiat Egea', true);
		$order->add_item($item);
		$order->calculate_totals();
		$order->save();
		$this->order = wc_get_order($order->get_id());
		$this->item  = current($this->order->get_items());
	}

	public function tearDown(): void
	{
		set_current_screen('front');
		parent::tearDown();
	}

	public function test_hidden_list_contains_the_four_keys(): void
	{
		$hidden = \Automattic\WooCommerce\Internal\Utilities\OrderItemMetaUtil::get_hidden_keys();

		foreach (OrderItemAdminMeta::HIDDEN as $key) {
			$this->assertContains($key, $hidden);
		}
		$this->assertContains('_qty', $hidden, 'WooCommerce\'s own hidden keys stay.');
	}

	public function test_admin_item_meta_html_has_no_raw_keys(): void
	{
		$html = $this->item_meta_html();

		$this->assertStringNotContainsString('_mhmrentiva_', $html, 'Neither the view nor the edit inputs show an internal key.');
		$this->assertStringContainsString('Fiat Egea', $html, 'The readable meta is still shown.');
	}

	public function test_saving_items_keeps_hidden_meta(): void
	{
		require_once WC()->plugin_path() . '/includes/admin/wc-admin-functions.php';
		$item_id = (int) $this->item->get_id();
		$before  = array();
		foreach (OrderItemAdminMeta::HIDDEN as $key) {
			$before[ $key ] = $this->item->get_meta($key, true);
		}

		wc_save_order_items($this->order->get_id(), array(
			'order_item_id'  => array( $item_id ),
			'order_item_qty' => array( $item_id => 1 ),
		));

		$saved = new \WC_Order_Item_Product($item_id);
		$keys  = array_map(static fn($meta) => $meta->key, $saved->get_meta_data());
		foreach (OrderItemAdminMeta::HIDDEN as $key) {
			$this->assertContains($key, $keys, "{$key} survives a save of the items.");
			$this->assertEquals($before[ $key ], $saved->get_meta($key, true), "{$key} keeps its value.");
		}
		$this->assertSame($this->booking_id, (int) $saved->get_meta('_mhmrentiva_booking_id', true));
	}

	public function test_booking_link_for_editor_plain_text_for_others(): void
	{
		set_current_screen('woocommerce_page_wc-orders');

		wp_set_current_user((int) self::factory()->user->create(array( 'role' => 'administrator' )));
		$linked = $this->link_html();
		$this->assertStringContainsString('Booking: #' . $this->booking_id, $linked);
		$this->assertStringContainsString('<a href="', $linked);
		$this->assertStringContainsString('post=' . $this->booking_id, $linked);

		wp_set_current_user((int) self::factory()->user->create(array( 'role' => 'shop_manager' )));
		$plain = $this->link_html();
		$this->assertStringContainsString('Booking: #' . $this->booking_id, $plain);
		$this->assertStringNotContainsString('<a href="', $plain, 'No edit link without the right to edit the booking.');
	}

	public function test_an_id_naming_another_post_type_gets_no_line(): void
	{
		set_current_screen('woocommerce_page_wc-orders');
		wp_set_current_user((int) self::factory()->user->create(array( 'role' => 'administrator' )));
		$page = (int) self::factory()->post->create(array( 'post_type' => 'page' ));
		$this->item->update_meta_data('_mhmrentiva_booking_id', $page);

		$this->assertSame('', $this->link_html(), 'A page is not a booking: no line, no edit link.');
	}

	public function test_no_link_outside_admin(): void
	{
		set_current_screen('front');

		$this->assertSame('', $this->link_html());
	}

	public function test_rest_order_response_meta_unchanged(): void
	{
		$controller = new \WC_REST_Orders_Controller();
		$request    = new \WP_REST_Request('GET', '/wc/v3/orders/' . $this->order->get_id());
		$data       = $controller->prepare_object_for_response($this->order, $request)->get_data();

		$keys = array();
		foreach ($data['line_items'][0]['meta_data'] ?? array() as $meta) {
			$keys[] = is_array($meta) ? ( $meta['key'] ?? '' ) : '';
		}
		$this->assertContains('_mhmrentiva_booking_id', $keys, 'The REST API still carries the link.');
	}

	public function test_customer_formatted_meta_unchanged(): void
	{
		$shown = array();
		foreach ($this->item->get_formatted_meta_data('_') as $meta) {
			$shown[] = $meta->key;
		}

		$this->assertSame(array( 'Vehicle' ), $shown, 'The customer sees what it always saw.');
	}

	private function item_meta_html(): string
	{
		$item    = $this->item;
		$item_id = (int) $item->get_id();
		$product = $item->get_product();
		ob_start();
		include WC()->plugin_path() . '/includes/admin/meta-boxes/views/html-order-item-meta.php';

		return (string) ob_get_clean();
	}

	private function link_html(): string
	{
		ob_start();
		OrderItemAdminMeta::render_booking_link((int) $this->item->get_id(), $this->item, null);

		return (string) ob_get_clean();
	}
}
