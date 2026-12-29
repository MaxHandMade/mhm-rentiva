<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Pickup;

use MHMRentiva\Admin\Core\MetaKeys;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Remaining\RemainingFreeze;
use MHMRentiva\Admin\Payment\Remaining\RemainingPolicy;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Admin\Vehicle\Deposit\DepositCalculator;
use MHMRentiva\Tests\Support\TransferRequestFixtures;
use WP_UnitTestCase;

/**
 * Transfers and rentals have their own switch: which cart is a request, what it
 * may hold and how it is sent.
 *
 * @covers \MHMRentiva\Admin\Payment\Pickup\PayAtPickup
 * @covers \MHMRentiva\Admin\Payment\Pickup\RequestCartRule
 * @covers \MHMRentiva\Admin\Payment\Pickup\RequestCheckout
 */
final class TransferModeTest extends WP_UnitTestCase
{
	use TransferRequestFixtures;

	private const OURS = PayAtPickup::GATEWAY_ID;

	public function setUp(): void
	{
		parent::setUp();
		$this->set_up_transfer_requests();
	}

	public function tearDown(): void
	{
		$this->tear_down_requests();
		parent::tearDown();
	}

	public function test_each_switch_answers_for_its_own_kind_and_never_for_a_vendor(): void
	{
		$rental   = $this->rental_data($this->site_vehicle);
		$transfer = $this->transfer_data($this->site_vehicle);
		$vendors  = $this->transfer_data($this->vendor_vehicle);
		$ask      = static fn (): array => array( PayAtPickup::is_request($rental), PayAtPickup::is_request($transfer), PayAtPickup::is_request($vendors) );

		$this->assertSame(array( false, false, false ), $ask());
		$this->mode_on();
		$this->assertSame(array( true, false, false ), $ask());
		$this->transfers_on();
		$this->assertSame(array( true, true, false ), $ask());
		$this->mode_off();
		$this->assertSame(array( false, true, false ), $ask());
		$this->assertTrue(PayAtPickup::applies_to_transfer($this->site_vehicle));
		$this->assertFalse(PayAtPickup::applies_to_transfer($this->vendor_vehicle));
		$this->assertFalse(PayAtPickup::applies_to_vehicle($this->site_vehicle));
	}

	public function test_only_a_real_true_turns_the_mode_on(): void
	{
		foreach (array( 1, '1', 'yes', null, array( true ) ) as $answer) {
			$say = static fn () => $answer;
			add_filter('mhmrentiva_transfer_pay_at_pickup', $say, 20);
			$this->assertFalse(PayAtPickup::transfers_active(), (string) wp_json_encode($answer));
			remove_filter('mhmrentiva_transfer_pay_at_pickup', $say, 20);
		}
	}

	public function test_a_transfer_is_offered_our_method_alone_under_its_own_name(): void
	{
		$this->transfers_on();
		$this->choose($this->transfer_data($this->site_vehicle));

		$this->assertSame(array( self::OURS ), $this->offered());
		$this->assertSame('Pay in the vehicle', WC()->payment_gateways()->get_available_payment_gateways()[ self::OURS ]->get_title());
	}

	public function test_a_vendor_transfer_is_paid_for_as_before(): void
	{
		$this->transfers_on();
		$this->choose($this->transfer_data($this->vendor_vehicle));

		$this->assertSame(array( 'bacs' ), $this->offered());
	}

	/** @return array<string, array{0: string, 1: string}> */
	public static function pairs(): array
	{
		return array(
			'a transfer, then a rental that is paid'  => array( 'transfer', 'rental' ),
			'a rental that is paid, then a transfer'  => array( 'rental', 'transfer' ),
			'a transfer, then a vendor transfer'      => array( 'transfer', 'vendor' ),
			'a vendor transfer, then a transfer'      => array( 'vendor', 'transfer' ),
		);
	}

	/** @dataProvider pairs */
	public function test_a_request_does_not_share_the_cart_with_a_payment(string $first, string $second): void
	{
		$this->transfers_on();
		$data = array(
			'transfer' => $this->transfer_data($this->site_vehicle),
			'rental'   => $this->rental_data($this->pickup_vehicle('Clio')),
			'vendor'   => $this->transfer_data($this->vendor_vehicle),
		);
		$this->choose($data[ $first ]);

		$this->assertFalse(WooCommerceBridge::add_booking_data_to_cart($data[ $second ], (float) $data[ $second ]['total_price']));
		$this->assertCount(1, WC()->cart->get_cart());
		$notices = $this->error_notices();
		$this->assertCount(1, $notices);
		$this->assertStringContainsString('equest', $notices[0]);
		$this->assertStringNotContainsStringIgnoringCase('rental', $notices[0]);
	}

