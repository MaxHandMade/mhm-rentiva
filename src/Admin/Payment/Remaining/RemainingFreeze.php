<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\Remaining;

use MHMRentiva\Admin\Booking\Helpers\CancellationWindow;
use MHMRentiva\Admin\Settings\Core\SettingsCore;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * What a booking with an online remainder keeps from the moment it is made.
 *
 * A booking created on an `online` vehicle records the policy, the number of
 * free-cancellation hours in force and the resulting deadline, so a later
 * change of the site setting never moves the date the customer was given.
 *
 * The deposit itself is offered on such a vehicle only while there is time to
 * pay the remainder: until 24 hours before that deadline. Inside that span the
 * whole amount is due at once.
 */
final class RemainingFreeze {

	public const DEADLINE_META = '_mhmrentiva_remaining_deadline';

	/**
	 * The time left to pay the remainder after the deposit, at the least.
	 */
	public const MIN_PAYMENT_SPAN = DAY_IN_SECONDS;

	/**
	 * Record the remainder terms on a booking just created. A `pickup` vehicle
	 * gets nothing: its bookings keep following the live settings.
	 */
	public static function apply(int $booking_id, int $vehicle_id): void
	{
		if (RemainingPolicy::ONLINE !== RemainingPolicy::for_vehicle($vehicle_id)) {
			return;
		}

		$hours = self::live_hours();

		update_post_meta($booking_id, RemainingPolicy::BOOKING_META, RemainingPolicy::ONLINE);
		update_post_meta($booking_id, CancellationWindow::FROZEN_HOURS_META, (string) $hours);

		$moment = CancellationWindow::moment($booking_id, $hours);
		if (! is_wp_error($moment)) {
			update_post_meta($booking_id, self::DEADLINE_META, gmdate('Y-m-d H:i:s', (int) $moment['deadline']));
		}

		// The reminder and the expiry follow the deadline. They are set once
		// the booking is committed: this runs inside the transaction that
		// creates it, and an event written here would keep the site's cron
		// row locked until that transaction ends -- and outlive a rollback.
		RemainingSchedule::reschedule_after_commit($booking_id);
	}

	/**
	 * Whether a deposit may be taken for a start instant on this vehicle.
	 *
	 * @param int      $vehicle_id Vehicle post ID.
	 * @param int      $start_ts   Pickup (or transfer start) as a Unix timestamp.
	 * @param int|null $now        The moment of the decision; null is now.
	 */
	public static function deposit_allowed(int $vehicle_id, int $start_ts, ?int $now = null): bool
	{
		if (RemainingPolicy::ONLINE !== RemainingPolicy::for_vehicle($vehicle_id)) {
			return true;
		}

		$now      = null === $now ? time() : $now;
		$deadline = CancellationWindow::from_start($start_ts, self::live_hours());

		return $now < $deadline - self::MIN_PAYMENT_SPAN;
	}

	private static function live_hours(): int
	{
		return max(0, (int) SettingsCore::get('mhmrentiva_booking_cancellation_deadline_hours', 24));
	}
}
