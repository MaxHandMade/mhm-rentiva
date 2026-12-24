<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\WooCommerce;

use Automattic\WooCommerce\Internal\Checkout\PaymentRecovery;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * WooCommerce 11.4 asks, before it validates a repeated submit, whether the
 * order this session sent to the gateway "moved past payment": any status that
 * is not payable, a draft or closed. refuse_payment_without_booking() answers
 * that nothing is payable for an unpaid order without a booking, so its
 * `pending` read as moved on, and the customer was sent to "order received"
 * with nothing paid and nothing booked.
 *
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge::refuse_payment_without_booking
 */
final class PaymentRecoveryRetryTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;

	private \WC_Product $product;

	public function setUp(): void
	{
		parent::setUp();

		$this->require_woocommerce();
		if (! class_exists(PaymentRecovery::class)) {
			$this->markTestSkipped('WooCommerce before 11.4 has no payment recovery.');
		}
		$this->product = $this->ensure_booking_product('100');
		wc_load_cart();
		WC()->cart->empty_cart();

		add_action('woocommerce_checkout_order_processed', array( WooCommerceBridge::class, 'create_booking_from_order' ), 10, 3);
		add_filter('woocommerce_valid_order_statuses_for_payment', array( WooCommerceBridge::class, 'refuse_payment_without_booking' ), 1000, 2);
	}

	public function tearDown(): void
	{
		remove_action('woocommerce_checkout_order_processed', array( WooCommerceBridge::class, 'create_booking_from_order' ), 10);
		remove_filter('woocommerce_valid_order_statuses_for_payment', array( WooCommerceBridge::class, 'refuse_payment_without_booking' ), 1000);
		if (function_exists('WC') && WC()->cart) {
			WC()->cart->empty_cart();
		}
		parent::tearDown();
	}

	private function vehicle(string $title): int
	{
		$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish', 'post_title' => $title ));
		update_post_meta($id, '_mhmrentiva_price_per_day', 100);

		return $id;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function snapshot(int $vehicle_id): array
	{
		return array(
			'vehicle_id'          => $vehicle_id,
			'pickup_date'         => '2031-03-10',
			'pickup_time'         => '10:00',
			'dropoff_date'        => '2031-03-13',
			'dropoff_time'        => '10:00',
			'guests'              => 2,
			'customer_user_id'    => 0,
			'customer_name'       => 'Jane Customer',
			'customer_first_name' => 'Jane',
			'customer_last_name'  => 'Customer',
			'customer_email'      => 'jane@example.com',
			'customer_phone'      => '5551234567',
			'payment_type'        => 'full',
			'deposit_amount'      => 0.0,
			'remaining_amount'    => 0.0,
			'payment_display'     => 'Full',
			'total_price'         => 300.0,
			'rental_days'         => 3,
			'selected_addons'     => array(),
		);
	}

	private function pending_order(int ...$vehicle_ids): \WC_Order
	{
		$order = wc_create_order();
		foreach ($vehicle_ids as $vehicle_id) {
			$item = new \WC_Order_Item_Product();
			$item->set_product($this->product);
			$item->set_quantity(1);
			$item->set_subtotal('300');
			$item->set_total('300');
			$item->add_meta_data('_mhmrentiva_booking_data', $this->snapshot($vehicle_id));
			$item->add_meta_data('_mhmrentiva_booking_pending', true);
			$order->add_item($item);
		}
		$order->calculate_totals();
		$order->set_status('pending');
		$order->save();

		return $order;
	}

	private function place(\WC_Order $order): void
	{
		do_action('woocommerce_checkout_order_processed', $order->get_id(), array(), $order);
	}

	/**
	 * Two cars, the payment failed, the office deleted both unpaid bookings and
	 * gave one car to someone else. The retry books the first car, is refused
	 * the second, takes the first back -- and the customer presses again.
	 */
	public function test_a_refused_retry_is_not_taken_for_an_order_already_paid(): void
	{
		$first  = $this->vehicle('Fiat Egea');
		$second = $this->vehicle('Renault Clio');
		foreach (array( $first, $second ) as $vehicle_id) {
			WC()->cart->add_to_cart($this->product->get_id(), 1, 0, array(), array( 'mhmrentiva_booking_data' => $this->snapshot($vehicle_id), 'mhmrentiva_booking_price' => 300.0, 'mhmrentiva_booking_pending' => true ));
		}

		$order = $this->pending_order($first, $second);
		PaymentRecovery::remember_order_sent_to_gateway($order->get_id());
		$this->place($this->pending_order($second));

		try {
			$this->place($order);
			$this->fail('The second car is taken: the retry must be refused.');
		} catch (\Exception $e) {
			$this->assertStringContainsString('Renault Clio', $e->getMessage());
		}

		$order = wc_get_order($order->get_id());
		$this->assertSame('pending', $order->get_status());
		$this->assertSame('', $order->get_meta('_mhmrentiva_booking_id', true));
		$this->assertFalse($order->needs_payment(), 'Outside the checkout it still cannot be paid.');

		// WC_Checkout::process_checkout(): this action, then the question.
		do_action('woocommerce_checkout_process');
		$this->assertNull(PaymentRecovery::get_session_order_moved_past_payment(), 'Nothing was paid: the checkout must go on and book or refuse.');

		// WC_Form_Handler::pay_action() runs inside `wp`, later in the same request.
		$GLOBALS['wp_current_filter'][] = 'wp';
		$payable                        = $order->needs_payment();
		array_pop($GLOBALS['wp_current_filter']);
		$this->assertFalse($payable, 'The order-pay form stays closed in a request that also ran the checkout.');
	}

	/**
	 * WC_Form_Handler::checkout_action() runs on any URL that posts the checkout
	 * button. When validation fails the page still renders, so the same request
	 * could show the order-pay form, or a gateway's receipt page, of an order
	 * without a booking.
	 */
	public function test_a_page_rendered_after_a_failed_checkout_post_offers_no_payment(): void
	{
		$order = $this->pending_order($this->vehicle('Fiat Egea'));

		do_action('woocommerce_checkout_process');
		$this->assertTrue($order->needs_payment(), 'The checkout itself runs on wp_loaded, before `wp`.');

		do_action('wp', $GLOBALS['wp']);
		$this->assertFalse($order->needs_payment(), 'The page of that request takes no money.');
	}

	/**
	 * The button posts to `?wc-ajax=checkout`, which WooCommerce answers on
	 * template_redirect, after `wp`. Inside `wp` the order-pay form stays closed
	 * there too: `wc-ajax` can be added to any URL.
	 */
	public function test_the_ajax_checkout_stays_open_after_wp_but_not_inside_it(): void
	{
		$order  = $this->pending_order($this->vehicle('Fiat Egea'));
		$inside = null;
		$ask    = static function () use ($order, &$inside): void {
			$inside = $order->needs_payment();
		};
		add_filter('wp_doing_ajax', '__return_true');
		add_action('wp', $ask, 20);

		do_action('woocommerce_checkout_process');
		do_action('wp', $GLOBALS['wp']);

		$this->assertFalse($inside);
		$this->assertTrue($order->needs_payment());
	}

	public function test_an_order_the_gateway_moved_on_is_still_recognised(): void
	{
		$vehicle_id = $this->vehicle('Fiat Egea');
		WC()->cart->add_to_cart($this->product->get_id(), 1, 0, array(), array( 'mhmrentiva_booking_data' => $this->snapshot($vehicle_id), 'mhmrentiva_booking_price' => 300.0, 'mhmrentiva_booking_pending' => true ));

		$order = $this->pending_order($vehicle_id);
		$this->place($order);
		PaymentRecovery::remember_order_sent_to_gateway($order->get_id());
		$order->set_status('on-hold');
		$order->save();

		do_action('woocommerce_checkout_process');
		$moved = PaymentRecovery::get_session_order_moved_past_payment();
		$this->assertInstanceOf(\WC_Order::class, $moved, 'No second order for a payment already taken.');
		$this->assertSame($order->get_id(), $moved->get_id());
	}
}