	/**
	 * @dataProvider routes
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_both_switches_send_a_rental_and_a_transfer_as_one_order(string $route): void
	{
		$this->turn_on();
		$this->transfers_on();
		$this->choose($this->rental_data($this->site_vehicle));
		$this->choose($this->transfer_data($this->pickup_vehicle('Vito')));

		$order    = $this->send($route, self::OURS);
		$bookings = $this->all_bookings();

		$this->assertCount(2, $bookings);
		$this->assertSame(array( true, true ), array_map(PayAtPickup::is_marked(...), $bookings));
		$this->assertSame('on-hold', $order->get_status());
		$this->assertSame(250.0, (float) $order->get_total());
	}

	/** @return array<string, array{0: string}> */
	public static function routes(): array
	{
		return array( 'classic' => array( 'classic' ), 'store api' => array( 'store api' ) );
	}

	/** @dataProvider routes */
	public function test_a_page_from_before_the_switch_is_refused_both_ways(string $route): void
	{
		$refused = function (string $method) use ($route): string {
			wc_clear_notices();
			if ('classic' === $route) {
				return implode(' ', $this->classic_errors($method)->get_error_messages());
			}
			$response = $this->store_api($method);
			$this->assertGreaterThanOrEqual(400, $response->get_status(), (string) wp_json_encode($response->get_data()));

			return (string) ( $response->get_data()['message'] ?? '' );
		};

		$this->choose($this->transfer_data($this->site_vehicle));
		$this->transfers_on();
		$this->assertStringContainsString('This booking is sent as a request, without payment.', $refused('bacs'));
		$this->assertSame(array(), $this->all_bookings());

		$this->transfers_off();
		$this->assertNotSame('', $refused(self::OURS));
		$this->assertSame(array(), $this->all_bookings());
	}

	public function test_a_deposit_waiting_in_the_cart_becomes_a_request_for_the_whole(): void
	{
		$this->choose(array( 'payment_type' => 'deposit', 'deposit_amount' => 10.0, 'remaining_amount' => 40.0, 'deposit_type' => 'percentage', 'deposit_percentage' => 20 ) + $this->transfer_data($this->site_vehicle));
		$this->assertSame(10.0, (float) WC()->cart->get_total('edit'), 'Fixture: a deposit.');

		$this->transfers_on();
		WooCommerceBridge::reset_request_state();
		do_action('woocommerce_cart_loaded_from_session', WC()->cart);
		WC()->cart->calculate_totals();
		do_action('woocommerce_check_cart_items');
		WC()->cart->calculate_totals();

		$this->assertSame(50.0, (float) WC()->cart->get_total('edit'));
	}

	public function test_a_transfer_whose_pickup_has_passed_leaves_the_cart(): void
	{
		$this->transfers_on();
		$past = wp_date('Y-m-d', time() - DAY_IN_SECONDS);
		$data = $this->transfer_data($this->site_vehicle, array( 'pickup_date' => $past, 'dropoff_date' => $past ));

		$this->choose($this->transfer_data($this->site_vehicle));
		$keys = array_keys(WC()->cart->get_cart());
		WC()->cart->cart_contents[ $keys[0] ]['mhmrentiva_booking_data'] = $data;
		wc_clear_notices();
		do_action('woocommerce_check_cart_items');

		$this->assertStringContainsString('The pickup time of this transfer has passed.', implode(' ', $this->error_notices()));

		// Paid transfers are left to their payment window, as before.
		$this->transfers_off();
		wc_clear_notices();
		WC()->cart->empty_cart();
		$this->choose($this->transfer_data($this->site_vehicle));
		$keys = array_keys(WC()->cart->get_cart());
		WC()->cart->cart_contents[ $keys[0] ]['mhmrentiva_booking_data'] = $data;
		wc_clear_notices();
		do_action('woocommerce_check_cart_items');
		$this->assertStringNotContainsString('The pickup time of this transfer', implode(' ', $this->error_notices()));
	}

