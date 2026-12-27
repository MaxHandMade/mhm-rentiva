<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Pickup;

use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\RequestCheckout;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\PickupCheckouts;
use WP_UnitTestCase;

/**
 * A request goes out with its own method and with no other; no other order
 * takes that method. Asked on every way to place or pay an order.
 *
 * @covers \MHMRentiva\Admin\Payment\Pickup\RequestCheckout
 */
final class RequestCheckoutTest extends WP_UnitTestCase
{
	use PickupCheckouts;

	private const OURS = PayAtPickup::GATEWAY_ID;

	private const REQUEST_ONLY = 'This site takes rental requests without payment. Please refresh the page and send your request again.';

	private const NOT_HERE = 'Pay at pickup is not available for this order. Please refresh the page and choose another payment method.';

	public function setUp(): void
	{
		parent::setUp();
		$this->set_up_checkouts();
	}

	public function tearDown(): void
	{
		$this->tear_down_checkouts();
		parent::tearDown();
	}

	// ------------------------------------------------------------- the list

	public function test_the_request_is_the_only_method_for_a_covered_cart(): void
	{
		$this->turn_on();
		$this->choose($this->rental_data($this->site_vehicle));

		$this->assertSame(array( self::OURS ), $this->offered());
	}

	/** An empty list stops the checkout; another method would take money for a request. */
	public function test_a_covered_cart_without_the_method_is_offered_nothing(): void
	{
		$this->turn_on();
		$this->choose($this->rental_data($this->site_vehicle));
		$all = WC()->payment_gateways()->payment_gateways();
		unset($all[ self::OURS ]);

		$this->assertSame(array(), RequestCheckout::offered_methods($all));
	}

	public function test_it_is_not_offered_for_any_other_cart_or_on_order_pay(): void
	{
		$this->turn_on();

		$this->choose_product();
		$this->assertContains('bacs', $this->offered());
		$this->assertNotContains(self::OURS, $this->offered());

		WC()->cart->empty_cart();
		$this->choose($this->rental_data($this->vendor_vehicle));
		$this->assertSame(array( 'bacs' ), $this->offered());

		WC()->cart->empty_cart();
		$this->assertNotContains(self::OURS, $this->offered());

		// Somebody pays an order while a request waits in the cart.
		$this->choose($this->rental_data($this->site_vehicle));
		$order = $this->rental_order(array( $this->rental_data($this->vendor_vehicle) ), 'bacs');
		$this->pay_page($order);
		$this->assertSame(array( 'bacs' ), $this->offered());
	}

	public function test_no_method_is_offered_to_pay_a_marked_order(): void
	{
		$this->turn_on();
		$order = $this->rental_order(array( $this->rental_data($this->site_vehicle) ));
		list( $booking_id ) = $this->place($order);
		$this->assertTrue(PayAtPickup::is_marked($booking_id), 'Fixture.');
		$this->pay_page($order);
		$this->assertSame(array(), $this->offered());

		// The booking says so, not the setting.
		$this->turn_off();
		$this->assertSame(array(), $this->offered());
	}

	public function test_switch_off_leaves_the_list_and_cod_refusal_as_before(): void
	{
		$this->raw_setting();
		$this->choose($this->rental_data($this->site_vehicle));

		$with = $this->offered();
		remove_filter('woocommerce_available_payment_gateways', array( RequestCheckout::class, 'offered_methods' ), 9);
		$this->assertSame($this->offered(), $with);
		$this->assertSame(array( 'bacs' ), $with, 'No cash on delivery for a rental.');
		$this->assertSame(array( 'Cash on delivery is not available for a booking. Please choose another payment method.' ), $this->classic_errors('cod')->get_error_messages('payment'));
	}

	// ----------------------------------------------------- classic checkout

