<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Actions;

if (!defined('ABSPATH')) {
    exit;
}

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Helpers\BookingMetaReader;
use MHMRentiva\Admin\Booking\Helpers\BookingMutex;
use MHMRentiva\Admin\Booking\Helpers\BookingMutexBusy;
use MHMRentiva\Admin\Booking\Helpers\Cache;
use MHMRentiva\Admin\Booking\Helpers\CancellationHandler;
use MHMRentiva\Admin\Booking\Helpers\Locker;
use MHMRentiva\Admin\Booking\Helpers\Util;
use MHMRentiva\Admin\Booking\Resource\BookingResources;
use MHMRentiva\Admin\Booking\Resource\ResourceGate;
use MHMRentiva\Admin\Payment\Core\RefundStatus;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\PickupView;
use MHMRentiva\Admin\Payment\Pickup\RequestGate;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;

/**
 * "Approve" row action on the Bookings list, and "Reject" for a rental
 * request (reject()). Admin-only (wp_ajax_ only, no nopriv counterpart).
 *
 * Moves a `pending` booking to `confirmed` and fires
 * `mhmrentiva_booking_status_changed`, which the
 * occupancy-map invalidation subscribes to. A request paid at pickup goes
 * through Status::update_status() to RequestGate, and one that takes no
 * vehicle to ResourceGate; every other booking is decided here (confirm()): one that does not hold its vehicle (its payment
 * deadline has passed, or its status is missing) has its dates checked first.
 * This endpoint does not touch
 * `_mhmrentiva_payment_status` or any other payment meta: approving a
 * booking's schedule status is a separate concern from confirming its
 * payment, which DepositManagementAjax::approve_payment() already owns.
 *
 * Authorization is BookingActionGuard::authorize() under this endpoint's own
 * nonce action -- see that class for the four checks (nonce, id, post_type,
 * edit_post capability) it runs before this method ever sees the request.
 * approve() ALSO carries a line-local `check_ajax_referer()` and
 * `current_user_can( 'edit_post', $booking_id )`: redundant with the guard by
 * construction, kept so that reading (or grepping) this file alone answers
 * "what protects this write endpoint?" -- the question the extraction made
 * un-answerable from here.
 */
final class BookingApproveAjax {

	public static function register(): void {
		add_action( 'wp_ajax_mhmrentiva_approve_booking', array( self::class, 'approve' ) );
		add_action( 'wp_ajax_mhmrentiva_reject_request', array( self::class, 'reject' ) );
	}

