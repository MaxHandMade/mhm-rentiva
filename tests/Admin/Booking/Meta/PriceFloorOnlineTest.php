<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Meta;

use MHMRentiva\Admin\Booking\Core\BookingPricingInputs;
use MHMRentiva\Admin\Booking\Helpers\CancellationWindow;
use MHMRentiva\Admin\Booking\Meta\BookingEditMetaBox;
use MHMRentiva\Admin\Booking\Meta\BookingEditNotice;
use MHMRentiva\Admin\Booking\Meta\BookingEditPriceFloor;
use MHMRentiva\Admin\Booking\Meta\BookingMeta;
use MHMRentiva\Admin\Payment\Remaining\RemainingFreeze;
use MHMRentiva\Admin\Payment\Remaining\RemainingPolicy;
use MHMRentiva\Admin\Payment\Remaining\RemainingSchedule;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * The price floor and a booking's remaining-payment order.
 *
 * A booking collected at pickup is not re-priced once a remaining-payment
 * order exists for it, whatever that order's status. A booking whose
 * remainder is collected online is paid through orders only: once its
 * remaining-payment order is paid, a new price owes the difference through a
 * new order; only an order still waiting for its money blocks the change.
 *
 * The booking: three days at 850 (2,550), 1,000 paid as the deposit through
 * an order and 1,550 as the remainder; today's rate is 1,000 a day.
 *
 * @covers \MHMRentiva\Admin\Booking\Meta\BookingEditPriceFloor
 */