	public function test_classic_checkout_refuses_a_forced_method_both_ways(): void
	{
		$this->turn_on();
		$this->choose($this->rental_data($this->site_vehicle));

		foreach (array( 'bacs', 'cod', '' ) as $method) {
			$errors = $this->classic_errors($method);
			$this->assertSame(array( 'payment' ), $errors->get_error_codes(), $method);
			$this->assertSame(array( self::REQUEST_ONLY ), $errors->get_error_messages('payment'), $method);
		}
		$this->assertFalse($this->classic_errors(self::OURS)->has_errors());

		WC()->cart->empty_cart();
		$this->choose_product();
		$this->assertSame(array( self::NOT_HERE ), $this->classic_errors(self::OURS)->get_error_messages());
		$this->assertFalse($this->classic_errors('bacs')->has_errors());
	}

	public function test_turning_the_mode_off_while_the_page_is_open_refuses(): void
	{
		$this->turn_on();
		$this->choose($this->rental_data($this->site_vehicle));
		$this->turn_off();

		$this->assertSame(array( self::NOT_HERE ), $this->classic_errors(self::OURS)->get_error_messages());
		$this->assertSame(self::NOT_HERE, $this->refused_classic(self::OURS));
		$this->assertSame(array(), $this->all_bookings());
	}

	public function test_turning_the_mode_on_while_the_page_is_open_refuses(): void
	{
		$this->choose($this->deposit_data($this->site_vehicle));
		$this->turn_on();

		$this->assertSame(array( self::REQUEST_ONLY ), $this->classic_errors('bacs')->get_error_messages('payment'));
		$this->assertSame(self::REQUEST_ONLY, $this->refused_classic('bacs'));
		$this->assertSame(array(), $this->all_bookings());
	}

	/** A pay button that skips the form still writes an order: the last word is on the order. */
	public function test_a_refused_order_keeps_no_method_and_says_why(): void
	{
		$this->turn_on();
		$this->choose($this->rental_data($this->site_vehicle));
		$this->assertSame(self::REQUEST_ONLY, $this->refused_classic('bacs'));

		$orders = wc_get_orders(array( 'limit' => 1, 'orderby' => 'ID', 'order' => 'DESC' ));
		$this->assertCount(1, $orders);
		$this->assertSame('pending', $orders[0]->get_status());
		$this->assertSame('', $orders[0]->get_payment_method());
		$this->assertSame('', $orders[0]->get_payment_method_title());
		$notes = wp_json_encode(array_column(wc_get_order_notes(array( 'order_id' => $orders[0]->get_id() )), 'content'));
		$this->assertStringContainsString('no payment taken', (string) $notes);
	}

	// ------------------------------------------------------------ order-pay

	public function test_order_pay_refuses_a_forced_method_both_ways(): void
	{
		$this->turn_on();
		// REST state left behind: the list is loose, and WooCommerce writes the posted method.
		add_filter('wp_is_rest_endpoint', '__return_true');

		$marked = $this->rental_order(array( $this->rental_data($this->site_vehicle) ));
		$this->place($marked);
		$this->pay_form($marked, 'bacs');
		$this->assertSame(array(), $this->error_notices(), 'Not payable: WooCommerce does not take the form.');
		$this->assertSame(self::OURS, wc_get_order($marked->get_id())->get_payment_method());

		// Another plugin may call it payable all the same.
		add_filter('woocommerce_order_needs_payment', '__return_true', 99);
		$this->pay_form($marked, 'bacs');
		remove_filter('woocommerce_order_needs_payment', '__return_true', 99);
		$this->assertSame(array( self::REQUEST_ONLY ), $this->error_notices());
		$this->assertSame(self::OURS, wc_get_order($marked->get_id())->get_payment_method(), 'Not left on bank transfer.');
		$this->assertSame('pending', wc_get_order($marked->get_id())->get_status());

		$this->choose($this->rental_data($this->pickup_vehicle('Another Egea'))); // Keeps our method in the loose list.
		$vendor = $this->rental_order(array( $this->rental_data($this->vendor_vehicle) ), 'bacs');
		$this->place($vendor);
		$this->pay_form($vendor, self::OURS);
		$this->assertSame(array( self::NOT_HERE ), $this->error_notices());
		$this->assertSame('bacs', wc_get_order($vendor->get_id())->get_payment_method());
		$this->assertSame('pending', wc_get_order($vendor->get_id())->get_status());
	}

