<?php
/**
 * An admin Update that moves a booking to another vehicle.
 *
 * @package MHM_Rentiva
 */

declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Meta;

use MHMRentiva\Admin\Booking\Helpers\CancellationWindow;
use MHMRentiva\Admin\Booking\Helpers\Util;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\Remaining\RemainingFreeze;
use MHMRentiva\Admin\Payment\Remaining\RemainingPolicy;
use MHMRentiva\Admin\Payment\Remaining\RemainingSchedule;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Which vehicle a booking may be moved to, and what the move changes.
 *
 * A booking nothing has been paid for is taken as made on the new vehicle:
 * its remainder terms are those of that vehicle (RemainingFreeze), including
 * the rule that no deposit is taken online too close to the deadline.
 *
 * A booking with money collected keeps the terms it was paid under. It may
 * move only to a vehicle on the same side -- the site's own fleet or vendors'
 * -- whose remainder is collected the way the booking's is; any other move is
 * refused, the stored vehicle stays and the rest of the Update is saved.
 */
final class BookingEditVehicleMove {

	/**
	 * Should this Update keep the stored vehicle? Decided before anything is
	 * written; the notice is queued here.
	 */
	public static function refuse( int $post_id, int $vehicle_id ): bool {
		$stored = (int) get_post_meta( $post_id, '_mhmrentiva_vehicle_id', true );
		if ( $vehicle_id <= 0 || $vehicle_id === $stored || 'mhmrentiva_vehicle' !== get_post_type( $vehicle_id ) ) {
			return false;
		}
		if ( ! self::is_paid( $post_id ) ) {
			return false;
		}

		if ( RemainingPolicy::owner_side( $stored ) !== RemainingPolicy::owner_side( $vehicle_id ) ) {
			self::notify( $post_id, __( 'A paid booking cannot be moved between the site\'s vehicles and vendor vehicles. Cancel it and create a new booking.', 'mhm-rentiva' ) );

			return true;
		}

		if ( RemainingPolicy::of_booking( $post_id ) !== RemainingPolicy::for_vehicle( $vehicle_id ) ) {
			self::notify( $post_id, __( 'A paid booking cannot be moved to a vehicle whose remaining payment is collected differently. Cancel it and create a new booking.', 'mhm-rentiva' ) );

			return true;
		}

		return false;
	}

	/**
	 * After the new vehicle, dates and times are written and before the booking
	 * is re-priced: an unpaid booking takes the remainder terms of its new
	 * vehicle. A paid one keeps its own.
	 */
	public static function reevaluate( int $post_id, int $vehicle_id ): void {
		if ( self::is_paid( $post_id ) ) {
			return;
		}

		if ( RemainingPolicy::ONLINE === RemainingPolicy::for_vehicle( $vehicle_id ) ) {
			RemainingFreeze::apply( $post_id, $vehicle_id );

			// Too close to the deadline for a deposit on this vehicle: the
			// whole amount is due, and the re-pricing that follows writes it.
			$start = self::start_ts( $post_id );
			if ( null !== $start
				&& 'deposit' === (string) get_post_meta( $post_id, '_mhmrentiva_payment_type', true )
				&& ! RemainingFreeze::deposit_allowed( $vehicle_id, $start )
			) {
				update_post_meta( $post_id, '_mhmrentiva_payment_type', 'full' );
			}

			return;
		}

		if ( RemainingPolicy::ONLINE !== RemainingPolicy::of_booking( $post_id ) ) {
			return;
		}

		// Collected at pickup from now on: no deadline, no reminder, no expiry.
		delete_post_meta( $post_id, RemainingPolicy::BOOKING_META );
		delete_post_meta( $post_id, CancellationWindow::FROZEN_HOURS_META );
		delete_post_meta( $post_id, RemainingFreeze::DEADLINE_META );
		RemainingSchedule::reschedule( $post_id );
	}

	/**
	 * Has any money been collected for the booking, through an order or
	 * offline? Read from the database, not a snapshot of this request.
	 */
	private static function is_paid( int $post_id ): bool {
		$state = PaymentState::forBooking( $post_id, true );

		return $state->paidThroughOrders() > 0 || $state->paid() > 0;
	}

	private static function start_ts( int $post_id ): ?int {
		$times = Util::parse_datetimes(
			(string) get_post_meta( $post_id, '_mhmrentiva_pickup_date', true ),
			(string) get_post_meta( $post_id, '_mhmrentiva_start_time', true ),
			(string) get_post_meta( $post_id, '_mhmrentiva_dropoff_date', true ),
			(string) get_post_meta( $post_id, '_mhmrentiva_end_time', true )
		);

		return is_wp_error( $times ) ? null : (int) $times['start_ts'];
	}

	/** One notice slot per booking: an earlier refusal in the same Update is kept. */
	private static function notify( int $post_id, string $message ): void {
		$earlier = BookingEditNotice::peek( $post_id );
		BookingEditNotice::queue( $post_id, '' !== $earlier && $earlier !== $message ? $earlier . ' ' . $message : $message, 'warning' );
	}
}
