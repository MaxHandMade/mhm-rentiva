<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\WooCommerce;

use MHMRentiva\Admin\Booking\Pricing\PricingCalendar;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendarMigration;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendarStore;
use MHMRentiva\Admin\Booking\Pricing\PricingUnavailable;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\PricingCalendarFixture;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use MHMRentiva\Tests\Support\WooCommerceOptionSandbox;
use ReflectionProperty;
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
		set_current_screen('front');
		$this->forget_request_flags();
	}

	public function tearDown(): void
	{
		remove_filter('pre_option_mhmrentiva_settings', array( $this, 'settings_filter' ));
		remove_all_filters('woocommerce_is_checkout');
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

		$first = new \WP_Error();
		WooCommerceBridge::store_api_cart_errors($first, WC()->cart);
		$this->assertSame(array( self::NOTICE ), $first->get_error_messages('mhmrentiva_price_changed'));

		WC()->cart->calculate_totals();
		$second = new \WP_Error();
		WooCommerceBridge::store_api_cart_errors($second, WC()->cart);
		$this->assertSame(array(), $second->get_error_messages('mhmrentiva_price_changed'), 'The new total stands; the next attempt goes through.');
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
		$this->assertSame('Price could not be calculated.', $session_cart[ $key ][ WooCommerceBridge::PRICE_REFUSED ] ?? null, 'The refusal lives in the session.');

		// Classic checkout, twice: refused both times (no price to accept).
		foreach (array( 1, 2 ) as $attempt) {
			$this->forget_request_flags();
			WC()->cart->calculate_totals();
			$errors = new \WP_Error();
			WooCommerceBridge::refuse_repriced_rental_at_checkout(array(), $errors);
			$this->assertSame(array( 'Price could not be calculated.' ), $errors->get_error_messages('mhmrentiva_price_not_calculated'), 'Classic attempt ' . $attempt);
		}

		// Store API, twice.
		foreach (array( 1, 2 ) as $attempt) {
			$this->forget_request_flags();
			WC()->cart->calculate_totals();
			$errors = new \WP_Error();
			WooCommerceBridge::store_api_cart_errors($errors, WC()->cart);
			$this->assertSame(array( 'Price could not be calculated.' ), $errors->get_error_messages('mhmrentiva_price_not_calculated'), 'Store API attempt ' . $attempt);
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
	private function raise_prices(float $base): void
	{
		$calendar                    = PricingCalendarFixture::neutral();
		$calendar['base_multiplier'] = $base;
		PricingCalendarFixture::set($calendar);
		PricingCalendar::reset_request_state();
	}

	private function add_rental(int $offset = 30): string
	{
		$this->assertTrue(WooCommerceBridge::add_booking_data_to_cart($this->snapshot($offset), 600.0));

		$keys = array_keys(WC()->cart->get_cart());
		return (string) end($keys);
	}

	/**
	 * A line put in the cart as an older release (or another path) left it.
	 *
	 * @param array<string, mixed> $cart_item_data
	 */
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
		foreach (array( 'deposit_repriced', 'rental_price_notice_added', 'rental_price_unavailable' ) as $name) {
			if (property_exists(WooCommerceBridge::class, $name)) {
				$flag = new ReflectionProperty(WooCommerceBridge::class, $name);
				$flag->setAccessible(true);
				$flag->setValue(null, false);
			}
		}
	}
}