final class PriceFloorOnlineTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;

	private int $vehicle;

	private int $booking;

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();
		BookingPricingInputs::reset();
		BookingEditPriceFloor::reset();
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));

		$this->vehicle = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_vehicle',
			'post_status' => 'publish',
		));
		update_post_meta($this->vehicle, '_mhmrentiva_price_per_day', '1000');
		update_post_meta($this->vehicle, '_mhmrentiva_vehicle_status', 'active');

		$this->booking = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_booking',
			'post_status' => 'publish',
		));
		foreach (array(
			'_mhmrentiva_vehicle_id'           => (string) $this->vehicle,
			'_mhmrentiva_status'               => 'confirmed',
			'_mhmrentiva_payment_status'       => 'paid',
			'_mhmrentiva_payment_type'         => 'deposit',
			'_mhmrentiva_total_price'          => '2550',
			'_mhmrentiva_deposit_amount'       => '1000',
			'_mhmrentiva_remaining_amount'     => '0',
			'_mhmrentiva_pickup_date'          => '2099-05-04',
			'_mhmrentiva_start_time'           => '10:00',
			'_mhmrentiva_dropoff_date'         => '2099-05-07',
			'_mhmrentiva_end_time'             => '10:00',
			RemainingPolicy::BOOKING_META      => RemainingPolicy::ONLINE,
			CancellationWindow::FROZEN_HOURS_META => '24',
			RemainingFreeze::DEADLINE_META     => '2099-05-03 07:00:00',
		) as $key => $value) {
			update_post_meta($this->booking, $key, $value);
		}
		$this->create_paid_order_for_booking($this->booking, '1000');

		add_action('save_post', array( BookingPricingInputs::class, 'open' ), 1, 2);
		add_action('save_post', array( BookingEditMetaBox::class, 'save_booking_details' ), 5);
		add_action('save_post', array( BookingMeta::class, 'save_meta' ), 10, 2);
		add_action('save_post', array( BookingPricingInputs::class, 'close' ), 99, 2);
	}

	public function tearDown(): void
	{
		$_POST = array();
		foreach (array( RemainingSchedule::REMINDER_HOOK, RemainingSchedule::EXPIRE_HOOK ) as $hook) {
			wp_unschedule_hook($hook);
		}
		BookingPricingInputs::reset();
		BookingEditPriceFloor::reset();
		parent::tearDown();
	}

	/** The booking's remainder order of 1,550 in the given status. */
	private function remainder_order(string $status): \WC_Order
	{
		if ('completed' === $status) {
			$order = $this->create_paid_order_for_booking($this->booking, '1550');
			$order->update_status('completed');
		} else {
			$order = wc_create_order(array( 'status' => $status ));
			$order->update_meta_data('_mhmrentiva_booking_id', $this->booking);
			$order->set_total('1550');
		}
		$order->update_meta_data('_mhmrentiva_is_remaining_payment', '1');
		$order->save();
		update_post_meta($this->booking, '_mhmrentiva_remaining_order_id', $order->get_id());

		return $order;
	}

	/** Four days at today's 1,000. */
	private function extend(): void
	{
		BookingEditPriceFloor::reset();
		$_POST = array(
			'_wpnonce'                      => wp_create_nonce('update-post_' . $this->booking),
			'mhmrentiva_edit_vehicle_id'    => (string) $this->vehicle,
			'mhmrentiva_edit_pickup_date'   => '2099-05-04',
			'mhmrentiva_edit_pickup_time'   => '10:00',
			'mhmrentiva_edit_dropoff_date'  => '2099-05-08',
			'mhmrentiva_edit_dropoff_time'  => '10:00',
			'mhmrentiva_edit_status'        => 'confirmed',
			'mhmrentiva_edit_special_notes' => 'Note from this Update',
		);
		wp_update_post(array( 'ID' => $this->booking, 'post_title' => 'Updated' ));
	}

	private function meta(string $key): string
	{
		wp_cache_delete($this->booking, 'post_meta');

		return (string) get_post_meta($this->booking, $key, true);
	}

	private function assert_price_inputs_kept(): void
	{
		$this->assertSame('2099-05-07', $this->meta('_mhmrentiva_dropoff_date'), 'dates kept');
		$this->assertSame('2550', $this->meta('_mhmrentiva_total_price'), 'price kept');
		$this->assertSame('Note from this Update', $this->meta('_mhmrentiva_special_notes'), 'the rest of the Update is saved');
		$this->assertStringContainsString('remaining-payment link', BookingEditNotice::peek($this->booking));
	}

	public function test_paid_remainder_order_does_not_block_repricing_on_online(): void
	{
		$this->remainder_order('completed');
		$this->assertFalse(BookingEditPriceFloor::has_open_remaining_order($this->booking), 'PREMISE: paid');

		$this->extend();

		$this->assertStringNotContainsString('remaining-payment link', BookingEditNotice::peek($this->booking));
		$this->assertSame('2099-05-08', $this->meta('_mhmrentiva_dropoff_date'));
		$this->assertSame(4000.0, (float) $this->meta('_mhmrentiva_total_price'));
		$this->assertSame(1450.0, (float) $this->meta('_mhmrentiva_remaining_amount'), 'the new total less the two paid orders');
	}

	public function test_open_remainder_order_still_blocks(): void
	{
		$this->remainder_order('pending');

		$this->extend();

		$this->assert_price_inputs_kept();
	}

	public function test_a_failed_remainder_order_still_blocks(): void
	{
		$this->remainder_order('failed');

		$this->extend();

		$this->assert_price_inputs_kept();
	}

	public function test_an_on_hold_remainder_order_still_blocks(): void
	{
		$this->remainder_order('on-hold');

		$this->assertTrue(BookingEditPriceFloor::has_open_remaining_order($this->booking));
	}

	public function test_a_cancelled_remainder_order_does_not_block(): void
	{
		$this->remainder_order('cancelled');

		$this->assertFalse(BookingEditPriceFloor::has_open_remaining_order($this->booking));
	}

	public function test_another_bookings_open_remainder_order_does_not_count(): void
	{
		$other = wc_create_order(array( 'status' => 'pending' ));
		$other->update_meta_data('_mhmrentiva_booking_id', $this->booking + 1000);
		$other->update_meta_data('_mhmrentiva_is_remaining_payment', '1');
		$other->save();

		$this->assertFalse(BookingEditPriceFloor::has_open_remaining_order($this->booking));
	}

	public function test_the_posts_store_finds_only_an_open_remainder_order(): void
	{
		$orders = array();
		foreach (array( 'wc-completed', 'wc-cancelled', 'wc-pending' ) as $i => $status) {
			$orders[ $i ] = (int) self::factory()->post->create(array(
				'post_type'   => 'shop_order',
				'post_status' => $status,
			));
			update_post_meta($orders[ $i ], '_mhmrentiva_booking_id', (string) $this->booking);
			update_post_meta($orders[ $i ], '_mhmrentiva_is_remaining_payment', '1');
		}
		$this->assertSame(array( $orders[2] ), BookingEditPriceFloor::open_remaining_orders_in_posts($this->booking));
	}

	public function test_pickup_booking_keeps_todays_block(): void
	{
		delete_post_meta($this->booking, RemainingPolicy::BOOKING_META);
		$this->remainder_order('completed');

		$this->extend();

		$this->assert_price_inputs_kept();
	}
}