	public function test_an_unbooked_request_cannot_be_paid_by_card_on_order_pay(): void
	{
		$this->turn_on();
		$order = $this->guest_order($this->rental_order(array( $this->rental_data($this->site_vehicle) )));
		$this->pay_page($order);
		$this->assertSame(array(), $this->offered());

		// Another plugin may call an unbooked order payable.
		add_filter('woocommerce_order_needs_payment', '__return_true', 99);
		add_filter('wp_is_rest_endpoint', '__return_true');
		$this->pay_form($order, 'bacs');

		$this->assertSame(array( self::REQUEST_ONLY ), $this->error_notices());
		$this->assertSame('pending', wc_get_order($order->get_id())->get_status());
		$this->assertSame('', wc_get_order($order->get_id())->get_payment_method());
	}

	/**
	 * A card or transfer booking made before the mode is still paid.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_card_booking_made_before_the_mode_can_still_be_paid(): void
	{
		$order = $this->rental_order(array( $this->rental_data($this->site_vehicle) ), 'bacs');
		$this->place($order);
		$order = $this->guest_order($order, 'bacs');
		$this->turn_on();

		$this->assertSame('', RequestCheckout::refusal_for_order($order, false));
		$this->pay_page($order);
		$this->assertSame(array( 'bacs' ), $this->offered());
		unset($GLOBALS['wp']->query_vars['order-pay']);

		$response = $this->store_api('bacs', $order);
		$this->assertSame(200, $response->get_status(), (string) wp_json_encode($response->get_data()));
		$this->assertSame('on-hold', wc_get_order($order->get_id())->get_status());
	}

	// ------------------------------------------------------------ Store API

	/** @return array<string, array{0: list<string>, 1: string|null}> */
	public function forced(): array
	{
		return array(
			'bank transfer for a request'         => array( array( 'site' ), 'bacs' ),
			'no method for a free request'        => array( array( 'site', 'free' ), null ),
			'bank transfer for a mixed cart'      => array( array( 'site', 'product' ), 'bacs' ),
			'the request method, mixed cart'      => array( array( 'site', 'product' ), self::OURS ),
			'the request method, shop product'    => array( array( 'product' ), self::OURS ),
			'the request method, vendor vehicle'  => array( array( 'vendor' ), self::OURS ),
			'the request method, a deposit line'  => array( array( 'deposit' ), self::OURS ),
		);
	}

	/**
	 * @dataProvider forced
	 * @param list<string> $cart
	 */
	public function test_the_order_guard_refuses_and_books_nothing(array $cart, ?string $method): void
	{
		$this->turn_on();
		$order = wc_create_order();
		foreach ($cart as $what) {
			if ('product' === $what) {
				$order->add_product(wc_get_product($this->shop_product()), 1);
			} elseif ('free' !== $what) {
				$data = 'deposit' === $what ? $this->deposit_data($this->site_vehicle) : $this->rental_data('vendor' === $what ? $this->vendor_vehicle : $this->site_vehicle);
				foreach ($this->rental_order(array( $data ))->get_items() as $item) {
					$copy = new \WC_Order_Item_Product();
					$copy->set_product($item->get_product());
					$copy->set_quantity(1);
					$copy->set_total(in_array('free', $cart, true) ? 0 : 200.0);
					foreach ($item->get_meta_data() as $meta) {
						$copy->add_meta_data($meta->key, $meta->value);
					}
					$order->add_item($copy);
				}
			}
		}
		$order->set_payment_method( (string) $method);
		$order->calculate_totals();
		$order->save();
		$expected = self::OURS === $method ? self::NOT_HERE : self::REQUEST_ONLY;

		foreach (array( 'classic', 'store' ) as $route) {
			$order->set_payment_method( (string) $method);
			$order->save();
			$this->assertSame($expected, $this->refused_order($order, $route), $route);
		}
		$this->assertSame(array(), $this->all_bookings());
	}

	/** @return array<string, array{0: list<string>, 1: string|null}> */
	public function forced_on_the_route(): array
	{
		return array(
			'bank transfer for a request'      => array( array( 'site' ), 'bacs' ),
			'no method for a free request'     => array( array( 'site', 'free' ), null ),
			'the request method, shop product' => array( array( 'product' ), self::OURS ),
		);
	}