	/**
	 * Reject a rental request: the same cancellation the "Cancel Booking"
	 * button makes, but only while the request still waits. One that was
	 * approved a moment ago stays approved.
	 */
	public static function reject(): void {
		// Line-local checks, redundant by design, as in approve().
		check_ajax_referer( 'mhmrentiva_reject_request', 'nonce', false );

		$booking_id = BookingActionGuard::authorize( 'mhmrentiva_reject_request' );
		if ( ! $booking_id ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $booking_id ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission for this action.', 'mhm-rentiva' ) ) );
		}

		if ( 'publish' !== get_post_status( $booking_id ) || ! PayAtPickup::is_marked( $booking_id ) || Status::PENDING !== Status::get( $booking_id ) ) {
			wp_send_json_error( array( 'message' => self::reject_failed_message() ), 409 );
		}

		$result = CancellationHandler::cancel_booking( $booking_id, get_current_user_id(), '', true, false, 'admin_deposit', Status::PENDING );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 409 );
		}

		$answer = array(
			'status' => Status::CANCELLED,
			'label'  => Status::get_label( Status::CANCELLED ),
		);
		wp_cache_delete( $booking_id, 'post_meta' );
		// Money received at pickup goes back by hand, so a paid request leaves work.
		$refund_done = in_array( RefundStatus::get( $booking_id ), array( '', RefundStatus::NOT_REQUIRED, RefundStatus::COMPLETED, RefundStatus::COMPLETED_MANUALLY, RefundStatus::COMPLETED_EXTERNALLY ), true );
		if ( ! $refund_done || array() !== $result['problems'] || PickupView::KEPT === PickupView::state( $booking_id ) ) {
			$answer += array(
				'message' => __( 'The request was rejected, but its payment is not given back by itself. Open the booking again and follow its Refund box.', 'mhm-rentiva' ),
				'level'   => 'warning',
			);
		}
		wp_send_json_success( $answer );
	}

	public static function reject_failed_message(): string {
		return __( 'This request could not be rejected. It may have changed. Reload the page.', 'mhm-rentiva' );
	}

	public static function approve(): void {
		// Line-local nonce check, REDUNDANT BY DESIGN. The authoritative
		// verification is BookingActionGuard::authorize() one line below
		// (it rejects and responds); this restores what a reviewer -- or a
		// static tool -- sees when grepping THIS file for a nonce check,
		// which the guard extraction moved out of it. $die = false so the
		// guard, not this line, still owns the failure response.
		check_ajax_referer( 'mhmrentiva_approve_booking', 'nonce', false );

		// Authorizes: nonce mhmrentiva_approve_booking + current_user_can( 'edit_post', $id ) + post_type check -- see BookingActionGuard::authorize().
		$booking_id = BookingActionGuard::authorize( 'mhmrentiva_approve_booking' );
		if ( ! $booking_id ) {
			return;
		}

		// Same idea for the capability: the guard already ran exactly this
		// check on exactly this id, so this branch is unreachable in
		// practice. It stays because the capability that protects a write
		// endpoint should be readable IN the endpoint.
		if ( ! current_user_can( 'edit_post', $booking_id ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission for this action.', 'mhm-rentiva' ) ) );
			return;
		}

		// Defense in depth for the same trash-view gap the row action guards
		// against (BookingColumns::add_approve_row_action()): the guard
		// above only checks post_type, not post_status, so a request naming
		// a trashed booking's id still passes it. Approving one would fire
		// Status::update_status() -> mhmrentiva_booking_status_changed ->
		// Hooks::handle_status_automation(), which emails the customer a
		// confirmation for a booking that is not live. The row link is
		// already gone for this case, but the endpoint -- not the UI -- is
		// the actual door, so it re-checks rather than trusting the link's
		// absence.
		$booking = get_post( $booking_id );
		if ( ! $booking || 'publish' !== $booking->post_status ) {
			wp_send_json_error( array( 'message' => __( 'Booking not found.', 'mhm-rentiva' ) ) );
			return;
		}

		// "Approve" answers a booking that waits. One that was cancelled since the
		// page was opened may be opened again, but only from its own screen: the
		// customer was already told it is off. The status is compared with this
		// same reading once more under the lock.
		$refusal = self::changed_message();
		if ( Status::PENDING === Status::get( $booking_id ) ) {
			if ( ! PayAtPickup::is_marked( $booking_id ) && ! BookingResources::is_named_booking( $booking_id ) ) {
				$refusal = self::confirm( $booking_id );
			} elseif ( Status::update_status( $booking_id, Status::CONFIRMED ) ) {
				$refusal = '';
			} else {
				$reason  = RequestGate::refusal( $booking_id ) ?: ResourceGate::refusal( $booking_id );
				$refusal = '' !== $reason ? $reason : $refusal;
			}
		}
		if ( '' !== $refusal ) {
			wp_send_json_error( array( 'message' => $refusal ), 409 );
			return;
		}

		wp_send_json_success(
			array(
				'status' => Status::CONFIRMED,
				'label'  => Status::get_label( Status::CONFIRMED ),
			)
		);
	}

	private static function changed_message(): string {
		return __( 'This booking could not be approved. It may have changed — reload the list.', 'mhm-rentiva' );
	}

	/**
	 * Approve a booking that is not paid at pickup.
	 *
	 * Decided under the lock order of every booking decision (booking mutex,
	 * vehicle, booking row; see DepositManagementAjax::settle_by_hand()), so a
	 * cancellation or another customer's checkout cannot fall in between.
	 * Listeners run after the commit and outside the lock.
	 *
	 * @return string '' when it was approved, else why not.
	 */
	private static function confirm( int $booking_id ): string {
		$vehicle_id = 0;
		try {
			$refusal = BookingMutex::run(
				$booking_id,
				static function () use ( $booking_id, &$vehicle_id ): ?string {
					clean_post_cache( $booking_id );
					wp_cache_delete( $booking_id, 'post_meta' );

					list( $vehicle_id ) = WooCommerceBridge::booking_window( $booking_id );
					// A vehicle that no longer exists cannot be locked.
					if ( $vehicle_id > 0 && ! get_post( $vehicle_id ) instanceof \WP_Post ) {
						$vehicle_id = 0;
					}
					$decide = static fn(): string => self::confirm_locked( $booking_id, $vehicle_id );

					return $vehicle_id > 0
						? Locker::withLock( $vehicle_id, $decide )
						: Locker::withBookingLock( $booking_id, $decide );
				},
				BookingMutex::waitSeconds( $booking_id )
			);
		} catch ( BookingMutexBusy $e ) {
			$refusal = RequestGate::busy_message();
		} catch ( \RuntimeException $e ) {
			$refusal = 'mhmrentiva_booking_write_failed' === $e->getMessage()
				? __( 'The booking could not be updated, so nothing was changed. Please try again in a moment.', 'mhm-rentiva' )
				: null;
		} finally {
			wp_cache_delete( $booking_id, 'post_meta' );
		}

		if ( null === $refusal ) {
			return self::unknown_message();
		}
		if ( '' === $refusal ) {
			Cache::invalidateVehicle( $vehicle_id );
			do_action( 'mhmrentiva_booking_status_changed', $booking_id, Status::PENDING, Status::CONFIRMED );
		}

		return $refusal;
	}

	/**
	 * @return string '' when the booking was approved, else why not.
	 * @throws \RuntimeException When the status did not hold; the transaction rolls back.
	 */
	private static function confirm_locked( int $booking_id, int $vehicle_id ): string {
		BookingMetaReader::lockBookingRow( $booking_id );
		$stored = BookingMetaReader::one( $booking_id, '_mhmrentiva_status', true );
		clean_post_cache( $booking_id );
		wp_cache_delete( $booking_id, 'post_meta' );
		$window = WooCommerceBridge::booking_window( $booking_id );
		// A status that is missing or unknown reads as pending (Status::get()).
		$waits = Status::PENDING === $stored || ! in_array( $stored, Status::allowed(), true );
		if ( ! $waits || 'publish' !== get_post_status( $booking_id ) || ( $vehicle_id > 0 && $window[0] !== $vehicle_id ) ) {
			return self::changed_message();
		}

		$deadline = BookingMetaReader::one( $booking_id, '_mhmrentiva_payment_deadline', true );
		if ( Status::PENDING !== $stored || ( '' !== $deadline && $deadline <= gmdate( 'Y-m-d H:i:s' ) ) ) {
			// It does not hold its dates (BookingConflicts), so they must still be free.
			if ( $vehicle_id <= 0 ) {
				return __( 'This booking has no vehicle or dates that can be checked. Complete its vehicle and dates first.', 'mhm-rentiva' );
			}
			$overlaps = Util::count_overlaps_locked( $vehicle_id, $window[1], $window[2], $booking_id );
			if ( null === $overlaps ) {
				return self::unknown_message();
			}
			if ( $overlaps > 0 ) {
				return __( 'The vehicle is booked or closed for these dates now, so the booking was not approved. Move the booking to other dates or another vehicle first.', 'mhm-rentiva' );
			}
		}

		update_post_meta( $booking_id, '_mhmrentiva_status', Status::CONFIRMED );
		if ( Status::CONFIRMED !== BookingMetaReader::one( $booking_id, '_mhmrentiva_status', true ) ) {
			throw new \RuntimeException( 'mhmrentiva_booking_write_failed' );
		}

		return '';
	}

	private static function unknown_message(): string {
		return __( 'The availability of this booking could not be checked, so nothing was changed. Please try again in a moment.', 'mhm-rentiva' );
	}
}
