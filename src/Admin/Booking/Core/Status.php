<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Core;

if (! defined('ABSPATH')) {
	exit;
}

use MHMRentiva\Admin\Booking\Resource\ResourceGate;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\RequestGate;

final class Status {


	// Basic statuses
	public const DRAFT           = 'draft';
	public const PENDING_PAYMENT = 'pending_payment'; // Payment pending
	public const PENDING         = 'pending';
	public const CONFIRMED       = 'confirmed';
	public const IN_PROGRESS     = 'in_progress';
	public const COMPLETED       = 'completed';
	public const CANCELLED       = 'cancelled';
	public const REFUNDED        = 'refunded';
	public const NO_SHOW         = 'no_show';

	public static function register(): void
	{
		// Can be used for global rules in the future
	}

	public static function get(int $booking_id): string
	{
		$status = get_post_meta($booking_id, '_mhmrentiva_status', true);
		return in_array($status, self::allowed(), true) ? $status : self::PENDING;
	}

	public static function allowed(): array
	{
		return array(
			self::DRAFT,
			self::PENDING_PAYMENT,
			self::PENDING,
			self::CONFIRMED,
			self::IN_PROGRESS,
			self::COMPLETED,
			self::CANCELLED,
			self::REFUNDED,
			self::NO_SHOW,
		);
	}

	/**
	 * The statuses whose price is money the business has.
	 *
	 * The dashboard revenue cards, the reports and the Customers screen all
	 * mean this set when they sum `_mhmrentiva_total_price`; a cancelled,
	 * refunded, unpaid or status-less booking is not revenue.
	 *
	 * @return string[]
	 */
	public static function revenue_statuses(): array
	{
		return array( self::COMPLETED, self::CONFIRMED );
	}

	public static function can_transition(string $from, string $to): bool
	{
		if ($from === $to) {
			return false; // No transition to the same status
		}

		$allowed_transitions = array(
			self::DRAFT           => array( self::PENDING_PAYMENT, self::CANCELLED ),
			self::PENDING_PAYMENT => array( self::CONFIRMED, self::CANCELLED ), // Payment made or time expired
			self::PENDING         => array( self::CONFIRMED, self::COMPLETED, self::CANCELLED ), // ✅ Allow direct completion
			self::CONFIRMED       => array( self::IN_PROGRESS, self::COMPLETED, self::CANCELLED, self::NO_SHOW, self::PENDING ), // ✅ Allow revert to pending
			self::IN_PROGRESS     => array( self::COMPLETED, self::CANCELLED ),
			self::COMPLETED       => array( self::REFUNDED, self::IN_PROGRESS ), // ✅ IN_PROGRESS for early-completion correction (cron misfire, manual mistake)
			self::CANCELLED       => array( self::PENDING_PAYMENT, self::CONFIRMED, self::PENDING ), // Re-booking
			self::REFUNDED        => array(), // Final status
			self::NO_SHOW         => array( self::CANCELLED ), // Can be cancelled
		);

		return isset($allowed_transitions[ $from ]) && in_array($to, $allowed_transitions[ $from ], true);
	}

	public static function update_status(int $booking_id, string $new_status, int $actor_user_id = 0): bool
	{
		// Valid status check
		if (! in_array($new_status, self::allowed(), true)) {
			return false;
		}

		// Get current status
		$old_status = self::get($booking_id);

		// Transition check
		if (! self::can_transition($old_status, $new_status)) {
			if (PayAtPickup::is_marked($booking_id)) {
				RequestGate::refuse_by_table($booking_id, $old_status, $new_status);
			}

			return false;
		}

		// A request paid at pickup: approving it or opening it again is decided under
		// the booking's and the vehicle's locks.
		if (RequestGate::covers($booking_id, $old_status, $new_status)) {
			return RequestGate::change($booking_id, $new_status);
		}

		// A booking without a vehicle takes its places back only when its resource
		// says that there is room.
		if (ResourceGate::covers($booking_id, $old_status, $new_status)) {
			return ResourceGate::change($booking_id, $old_status, $new_status);
		}

		// A booking goes on, or comes back, only from the status this was decided
		// on: another request may have cancelled it since, and what it held may be
		// sold. Letting go is always written. A status that is missing or unknown
		// reads as pending and has nothing to compare, and of a doubled one every
		// row has to change.
		$compare = ! in_array($new_status, array( self::CANCELLED, self::REFUNDED, self::NO_SHOW ), true)
			&& array( $old_status ) === get_post_meta($booking_id, '_mhmrentiva_status');
		$updated = update_post_meta($booking_id, '_mhmrentiva_status', $new_status, $compare ? $old_status : '');

		if ($updated) {
			// Trigger status change action
			do_action('mhmrentiva_booking_status_changed', $booking_id, $old_status, $new_status);
			return true;
		}

		// What was read may be stale.
		wp_cache_delete($booking_id, 'post_meta');

		return false;
	}

	public static function get_label(string $status): string
	{
		$labels = array(
			self::DRAFT           => __('Draft', 'mhm-rentiva'),
			self::PENDING_PAYMENT => __('Pending Payment', 'mhm-rentiva'),
			self::PENDING         => __('Pending', 'mhm-rentiva'),
			self::CONFIRMED       => __('Confirmed', 'mhm-rentiva'),
			self::IN_PROGRESS     => __('In Progress', 'mhm-rentiva'),
			self::COMPLETED       => __('Completed', 'mhm-rentiva'),
			self::CANCELLED       => __('Cancelled', 'mhm-rentiva'),
			self::REFUNDED        => __('Refunded', 'mhm-rentiva'),
			self::NO_SHOW         => __('No Show', 'mhm-rentiva'),
		);

		return $labels[ $status ] ?? $status;
	}

	public static function get_color(string $status): string
	{
		$colors = array(
			self::DRAFT           => '#6c757d',
			self::PENDING_PAYMENT => '#fd7e14', // Orange - payment pending
			self::PENDING         => '#ffc107',
			self::CONFIRMED       => '#28a745',
			self::IN_PROGRESS     => '#17a2b8',
			self::COMPLETED       => '#28a745',
			self::CANCELLED       => '#dc3545',
			self::REFUNDED        => '#ffc107',
			self::NO_SHOW         => '#dc3545',
		);

		return $colors[ $status ] ?? '#6c757d';
	}
}
