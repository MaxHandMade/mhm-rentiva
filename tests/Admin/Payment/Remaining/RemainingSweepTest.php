<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Remaining;

use MHMRentiva\Admin\Booking\Helpers\BookingMutex;
use MHMRentiva\Admin\Payment\Remaining\RemainingFreeze;
use MHMRentiva\Admin\Payment\Remaining\RemainingSchedule;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\OnlineRemainderFixtures;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * Once a day every open online booking is looked at again: an event that went
 * missing is put back, a deadline that passed unnoticed is acted on, and a
 * payment that could not be settled is settled.
 *
 * @covers \MHMRentiva\Admin\Payment\Remaining\RemainingSchedule::sweep
 */
final class RemainingSweepTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;
	use OnlineRemainderFixtures;

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();
		$this->open_committed_fixtures();
	}

	public function tearDown(): void
	{
		$this->remove_committed_fixtures();
		parent::tearDown();
	}

	public function test_the_sweep_runs_daily(): void
	{
		wp_unschedule_hook(RemainingSchedule::SWEEP_HOOK);

		RemainingSchedule::maybe_schedule_sweep();

		$this->assertIsInt(wp_next_scheduled(RemainingSchedule::SWEEP_HOOK));
		$this->assertSame('daily', wp_get_schedule(RemainingSchedule::SWEEP_HOOK));
	}

	public function test_sweep_recreates_missing_events(): void
	{
		$booking_id = $this->online_booking(3 * DAY_IN_SECONDS);
		$deadline   = (int) strtotime($this->meta_of($booking_id, RemainingFreeze::DEADLINE_META) . ' UTC');
		$this->assertFalse(wp_next_scheduled(RemainingSchedule::EXPIRE_HOOK, array( $booking_id )), 'PREMISE');

		RemainingSchedule::sweep();

		$this->assertSame($deadline, wp_next_scheduled(RemainingSchedule::EXPIRE_HOOK, array( $booking_id )));
		$this->assertSame($deadline - DAY_IN_SECONDS, wp_next_scheduled(RemainingSchedule::REMINDER_HOOK, array( $booking_id )));
		$this->assertSame('confirmed', $this->status_of($booking_id));
	}

	public function test_sweep_expires_a_passed_deadline(): void
	{
		$booking_id = $this->online_booking(-3 * HOUR_IN_SECONDS);

		RemainingSchedule::sweep();

		$this->assertSame('cancelled', $this->status_of($booking_id));
	}

	public function test_sweep_retries_busy_settlement(): void
	{
		$booking_id = $this->online_booking(3 * DAY_IN_SECONDS);
		$link       = $this->link_for($booking_id);
		// The payment arrived while the booking was busy: nothing was settled,
		// the booking and the order carry the mark, and the retry event is gone.
		remove_action('woocommerce_order_status_changed', array( WooCommerceBridge::class, 'handle_order_status_change' ), 10);
		try {
			$link->update_status('processing');
		} finally {
			add_action('woocommerce_order_status_changed', array( WooCommerceBridge::class, 'handle_order_status_change' ), 10, 4);
		}
		$link->update_meta_data('_mhmrentiva_remaining_retry', '1');
		$link->save();
		update_post_meta($booking_id, '_mhmrentiva_remaining_retry', $link->get_id());
		// A later day.
		$this->start_request(time() + DAY_IN_SECONDS);

		RemainingSchedule::sweep();

		$this->assertSame(0.0, (float) $this->meta_of($booking_id, '_mhmrentiva_remaining_amount'));
		$this->assertSame('', $this->meta_of($booking_id, '_mhmrentiva_remaining_retry'));
		$this->assertSame('confirmed', $this->status_of($booking_id));
	}

	public function test_sweep_ignores_pickup_bookings(): void
	{
		$passed = $this->online_booking(-3 * HOUR_IN_SECONDS);
		$ahead  = $this->online_booking(3 * DAY_IN_SECONDS);
		delete_post_meta($passed, '_mhmrentiva_remaining_policy');
		delete_post_meta($ahead, '_mhmrentiva_remaining_policy');

		RemainingSchedule::sweep();

		$this->assertSame('confirmed', $this->status_of($passed));
		$this->assertFalse(wp_next_scheduled(RemainingSchedule::EXPIRE_HOOK, array( $ahead )));
		$this->assertFalse(wp_next_scheduled(RemainingSchedule::REMINDER_HOOK, array( $ahead )));
	}

	public function test_sweep_leaves_started_bookings_alone(): void
	{
		$started = $this->online_booking(-3 * HOUR_IN_SECONDS, array( '_mhmrentiva_status' => 'in_progress' ));

		RemainingSchedule::sweep();

		$this->assertSame('in_progress', $this->status_of($started));
	}

	public function test_sweep_releases_each_lock_before_the_next(): void
	{
		$first  = $this->online_booking(-3 * HOUR_IN_SECONDS);
		$second = $this->online_booking(-3 * HOUR_IN_SECONDS);
		$this->assertLessThan($second, $first);

		// While the sweep is on the second booking, another request asks for
		// the first one's lock.
		$free = null;
		$this->hook(
			'query',
			function ($query) use (&$free, $first, $second) {
				if (null === $free && false !== strpos( (string) $query, 'GET_LOCK') && false !== strpos( (string) $query, BookingMutex::name($second))) {
					$free = $this->other->lock(BookingMutex::name($first));
					$this->other->unlock(BookingMutex::name($first));
				}

				return $query;
			}
		);

		RemainingSchedule::sweep();

		$this->assertSame('cancelled', $this->status_of($first), 'PREMISE: the first booking was handled under its lock.');
		$this->assertSame('cancelled', $this->status_of($second), 'PREMISE');
		$this->assertTrue($free, 'The first booking\'s lock was free while the second was being decided.');
	}
}
