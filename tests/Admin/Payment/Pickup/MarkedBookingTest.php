<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Pickup;

use MHMRentiva\Admin\Booking\Meta\BookingEditPriceFloor;
use MHMRentiva\Admin\Booking\Meta\BookingMeta;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickupGateway;
use MHMRentiva\Admin\Payment\Remaining\RemainingPolicy;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\PickupFixtures;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * A booking made as a request says so itself, and keeps one shape for its
 * whole life: paid in full, no deposit, nothing left to collect online.
 *
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge::create_booking_from_order
 * @covers \MHMRentiva\Admin\Booking\Meta\BookingMeta::recalculate_booking_costs
 */
final class MarkedBookingTest extends WP_UnitTestCase
{
	use PickupFixtures;
	use WooCommerceFixtures;

	private int $vehicle_id;

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();
		$this->ensure_booking_product('1');
		$this->use_pickup_settings();
		wc_load_cart();
		WC()->cart->empty_cart();
		wc_clear_notices();
		WooCommerceBridge::reset_request_state();
		$this->vehicle_id = $this->pickup_vehicle();
	}

	public function tearDown(): void
	{
		PayAtPickup::release_for_tests(null);
		WC()->cart->empty_cart();
		wc_clear_notices();
		WooCommerceBridge::reset_request_state();
		parent::tearDown();
	}

	public function test_an_order_with_the_method_makes_a_marked_booking(): void
	{
		$this->mode_on();
		$order = $this->rental_order(array( $this->rental_data($this->vehicle_id, array( 'deposit_amount' => 200.0 )) ));

		list( $booking_id ) = $this->place($order);
		( new PayAtPickupGateway() )->process_payment($order->get_id());

		$this->assertTrue(PayAtPickup::is_marked($booking_id));
		$this->assert_full_zero_zero($booking_id, 200.0);
		$this->assertSame('pending', get_post_meta($booking_id, '_mhmrentiva_status', true));
		$this->assertSame('pending', get_post_meta($booking_id, '_mhmrentiva_payment_status', true));
		$this->assertSame('on-hold', wc_get_order($order->get_id())->get_status());
	}

	/** Paid orders are booked late, after the setting may have changed: the order says what was agreed. */
	public function test_the_mark_follows_the_order_when_the_setting_was_turned_off(): void
	{
		$this->mode_on();
		$order = $this->rental_order(array( $this->rental_data($this->vehicle_id) ));
		$this->mode_off();
		// The site now collects remainders online; a request has none.
		add_filter('mhmrentiva_vehicle_remaining_policy', static fn (): string => RemainingPolicy::ONLINE);

		WooCommerceBridge::create_booking_from_order($order->get_id());

		$booking_id = $this->booking_of($order);
		$this->assertTrue(PayAtPickup::is_marked($booking_id));
		$this->assert_full_zero_zero($booking_id, 200.0);
		$this->assertNotSame(RemainingPolicy::ONLINE, RemainingPolicy::of_booking($booking_id));
	}

	/** @return array<string, array{0: bool}> */
	public function switches(): array
	{
		return array(
			'switch on, setting off' => array( true ),
			'switch off, raw value'  => array( false ),
		);
	}

	/** @dataProvider switches */
	public function test_any_other_method_leaves_no_mark_and_no_address_hash(bool $released): void
	{
		if ($released) {
			$this->mode_on();
			$this->mode_off();
		} else {
			$this->store_pickup_mode();
		}
		$order = $this->rental_order(array( $this->rental_data($this->vehicle_id, array( 'deposit_amount' => 200.0 )) ), 'bacs');

		list( $booking_id ) = $this->place($order);

		$this->assertGreaterThan(0, $booking_id);
		$this->assertFalse(metadata_exists('post', $booking_id, PayAtPickup::META));
		$this->assertFalse(metadata_exists('post', $booking_id, PayAtPickup::IP_META));
		$this->assertSame(200.0, (float) get_post_meta($booking_id, '_mhmrentiva_deposit_amount', true), 'Written as before.');
	}

	public function test_changing_dates_vehicle_or_addons_keeps_full_zero_zero(): void
	{
		$booking_id = $this->marked_booking();

		BookingMeta::recalculate_booking_costs($booking_id, '2031-05-12', '2031-05-15');
		$this->assert_full_zero_zero($booking_id, 300.0);

		$dearer = $this->pickup_vehicle('Dearer Egea');
		update_post_meta($dearer, '_mhmrentiva_price_per_day', '250');
		update_post_meta($dearer, '_mhmrentiva_deposit', '40');
		update_post_meta($booking_id, '_mhmrentiva_vehicle_id', $dearer);
		BookingMeta::recalculate_booking_costs($booking_id, '2031-05-12', '2031-05-14');
		$this->assert_full_zero_zero($booking_id, 500.0);

		$addon = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_addon', 'post_status' => 'publish' ));
		update_post_meta($addon, 'mhmrentiva_addon_price', '25');
		update_post_meta($addon, '_mhmrentiva_addon_pricing_type', 'per_booking');
		update_post_meta($booking_id, '_mhmrentiva_selected_addons', array( $addon ));
		BookingMeta::recalculate_booking_costs($booking_id, '2031-05-12', '2031-05-14');
		$this->assert_full_zero_zero($booking_id, 525.0);
	}

	/** The setting was turned off, and its vehicle now asks for a deposit: not from this booking. */
	/** Its deposit and remainder are 0: without the mark it would read as paid in full. */
	public function test_a_mark_that_was_not_written_books_nothing(): void
	{
		$this->mode_on();
		add_filter('add_post_metadata', static fn ($check, $id, $key) => PayAtPickup::META === $key ? false : $check, 10, 3);
		$order  = $this->rental_order(array( $this->rental_data($this->pickup_vehicle()) ));
		$before = $this->booking_count();

		$message = '';
		try {
			$this->place($order);
		} catch (\Exception $e) {
			$message = $e->getMessage();
		}

		$this->assertStringContainsString('no payment was taken', $message);
		$this->assertSame($before, $this->booking_count());
	}

	private function booking_count(): int
	{
		return (int) $GLOBALS['wpdb']->get_var("SELECT COUNT(*) FROM {$GLOBALS['wpdb']->posts} WHERE post_type = 'mhmrentiva_booking'");
	}

	public function test_repricing_reads_the_mark_not_the_setting(): void
	{
		$booking_id = $this->marked_booking();
		$this->mode_off();

		BookingMeta::recalculate_booking_costs($booking_id, '2031-05-12', '2031-05-15');

		$this->assert_full_zero_zero($booking_id, 300.0);
	}

	public function test_a_marked_booking_with_unknown_or_order_money_keeps_full_zero_zero(): void
	{
		// An order the staff marked paid holds money for it.
		$paid = $this->marked_booking();
		wc_get_order( (int) get_post_meta($paid, '_mhmrentiva_woocommerce_order_id', true))->payment_complete();
		$this->assertGreaterThan(0, PaymentState::forBooking($paid)->paidOnPriceBasis(), 'Fixture: money is recorded.');
		BookingMeta::recalculate_booking_costs($paid, '2031-05-12', '2031-05-15');
		$this->assert_full_zero_zero($paid, 300.0);

		// One order, two bookings: this booking's own share is unknown.
		$second  = $this->pickup_vehicle('Second Egea');
		$order   = $this->rental_order(array( $this->rental_data($this->pickup_vehicle('Third Egea')), $this->rental_data($second) ));
		$ids     = $this->place($order);
		$order   = wc_get_order($order->get_id());
		$order->payment_complete();
		$unknown = $ids[1];
		$this->assertTrue(BookingEditPriceFloor::collected_is_unknown($unknown, PaymentState::forBooking($unknown)), 'Fixture: the share is unknown.');
		update_post_meta($unknown, '_mhmrentiva_payment_type', 'deposit');
		BookingMeta::recalculate_booking_costs($unknown, '2031-05-12', '2031-05-15');
		$this->assert_full_zero_zero($unknown, 300.0);
	}

	public function test_an_unmarked_full_booking_is_repriced_as_before(): void
	{
		$order              = $this->rental_order(array( $this->rental_data($this->vehicle_id) ), 'bacs');
		list( $booking_id ) = $this->place($order);

		BookingMeta::recalculate_booking_costs($booking_id, '2031-05-12', '2031-05-15');

		$this->assertSame('full', get_post_meta($booking_id, '_mhmrentiva_payment_type', true));
		$this->assertSame(300.0, (float) get_post_meta($booking_id, '_mhmrentiva_deposit_amount', true));
		$this->assertSame(0.0, (float) get_post_meta($booking_id, '_mhmrentiva_remaining_amount', true));
	}

	// ----------------------------------------------------------- fixtures

	private function marked_booking(): int
	{
		$this->mode_on();
		list( $booking_id ) = $this->place($this->rental_order(array( $this->rental_data($this->vehicle_id) )));
		$this->assertTrue(PayAtPickup::is_marked($booking_id), 'Fixture: the booking is a request.');

		return $booking_id;
	}

	private function booking_of(\WC_Order $order): int
	{
		foreach (wc_get_order($order->get_id())->get_items() as $item) {
			return (int) $item->get_meta('_mhmrentiva_booking_id');
		}

		return 0;
	}

	private function assert_full_zero_zero(int $booking_id, float $total): void
	{
		$this->assertSame($total, (float) get_post_meta($booking_id, '_mhmrentiva_total_price', true));
		$this->assertSame('full', get_post_meta($booking_id, '_mhmrentiva_payment_type', true));
		$this->assertSame('0', get_post_meta($booking_id, '_mhmrentiva_deposit_amount', true));
		$this->assertSame('0', get_post_meta($booking_id, '_mhmrentiva_remaining_amount', true));
	}
}