	public function test_the_vehicles_own_rate_counts_only_where_a_deposit_is_taken(): void
	{
		foreach (array( $this->site_vehicle, $this->vendor_vehicle ) as $vehicle_id) {
			update_post_meta($vehicle_id, MetaKeys::VEHICLE_DEPOSIT, '30');
		}
		$rates = fn (): array => array(
			DepositCalculator::resolve_rate($this->site_vehicle, 'transfer'),
			DepositCalculator::resolve_rate($this->site_vehicle, 'rental'),
			DepositCalculator::resolve_rate($this->vendor_vehicle, 'transfer'),
		);
		$this->assertSame(array( 30.0, 30.0, 30.0 ), $rates(), 'Fixture.');

		$this->transfers_on();
		$this->assertSame(array( 0.0, 30.0, 30.0 ), $rates());
		$this->transfers_off();
		$this->assertSame(array( 30.0, 30.0, 30.0 ), $rates());
	}

	/** The stored value alone: a vendor's transfers go on as before when the add-on is gone, too. */
	public function test_a_vendor_transfer_keeps_the_type_the_site_had_before_the_mode(): void
	{
		$this->pickup_settings['mhmrentiva_transfer_deposit_rate'] = 20;
		$this->pickup_settings[ PayAtPickup::TRANSFER_TYPE_OPTION_KEY ] = PayAtPickup::VALUE;
		foreach (array( 'percentage' => 20.0, 'full_payment' => 0.0 ) as $base => $rate) {
			$this->pickup_settings[ PayAtPickup::TRANSFER_BASE_OPTION_KEY ] = $base;
			$this->assertSame($rate, DepositCalculator::resolve_rate($this->vendor_vehicle, 'transfer'), $base);
		}
	}

	/** "The remainder is paid online" sends one booking at a time; a request has no remainder. */
	public function test_both_ways_of_a_transfer_go_together_under_the_online_remainder(): void
	{
		$this->pickup_settings[ RemainingPolicy::OPTION ] = RemainingPolicy::ONLINE;
		$back = $this->transfer_data($this->site_vehicle, array( 'transfer_origin_id' => 8, 'transfer_destination_id' => 7, 'pickup_date' => '2031-05-20', 'dropoff_date' => '2031-05-20' ));
		$this->assertSame(RemainingPolicy::ONLINE, RemainingPolicy::for_vehicle($this->site_vehicle, true), 'Fixture.');

		$this->transfers_on();
		$this->assertSame(RemainingPolicy::PICKUP, RemainingPolicy::for_vehicle($this->site_vehicle, true));
		$this->assertSame(RemainingPolicy::ONLINE, RemainingPolicy::for_vehicle($this->site_vehicle));
		$soon = time() + 2 * HOUR_IN_SECONDS;
		$this->assertTrue(RemainingFreeze::deposit_allowed($this->site_vehicle, $soon, null, true));
		$this->assertFalse(RemainingFreeze::deposit_allowed($this->site_vehicle, $soon));

		$this->choose($this->transfer_data($this->site_vehicle));
		$this->choose($back);
		$this->assertCount(2, WC()->cart->get_cart());
		$this->free_coupon();

		$this->send('classic', self::OURS);
		$bookings = $this->all_bookings();
		$this->assertCount(2, $bookings);
		foreach ($bookings as $booking_id) {
			$this->assertTrue(PayAtPickup::is_marked($booking_id));
			$this->assertNotSame(RemainingPolicy::ONLINE, $this->meta($booking_id, RemainingPolicy::BOOKING_META));
		}
	}

	/** @return array<string, array{0: string, 1: string, 2: string}> */
	public static function names_on_the_order(): array
	{
		return array(
			'the shop\'s name, classic'   => array( 'classic', 'Cash to the driver', 'Cash to the driver' ),
			'the shop\'s name, store api' => array( 'store api', 'Cash to the driver', 'Cash to the driver' ),
			// One of our own names is no choice of the shop: the order's lines decide.
			'our name, classic'           => array( 'classic', 'Pay at pickup', 'Pay in the vehicle' ),
			'our name, store api'         => array( 'store api', 'Pay at pickup', 'Pay in the vehicle' ),
		);
	}

	/**
	 * The name is given to the order itself: WooCommerce 11.1 does not ask
	 * woocommerce_gateway_title on the Store API route.
	 *
	 * @dataProvider names_on_the_order
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_name_the_shop_gave_the_method_stays_on_the_order(string $route, string $given, string $kept): void
	{
		$this->transfers_on();
		$name = static fn (\WC_Order $order) => $order->set_payment_method_title($given);
		add_action('woocommerce_checkout_create_order', $name);
		add_action('woocommerce_store_api_checkout_update_order_from_request', $name, 1);
		$this->choose($this->transfer_data($this->site_vehicle));

		$this->assertSame($kept, $this->send($route, self::OURS)->get_payment_method_title());
	}
}
