<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Remaining;

use MHMRentiva\Admin\Payment\Remaining\RemainingCartRule;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * A booking whose remainder is paid online by a deadline is paid on its own:
 * its order never carries a second line, so every later payment and refund
 * of that order belongs to that one booking.
 *
 * @covers \MHMRentiva\Admin\Payment\Remaining\RemainingCartRule
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge::add_booking_data_to_cart
 */
final class RemainingCartRuleTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;

	private int $online_vehicle;

	private int $pickup_vehicle;

	public function setUp(): void
	{
		parent::setUp();
		$this->lift_the_advance_limit();
		$this->require_woocommerce();

		$product = $this->ensure_booking_product('1');
		$product->set_sold_individually(true);
		$product->save();
		wc_load_cart();
		WC()->cart->empty_cart();
		wc_clear_notices();

		$this->online_vehicle = $this->vehicle('Online Sedan');
		$this->pickup_vehicle = $this->vehicle('Pickup Hatch');
		add_filter('mhmrentiva_vehicle_remaining_policy', array( $this, 'policy' ), 10, 2);
	}

	public function tearDown(): void
	{
		remove_filter('mhmrentiva_vehicle_remaining_policy', array( $this, 'policy' ), 10);
		if (function_exists('WC') && isset(WC()->cart)) {
			WC()->cart->empty_cart();
		}
		if (function_exists('wc_clear_notices')) {
			wc_clear_notices();
		}
		parent::tearDown();
	}

	public function policy(string $policy, int $vehicle_id): string
	{
		return $vehicle_id === $this->online_vehicle ? 'online' : 'pickup';
	}

	public function test_online_booking_refused_on_a_non_empty_cart_and_cart_untouched(): void
	{
		$this->assertTrue(WooCommerceBridge::add_booking_data_to_cart($this->rental($this->pickup_vehicle), 200.0));
		$this->assertIsString(WC()->cart->add_to_cart($this->plain_product(), 1));
		$before = $this->cart_snapshot();

		$added = WooCommerceBridge::add_booking_data_to_cart($this->rental($this->online_vehicle), 300.0);
		// Chosen again (a second click): still one sentence.
		WooCommerceBridge::add_booking_data_to_cart($this->rental($this->online_vehicle), 300.0);

		$this->assertFalse($added);
		$this->assertSame($before, $this->cart_snapshot(), 'The cart is never emptied: other lines may belong to another plugin.');
		$this->assertSame(
			array( 'This booking is paid on its own. Complete or remove the other items in your cart first, then add this booking again.' ),
			$this->notices('error')
		);
		$this->assertSame(0, wc_notice_count('notice'));
	}

	public function test_online_booking_into_an_empty_cart_says_nothing(): void
	{
		$this->assertTrue(WooCommerceBridge::add_booking_data_to_cart($this->rental($this->online_vehicle), 300.0));

		$this->assertCount(1, WC()->cart->get_cart());
		$this->assertSame(0, wc_notice_count());
	}

	public function test_product_refused_while_online_booking_in_cart(): void
	{
		WooCommerceBridge::add_booking_data_to_cart($this->rental($this->online_vehicle), 300.0);

		$product = $this->plain_product();
		$passed  = apply_filters('woocommerce_add_to_cart_validation', true, $product, 1);
		apply_filters('woocommerce_add_to_cart_validation', true, $product, 1);

		$this->assertFalse($passed);
		$this->assertSame(array( $this->refusal() ), $this->notices('error'));
		$this->assertCount(1, WC()->cart->get_cart());
	}

	public function test_product_allowed_beside_pickup_bookings(): void
	{
		WooCommerceBridge::add_booking_data_to_cart($this->rental($this->pickup_vehicle), 200.0);

		$this->assertTrue(apply_filters('woocommerce_add_to_cart_validation', true, $this->plain_product(), 1));
		$this->assertSame(0, wc_notice_count('error'));
	}

	public function test_second_booking_refused_while_online_booking_in_cart(): void
	{
		WooCommerceBridge::add_booking_data_to_cart($this->rental($this->online_vehicle), 300.0);

		$added = WooCommerceBridge::add_booking_data_to_cart($this->rental($this->pickup_vehicle), 200.0);

		$this->assertFalse($added);
		$lines = array_values(WC()->cart->get_cart());
		$this->assertCount(1, $lines);
		$this->assertSame($this->online_vehicle, (int) $lines[0]['mhmrentiva_booking_data']['vehicle_id']);
		$this->assertSame(array( $this->refusal() ), $this->notices('error'));
	}

	public function test_the_same_online_rental_chosen_again_stays_one_line(): void
	{
		WooCommerceBridge::add_booking_data_to_cart($this->rental($this->online_vehicle), 300.0);

		// The same choice again, then a changed choice for overlapping dates:
		// each replaces the line it repeats, and the cart holds nothing else.
		$this->assertTrue(WooCommerceBridge::add_booking_data_to_cart($this->rental($this->online_vehicle), 300.0));
		$changed                 = $this->rental($this->online_vehicle);
		$changed['dropoff_date'] = '2031-05-15';
		$this->assertTrue(WooCommerceBridge::add_booking_data_to_cart($changed, 450.0));

		$lines = array_values(WC()->cart->get_cart());
		$this->assertCount(1, $lines);
		$this->assertSame(1, (int) $lines[0]['quantity']);
		$this->assertSame('2031-05-15', $lines[0]['mhmrentiva_booking_data']['dropoff_date']);
		$this->assertSame(0, wc_notice_count('error'));
	}

	public function test_checkout_refuses_a_mixed_cart(): void
	{
		// A cart restored from a session or written through the REST cart:
		// both lines got in past the add-to-cart rule.
		$this->force_line($this->rental($this->online_vehicle));
		$this->assertIsString(WC()->cart->add_to_cart($this->plain_product(), 1));

		// Classic checkout.
		do_action('woocommerce_check_cart_items');
		do_action('woocommerce_check_cart_items');
		$this->assertSame(
			'A booking that is paid online by a deadline is paid on its own. Remove the other items from your cart, or this booking, to continue.',
			RemainingCartRule::mixed_cart_notice()
		);
		$this->assertSame(array( RemainingCartRule::mixed_cart_notice() ), $this->notices('error'), 'Said once.');

		// Store API checkout.
		$errors = new \WP_Error();
		do_action('woocommerce_store_api_cart_errors', $errors, WC()->cart);
		$this->assertContains('mhmrentiva_online_booking_not_alone', $errors->get_error_codes());
		$this->assertSame(RemainingCartRule::mixed_cart_notice(), $errors->get_error_message('mhmrentiva_online_booking_not_alone'));
	}

	public function test_checkout_accepts_an_online_booking_alone(): void
	{
		$this->force_line($this->rental($this->online_vehicle));

		RemainingCartRule::check_cart_items();
		$errors = new \WP_Error();
		RemainingCartRule::store_api_cart_errors($errors, WC()->cart);

		$this->assertSame(0, wc_notice_count('error'));
		$this->assertNotContains('mhmrentiva_online_booking_not_alone', $errors->get_error_codes());
	}

	public function test_pickup_bookings_still_share_a_cart(): void
	{
		$this->assertTrue(WooCommerceBridge::add_booking_data_to_cart($this->rental($this->pickup_vehicle), 200.0));
		$this->assertTrue(WooCommerceBridge::add_booking_data_to_cart($this->rental($this->vehicle('Second Hatch')), 150.0));
		$this->assertIsString(WC()->cart->add_to_cart($this->plain_product(), 1));

		$this->assertCount(3, WC()->cart->get_cart());

		RemainingCartRule::check_cart_items();
		$errors = new \WP_Error();
		RemainingCartRule::store_api_cart_errors($errors, WC()->cart);
		$this->assertSame(0, wc_notice_count('error'));
		$this->assertFalse($errors->has_errors());
	}

	public function test_online_booking_order_has_one_booking_line(): void
	{
		WooCommerceBridge::add_booking_data_to_cart($this->rental($this->online_vehicle), 300.0);
		WooCommerceBridge::add_booking_data_to_cart($this->rental($this->pickup_vehicle), 200.0);

		// The order checkout writes from this cart.
		$order = wc_create_order();
		foreach (WC()->cart->get_cart() as $key => $values) {
			$item = new \WC_Order_Item_Product();
			$item->set_product($values['data']);
			$item->set_quantity(1);
			$item->set_subtotal((float) $values['mhmrentiva_booking_price']);
			$item->set_total((float) $values['mhmrentiva_booking_price']);
			WooCommerceBridge::add_order_item_meta($item, $key, $values, $order);
			$order->add_item($item);
		}
		$order->calculate_totals();
		$order->save();

		add_action('woocommerce_checkout_order_processed', array( WooCommerceBridge::class, 'create_booking_from_order' ), 10, 3);
		do_action('woocommerce_checkout_order_processed', $order->get_id(), array(), $order);
		remove_action('woocommerce_checkout_order_processed', array( WooCommerceBridge::class, 'create_booking_from_order' ), 10);

		$order = wc_get_order($order->get_id());
		$this->assertCount(1, $order->get_items(), 'The online booking order has one line.');

		$bookings = get_posts(array(
			'post_type'   => 'mhmrentiva_booking',
			'post_status' => 'any',
			'numberposts' => -1,
			'fields'      => 'ids',
		));
		$this->assertCount(1, $bookings, 'One booking from the one line.');
		$this->assertSame((string) $this->online_vehicle, (string) get_post_meta($bookings[0], '_mhmrentiva_vehicle_id', true));
		$this->assertSame('online', get_post_meta($bookings[0], '_mhmrentiva_remaining_policy', true));
	}

	public function test_coupon_refused_on_a_cart_holding_an_online_booking(): void
	{
		WooCommerceBridge::add_booking_data_to_cart($this->rental($this->online_vehicle), 300.0);
		$coupon = $this->coupon('online-ten');

		$valid = ( new \WC_Discounts(WC()->cart) )->is_coupon_valid($coupon);
		$this->assertInstanceOf(\WP_Error::class, $valid);
		$this->assertSame(RemainingCartRule::coupon_notice(), $valid->get_error_message());

		$this->assertFalse(WC()->cart->apply_coupon('online-ten'));
		$this->assertSame(array(), WC()->cart->get_applied_coupons());
	}

	public function test_coupon_applied_before_the_online_booking_is_dropped(): void
	{
		$this->coupon('early-ten');
		$this->assertTrue(WC()->cart->apply_coupon('early-ten'));
		wc_clear_notices();

		$this->assertTrue(WooCommerceBridge::add_booking_data_to_cart($this->rental($this->online_vehicle), 300.0));
		WC()->cart->calculate_totals();
		WC()->cart->check_cart_coupons();

		$this->assertSame(array(), WC()->cart->get_applied_coupons());
		$this->assertSame(0.0, (float) WC()->cart->get_discount_total());
	}

	public function test_coupon_still_applies_to_a_pickup_booking(): void
	{
		WooCommerceBridge::add_booking_data_to_cart($this->rental($this->pickup_vehicle), 200.0);
		$coupon = $this->coupon('pickup-ten');

		$this->assertTrue(( new \WC_Discounts(WC()->cart) )->is_coupon_valid($coupon));
	}

	// ----------------------------------------------------------- fixtures

	private function coupon(string $code): \WC_Coupon
	{
		$coupon = new \WC_Coupon();
		$coupon->set_code($code);
		$coupon->set_discount_type('fixed_cart');
		$coupon->set_amount(10);
		$coupon->save();

		return new \WC_Coupon($code);
	}

	/** @return array<string, array{0: int, 1: int}> Cart key => product, quantity. */
	private function cart_snapshot(): array
	{
		$lines = array();
		foreach (WC()->cart->get_cart() as $key => $item) {
			$lines[ (string) $key ] = array( (int) $item['product_id'], (int) $item['quantity'] );
		}

		return $lines;
	}

	private function refusal(): string
	{
		return 'A booking that is paid online by a deadline is paid on its own. Complete it first, then continue shopping.';
	}

	private function vehicle(string $title): int
	{
		$id = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_vehicle',
			'post_status' => 'publish',
			'post_title'  => $title,
		));
		update_post_meta($id, '_mhmrentiva_price_per_day', '100');
		update_post_meta($id, '_mhmrentiva_vehicle_status', 'active');

		return $id;
	}

	private function plain_product(): int
	{
		$product = new \WC_Product_Simple();
		$product->set_name('Sunglasses');
		$product->set_regular_price('25');
		$product->set_price('25');
		$product->save();

		return $product->get_id();
	}

	/** A line put in the cart directly, past add_booking_data_to_cart(). */
	private function force_line(array $rental): void
	{
		$this->assertIsString(WC()->cart->add_to_cart(
			WooCommerceBridge::get_booking_product_id(),
			1,
			0,
			array(),
			array(
				'mhmrentiva_booking_data'    => $rental,
				'mhmrentiva_booking_price'   => 300.0,
				'mhmrentiva_booking_pending' => true,
			)
		), 'Fixture: the line reached the cart.');
	}

	/** @return list<string> */
	private function notices(string $type): array
	{
		return array_values(array_map(
			static fn($notice): string => (string) ( is_array($notice) ? ( $notice['notice'] ?? '' ) : $notice ),
			wc_get_notices($type)
		));
	}

	/** @return array<string, mixed> */
	private function rental(int $vehicle_id): array
	{
		// Monday to Wednesday at 100 a day: the 200 the snapshot says, so the
		// cart does not reprice it (K3 Task 2.7) and says nothing about a price.

		return array(
			'vehicle_id'          => $vehicle_id,
			'pickup_date'         => '2031-05-12',
			'pickup_time'         => '10:00',
			'dropoff_date'        => '2031-05-14',
			'dropoff_time'        => '10:00',
			'guests'              => 1,
			'customer_user_id'    => 0,
			'customer_name'       => 'Jane Customer',
			'customer_first_name' => 'Jane',
			'customer_last_name'  => 'Customer',
			'customer_email'      => 'jane@example.com',
			'customer_phone'      => '5551234567',
			'payment_type'        => 'full',
			'deposit_amount'      => 0.0,
			'remaining_amount'    => 0.0,
			'payment_display'     => 'Full Payment',
			'total_price'         => 200.0,
			'rental_days'         => 2,
			'selected_addons'     => array(),
		);
	}
}
