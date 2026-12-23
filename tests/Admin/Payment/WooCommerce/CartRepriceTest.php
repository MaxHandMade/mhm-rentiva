<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\WooCommerce;

use MHMRentiva\Admin\Booking\Pricing\PricingCalendar;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendarMigration;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendarStore;
use MHMRentiva\Admin\Booking\Pricing\PricingUnavailable;
use MHMRentiva\Admin\Payment\Remaining\RemainingFreeze;
use MHMRentiva\Admin\Payment\Remaining\RemainingPolicy;
use MHMRentiva\Admin\Payment\WooCommerce\CheckoutJourney;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\PricingCalendarFixture;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use MHMRentiva\Tests\Support\WooCommerceOptionSandbox;
use WP_UnitTestCase;

/**
 * K3 Task 2.7 (spec §7, §11.8): an open cart's rental line still to be
 * booked moves to the current price, every money field together; the
 * customer is told once and the checkout is refused once. Lines tied to a
 * booking or an order never move.
 *
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge::calculate_totals
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge::refuse_repriced_rental_at_checkout
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge::store_api_cart_errors
 * @covers \MHMRentiva\Admin\Frontend\Shortcodes\BookingForm::payment_fields
 */
final class CartRepriceTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;
	use WooCommerceOptionSandbox;

	private const NOTICE = 'The price of your rental changed. Please check the new total.';

	private const DEPOSIT_NOTICE = 'The deposit is no longer available for this pickup time, so the full amount is now due. Please check the new total and place the order again.';

	private const CHOICE_NOTICE = 'The amount for this booking no longer matches its payment option. Please check your cart and place the order again.';

	private int $vehicle_id;

	/** @var array<string, mixed> */
	private array $settings = array();

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();

		$this->vehicle_id = (int) self::factory()->post->create(
			array(
				'post_type'   => 'mhmrentiva_vehicle',
				'post_status' => 'publish',
				'post_title'  => 'Reprice Sedan',
			)
		);
		update_post_meta($this->vehicle_id, '_mhmrentiva_price_per_day', '1000');
		update_post_meta($this->vehicle_id, '_mhmrentiva_vehicle_status', 'active');

		$this->settings = array(
			'mhmrentiva_rental_deposit_type'     => 'percentage',
			'mhmrentiva_rental_deposit_rate'     => 30,
			'mhmrentiva_vehicle_min_rental_days' => 1,
			'mhmrentiva_vehicle_max_rental_days' => 30,
		);
		add_filter('pre_option_mhmrentiva_settings', array( $this, 'settings_filter' ));

		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		PricingCalendar::reset_request_state();
		PricingUnavailable::reset_request_state();

		$this->sandbox_option('woocommerce_calc_taxes', 'no');
		wp_set_current_user(0);
		$this->ensure_booking_product('1');
		wc_load_cart();
		WC()->cart->empty_cart();
		wc_clear_notices();
		WC()->session->__unset('refresh_totals');
		set_current_screen('front');
		$this->forget_request_flags();
	}

	public function tearDown(): void
	{
		remove_filter('pre_option_mhmrentiva_settings', array( $this, 'settings_filter' ));
		remove_all_filters('woocommerce_is_checkout');
		remove_all_filters('woocommerce_is_cart');
		remove_all_filters('wp_doing_ajax');
		remove_filter('mhmrentiva_vehicle_remaining_policy', array( $this, 'online_policy' ));
		unset($_POST['payment_type'], $_POST['nonce'], $_REQUEST['nonce']);
		if (function_exists('WC') && WC()->session) {
			WC()->session->__unset('refresh_totals');
		}
		unset($GLOBALS['wp']->query_vars['order-pay']);
		$this->restore_sandboxed_options();
		if (function_exists('WC') && isset(WC()->cart)) {
			WC()->cart->empty_cart();
		}
		if (function_exists('wc_clear_notices')) {
			wc_clear_notices();
		}
		$this->forget_request_flags();
		delete_option(PricingCalendarStore::OPTION);
		delete_option(PricingCalendarStore::FLAG);
		delete_option(PricingCalendarMigration::WELCOME_OPTION);
		PricingCalendarStore::forget();
		PricingCalendar::reset_request_state();
		PricingUnavailable::reset_request_state();
		parent::tearDown();
	}

	/**
	 * @return array<string, mixed>
	 */
	public function settings_filter(): array
	{
		return $this->settings;
	}

	// ------------------------------------------------------------ reprice

	public function test_open_cart_line_moves_to_new_price_all_money_fields(): void
	{
		$key = $this->add_rental();
		WC()->cart->calculate_totals();
		$this->assertEqualsWithDelta(600.0, (float) WC()->cart->get_total('edit'), 0.001, 'Unchanged price: the line stays as added.');
		$this->assertArrayNotHasKey(WooCommerceBridge::PRICE_UNCONFIRMED, WC()->cart->cart_contents[ $key ]);

		$this->raise_prices(1.5);
		WC()->cart->calculate_totals();

		$line = WC()->cart->cart_contents[ $key ];
		$data = $line['mhmrentiva_booking_data'];
		$this->assertSame('deposit', $data['payment_type']);
		$this->assertEqualsWithDelta(3000.0, (float) $data['total_price'], 0.001);
		$this->assertEqualsWithDelta(900.0, (float) $data['deposit_amount'], 0.001);
		$this->assertEqualsWithDelta(2100.0, (float) $data['remaining_amount'], 0.001);
		$this->assertEqualsWithDelta(900.0, (float) $line['mhmrentiva_booking_price'], 0.001);
		$this->assertEqualsWithDelta(900.0, (float) $line['line_total'], 0.001);
		$this->assertEqualsWithDelta(900.0, (float) WC()->cart->get_total('edit'), 0.001);
		$this->assertTrue($line[ WooCommerceBridge::PRICE_UNCONFIRMED ]);
		$this->assertSame('Jane Doe', $data['customer_name'], 'Every other snapshot key is kept.');

		// What the order line carries is the new snapshot.
		$item = new \WC_Order_Item_Product();
		WooCommerceBridge::add_order_item_meta($item, $key, $line, wc_create_order());
		$stored = $item->get_meta('_mhmrentiva_booking_data');
		$this->assertEqualsWithDelta(3000.0, (float) $stored['total_price'], 0.001);
		$this->assertEqualsWithDelta(900.0, (float) $stored['deposit_amount'], 0.001);
		$this->assertEqualsWithDelta(2100.0, (float) $stored['remaining_amount'], 0.001);
		$this->assertEqualsWithDelta(900.0, (float) $item->get_meta('_mhmrentiva_booking_price'), 0.001);
	}

	public function test_classic_notice_once(): void
	{
		$this->add_rental(30);
		$this->add_rental(40);
		$this->raise_prices(1.5);

		WC()->cart->calculate_totals();
		WC()->cart->calculate_totals();

		$this->assertSame(1, $this->notice_count(self::NOTICE), 'Two repriced lines, two totals runs: one notice.');
		$this->assertSame(0, wc_notice_count('error'));
	}

	public function test_store_api_cart_errors_refuses_once_then_passes(): void
	{
		$this->add_rental();
		$this->raise_prices(1.5);
		WC()->cart->calculate_totals();

		$first = $this->store_api_checkout_errors();
		$this->assertSame(array( self::NOTICE ), $first->get_error_messages('mhmrentiva_price_changed'));

		WC()->cart->calculate_totals();
		$second = $this->store_api_checkout_errors();
		$this->assertSame(array(), $second->get_error_messages('mhmrentiva_price_changed'), 'The new total stands; the next attempt goes through.');
	}

	/**
	 * A mini-cart, a second tab or a prefetch reads the cart without showing
	 * anybody the message: the checkout still owes its refusal.
	 */
	public function test_store_api_cart_reads_do_not_use_up_the_checkout_refusal(): void
	{
		$key = $this->add_rental();
		$this->raise_prices(1.5);
		WC()->cart->calculate_totals();

		foreach (array( 'first', 'second' ) as $read) {
			$errors = new \WP_Error();
			WooCommerceBridge::store_api_cart_errors($errors, WC()->cart);
			$this->assertSame(array( self::NOTICE ), $errors->get_error_messages('mhmrentiva_price_changed'), $read . ' read');
		}
		$this->assertTrue(WC()->session->get('cart')[ $key ][ WooCommerceBridge::PRICE_UNCONFIRMED ] ?? false);

		$this->assertSame(array( self::NOTICE ), $this->store_api_checkout_errors()->get_error_messages('mhmrentiva_price_changed'));
		$this->assertArrayNotHasKey(WooCommerceBridge::PRICE_UNCONFIRMED, WC()->session->get('cart')[ $key ]);
		$this->assertFalse($this->store_api_checkout_errors()->has_errors(), 'Refused once.');
	}

	/**
	 * The routes themselves: only POST /checkout uses the refusal up, and the
	 * POST after it places the order.
	 *
	 * Its own process: the route defines WOOCOMMERCE_CHECKOUT.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_only_the_store_api_checkout_post_uses_up_the_refusal(): void
	{
		$this->sandbox_option('woocommerce_bacs_settings', array( 'enabled' => 'yes', 'title' => 'Bank transfer' ));
		WC()->payment_gateways()->init();
		WooCommerceBridge::register();
		add_filter('woocommerce_store_api_disable_nonce_check', '__return_true');

		$this->add_rental();
		$this->raise_prices(1.5);
		WC()->cart->calculate_totals();

		foreach (array( 'first', 'second' ) as $read) {
			$cart = $this->store_api('GET', 'cart');
			$this->assertSame(200, $cart->get_status());
			$this->assertStringContainsString(self::NOTICE, (string) wp_json_encode($cart->get_data()), $read . ' cart read');
		}
		$this->assertSame(409, $this->store_api('PUT', 'checkout', array( 'payment_method' => 'bacs' ), array( '__experimental_calc_totals' => true ))->get_status(), 'A form change is not the order.');

		$refused = $this->store_api('POST', 'checkout');
		$this->assertSame(409, $refused->get_status());
		$this->assertSame('mhmrentiva_price_changed', $refused->get_data()['code']);
		$sent = json_decode( (string) wp_json_encode($refused->get_data()), true);
		$this->assertSame('90000', $sent['data']['cart']['totals']['total_price'] ?? null, 'The refusal brings the new total, in minor units.');

		$placed = $this->store_api('POST', 'checkout');
		$this->assertSame(200, $placed->get_status(), (string) wp_json_encode($placed->get_data()));
		$this->assertEqualsWithDelta(900.0, (float) wc_get_order( (int) $placed->get_data()['order_id'])->get_total(), 0.001);
	}

	/**
	 * The Checkout block shows the first error of a refused order: a changed
	 * price behind another reason has not been said yet.
	 *
	 * Its own process: the route defines WOOCOMMERCE_CHECKOUT.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_store_api_refusal_for_another_reason_keeps_the_changed_price(): void
	{
		$this->sandbox_option('woocommerce_bacs_settings', array( 'enabled' => 'yes', 'title' => 'Bank transfer' ));
		WC()->payment_gateways()->init();
		WooCommerceBridge::register();
		add_filter('woocommerce_store_api_disable_nonce_check', '__return_true');

		$other = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish', 'post_title' => 'Priceless Van' ));
		update_post_meta($other, '_mhmrentiva_price_per_day', '1000');
		update_post_meta($other, '_mhmrentiva_vehicle_status', 'active');
		$this->add_rental();
		$unpriceable = $this->add_rental(40, array( 'vehicle_id' => $other ));
		$this->raise_prices(1.5);
		update_post_meta($other, '_mhmrentiva_price_per_day', '0');

		$first = $this->store_api('POST', 'checkout');
		$this->assertSame(409, $first->get_status());
		$this->assertSame('mhmrentiva_price_not_calculated', $first->get_data()['code']);

		$this->assertSame(200, $this->store_api('POST', 'cart/remove-item', array( 'key' => $unpriceable ))->get_status());
		$second = $this->store_api('POST', 'checkout');
		$this->assertSame('mhmrentiva_price_changed', $second->get_data()['code'] ?? null, 'The changed price is said once it is the reason.');

		$placed = $this->store_api('POST', 'checkout');
		$this->assertSame(200, $placed->get_status(), (string) wp_json_encode($placed->get_data()));
		$this->assertEqualsWithDelta(900.0, (float) wc_get_order( (int) $placed->get_data()['order_id'])->get_total(), 0.001);
	}

	public function test_checkout_submit_during_change_refused_once(): void
	{
		$key = $this->add_rental();
		WC()->cart->calculate_totals();

		// The price changes while the customer is on the checkout page; the
		// submission totals the cart before it validates.
		$this->raise_prices(1.5);
		WC()->cart->calculate_totals();
		$first = new \WP_Error();
		WooCommerceBridge::refuse_repriced_rental_at_checkout(array(), $first);
		$this->assertSame(array( self::NOTICE ), $first->get_error_messages());
		$this->assertArrayNotHasKey(WooCommerceBridge::PRICE_UNCONFIRMED, WC()->cart->cart_contents[ $key ], 'The refusal clears the mark.');

		$this->forget_request_flags();
		WC()->cart->calculate_totals();
		$second = new \WP_Error();
		WooCommerceBridge::refuse_repriced_rental_at_checkout(array(), $second);
		$this->assertFalse($second->has_errors());
		$this->assertEqualsWithDelta(900.0, (float) WC()->cart->get_total('edit'), 0.001, 'The order is placed on the total shown.');
	}

	public function test_reprice_in_other_request_still_refused_at_checkout(): void
	{
		$key = $this->add_rental();
		$this->raise_prices(1.5);

		// Request 1: the cart page reprices (and saves the line to the session).
		WC()->cart->calculate_totals();
		$session_cart = WC()->session->get('cart');
		$this->assertTrue($session_cart[ $key ][ WooCommerceBridge::PRICE_UNCONFIRMED ] ?? false, 'The mark lives in the session, not in the request.');

		// Request 2: the checkout sees no difference, but the mark refuses once.
		$this->forget_request_flags();
		wc_clear_notices();
		WC()->cart->calculate_totals();
		$errors = new \WP_Error();
		WooCommerceBridge::refuse_repriced_rental_at_checkout(array(), $errors);
		$this->assertSame(array( self::NOTICE ), $errors->get_error_messages());
		$this->assertSame(0, $this->notice_count(self::NOTICE), 'Nothing changed in this request: no second cart notice.');

		$session_cart = WC()->session->get('cart');
		$this->assertArrayNotHasKey(WooCommerceBridge::PRICE_UNCONFIRMED, $session_cart[ $key ], 'Cleared in the session too.');
	}

	public function test_deposit_eligibility_change_updates_payment_type_with_amounts(): void
	{
		$key = $this->add_rental();
		$this->raise_prices(1.5);
		$this->settings['mhmrentiva_rental_deposit_rate'] = 0;

		WC()->cart->calculate_totals();

		$line = WC()->cart->cart_contents[ $key ];
		$data = $line['mhmrentiva_booking_data'];
		$this->assertSame('full', $data['payment_type'], 'The type changes with the amounts, never apart from them.');
		$this->assertEqualsWithDelta(3000.0, (float) $data['total_price'], 0.001);
		$this->assertEqualsWithDelta(3000.0, (float) $data['deposit_amount'], 0.001);
		$this->assertEqualsWithDelta(0.0, (float) $data['remaining_amount'], 0.001);
		$this->assertSame('full_payment', $data['deposit_type']);
		$this->assertEqualsWithDelta(3000.0, (float) $line['mhmrentiva_booking_price'], 0.001);
		$this->assertEqualsWithDelta(3000.0, (float) WC()->cart->get_total('edit'), 0.001);
	}

	/**
	 * Review Focus 1: a line added before this release (no `addon_lines`, no
	 * `addon_quantities`, `deposit_percentage` or `dropoff_time`, the payment
	 * type only implied by the amounts).
	 */
	public function test_legacy_cart_snapshot_reprices_without_fatal(): void
	{
		$snapshot = $this->snapshot(30);
		unset($snapshot['addon_lines'], $snapshot['addon_quantities'], $snapshot['deposit_percentage'], $snapshot['dropoff_time'], $snapshot['payment_type']);
		$key = $this->put_line(
			array(
				'mhmrentiva_booking_data'    => $snapshot,
				'mhmrentiva_booking_price'   => 600.0,
				'mhmrentiva_booking_pending' => true,
			)
		);

		WC()->cart->calculate_totals();
		$this->assertArrayNotHasKey('addon_lines', WC()->cart->cart_contents[ $key ]['mhmrentiva_booking_data'], 'Unchanged price: the old shape is left alone.');

		$this->raise_prices(1.5);
		WC()->cart->calculate_totals();

		$data = WC()->cart->cart_contents[ $key ]['mhmrentiva_booking_data'];
		$this->assertSame('deposit', $data['payment_type']);
		$this->assertEqualsWithDelta(3000.0, (float) $data['total_price'], 0.001);
		$this->assertEqualsWithDelta(900.0, (float) $data['deposit_amount'], 0.001);
		$this->assertSame(array(), $data['addon_lines']);
		$this->assertSame('jane@example.com', $data['customer_email']);
		$this->assertEqualsWithDelta(900.0, (float) WC()->cart->get_total('edit'), 0.001);
	}

	// ------------------------------------------------------------- exempt

	public function test_remaining_payment_line_not_repriced(): void
	{
		// A line paying for a booking that exists (RemainingCartRule's test).
		$key = $this->put_line(
			array(
				'mhmrentiva_booking_id'      => 4242,
				'mhmrentiva_booking_data'    => $this->snapshot(30),
				'mhmrentiva_booking_price'   => 600.0,
				'mhmrentiva_booking_pending' => true,
			)
		);
		$this->raise_prices(1.5);

		WC()->cart->calculate_totals();

		$this->assert_line_untouched($key);
	}

	public function test_admin_payment_link_line_not_repriced(): void
	{
		// process_payment(): a snapshot naming the booking it pays for.
		$snapshot               = $this->snapshot(30);
		$snapshot['booking_id'] = 4243;
		$key                    = $this->put_line(
			array(
				'mhmrentiva_booking_data'    => $snapshot,
				'mhmrentiva_booking_price'   => 600.0,
				'mhmrentiva_booking_pending' => true,
			)
		);
		// A transfer is the add-on's to price.
		$transfer                 = $this->snapshot(50);
		$transfer['booking_type'] = 'transfer';
		$transfer_key             = $this->put_line(
			array(
				'mhmrentiva_booking_data'    => $transfer,
				'mhmrentiva_booking_price'   => 600.0,
				'mhmrentiva_booking_pending' => true,
			)
		);
		$this->raise_prices(1.5);

		WC()->cart->calculate_totals();

		$this->assert_line_untouched($key);
		$this->assert_line_untouched($transfer_key);
	}

	public function test_order_pay_and_paid_order_not_repriced(): void
	{
		// A paid order keeps the snapshot it was placed with.
		$key  = $this->add_rental();
		$line = WC()->cart->cart_contents[ $key ];
		$item = new \WC_Order_Item_Product();
		WooCommerceBridge::add_order_item_meta($item, $key, $line, wc_create_order());
		$order = wc_create_order();
		$order->add_item($item);
		$order->set_total('600');
		$order->set_status('processing');
		$order->save();

		// The order-pay page (remaining payments and admin payment links are
		// paid there) never moves the cart.
		add_filter('woocommerce_is_checkout', '__return_true');
		$GLOBALS['wp']->query_vars['order-pay'] = $order->get_id();
		$this->raise_prices(1.5);

		WC()->cart->calculate_totals();
		$this->assert_line_untouched($key);

		$reloaded = wc_get_order($order->get_id());
		foreach ($reloaded->get_items() as $order_item) {
			$this->assertEqualsWithDelta(2000.0, (float) $order_item->get_meta('_mhmrentiva_booking_data')['total_price'], 0.001);
			$this->assertEqualsWithDelta(600.0, (float) $order_item->get_meta('_mhmrentiva_booking_price'), 0.001);
		}
		$this->assertEqualsWithDelta(600.0, (float) $reloaded->get_total(), 0.001);

		// Off the order-pay page the open cart line does move.
		unset($GLOBALS['wp']->query_vars['order-pay']);
		WC()->cart->calculate_totals();
		$this->assertEqualsWithDelta(3000.0, (float) WC()->cart->cart_contents[ $key ]['mhmrentiva_booking_data']['total_price'], 0.001);
	}

	public function test_unreadable_calendar_leaves_line_and_refuses_checkout(): void
	{
		$key = $this->add_rental();
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture: a raw row update_option() would serialize.
		$wpdb->update($wpdb->options, array( 'option_value' => 'not a calendar' ), array( 'option_name' => PricingCalendarStore::OPTION ));
		PricingCalendarStore::forget();
		PricingCalendar::reset_request_state();

		WC()->cart->calculate_totals();
		$this->assert_line_untouched($key);
		$this->assertContains('cart_reprice', PricingUnavailable::logged_entries());

		$errors = new \WP_Error();
		WooCommerceBridge::refuse_repriced_rental_at_checkout(array(), $errors);
		$this->assertSame(array( PricingUnavailable::customer_message() ), $errors->get_error_messages('mhmrentiva_price_unavailable'), 'No default price: the checkout stops.');
	}

	/**
	 * Every validation of a request refuses while the last repricing could not
	 * read the calendar; a repricing that can read it ends the refusal.
	 */
	public function test_unreadable_calendar_refuses_every_validation_until_repriced(): void
	{
		$this->add_rental();
		global $wpdb;
		$stored = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", PricingCalendarStore::OPTION));
		$wpdb->update($wpdb->options, array( 'option_value' => 'not a calendar' ), array( 'option_name' => PricingCalendarStore::OPTION ));
		PricingCalendarStore::forget();
		PricingCalendar::reset_request_state();
		WC()->cart->calculate_totals();

		foreach (array( 'first', 'second' ) as $validation) {
			$errors = new \WP_Error();
			WooCommerceBridge::refuse_repriced_rental_at_checkout(array(), $errors);
			$this->assertSame(array( 'mhmrentiva_price_unavailable' ), $errors->get_error_codes(), "Classic, {$validation} validation.");
			$errors = new \WP_Error();
			WooCommerceBridge::store_api_cart_errors($errors, WC()->cart);
			$this->assertContains('mhmrentiva_price_unavailable', $errors->get_error_codes(), "Store API, {$validation} validation.");
		}

		$wpdb->update($wpdb->options, array( 'option_value' => $stored ), array( 'option_name' => PricingCalendarStore::OPTION ));
		PricingCalendarStore::forget();
		PricingCalendar::reset_request_state();
		WC()->cart->calculate_totals();

		$errors = new \WP_Error();
		WooCommerceBridge::refuse_repriced_rental_at_checkout(array(), $errors);
		$this->assertSame(array(), $errors->get_error_codes(), 'The price was read again: nothing to refuse.');
	}

	/**
	 * Another plugin may total carts of its own in the same request: only a
	 * cart's own repricing says whether its price could be read.
	 */
	public function test_another_cart_does_not_end_the_unreadable_calendar_refusal(): void
	{
		$this->add_rental();
		$other = clone WC()->cart;
		$empty = new \WC_Cart();
		$good  = $this->break_calendar();
		WC()->cart->calculate_totals();
		$this->assertContains('mhmrentiva_price_unavailable', $this->validation_codes());

		// A cart without a rental, then a copy that can read the calendar again.
		$empty->calculate_totals();
		$this->assertContains('mhmrentiva_price_unavailable', $this->validation_codes(), 'An empty cart says nothing of the customer\'s.');
		$this->repair_calendar($good);
		$other->calculate_totals();
		$this->assertContains('mhmrentiva_price_unavailable', $this->validation_codes(), 'Nor does a copy that was priced.');

		WC()->cart->calculate_totals();
		$this->assertSame(array(), $this->validation_codes(), 'Its own repricing ends the refusal.');
	}

	public function test_another_carts_unreadable_calendar_does_not_refuse_the_customer(): void
	{
		$this->add_rental();
		WC()->cart->calculate_totals();
		$other = clone WC()->cart;
		$good  = $this->break_calendar();
		$other->calculate_totals();

		$this->assertSame(array(), $this->validation_codes(), 'The customer\'s own cart was priced.');
		$errors = new \WP_Error();
		WooCommerceBridge::store_api_cart_errors($errors, $other);
		$this->assertContains('mhmrentiva_price_unavailable', $errors->get_error_codes(), 'The other one was not.');

		// A cart made after that one is gone starts clean, whatever its object id.
		$gone = \WeakReference::create($other);
		unset($other);
		gc_collect_cycles();
		$this->assertNull($gone->get(), 'Nothing keeps a finished cart alive.');
		$this->repair_calendar($good);
		for ($i = 0; $i < 5; $i++) {
			$next   = new \WC_Cart();
			$errors = new \WP_Error();
			WooCommerceBridge::store_api_cart_errors($errors, $next);
			$this->assertNotContains('mhmrentiva_price_unavailable', $errors->get_error_codes());
			unset($next);
		}
	}

	/**
	 * Fix round 1: a line that can no longer be priced (daily price gone) is
	 * not charged its stale snapshot. Every checkout is refused -- classic and
	 * Store API, in any later request -- until it can be priced again.
	 */
	public function test_unpriceable_line_refuses_checkout(): void
	{
		$key = $this->add_rental();
		update_post_meta($this->vehicle_id, '_mhmrentiva_price_per_day', '0');

		// Request 1: the cart page totals; the line is kept as it was.
		WC()->cart->calculate_totals();
		$this->assert_line_untouched($key);
		$session_cart = WC()->session->get('cart');
		$this->assertTrue($session_cart[ $key ][ WooCommerceBridge::PRICE_REFUSED ] ?? false, 'The refusal lives in the session.');

		// Classic checkout, twice: refused both times (no price to accept).
		foreach (array( 1, 2 ) as $attempt) {
			$this->forget_request_flags();
			WC()->cart->calculate_totals();
			$errors = new \WP_Error();
			WooCommerceBridge::refuse_repriced_rental_at_checkout(array(), $errors);
			$this->assertSame(array( $this->unpriceable_message() ), $errors->get_error_messages('mhmrentiva_price_not_calculated'), 'Classic attempt ' . $attempt);
		}

		// Store API, twice.
		foreach (array( 1, 2 ) as $attempt) {
			$this->forget_request_flags();
			WC()->cart->calculate_totals();
			$errors = new \WP_Error();
			WooCommerceBridge::store_api_cart_errors($errors, WC()->cart);
			$this->assertSame(array( $this->unpriceable_message() ), $errors->get_error_messages('mhmrentiva_price_not_calculated'), 'Store API attempt ' . $attempt);
		}
		$this->assert_line_untouched($key);

		// Priced again: the refusal goes, and the checkout passes.
		update_post_meta($this->vehicle_id, '_mhmrentiva_price_per_day', '1000');
		$this->forget_request_flags();
		WC()->cart->calculate_totals();
		$this->assertArrayNotHasKey(WooCommerceBridge::PRICE_REFUSED, WC()->cart->cart_contents[ $key ]);
		$errors = new \WP_Error();
		WooCommerceBridge::refuse_repriced_rental_at_checkout(array(), $errors);
		$this->assertFalse($errors->has_errors());
	}

	// ----------------------------------------- classic checkout refresh

	/**
	 * The refusal reloads the order review: WooCommerce sends `refresh` from
	 * this session key, and without it the page keeps the old total.
	 */
	public function test_classic_refusal_refreshes_the_order_review(): void
	{
		$this->add_rental();
		WC()->cart->calculate_totals();
		WooCommerceBridge::refuse_repriced_rental_at_checkout(array(), new \WP_Error());
		$this->assertNull(WC()->session->get('refresh_totals'), 'Nothing repriced: no refresh.');

		$this->raise_prices(1.5);
		WC()->cart->calculate_totals();
		WooCommerceBridge::refuse_repriced_rental_at_checkout(array(), new \WP_Error());
		$this->assertTrue(WC()->session->get('refresh_totals'));

		// The next submission is clean.
		WC()->session->__unset('refresh_totals');
		$this->forget_request_flags();
		WC()->cart->calculate_totals();
		WooCommerceBridge::refuse_repriced_rental_at_checkout(array(), new \WP_Error());
		$this->assertNull(WC()->session->get('refresh_totals'));
	}

	/**
	 * The submission's own totals run queues the cart notice, and WooCommerce
	 * prints every queued notice beside the refusal.
	 */
	public function test_a_classic_refusal_says_the_changed_price_once(): void
	{
		$this->add_rental();
		$this->choose_payment('full');
		wc_add_notice('Something else.', 'notice');
		wc_add_notice('Saved.', 'success');
		$this->raise_prices(1.5);

		$errors = $this->checkout_errors('full');

		$this->assertSame(array( self::NOTICE ), $errors->get_error_messages());
		$this->assertSame(0, $this->notice_count(self::NOTICE), 'The refusal says it.');
		$this->assertSame(1, $this->notice_count('Something else.'), 'No other notice is touched.');
		$this->assertTrue(wc_has_notice('Saved.', 'success'));
	}

	/**
	 * A deposit refusal has another text: the price notice is not a repeat of it.
	 */
	public function test_a_deposit_refusal_leaves_the_price_notice(): void
	{
		$this->add_rental();
		$this->end_deposits();
		$this->raise_prices(1.5);
		WC()->cart->calculate_totals();

		$errors = new \WP_Error();
		WooCommerceBridge::refuse_repriced_rental_at_checkout(array(), $errors);

		$this->assertSame(array( self::DEPOSIT_NOTICE ), $errors->get_error_messages(), 'Once.');
		$this->assertSame(1, $this->notice_count(self::NOTICE));
	}

	public function test_deposit_refusal_refreshes_the_order_review(): void
	{
		$this->add_rental();
		$this->end_deposits();
		WC()->cart->calculate_totals();

		$errors = new \WP_Error();
		WooCommerceBridge::refuse_repriced_rental_at_checkout(array(), $errors);
		$this->assertSame(array( self::DEPOSIT_NOTICE ), $errors->get_error_messages('mhmrentiva_deposit_unavailable'));
		$this->assertTrue(WC()->session->get('refresh_totals'));
	}

	public function test_store_api_and_unpriceable_refusals_do_not_ask_for_a_refresh(): void
	{
		$this->add_rental();
		$this->raise_prices(1.5);
		WC()->cart->calculate_totals();
		$errors = new \WP_Error();
		WooCommerceBridge::store_api_cart_errors($errors, WC()->cart);
		$this->assertTrue($errors->has_errors());
		$this->assertNull(WC()->session->get('refresh_totals'), 'The Store API answers with its own cart.');

		WC()->cart->empty_cart();
		$this->raise_prices(1.0);
		$this->add_rental();
		update_post_meta($this->vehicle_id, '_mhmrentiva_price_per_day', '0');
		WC()->cart->calculate_totals();
		$errors = new \WP_Error();
		WooCommerceBridge::refuse_repriced_rental_at_checkout(array(), $errors);
		$this->assertTrue($errors->has_errors());
		$this->assertNull(WC()->session->get('refresh_totals'), 'No total changed.');
	}

	/**
	 * A mini-cart block in another tab reads the cart through the Store API;
	 * that must not spend the refusal the open classic checkout still owes.
	 */
	public function test_store_api_cart_read_keeps_the_classic_refusal(): void
	{
		$key      = $this->add_rental();
		$snapshot = WC()->cart->cart_contents[ $key ]['mhmrentiva_booking_data'];
		$this->raise_prices(1.5);
		WC()->cart->calculate_totals();

		$read = new \WP_Error();
		WooCommerceBridge::store_api_cart_errors($read, WC()->cart);
		$this->assertSame(array( self::NOTICE ), $read->get_error_messages('mhmrentiva_price_changed'));

		// The marks never leave the cart line: not in its id, its snapshot or the order line.
		$line = WC()->cart->cart_contents[ $key ];
		$this->assertTrue($line[ WooCommerceBridge::PRICE_UNCONFIRMED_CLASSIC ]);
		$this->assertSame($key, $line['key']);
		$this->assertSame(array_keys($snapshot), array_keys($line['mhmrentiva_booking_data']));
		$item = new \WC_Order_Item_Product();
		WooCommerceBridge::add_order_item_meta($item, $key, $line, wc_create_order());
		foreach ($item->get_meta_data() as $meta) {
			$this->assertStringNotContainsString('unconfirmed', $meta->key);
		}

		// Next request: the classic checkout.
		$this->forget_request_flags();
		WC()->cart->calculate_totals();
		$first = new \WP_Error();
		WooCommerceBridge::refuse_repriced_rental_at_checkout(array(), $first);
		$this->assertSame(array( self::NOTICE ), $first->get_error_messages());
		$session_line = WC()->session->get('cart')[ $key ];
		$this->assertArrayNotHasKey(WooCommerceBridge::PRICE_UNCONFIRMED, $session_line);
		$this->assertArrayNotHasKey(WooCommerceBridge::PRICE_UNCONFIRMED_CLASSIC, $session_line);

		$this->forget_request_flags();
		WC()->cart->calculate_totals();
		$second = new \WP_Error();
		WooCommerceBridge::refuse_repriced_rental_at_checkout(array(), $second);
		$this->assertFalse($second->has_errors());
	}

	// ------------------------------------------------------ late deposit

	/**
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public function late_deposit_lines(): array
	{
		return array(
			'rental'   => array( array() ),
			'transfer' => array( array( 'booking_type' => 'transfer', 'transfer_origin_id' => 7 ) ),
		);
	}

	/**
	 * @dataProvider late_deposit_lines
	 * @param array<string, mixed> $extra
	 */
	public function test_store_api_cart_read_keeps_the_classic_deposit_refusal(array $extra): void
	{
		$key = $this->add_rental(30, $extra);
		$this->end_deposits();

		// Request 1: a mini-cart block reads the cart.
		WC()->cart->calculate_totals();
		$read = new \WP_Error();
		WooCommerceBridge::store_api_cart_errors($read, WC()->cart);
		$this->assertSame(array( self::DEPOSIT_NOTICE ), $read->get_error_messages('mhmrentiva_deposit_unavailable'));
		$this->assertSame(array( self::DEPOSIT_NOTICE ), $this->store_api_checkout_errors()->get_error_messages('mhmrentiva_deposit_unavailable'), 'The read did not use it up.');
		$this->assertSame(array(), $this->store_api_checkout_errors()->get_error_messages('mhmrentiva_deposit_unavailable'), 'The Store API checkout says it once.');

		$this->assert_classic_refuses_the_deposit_once($key);
	}

	/**
	 * @dataProvider late_deposit_lines
	 * @param array<string, mixed> $extra
	 */
	public function test_late_deposit_repriced_in_an_earlier_request_is_still_refused(array $extra): void
	{
		$key = $this->add_rental(30, $extra);
		$this->end_deposits();

		// Request 1: the cart page, or the order review, totals the cart.
		WC()->cart->calculate_totals();

		$this->assert_classic_refuses_the_deposit_once($key);
	}

	/**
	 * A line that names its booking answers to the same rule as a retry: the
	 * booking's own state decides, not the id on the line.
	 */
	public function test_late_deposit_asks_the_booking_a_line_names(): void
	{
		$snapshot = $this->snapshot(30);
		$pending  = array(
			'mhmrentiva_booking_price'   => 600.0,
			'mhmrentiva_booking_pending' => true,
		);
		$open     = $this->first_booking($snapshot);
		$gone     = $this->first_booking($snapshot, array( '_mhmrentiva_status' => 'cancelled' ));

		$by_line     = $this->put_line($pending + array( 'mhmrentiva_booking_id' => $open, 'mhmrentiva_booking_data' => $snapshot ));
		$by_snapshot = $this->put_line($pending + array( 'mhmrentiva_booking_data' => $snapshot + array( 'booking_id' => $open ) ));
		$cancelled   = $this->put_line($pending + array( 'mhmrentiva_booking_id' => $gone, 'mhmrentiva_booking_data' => $snapshot ));
		$this->end_deposits();

		WC()->cart->calculate_totals();

		$this->assert_line_untouched($by_line);
		$this->assert_line_untouched($by_snapshot);
		$this->assertSame('full', WC()->cart->cart_contents[ $cancelled ]['mhmrentiva_booking_data']['payment_type']);
	}

	/**
	 * The gateway failed and the customer tries again after the last moment
	 * for a new deposit. The line still charges the deposit its booking was
	 * made with: at another total WooCommerce makes a new order, refused for
	 * the dates that booking holds.
	 *
	 * @dataProvider retried_lines
	 * @param array<string, mixed> $extra       Added to the line's snapshot.
	 * @param int|null             $deadline_in Seconds to the booking's remainder deadline; null for none.
	 * @param array<string, mixed> $meta        The first booking's own values.
	 * @param string               $session_key Where the session names the order.
	 */
	public function test_late_deposit_leaves_a_retried_order_line(array $extra, ?int $deadline_in, bool $kept, array $meta = array(), string $session_key = 'order_awaiting_payment'): void
	{
		$key  = $this->add_rental(30, $extra);
		$data = WC()->cart->cart_contents[ $key ]['mhmrentiva_booking_data'];

		$order = wc_create_order();
		$order->set_status('failed');
		$order->set_cart_hash(WC()->cart->get_cart_hash());
		$order->save();
		$meta['_mhmrentiva_woocommerce_order_id'] = $order->get_id();
		if (null !== $deadline_in) {
			$meta[ RemainingFreeze::DEADLINE_META ] = gmdate('Y-m-d H:i:s', time() + $deadline_in);
		}
		$this->first_booking($data, $meta);
		$this->end_deposits();

		WC()->session->set($session_key, $order->get_id());
		try {
			WC()->cart->calculate_totals();
			$errors = new \WP_Error();
			WooCommerceBridge::refuse_repriced_rental_at_checkout(array(), $errors);
			if ($kept) {
				$this->assert_line_untouched($key);
				$this->assertSame(array(), $errors->get_error_codes(), 'Nothing changed: the retry is not refused.');
				$this->assertTrue($order->has_cart_hash(WC()->cart->get_cart_hash()), 'WooCommerce resumes the order only at the same cart hash.');
			} else {
				$this->assertSame('full', WC()->cart->cart_contents[ $key ]['mhmrentiva_booking_data']['payment_type']);
				$this->assertSame(array( 'mhmrentiva_deposit_unavailable' ), $errors->get_error_codes());
			}
		} finally {
			WC()->session->__unset($session_key);
		}

		// Without that order the same line is a new booking: no deposit any more.
		WC()->cart->calculate_totals();
		$this->assertSame('full', WC()->cart->cart_contents[ $key ]['mhmrentiva_booking_data']['payment_type']);
	}

	/**
	 * @return array<string, array<int, mixed>>
	 */
	public function retried_lines(): array
	{
		$transfer = array( 'booking_type' => 'transfer', 'transfer_origin_id' => 7 );
		$later    = 2 * HOUR_IN_SECONDS;
		$lapsed   = array( '_mhmrentiva_payment_deadline' => gmdate('Y-m-d H:i:s', time() - MINUTE_IN_SECONDS) );

		return array(
			'rental, remainder still payable'   => array( array(), $later, true ),
			'rental, remainder at pickup'       => array( array(), null, true ),
			'online remainder, no deadline'     => array( array(), null, false, array( RemainingPolicy::BOOKING_META => RemainingPolicy::ONLINE ) ),
			'block checkout draft'              => array( array(), $later, true, array(), 'store_api_draft_order' ),
			'transfer, remainder still payable' => array( $transfer, $later, true ),
			// A deposit paid now would be lost with the booking at the next sweep.
			'rental, deadline passed'           => array( array(), -MINUTE_IN_SECONDS, false ),
			'transfer, deadline passed'         => array( $transfer, -MINUTE_IN_SECONDS, false ),
			// The gateway may answer after the deadline.
			'rental, deadline within the hour'  => array( array(), HOUR_IN_SECONDS - MINUTE_IN_SECONDS, false ),
			// The dates are free again: a new booking, under today's rule.
			'booking cancelled'                 => array( array(), $later, false, array( '_mhmrentiva_status' => 'cancelled' ) ),
			'payment window lapsed'             => array( array(), $later, false, $lapsed ),
			// The full payment is the total that resumes its order.
			'booking made as a full payment'    => array( array(), $later, false, array( '_mhmrentiva_payment_type' => 'full' ) ),
		);
	}

	/**
	 * The vehicle takes the remainder at pickup now, but the first attempt's
	 * booking still has its online date: that date decides, not the vehicle.
	 *
	 * @dataProvider booking_dates_after_a_policy_change
	 */
	public function test_a_retried_line_follows_its_bookings_date_after_a_policy_change(int $deadline_in, string $type): void
	{
		$key   = $this->add_rental(30);
		$order = wc_create_order();
		$order->set_status('failed');
		$order->save();
		$this->first_booking(
			WC()->cart->cart_contents[ $key ]['mhmrentiva_booking_data'],
			array(
				'_mhmrentiva_woocommerce_order_id' => $order->get_id(),
				RemainingPolicy::BOOKING_META      => RemainingPolicy::ONLINE,
				RemainingFreeze::DEADLINE_META     => gmdate('Y-m-d H:i:s', time() + $deadline_in),
			)
		);

		WC()->session->set('order_awaiting_payment', $order->get_id());
		WC()->cart->calculate_totals();
		WC()->session->__unset('order_awaiting_payment');

		$this->assertSame($type, WC()->cart->cart_contents[ $key ]['mhmrentiva_booking_data']['payment_type']);
	}

	/**
	 * @return array<string, array{0: int, 1: string}>
	 */
	public function booking_dates_after_a_policy_change(): array
	{
		return array(
			'time left'       => array( 2 * HOUR_IN_SECONDS, 'deposit' ),
			'within the hour' => array( 30 * MINUTE_IN_SECONDS, 'full' ),
		);
	}

	public function test_late_deposit_does_not_move_the_cart_on_the_order_pay_page(): void
	{
		$key = $this->add_rental();
		$this->end_deposits();
		add_filter('woocommerce_is_checkout', '__return_true');
		$GLOBALS['wp']->query_vars['order-pay'] = 1;

		WC()->cart->calculate_totals();
		$this->assert_line_untouched($key);

		unset($GLOBALS['wp']->query_vars['order-pay']);
		WC()->cart->calculate_totals();
		$this->assertSame('full', WC()->cart->cart_contents[ $key ]['mhmrentiva_booking_data']['payment_type']);
	}

	/**
	 * Any address may carry `order-pay`, the ones that check the cart out too:
	 * there the cart is what is paid, and it moves.
	 *
	 * @dataProvider cart_checkout_requests
	 */
	public function test_an_order_pay_address_does_not_shield_a_cart_checkout(string $request): void
	{
		$deposit = $this->add_rental();
		$this->end_deposits();
		add_filter('woocommerce_is_checkout', '__return_true');
		add_filter($request, '__return_true');
		$GLOBALS['wp']->query_vars['order-pay'] = 1;
		try {
			WC()->cart->calculate_totals();
			$this->assertSame('full', WC()->cart->cart_contents[ $deposit ]['mhmrentiva_booking_data']['payment_type']);
		} finally {
			unset($GLOBALS['wp']->query_vars['order-pay']);
		}
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function cart_checkout_requests(): array
	{
		return array(
			'classic checkout (wc-ajax)' => array( 'wp_doing_ajax' ),
			'block checkout (Store API)' => array( 'wp_is_rest_endpoint' ),
		);
	}

	/**
	 * The deposit ends and the price changes: the customer hears why the full
	 * amount is due, whichever came first.
	 */
	public function test_the_lost_deposit_is_named_when_the_price_changed_too(): void
	{
		// Both in one totals run.
		$this->add_rental();
		$this->end_deposits();
		$this->raise_prices(1.5);
		WC()->cart->calculate_totals();
		$this->assertEqualsWithDelta(3000.0, (float) WC()->cart->get_total('edit'), 0.001);
		$this->assert_only_the_deposit_refusal('both at once');

		// The price first.
		$this->restart_with_deposits();
		$this->add_rental();
		$this->raise_prices(1.5);
		WC()->cart->calculate_totals();
		$this->end_deposits();
		WC()->cart->calculate_totals();
		$this->assert_only_the_deposit_refusal('price, then deposit');

		// The deposit first.
		$this->restart_with_deposits();
		$this->add_rental();
		$this->end_deposits();
		WC()->cart->calculate_totals();
		$this->raise_prices(1.5);
		WC()->cart->calculate_totals();
		$this->assertEqualsWithDelta(3000.0, (float) WC()->cart->get_total('edit'), 0.001);
		$this->assert_only_the_deposit_refusal('deposit, then price');
	}

	// ----------------------------------------------- payment option cards

	public function test_order_review_fragment_redraws_the_payment_options(): void
	{
		$this->add_rental();
		$this->choose_payment('full');
		$this->raise_prices(1.5);
		WC()->cart->calculate_totals();

		$html = $this->payment_fragment();
		$this->assertStringStartsWith('<div id="mhm-booking-payment-type"', $html, 'The selector is the root element, with nothing before it.');
		$this->assertStringEndsWith('</div>', $html);
		$this->assertSame(array( 'deposit' => '900', 'full' => '3000' ), $this->option_amounts($html));
		$this->assertMatchesRegularExpression('/value="full"\s+checked/', $html);
	}

	public function test_order_review_fragment_drops_a_late_deposit(): void
	{
		$this->add_rental();
		$this->end_deposits();
		WC()->cart->calculate_totals();

		$html = $this->payment_fragment();
		$this->assertSame(array( 'full' => '2000' ), $this->option_amounts($html));
		$this->assertMatchesRegularExpression('/value="full"\s+checked/', $html);
	}

	public function test_order_review_fragment_covers_a_transfer(): void
	{
		$this->add_rental(30, array( 'booking_type' => 'transfer', 'transfer_origin_id' => 7 ));

		$this->assertSame(array( 'deposit' => '600', 'full' => '2000' ), $this->option_amounts($this->payment_fragment()));
	}

	public function test_order_review_fragment_absent_without_a_booking(): void
	{
		$product = new \WC_Product_Simple();
		$product->set_name('Sunglasses');
		$product->set_regular_price('25');
		$product->save();
		WC()->cart->add_to_cart($product->get_id(), 1);

		$this->assertSame(array( 'a' => 'b' ), CheckoutJourney::order_review_fragments(array( 'a' => 'b' )));
	}

	// ------------------------------------------------- full, then deposit

	/**
	 * "Full" picked at checkout keeps the deposit on the snapshot, so the
	 * customer can go back to it; a repricing must not take that away.
	 */
	public function test_reprice_in_full_keeps_the_deposit_choice(): void
	{
		$key = $this->add_rental();
		$this->choose_payment('full');
		$this->assertStringContainsString('value="deposit"', $this->payment_options(), 'Before the change the deposit is offered.');

		$this->raise_prices(1.5);
		WC()->cart->calculate_totals();

		$line = WC()->cart->cart_contents[ $key ];
		$data = $line['mhmrentiva_booking_data'];
		$this->assertSame('full', $data['payment_type']);
		$this->assertEqualsWithDelta(3000.0, (float) $data['total_price'], 0.001);
		$this->assertEqualsWithDelta(900.0, (float) $data['deposit_amount'], 0.001);
		$this->assertEqualsWithDelta(0.0, (float) $data['remaining_amount'], 0.001);
		$this->assertSame('percentage', $data['deposit_type']);
		$this->assertEqualsWithDelta(3000.0, (float) $line['mhmrentiva_booking_price'], 0.001);
		$this->assertEqualsWithDelta(3000.0, (float) WC()->cart->get_total('edit'), 0.001, 'The full total is charged.');
		$this->assertStringContainsString('value="deposit"', $this->payment_options());

		$this->choose_payment('deposit');
		$line = WC()->cart->cart_contents[ $key ];
		$data = $line['mhmrentiva_booking_data'];
		$this->assertSame('deposit', $data['payment_type']);
		$this->assertEqualsWithDelta(900.0, (float) $data['deposit_amount'], 0.001);
		$this->assertEqualsWithDelta(2100.0, (float) $data['remaining_amount'], 0.001);
		$this->assertEqualsWithDelta(900.0, (float) $line['mhmrentiva_booking_price'], 0.001);
		$this->assertEqualsWithDelta(900.0, (float) WC()->cart->get_total('edit'), 0.001);
	}

	public function test_reprice_in_full_offers_no_deposit_when_none_is_allowed(): void
	{
		$key = $this->add_rental();
		$this->choose_payment('full');
		$this->raise_prices(1.5);
		$this->settings['mhmrentiva_rental_deposit_rate'] = 0;
		WC()->cart->calculate_totals();

		$data = WC()->cart->cart_contents[ $key ]['mhmrentiva_booking_data'];
		$this->assertEqualsWithDelta(3000.0, (float) $data['deposit_amount'], 0.001);
		$this->assertSame('full_payment', $data['deposit_type']);
		$this->assertStringNotContainsString('value="deposit"', $this->payment_options());

		$this->choose_payment('deposit');
		$this->assertSame('full', WC()->cart->cart_contents[ $key ]['mhmrentiva_booking_data']['payment_type']);
	}

	/**
	 * "Full" picked on the booking form is a full-payment line from the start
	 * (deposit = total): the checkout offers no deposit, repriced or not.
	 */
	public function test_reprice_of_a_form_full_line_stays_full_only(): void
	{
		$snapshot = array_replace(
			$this->snapshot(30),
			array( 'payment_type' => 'full', 'deposit_amount' => 2000.0, 'remaining_amount' => 0.0, 'deposit_type' => 'full_payment', 'payment_display' => 'Full Payment' )
		);
		$this->assertTrue(WooCommerceBridge::add_booking_data_to_cart($snapshot, 2000.0));
		$this->assertStringNotContainsString('value="deposit"', $this->payment_options());

		$this->raise_prices(1.5);
		WC()->cart->calculate_totals();

		$this->assertEqualsWithDelta(3000.0, (float) WC()->cart->get_total('edit'), 0.001);
		$this->assertStringNotContainsString('value="deposit"', $this->payment_options());
	}

	// ------------------------------------------------- unpriceable notice

	public function test_unpriceable_line_is_named_on_the_classic_cart_page_only(): void
	{
		wp_update_post(array( 'ID' => $this->vehicle_id, 'post_title' => 'Sedan <5 & "Co"' ));
		$this->add_rental(30);
		$this->add_rental(40);
		update_post_meta($this->vehicle_id, '_mhmrentiva_price_per_day', '0');
		$message = $this->unpriceable_message();
		$this->assertStringNotContainsString('<5', $message, 'The title is escaped.');

		// Any other page, the checkout and an AJAX request: no notice.
		WC()->cart->calculate_totals();
		$this->assertSame(0, $this->notice_count($message));
		add_filter('woocommerce_is_cart', '__return_true');
		add_filter('woocommerce_is_checkout', '__return_true');
		WC()->cart->calculate_totals();
		$this->assertSame(0, $this->notice_count($message), 'The checkout form prints it itself.');
		remove_all_filters('woocommerce_is_checkout');
		add_filter('wp_doing_ajax', '__return_true');
		WC()->cart->calculate_totals();
		$this->assertSame(0, $this->notice_count($message), 'AJAX');
		remove_all_filters('wp_doing_ajax');
		$uri                    = $_SERVER['REQUEST_URI'] ?? '';
		$_SERVER['REQUEST_URI'] = '/' . rest_get_url_prefix() . '/wc/store/v1/cart';
		WC()->cart->calculate_totals();
		$_SERVER['REQUEST_URI'] = $uri;
		$this->assertSame(0, $this->notice_count($message), 'Store API');

		// The cart page: once, whatever the number of lines and totals runs.
		WC()->cart->calculate_totals();
		WC()->cart->calculate_totals();
		$this->assertSame(1, $this->notice_count($message));

		// A later request with the notice still unprinted: still one.
		$this->forget_request_flags();
		WC()->cart->calculate_totals();
		$this->assertSame(1, $this->notice_count($message));

		// Printed: a later totals run of the same request leaves none behind.
		wc_clear_notices();
		WC()->cart->calculate_totals();
		$this->assertSame(0, $this->notice_count($message));
	}

	/**
	 * A cart page with the Cart block: `mhmrentiva_classic_cart` (default on)
	 * draws the classic cart in its place, which must name the line; with it
	 * off the block is drawn and shows the Store API error.
	 *
	 * @dataProvider classic_cart_settings
	 */
	public function test_block_cart_page_notice_follows_the_cart_that_is_drawn(?string $setting, int $expected): void
	{
		if (null !== $setting) {
			$this->settings['mhmrentiva_classic_cart'] = $setting;
		}
		$page = (int) self::factory()->post->create(array( 'post_type' => 'page', 'post_content' => '<!-- wp:woocommerce/cart /-->' ));
		$this->sandbox_option('woocommerce_cart_page_id', (string) $page);
		$this->add_rental();
		update_post_meta($this->vehicle_id, '_mhmrentiva_price_per_day', '0');
		add_filter('woocommerce_is_cart', '__return_true');

		WC()->cart->calculate_totals();
		WC()->cart->calculate_totals();

		$this->assertSame($expected, $this->notice_count($this->unpriceable_message()));
	}

	/**
	 * @return array<string, array{0: string|null, 1: int}>
	 */
	public function classic_cart_settings(): array
	{
		return array(
			'default'          => array( null, 1 ),
			'classic cart on'  => array( '1', 1 ),
			'classic cart off' => array( '0', 0 ),
		);
	}

	/**
	 * The classic checkout names the line as it opens, before anybody fills the
	 * form in. As an error on the page, not a queued one: WooCommerce draws no
	 * form while an error is queued, and its script takes printed errors away
	 * when it shows the refusal of a submission.
	 */
	public function test_unpriceable_line_is_named_when_the_classic_checkout_opens(): void
	{
		$this->add_rental(30);
		$this->add_rental(40);
		$this->assertStringNotContainsString('cannot be calculated', $this->checkout_page(), 'Every line has a price.');

		update_post_meta($this->vehicle_id, '_mhmrentiva_price_per_day', '0');
		$this->forget_request_flags();
		$message = $this->unpriceable_message();
		$html    = $this->checkout_page();
		$this->assertSame(1, substr_count($html, $message), 'Two lines of one vehicle: said once.');
		$this->assertMatchesRegularExpression('/class="[^"]*(?:woocommerce-error|is-error)[^"]*".*?' . preg_quote($message, '/') . '/s', $html);
		$this->assertStringContainsString('name="checkout"', $html, 'The form is still drawn.');
		$this->assertSame(array(), wc_get_notices(), 'Nothing is left for a later page.');

		// The order review the page asks for next.
		$this->forget_request_flags();
		add_filter('wp_doing_ajax', '__return_true');
		WC()->cart->calculate_totals();
		$fragments = implode('', CheckoutJourney::order_review_fragments(array()));
		$this->assertSame(array(), wc_get_notices(), 'The order review does not repeat it.');
		$this->assertStringNotContainsString($message, $fragments);

		// The submission: the refusal alone.
		$errors = $this->checkout_errors(null);
		$this->assertSame(array( $message ), $errors->get_error_messages());
		$this->assertSame(array(), wc_get_notices());
		remove_all_filters('wp_doing_ajax');
	}

	/**
	 * Without JavaScript the submission draws the page itself, its refusals on top.
	 */
	public function test_a_submission_that_draws_the_checkout_names_the_line_once(): void
	{
		$this->add_rental();
		update_post_meta($this->vehicle_id, '_mhmrentiva_price_per_day', '0');
		$message = $this->unpriceable_message();

		$errors = $this->checkout_errors(null);
		foreach ($errors->get_error_messages() as $text) {
			wc_add_notice($text, 'error');
		}
		$_POST['billing_first_name'] = 'Jane';
		try {
			$html = $this->checkout_page();
		} finally {
			unset($_POST['billing_first_name']);
		}

		$this->assertStringContainsString('name="checkout"', $html);
		$this->assertSame(1, substr_count($html, $message));
	}

	public function test_deposit_rate_change_alone_does_not_reprice(): void
	{
		$key = $this->add_rental();
		$this->settings['mhmrentiva_rental_deposit_rate'] = 25;

		WC()->cart->calculate_totals();

		$this->assert_line_untouched($key);
		$this->assertEqualsWithDelta(1400.0, (float) WC()->cart->cart_contents[ $key ]['mhmrentiva_booking_data']['remaining_amount'], 0.001);
		$this->assertSame(0, $this->notice_count(self::NOTICE));
		$errors = new \WP_Error();
		WooCommerceBridge::refuse_repriced_rental_at_checkout(array(), $errors);
		$this->assertFalse($errors->has_errors(), 'The rate the customer was shown stands.');
	}

	// ----------------------------------------------------------- fixtures

	/**
	 * Every calendar day costs $base times the daily rate.
	 */
	// ------------------------------------------------- the payment choice

	/**
	 * The order was sent while the radio's answer was still on its way: the
	 * cart charges the other amount.
	 *
	 * @dataProvider payment_choices
	 */
	public function test_a_choice_the_cart_does_not_carry_yet_is_applied_and_refused_once(string $in_cart, string $posted, float $total): void
	{
		$key = $this->add_rental();
		if ('full' === $in_cart) {
			$this->choose_payment('full');
		}

		$first = $this->checkout_errors($posted);
		$this->assertSame(array( self::CHOICE_NOTICE ), $first->get_error_messages());
		$this->assertTrue(WC()->session->get('refresh_totals'), 'The page shows the new total.');
		$this->assertSame($posted, WC()->cart->cart_contents[ $key ]['mhmrentiva_booking_data']['payment_type']);
		$this->assertEqualsWithDelta($total, (float) WC()->cart->get_total('edit'), 0.001);
		$this->assertSame($posted, WC()->session->get('cart')[ $key ]['mhmrentiva_booking_data']['payment_type'], 'Saved for the next request.');

		$this->assertFalse($this->checkout_errors($posted)->has_errors(), 'The next submission charges what is shown.');
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: float}>
	 */
	public function payment_choices(): array
	{
		return array(
			'full chosen, deposit in the cart' => array( 'deposit', 'full', 2000.0 ),
			'deposit chosen, full in the cart' => array( 'full', 'deposit', 600.0 ),
		);
	}

	public function test_a_choice_that_means_nothing_to_the_cart_is_not_refused(): void
	{
		$key = $this->add_rental();
		foreach (array( null, 'deposit', 'half' ) as $posted) {
			$this->assertFalse($this->checkout_errors($posted)->has_errors(), (string) $posted);
		}
		$this->assertSame('deposit', WC()->cart->cart_contents[ $key ]['mhmrentiva_booking_data']['payment_type']);

		// A line without a deposit of its own has one amount, whatever is chosen.
		WC()->cart->empty_cart();
		$this->add_full_only_rental();
		$this->assertFalse($this->checkout_errors('deposit')->has_errors());
	}

	/**
	 * One line paid in full from the booking form, one with a deposit: the page
	 * sends the selected type as it loads, so "Full" selected here would move
	 * the deposit line to its total without anybody choosing it.
	 */
	public function test_a_full_only_line_does_not_select_full_for_the_deposit_line(): void
	{
		$this->add_full_only_rental(40);
		$key = $this->add_rental();

		$html = $this->payment_options();
		$this->assertSame('deposit', $this->selected_option($html));
		$this->assertSame(array( 'deposit' => '2600', 'full' => '4000' ), $this->option_amounts($html));

		$this->choose_payment($this->selected_option($html));
		$this->assertSame('deposit', WC()->cart->cart_contents[ $key ]['mhmrentiva_booking_data']['payment_type']);
		$this->assertEqualsWithDelta(2600.0, (float) WC()->cart->get_total('edit'), 0.001);

		$this->choose_payment('full');
		$this->assertSame('full', $this->selected_option($this->payment_options()), 'The customer chose it.');
	}

	/**
	 * A booking whose deposit is paid keeps its terms whatever is chosen: it
	 * does not select "Deposit" again for the line that was switched to "Full".
	 */
	public function test_a_settled_booking_does_not_select_the_deposit_for_another_line(): void
	{
		$paid = $this->first_booking($this->snapshot(60), array( '_mhmrentiva_payment_status' => 'paid', '_mhmrentiva_total_price' => '2000', '_mhmrentiva_deposit_amount' => '600', '_mhmrentiva_remaining_amount' => '1400' ));
		$this->put_line(array( 'mhmrentiva_booking_id' => $paid, 'mhmrentiva_booking_price' => 1400.0 ));
		$this->assertSame('deposit', $this->selected_option($this->payment_options()), 'Alone, it shows its own terms.');

		$this->add_rental();
		$this->assertSame('deposit', $this->selected_option($this->payment_options()));

		$this->choose_payment('full');
		$this->assertSame('full', $this->selected_option($this->payment_options()));
	}

	/**
	 * The remainder date of a retried deposit is its booking's: the vehicle's
	 * terms may have changed since.
	 */
	public function test_the_summary_shows_the_remainder_date_of_the_retried_booking(): void
	{
		$key      = $this->add_rental();
		$deadline = time() + 5 * DAY_IN_SECONDS;
		$order    = wc_create_order();
		$order->set_status('failed');
		$order->save();
		$this->first_booking(
			WC()->cart->cart_contents[ $key ]['mhmrentiva_booking_data'],
			array(
				'_mhmrentiva_woocommerce_order_id' => $order->get_id(),
				RemainingPolicy::BOOKING_META      => RemainingPolicy::ONLINE,
				RemainingFreeze::DEADLINE_META     => gmdate('Y-m-d H:i:s', $deadline),
			)
		);
		$label = esc_html(\MHMRentiva\Admin\Payment\Remaining\RemainingCopy::due_label_at($deadline));
		$cards = function (): array {
			ob_start();
			CheckoutJourney::render_checkout();
			$page = (string) ob_get_clean();
			ob_start();
			\MHMRentiva\Admin\Payment\WooCommerce\RentalMoneyLabels::render_cart_card();
			return array(
				'checkout' => $page,
				'refresh'  => implode('', CheckoutJourney::order_review_fragments(array())),
				'cart'     => (string) ob_get_clean(),
			);
		};

		foreach ($cards() as $where => $html) {
			$this->assertStringNotContainsString($label, $html, $where . ': a new booking follows the vehicle (paid at pickup).');
		}

		WC()->session->set('order_awaiting_payment', $order->get_id());
		$retried = $cards();
		WC()->session->__unset('order_awaiting_payment');
		foreach ($retried as $where => $html) {
			$this->assertStringContainsString($label, $html, $where);
		}
	}

	/**
	 * A rental paid in full from the booking form: deposit = total.
	 */
	private function add_full_only_rental(int $offset = 30): void
	{
		$this->assertTrue(
			WooCommerceBridge::add_booking_data_to_cart(
				array_replace($this->snapshot($offset), array( 'payment_type' => 'full', 'deposit_amount' => 2000.0, 'remaining_amount' => 0.0, 'deposit_type' => 'full_payment' )),
				2000.0
			)
		);
	}

	private function selected_option(string $html): string
	{
		$this->assertSame(1, preg_match_all('/value="(deposit|full)"[^>]*checked=/', $html, $found), $html);

		return $found[1][0];
	}

	/**
	 * One classic checkout submission: totalled, then validated.
	 */
	private function checkout_errors(?string $payment_type): \WP_Error
	{
		$_POST['woocommerce-process-checkout-nonce'] = wp_create_nonce('woocommerce-process_checkout');
		if (null !== $payment_type) {
			$_POST['mhmrentiva_booking_payment_type'] = $payment_type;
		}
		$this->forget_request_flags();
		WC()->session->__unset('refresh_totals');
		WC()->cart->calculate_totals();
		$errors = new \WP_Error();
		WooCommerceBridge::refuse_repriced_rental_at_checkout(array(), $errors);
		unset($_POST['woocommerce-process-checkout-nonce'], $_POST['mhmrentiva_booking_payment_type']);

		return $errors;
	}

	/**
	 * The classic checkout page, drawn by WooCommerce's shortcode.
	 */
	private function checkout_page(): string
	{
		add_filter('woocommerce_is_checkout', '__return_true');
		try {
			return do_shortcode('[woocommerce_checkout]');
		} finally {
			remove_filter('woocommerce_is_checkout', '__return_true');
		}
	}

	/**
	 * One Store API request, dispatched to its route.
	 *
	 * @param array<string, mixed> $body  Added to a customer's checkout data on a POST.
	 * @param array<string, mixed> $query
	 */
	private function store_api(string $method, string $route, array $body = array(), array $query = array()): \WP_REST_Response
	{
		$request = new \WP_REST_Request($method, '/wc/store/v1/' . $route);
		$request->set_query_params($query);
		if ('POST' === $method) {
			$address = array(
				'first_name' => 'Jane',
				'last_name'  => 'Doe',
				'address_1'  => 'Street 1',
				'city'       => 'Istanbul',
				'postcode'   => '34000',
				'country'    => 'TR',
				'state'      => 'TR34',
				'email'      => 'jane@example.com',
				'phone'      => '5551112233',
			);
			$body   += array( 'billing_address' => $address, 'shipping_address' => $address, 'payment_method' => 'bacs' );
		}
		if (array() !== $body) {
			$request->set_header('Content-Type', 'application/json');
			$request->set_body( (string) wp_json_encode($body));
		}

		return rest_get_server()->dispatch($request);
	}

	/**
	 * The stored calendar can no longer be read.
	 *
	 * @return string What was stored, for repair_calendar().
	 */
	private function break_calendar(): string
	{
		global $wpdb;
		$stored = (string) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", PricingCalendarStore::OPTION));
		$this->repair_calendar('not a calendar');

		return $stored;
	}

	private function repair_calendar(string $stored): void
	{
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture: a raw row update_option() would serialize.
		$wpdb->update($wpdb->options, array( 'option_value' => $stored ), array( 'option_name' => PricingCalendarStore::OPTION ));
		PricingCalendarStore::forget();
		PricingCalendar::reset_request_state();
	}

	/**
	 * What a classic validation of the customer's cart refuses.
	 *
	 * @return list<string|int>
	 */
	private function validation_codes(): array
	{
		$errors = new \WP_Error();
		WooCommerceBridge::refuse_repriced_rental_at_checkout(array(), $errors);

		return $errors->get_error_codes();
	}

	private function raise_prices(float $base): void
	{
		$calendar                    = PricingCalendarFixture::neutral();
		$calendar['base_multiplier'] = $base;
		PricingCalendarFixture::set($calendar);
		PricingCalendar::reset_request_state();
	}

	/**
	 * @param mixed $policy
	 */
	public function online_policy($policy): string
	{
		unset($policy);

		return 'online';
	}

	/**
	 * The remainder is due online and its deadline has passed for every
	 * pickup these tests use: no deposit any more.
	 */
	private function end_deposits(): void
	{
		$this->settings['mhmrentiva_booking_cancellation_deadline_hours'] = 60 * 24;
		add_filter('mhmrentiva_vehicle_remaining_policy', array( $this, 'online_policy' ));
	}

	private function restart_with_deposits(): void
	{
		unset($this->settings['mhmrentiva_booking_cancellation_deadline_hours']);
		remove_filter('mhmrentiva_vehicle_remaining_policy', array( $this, 'online_policy' ));
		WC()->cart->empty_cart();
		$this->raise_prices(1.0);
		$this->forget_request_flags();
	}

	/**
	 * The next requests' classic checkouts: refused once for the deposit, then clean.
	 */
	private function assert_classic_refuses_the_deposit_once(string $key): void
	{
		$this->forget_request_flags();
		WC()->cart->calculate_totals();
		$first = new \WP_Error();
		WooCommerceBridge::refuse_repriced_rental_at_checkout(array(), $first);
		$this->assertSame(array( self::DEPOSIT_NOTICE ), $first->get_error_messages());
		$session_line = WC()->session->get('cart')[ $key ];
		$this->assertArrayNotHasKey(WooCommerceBridge::PRICE_UNCONFIRMED, $session_line);
		$this->assertArrayNotHasKey(WooCommerceBridge::PRICE_UNCONFIRMED_CLASSIC, $session_line);

		$this->forget_request_flags();
		WC()->cart->calculate_totals();
		$second = new \WP_Error();
		WooCommerceBridge::refuse_repriced_rental_at_checkout(array(), $second);
		$this->assertFalse($second->has_errors());
		$this->assertEqualsWithDelta(2000.0, (float) WC()->cart->get_total('edit'), 0.001);
	}

	private function assert_only_the_deposit_refusal(string $case): void
	{
		$store = new \WP_Error();
		WooCommerceBridge::store_api_cart_errors($store, WC()->cart);
		$this->assertSame(array( self::DEPOSIT_NOTICE ), $store->get_error_messages('mhmrentiva_deposit_unavailable'), $case . ', Store API');

		$this->forget_request_flags();
		$classic = new \WP_Error();
		WooCommerceBridge::refuse_repriced_rental_at_checkout(array(), $classic);
		$this->assertSame(array( self::DEPOSIT_NOTICE ), $classic->get_error_messages(), $case . ', classic');
	}

	private function payment_fragment(): string
	{
		$fragments = CheckoutJourney::order_review_fragments(array());
		$this->assertArrayHasKey('#mhm-booking-payment-type', $fragments);

		return $fragments['#mhm-booking-payment-type'];
	}

	/**
	 * @return array<string, string> Offered payment type => its amount.
	 */
	private function option_amounts(string $html): array
	{
		preg_match_all('/value="(deposit|full)".*?data-amount="([^"]*)"/s', $html, $found);

		return array_combine($found[1], $found[2]);
	}

	/**
	 * @param array<string, mixed> $extra Snapshot keys to add or replace.
	 */
	private function add_rental(int $offset = 30, array $extra = array()): string
	{
		$this->assertTrue(WooCommerceBridge::add_booking_data_to_cart(array_replace($this->snapshot($offset), $extra), 600.0));

		$keys = array_keys(WC()->cart->get_cart());
		return (string) end($keys);
	}

	/**
	 * A line put in the cart as an older release (or another path) left it.
	 *
	 * @param array<string, mixed> $cart_item_data
	 */
	/**
	 * The booking a first attempt made for this snapshot, still waiting for
	 * its payment.
	 *
	 * @param array<string, mixed> $snapshot The line's snapshot.
	 * @param array<string, mixed> $meta     Values that differ from that.
	 */
	private function first_booking(array $snapshot, array $meta = array()): int
	{
		$zone    = wp_timezone();
		$booking = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		$meta   += array(
			'_mhmrentiva_vehicle_id'       => $this->vehicle_id,
			'_mhmrentiva_start_ts'         => ( new \DateTimeImmutable($snapshot['pickup_date'] . ' 10:00', $zone) )->getTimestamp(),
			'_mhmrentiva_end_ts'           => ( new \DateTimeImmutable($snapshot['dropoff_date'] . ' 10:00', $zone) )->getTimestamp(),
			'_mhmrentiva_status'           => 'pending',
			'_mhmrentiva_payment_type'     => 'deposit',
			'_mhmrentiva_payment_deadline' => gmdate('Y-m-d H:i:s', time() + 30 * MINUTE_IN_SECONDS),
		);
		foreach ($meta as $meta_key => $value) {
			update_post_meta($booking, $meta_key, $value);
		}

		return $booking;
	}

	private function put_line(array $cart_item_data): string
	{
		$product = $this->ensure_booking_product('1');
		$key     = WC()->cart->add_to_cart($product->get_id(), 1, 0, array(), $cart_item_data);
		$this->assertIsString($key);

		return $key;
	}

	private function assert_line_untouched(string $key): void
	{
		$line = WC()->cart->cart_contents[ $key ];
		$this->assertEqualsWithDelta(2000.0, (float) $line['mhmrentiva_booking_data']['total_price'], 0.001);
		$this->assertEqualsWithDelta(600.0, (float) $line['mhmrentiva_booking_data']['deposit_amount'], 0.001);
		$this->assertEqualsWithDelta(600.0, (float) $line['mhmrentiva_booking_price'], 0.001);
		$this->assertArrayNotHasKey(WooCommerceBridge::PRICE_UNCONFIRMED, $line);
	}

	private function day(int $offset): string
	{
		return wp_date('Y-m-d', time() + $offset * DAY_IN_SECONDS);
	}

	/**
	 * A two-day rental at 1000 a day, 30% deposit: 2000 total, 600 deposit.
	 *
	 * @return array<string, mixed>
	 */
	private function snapshot(int $offset): array
	{
		return array(
			'vehicle_id'          => $this->vehicle_id,
			'pickup_date'         => $this->day($offset),
			'pickup_time'         => '10:00',
			'dropoff_date'        => $this->day($offset + 2),
			'dropoff_time'        => '10:00',
			'guests'              => 1,
			'customer_user_id'    => 0,
			'customer_name'       => 'Jane Doe',
			'customer_first_name' => 'Jane',
			'customer_last_name'  => 'Doe',
			'customer_email'      => 'jane@example.com',
			'customer_phone'      => '5551112233',
			'payment_type'        => 'deposit',
			'deposit_amount'      => 600.0,
			'remaining_amount'    => 1400.0,
			'deposit_type'        => 'percentage',
			'deposit_percentage'  => 30.0,
			'payment_display'     => 'Deposit',
			'total_price'         => 2000.0,
			'rental_days'         => 2,
			'selected_addons'     => array(),
			'addon_quantities'    => array(),
		);
	}

	/**
	 * What the checkout says of a line that has no price now.
	 */
	private function unpriceable_message(): string
	{
		return 'The price of "' . esc_html(get_the_title($this->vehicle_id)) . '" cannot be calculated right now. Remove it from your cart to continue, or contact us.';
	}

	/**
	 * The checkout's payment choice, sent the way its radio sends it.
	 */
	private function choose_payment(string $type): void
	{
		$_POST['payment_type'] = $type;
		$_POST['nonce']        = wp_create_nonce('mhmrentiva_booking_payment_type');
		$_REQUEST['nonce']     = $_POST['nonce'];
		$die                   = static fn() => static function (): void {
			throw new \WPAjaxDieContinueException();
		};
		add_filter('wp_doing_ajax', '__return_true');
		add_filter('wp_die_ajax_handler', $die);
		ob_start();
		try {
			WooCommerceBridge::ajax_update_payment_type();
		} catch (\WPAjaxDieContinueException $e) {
			unset($e);
		} finally {
			$body = (string) ob_get_clean();
			remove_filter('wp_die_ajax_handler', $die);
			remove_filter('wp_doing_ajax', '__return_true');
		}
		$this->assertTrue(json_decode($body, true)['success'] ?? false, $body);
		WC()->cart->calculate_totals();
	}

	private function payment_options(): string
	{
		ob_start();
		WooCommerceBridge::display_payment_type_field();

		return (string) ob_get_clean();
	}

	private function notice_count(string $message): int
	{
		$count = 0;
		foreach (wc_get_notices('notice') as $notice) {
			if ($message === ( is_array($notice) ? ( $notice['notice'] ?? '' ) : $notice )) {
				++$count;
			}
		}

		return $count;
	}

	private function forget_request_flags(): void
	{
		WooCommerceBridge::reset_request_state();
	}
}
