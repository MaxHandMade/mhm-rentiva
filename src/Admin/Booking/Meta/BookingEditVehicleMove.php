<?php
/**
 * An admin Update that moves a booking to another vehicle.
 *
 * @package MHM_Rentiva
 */

declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Meta;

use MHMRentiva\Admin\Booking\Helpers\CancellationWindow;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\PickupWords;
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
 * its remainder terms are those of that vehicle (RemainingFreeze), and on a
 * vehicle collected online it is paid in full by payment link, as the manual
 * screen books one.
 *
 * A booking with money collected, or with an order still waiting for its
 * payment, keeps the terms it was paid or ordered under. It may
 * move only to a vehicle on the same side -- the site's own fleet or vendors'
 * -- and keeps those terms there, however the new vehicle's remainder is
 * collected today. A move across sides is refused, the stored vehicle stays
 * and the rest of the Update is saved.
 *
 * A rental request (pay at pickup) moves among the site's own vehicles only,
 * paid or not, and has no remainder terms.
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
		if ( PayAtPickup::is_marked( $post_id ) && RemainingPolicy::SIDE_SITE !== RemainingPolicy::owner_side( $vehicle_id ) ) {
			self::notify( $post_id, PickupWords::only_own_vehicles( PickupWords::of_booking( $post_id ) ) );

			return true;
		}
		if ( ! self::money_committed( $post_id ) ) {
			return false;
		}

		if ( RemainingPolicy::owner_side( $stored ) !== RemainingPolicy::owner_side( $vehicle_id ) ) {
			self::notify(
				$post_id,
				self::is_paid( $post_id )
					? __( 'A paid booking cannot be moved between the site\'s vehicles and vendor vehicles. Cancel it and create a new booking.', 'mhm-rentiva' )
					: __( 'This booking has a payment in progress, so it cannot be moved between the site\'s vehicles and vendor vehicles. Wait for the payment or cancel its order, then try again.', 'mhm-rentiva' )
			);

			return true;
		}

		/**
		 * Filters whether a booking with money committed may move to another
		 * vehicle on the same side. Return a message to refuse the move: the
		 * stored vehicle stays, the rest of the Update is saved and the message
		 * is shown to the administrator. Only asked when money is committed
		 * (collected, or an order on its way); an unpaid booking is taken as
		 * made on the new vehicle.
		 *
		 * @param string $refusal    '' to allow the move.
		 * @param int    $post_id    The booking.
		 * @param int    $stored     The vehicle on the booking now.
		 * @param int    $vehicle_id The vehicle the Update asks for.
		 */
		$refusal = apply_filters( 'mhmrentiva_booking_vehicle_move_refusal', '', $post_id, $stored, $vehicle_id );
		if ( is_string( $refusal ) && '' !== $refusal ) {
			self::notify( $post_id, $refusal );

			return true;
		}

		// Same side: allowed whichever way the new vehicle's remainder is
		// collected today -- a site that changed its setting after payment
		// still gives a customer a replacement car. The booking keeps the
		// terms it was paid under (reevaluate() leaves a paid booking alone,
		// and one with a payment in progress).
		return false;
	}

	/**
	 * After the new vehicle, dates and times are written and before the booking
	 * is re-priced: an unpaid booking takes the remainder terms of its new
	 * vehicle. A paid one, or one with a payment in progress, keeps its own; a
	 * rental request has none.
	 */
	public static function reevaluate( int $post_id, int $vehicle_id ): void {
		if ( PayAtPickup::is_marked( $post_id ) || self::money_committed( $post_id ) ) {
			return;
		}

		if ( RemainingPolicy::ONLINE === RemainingPolicy::for_vehicle_outside_the_mode( $vehicle_id ) ) {
			RemainingFreeze::freeze( $post_id );

			// Nothing is paid yet, so the booking is set up as the manual screen
			// books an online vehicle: in full, by payment link, with nothing
			// stored as remaining -- the payment link then asks for the total.
			// A deposit split left in place would not match what the orders
			// owe and no link could be made. The re-pricing that follows
			// writes the new total.
			if ( 'full' !== (string) get_post_meta( $post_id, '_mhmrentiva_payment_type', true ) ) {
				update_post_meta( $post_id, '_mhmrentiva_payment_type', 'full' );
				update_post_meta( $post_id, '_mhmrentiva_deposit_type', 'full_payment' );
				update_post_meta( $post_id, '_mhmrentiva_payment_display', __( 'Full Payment', 'mhm-rentiva' ) );
				update_post_meta( $post_id, '_mhmrentiva_deposit_amount', (string) get_post_meta( $post_id, '_mhmrentiva_total_price', true ) );
				update_post_meta( $post_id, '_mhmrentiva_remaining_amount', '0' );
			}
			if ( 'offline' === (string) get_post_meta( $post_id, '_mhmrentiva_payment_method', true ) ) {
				update_post_meta( $post_id, '_mhmrentiva_payment_method', 'online' );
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
	 * Is money committed to this booking under its current terms? Either some
	 * has been collected -- through an order or offline -- or one of its orders
	 * holds money or has money on its way: a bank transfer not yet received,
	 * a checkout not yet finished, a card payment that can be tried again, an
	 * order marked paid whose payment date is not written yet. Such an order
	 * was made for the booking's current amounts, so the booking is moved as
	 * a paid one is. Read from the database, not a snapshot of this request.
	 *
	 * Money recorded without an order is read first, the booking's orders
	 * last, in one pass that counts an order paid, being paid or waiting for
	 * payment alike: a payment that lands on any of its orders before that
	 * pass is seen by it, whatever the order looked like a moment earlier.
	 */
	public static function money_committed( int $booking_id ): bool {
		return self::paid_without_an_order( $booking_id ) || PaymentState::hasOrderMoneyCommitted( $booking_id );
	}

	/**
	 * Was money recorded for the booking outside WooCommerce -- marked paid by
	 * hand, with no paid order? Its orders are asked separately.
	 */
	private static function paid_without_an_order( int $booking_id ): bool {
		$state = PaymentState::forBooking( $booking_id, true );

		return array() === $state->orders() && $state->paid() > 0;
	}

	/**
	 * Has any money been collected for the booking, through an order or
	 * offline? Read from the database, not a snapshot of this request.
	 */
	private static function is_paid( int $post_id ): bool {
		$state = PaymentState::forBooking( $post_id, true );

		return $state->paidThroughOrders() > 0 || $state->paid() > 0;
	}

	/** One notice slot per booking: an earlier refusal in the same Update is kept. */
	private static function notify( int $post_id, string $message ): void {
		$earlier = BookingEditNotice::peek( $post_id );
		BookingEditNotice::queue( $post_id, '' !== $earlier && $earlier !== $message ? $earlier . ' ' . $message : $message, 'warning' );
	}
}
