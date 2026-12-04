<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Notice;

use MHMRentiva\Admin\Payment\Notice\PrepaymentNotice;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * The checkout keeps the record on the order; the booking the order makes
 * gets it when WooCommerceBridge::create_booking_from_order() books the line,
 * once, even when the order is processed again.
 *
 * @covers \MHMRentiva\Admin\Payment\Notice\PrepaymentNotice
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge
 */
final class PrepaymentNoticeOrderToBookingTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;

	private \WC_Product $product;

	private int $vehicle_id;

	public function setUp(): void
	{
		parent::setUp();

		$this->require_woocommerce();
		$this->product    = $this->ensure_booking_product('100');
		$this->vehicle_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish', 'post_title' => 'Fiat Egea' ));
		update_post_meta($this->vehicle_id, '_mhmrentiva_price_per_day', 100);

		wc_load_cart();
		WC()->cart->empty_cart();

		// A nested START TRANSACTION would commit the test's own transaction.
		add_filter('query', static function ($query) {
			return preg_match('/^\s*(START TRANSACTION|COMMIT|ROLLBACK)\b/i', (string) $query) ? 'SELECT 1' : $query;
		});
	}

	public function tearDown(): void
	{
		if (function_exists('WC') && WC()->cart) {
			WC()->cart->empty_cart();
		}
		delete_option('mhmrentiva_settings');
		$_POST = array();
		parent::tearDown();
	}

	private function order_from_cart(): \WC_Order
	{
		$key = WC()->cart->add_to_cart(
			$this->product->get_id(),
			1,
			0,
			array(),
			array(
				'mhmrentiva_booking_data'    => array(
					'vehicle_id'       => $this->vehicle_id,
					'pickup_date'      => '2031-03-10',
					'pickup_time'      => '10:00',
					'dropoff_date'     => '2031-03-13',
					'dropoff_time'     => '10:00',
					'guests'           => 2,
					'customer_user_id' => 0,
					'customer_name'    => 'Ali Veli',
					'customer_email'   => 'ali@example.com',
					'payment_type'     => 'full',
					'deposit_amount'   => 0.0,
					'remaining_amount' => 0.0,
					'total_price'      => 300.0,
					'rental_days'      => 3,
				),
				'mhmrentiva_booking_price'   => 300.0,
				'mhmrentiva_booking_pending' => true,
			)
		);
		$this->assertIsString($key);
		WC()->cart->calculate_totals();

		$order = wc_create_order();
		WC()->checkout()->create_order_line_items($order, WC()->cart);
		$order->calculate_totals();
		$order->set_status('pending');

		return $order;
	}

	public function test_the_booking_the_order_makes_carries_the_record_once(): void
	{
		update_option('mhmrentiva_settings', array( 'mhmrentiva_prepayment_notice_enabled' => '1' ));
		$order = $this->order_from_cart();
		$_POST = array(); // A theme without the hook: recorded as unverified.
		PrepaymentNotice::record_checkout($order);
		$order->save();

		WooCommerceBridge::create_booking_from_order($order->get_id(), array(), wc_get_order($order->get_id()));
		$booking_id = (int) wc_get_order($order->get_id())->get_meta('_mhmrentiva_booking_id');
		$this->assertGreaterThan(0, $booking_id, 'The order made its booking.');

		$rows = get_post_meta($booking_id, PrepaymentNotice::META, false);
		$this->assertCount(1, $rows);
		$this->assertSame($order->get_id(), $rows[0]['order_id']);
		$this->assertSame('checkout', $rows[0]['surface']);
		$this->assertSame(30000, $rows[0]['amount_minor']);

		// Processed again (a retried order): the booking is the order's own, no second row.
		WooCommerceBridge::create_booking_from_order($order->get_id(), array(), wc_get_order($order->get_id()));
		$this->assertCount(1, get_post_meta($booking_id, PrepaymentNotice::META, false));
	}

	public function test_without_the_notice_the_booking_gets_no_record(): void
	{
		$order = $this->order_from_cart();
		PrepaymentNotice::record_checkout($order);
		$order->save();

		WooCommerceBridge::create_booking_from_order($order->get_id(), array(), wc_get_order($order->get_id()));
		$booking_id = (int) wc_get_order($order->get_id())->get_meta('_mhmrentiva_booking_id');

		$this->assertGreaterThan(0, $booking_id);
		$this->assertSame(array(), get_post_meta($booking_id, PrepaymentNotice::META, false));
	}
}