	/**
	 * The route itself. Its own process: it defines WOOCOMMERCE_CHECKOUT.
	 *
	 * @dataProvider forced_on_the_route
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @param list<string> $cart
	 */
	public function test_the_store_api_route_refuses_and_books_nothing(array $cart, ?string $method): void
	{
		$this->turn_on();
		in_array('site', $cart, true) ? $this->choose($this->rental_data($this->site_vehicle)) : $this->choose_product();
		if (in_array('free', $cart, true)) {
			$this->free_coupon();
		}

		$response = $this->store_api($method);

		$data = (array) $response->get_data();
		$this->assertSame(400, $response->get_status(), (string) wp_json_encode($data));
		// A method the cart is not offered is turned away by WooCommerce, before any order.
		$this->assertSame(self::OURS === $method ? 'woocommerce_rest_checkout_payment_method_disabled' : 'mhmrentiva_booking_refused', $data['code'], (string) wp_json_encode($data));
		$this->assertSame(array(), $this->all_bookings());
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_store_api_route_takes_a_request(): void
	{
		$this->turn_on();
		$this->choose($this->rental_data($this->site_vehicle));

		$order = $this->send('store', self::OURS);

		$this->assertSame('on-hold', $order->get_status());
		$this->assertNull($order->get_date_paid());
		$this->assert_one_marked_booking();
	}

	public function test_the_classic_checkout_takes_a_request(): void
	{
		$this->turn_on();
		$this->choose($this->rental_data($this->site_vehicle));
		$this->choose($this->rental_data($this->pickup_vehicle('Second Egea')));

		$order = $this->send('classic', self::OURS);

		$this->assertSame('on-hold', $order->get_status());
		$this->assertSame('Pay at pickup', $order->get_payment_method_title());
		$bookings = $this->all_bookings();
		$this->assertCount(2, $bookings);
		foreach ($bookings as $booking_id) {
			$this->assertTrue(PayAtPickup::is_marked($booking_id));
			$this->assertSame('pending', get_post_meta($booking_id, '_mhmrentiva_status', true));
		}
		$this->assertTrue(WC()->cart->is_empty());
	}

	/**
	 * The list is built from the session's cart, a request; the order paid is another.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_paying_another_order_by_the_id_route_refuses_the_request_method(): void
	{
		$this->turn_on();
		$this->choose($this->rental_data($this->site_vehicle));
		$order = wc_create_order();
		$order->add_product(wc_get_product($this->shop_product()), 1);
		$order->calculate_totals();
		$order = $this->guest_order($order, 'bacs');

		$response = $this->store_api(self::OURS, $order);

		$data = (array) $response->get_data();
		$this->assertSame(400, $response->get_status(), (string) wp_json_encode($data));
		$this->assertSame('mhmrentiva_booking_refused', $data['code']);
		$this->assertSame('pending', wc_get_order($order->get_id())->get_status());
		$this->assertSame('bacs', wc_get_order($order->get_id())->get_payment_method(), 'Refused before WooCommerce saved the order.');
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_an_unbooked_request_cannot_be_paid_by_card_on_the_id_route(): void
	{
		$this->turn_on();
		$order = $this->guest_order($this->rental_order(array( $this->rental_data($this->site_vehicle) )));

		// This address stays open for a request that broke off; the booking step refuses.
		foreach (array( false, true ) as $payable_by_another_plugin) {
			if ($payable_by_another_plugin) {
				add_filter('woocommerce_order_needs_payment', '__return_true', 99);
			}
			$response = $this->store_api('bacs', $order);

			$data = (array) $response->get_data();
			$this->assertSame(400, $response->get_status(), (string) wp_json_encode($data));
			$this->assertSame('mhmrentiva_booking_refused', $data['code'] ?? '');
			$this->assertSame(array(), $this->all_bookings());
			$this->assertNull(wc_get_order($order->get_id())->get_date_paid());
		}
	}

	// ------------------------------------------------- what the mode leaves

	/** @return array<string, array{0: string, 1: string}> */
	public function card_routes(): array
	{
		$cases = array();
		foreach (array( 'transfer', 'vendor' ) as $what) {
			foreach (array( 'classic', 'store' ) as $route) {
				$cases[ $what . ', ' . $route ] = array( $what, $route );
			}
		}

		return $cases;
	}

	/**
	 * @dataProvider card_routes
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_transfer_and_vendor_orders_are_paid_by_card_in_the_mode(string $what, string $route): void
	{
		$this->turn_on();
		$this->choose($this->rental_of($what));

		$order = $this->send($route, 'bacs');

		$this->assertSame('on-hold', $order->get_status());
		$this->assertSame('bacs', $order->get_payment_method());
		$bookings = $this->all_bookings();
		$this->assertCount(1, $bookings);
		$this->assertFalse(PayAtPickup::is_marked($bookings[0]));
	}

	public function test_transfer_and_vendor_orders_are_paid_on_the_order_pay_form_in_the_mode(): void
	{
		$this->turn_on();
		foreach (array( 'transfer', 'vendor' ) as $what) {
			$order = $this->rental_order(array( $this->rental_of($what) ), 'bacs');
			$this->place($order);
			$order = wc_get_order($order->get_id());

			$this->pay_page($order);
			$this->assertSame(array( 'bacs' ), $this->offered(), $what);
			$_POST['payment_method']           = 'bacs';
			$_REQUEST['woocommerce-pay-nonce'] = wp_create_nonce('woocommerce-pay');
			do_action('woocommerce_before_pay_action', $order);
			$this->assertSame(array(), $this->error_notices(), $what);
		}
	}

	/** @return array<string, array{0: string}> */
	public function routes(): array
	{
		return array( 'classic' => array( 'classic' ), 'Store API' => array( 'store' ) );
	}

	/**
	 * A vehicle with a rate of its own: 6.8.0 reads the unknown setting as "no deposit" for the others.
	 *
	 * @dataProvider routes
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_switch_off_places_a_deposit_order_as_before(string $route): void
	{
		$this->raw_setting();
		update_post_meta($this->site_vehicle, '_mhmrentiva_deposit', '10');
		$this->choose($this->deposit_data($this->site_vehicle));
		$this->assertStringEndsNotWith('-pickup', WC()->cart->get_cart_hash());
		$this->assertNotContains(self::OURS, array_keys(WC()->payment_gateways()->payment_gateways()));

		$order = $this->send($route, 'bacs');

		$this->assertSame(20.0, (float) $order->get_total());
		$this->assertSame('on-hold', $order->get_status());
		list( $booking_id ) = $this->all_bookings();
		$this->assertSame('deposit', get_post_meta($booking_id, '_mhmrentiva_payment_type', true));
		$this->assertSame(20.0, (float) get_post_meta($booking_id, '_mhmrentiva_deposit_amount', true));
		$this->assertSame(180.0, (float) get_post_meta($booking_id, '_mhmrentiva_remaining_amount', true));
		$this->assertFalse(metadata_exists('post', $booking_id, PayAtPickup::META));
		$this->assertFalse(metadata_exists('post', $booking_id, PayAtPickup::IP_META));
	}

	/**
	 * @dataProvider routes
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_switch_off_completes_a_free_order_as_before(string $route): void
	{
		$this->raw_setting();
		$this->choose($this->rental_data($this->site_vehicle));
		$this->free_coupon();

		$order = 'classic' === $route ? $this->classic('') : wc_get_order( (int) $this->store_api(null)->get_data()['order_id']);

		$this->assertContains($order->get_status(), array( 'processing', 'completed' ));
		$this->assertNotNull($order->get_date_paid());
	}

	/**
	 * WooCommerce checks the method only when the cart needs payment, and writes
	 * what was sent: with the switch off the name means nothing.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_switch_off_a_free_order_naming_the_method_is_no_request(): void
	{
		$_SERVER['REMOTE_ADDR'] = '8.8.8.8';
		$this->raw_setting();
		$this->choose($this->rental_data($this->site_vehicle));
		$this->free_coupon();

		$order = $this->classic(self::OURS);

		$this->assertSame(self::OURS, $order->get_payment_method(), 'Fixture: WooCommerce keeps the name.');
		$this->assertNotNull($order->get_date_paid());
		list( $booking_id ) = $this->all_bookings();
		$this->assertFalse(metadata_exists('post', $booking_id, PayAtPickup::META));
		$this->assertFalse(metadata_exists('post', $booking_id, PayAtPickup::IP_META));
		$this->assertSame('confirmed', get_post_meta($booking_id, '_mhmrentiva_status', true));
	}

	/**
	 * @dataProvider routes
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_free_request_waits_for_approval(string $route): void
	{
		$this->turn_on();
		$this->choose($this->rental_data($this->site_vehicle));
		$this->free_coupon();

		$order = $this->send($route, self::OURS);

		$this->assertSame(0.0, (float) $order->get_total());
		$this->assertSame('on-hold', $order->get_status());
		$this->assertNull($order->get_date_paid());
		$this->assert_one_marked_booking();
	}

	public function test_a_zero_order_outside_that_request_needs_no_payment(): void
	{
		$this->turn_on();
		$order = $this->rental_order(array( $this->rental_data($this->site_vehicle, array( 'total_price' => 0.0 )) ));
		$this->place($order);
		$order = wc_get_order($order->get_id());
		$this->assertSame('pending', $order->get_status(), 'Fixture: a payable status.');

		$this->assertFalse($order->needs_payment());
	}

	public function test_register_wires_every_gate(): void
	{
		foreach (
			array(
				array( 'woocommerce_payment_gateways', 'add_gateway', 10 ),
				array( 'woocommerce_available_payment_gateways', 'offered_methods', 9 ),
				array( 'woocommerce_after_checkout_validation', 'refuse_at_checkout', 21 ),
				array( 'woocommerce_before_pay_action', 'refuse_on_pay', 5 ),
				array( 'woocommerce_after_pay_action', 'restore_refused_method', 10 ),
				array( 'woocommerce_store_api_checkout_update_order_from_request', 'refuse_on_store_pay', 10 ),
				array( 'woocommerce_cart_hash', 'cart_hash', 10 ),
				array( 'woocommerce_cart_needs_payment', 'cart_needs_payment', 10 ),
				array( 'woocommerce_order_needs_payment', 'order_needs_payment', 10 ),
			) as list( $hook, $method, $priority )
		) {
			$this->assertSame($priority, has_filter($hook, array( RequestCheckout::class, $method )), $hook);
		}
		$plugin = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Plugin.php');
		$this->assertStringContainsString('Pickup\RequestCheckout::register()', $plugin);
	}

	// ------------------------------------------------------------ fixtures

	/** @return array<string, mixed> */
	private function rental_of(string $what): array
	{
		return 'transfer' === $what
			? $this->rental_data($this->site_vehicle, array( 'booking_type' => 'transfer' ))
			: $this->rental_data($this->vendor_vehicle);
	}

	private function refused_classic(string $method): string
	{
		try {
			$this->classic($method);
		} catch (\Exception $e) {
			return $e->getMessage();
		}

		return '';
	}

	private function refused_order(\WC_Order $order, string $route): string
	{
		$request = new \WP_REST_Request('POST', '/wc/store/v1/checkout');
		try {
			if ('classic' === $route) {
				do_action('woocommerce_checkout_order_processed', $order->get_id(), array(), $order);
			} else {
				WooCommerceBridge::enter_store_checkout(null, array(), $request);
				do_action('woocommerce_store_api_checkout_order_processed', $order);
			}
		} catch (\Exception $e) {
			return $e->getMessage();
		} finally {
			WooCommerceBridge::leave_store_checkout(null, array(), $request);
		}

		return '';
	}

	private function assert_one_marked_booking(): void
	{
		$bookings = $this->all_bookings();
		$this->assertCount(1, $bookings);
		$this->assertTrue(PayAtPickup::is_marked($bookings[0]));
		$this->assertSame('pending', get_post_meta($bookings[0], '_mhmrentiva_status', true));
		$this->assertSame('pending', get_post_meta($bookings[0], '_mhmrentiva_payment_status', true));
	}
}
