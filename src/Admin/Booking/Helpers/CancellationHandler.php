<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Helpers;

if (!defined('ABSPATH')) {
    exit;
}



// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cancellation workflows validate booking/payment state through controlled direct queries.



use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Resource\BookingResources;
use MHMRentiva\Admin\Payment\Pickup\RequestOrder;
use MHMRentiva\Admin\Payment\WooCommerce\SharedUnpaidOrder;
use MHMRentiva\Admin\Settings\Core\SettingsCore;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Booking Cancellation Handler
 *
 * Handles booking cancellations with deadline validation,
 * availability management, email notifications, and refunds.
 *
 * @since 4.0.0
 */
final class CancellationHandler {

	/**
	 * Booking id => the operator's refund-failed e-mail has already been
	 * sent SUCCESSFULLY once for this booking, this request.
	 *
	 * Both settle_refund()'s PENDING-not-recorded refusal and cancel_booking()'s
	 * own post-commit recovery block decide to send
	 * NotificationHelper::send_refund_failed_email() on the identical
	 * `ownRefundable() > 0` condition, and both can fire in the SAME
	 * cancel_booking() call: the refusal returns a value rather than
	 * throwing, so execution continues normally into
	 * `do_action( 'mhmrentiva_booking_cancelled', ... )`, and if a LATER
	 * listener on that hook throws for an unrelated reason, the recovery
	 * block runs too -- sending the operator the identical e-mail a
	 * second time. Request-local by design, not persisted: the risk this
	 * closes is two sends inside one PHP execution, not deduplication
	 * across separate requests (a genuinely later, independent failure on
	 * the same booking should still be able to notify).
	 *
	 * @var array<int, bool>
	 */
	private static array $refund_failed_email_sent = array();

	/**
	 * Cancel a booking
	 *
	 * @param int    $booking_id Booking ID
	 * @param int    $user_id User ID who is cancelling (0 for admin)
	 * @param string $reason Cancellation reason (optional)
	 * @param bool   $force Force cancellation even if deadline passed (admin only)
	 * @param bool   $system Attribution only: true for cron/automation callers, which
	 *                       have no current user. It buys nothing at the money step --
	 *                       no unattended path moves money at all, an
	 *                       unattributed 0 actor is refused by MoneyAuthorization
	 *                       regardless of this flag. Kept on the signature
	 *                       so a caller can still say who it is without that
	 *                       declaration becoming a bypass.
	 * @param string $surface The screen that asked, for the money step and the record.
	 * @param string $only_from Cancel only a booking in this status ('' for any that can be
	 *                       cancelled): one that was approved since the screen was drawn stays.
	 *
	 * @return array{cancelled: bool, problems: array<int, string>}|\WP_Error
	 *               An array on success -- 'cancelled' is always true past
	 *               COMMIT, and 'problems' lists process_refund()'s own
	 *               refusal (a string describing a refusal it could not
	 *               even start) plus any post-commit
	 *               \Throwable messages, empty when nothing went wrong
	 *               after COMMIT. WP_Error only for a failure BEFORE
	 *               COMMIT (validation, the deadline, permission, or a
	 *               rolled-back write).
	 *
	 *               A 'refund' key used to sit beside
	 *               'problems' carrying the exact same value process_refund()
	 *               returned (null = nothing to surface, a string = a
	 *               refusal, ALREADY copied into 'problems' too) -- reversed
	 *               polarity from what its name suggests (a non-null string
	 *               means the refund did NOT start, not that one did), and
	 *               measured to have zero readers on this unpublished branch.
	 *               The measurement covered
	 *               `src/ tests/ templates/ assets/` in this repo and the
	 *               local Pro checkout (`plugins/mhm-rentiva-pro/`) --
	 *               `grep -rn "['refund']"` over its whole tree returns
	 *               nothing, and Pro has no caller of
	 *               `CancellationHandler::cancel_booking()` at all, so it
	 *               cannot be reading this return value's 'refund' key
	 *               either way. Removed before anything could depend on it;
	 *               $refund is still used internally to build 'problems'.
	 */
	public static function cancel_booking( int $booking_id, int $user_id = 0, string $reason = '', bool $force = false, bool $system = false, string $surface = '', string $only_from = '' ) {
		// Validate booking exists
		$booking = get_post( $booking_id );
		if ( ! $booking || $booking->post_type !== 'mhmrentiva_booking' ) {
			return new \WP_Error(
				'invalid_booking',
				__( 'Invalid booking ID.', 'mhm-rentiva' )
			);
		}

		// What the cancellation is decided on, as the booking stands now. Read
		// from the database: the same facts are read again under the booking's
		// lock, and a difference between the two means the booking changed in
		// between, which a value left in the object cache must not fake.
		try {
			$before = self::decisive_state( $booking_id, false );
		} catch ( \RuntimeException $e ) {
			return self::unreadable_error();
		}
		if ( '' !== $only_from && $only_from !== $before['status'] ) {
			return self::changed_error();
		}

		// Check if booking can be cancelled
		$status_refusal = self::status_refusal( $before['status'] );
		if ( null !== $status_refusal ) {
			return $status_refusal;
		}

		// Check cancellation deadline (skip for admin with force flag)
		if ( ! $force ) {
			$deadline_check = self::check_cancellation_deadline( $booking_id );
			if ( is_wp_error( $deadline_check ) ) {
				return $deadline_check;
			}
		}

		// Check user permission (user can only cancel their own bookings).
		// Tied to the same predicate the money step uses: both
		// questions -- may this actor cancel, may this actor move money --
		// resolve to "is this actor the booking's customer, or an admin",
		// and asking current_user_can() here (the request, not the argument)
		// let an ambient administrator push through a cancellation attributed
		// to someone else. $user_id === 0 (a declared system caller) skips
		// this check entirely, same as before -- the money step's own hard
		// floor is what refuses an unattributed actor.
		if ( $user_id > 0 && ! \MHMRentiva\Admin\Payment\Core\MoneyAuthorization::mayMoveMoney( $booking_id, $user_id, 'cancel' ) ) {
			return new \WP_Error(
				'permission_denied',
				__( 'You do not have permission to cancel this booking.', 'mhm-rentiva' )
			);
		}

		// The decision and its writes run under the booking's lock, which the
		// settlement of a remaining payment takes too: the two never cross.
		// Everything after the commit -- the refund, the e-mails, the
		// cancelled action -- runs with the lock released again (a refund
		// listener may take a lock of its own, and the two must not nest).
		try {
			$committed = BookingMutex::run(
				$booking_id,
				static function () use ( $booking_id, $user_id, $reason, $surface, $before ) {
					return self::cancel_under_lock( $booking_id, $user_id, $reason, $surface, $before );
				},
				BookingMutex::waitSeconds( $booking_id )
			);
		} catch ( BookingMutexBusy $e ) {
			return self::busy_error();
		}

		if ( is_wp_error( $committed ) ) {
			SharedUnpaidOrder::drop_deferred( $booking_id );

			return $committed;
		}

		// The order the booking shared: it could not be touched inside the
		// transaction above.
		SharedUnpaidOrder::run_deferred();
		RequestOrder::run_deferred();

		return self::after_commit( $booking_id, $user_id, $reason, $surface );
	}

	/**
	 * The facts a cancellation is decided on: the booking's status, what it
	 * still owes and how it is paid, and the orders that hold its money.
	 *
	 * @param bool $lock Inside the cancellation's transaction: locking reads,
	 *                   which return the latest committed rows rather than the
	 *                   transaction's view, and the booking's orders read past
	 *                   the copies this request has already loaded.
	 * @return array<string, mixed>
	 * @throws BookingMutexBusy  When a row is locked elsewhere and was not released in time.
	 * @throws \RuntimeException When a read failed.
	 */
	private static function decisive_state( int $booking_id, bool $lock ): array {
		$state = array();
		foreach (
			array(
				'status'         => '_mhmrentiva_status',
				'remaining'      => '_mhmrentiva_remaining_amount',
				'payment_status' => '_mhmrentiva_payment_status',
				'payment_type'   => '_mhmrentiva_payment_type',
				'hold'           => '_mhmrentiva_remaining_admin_hold',
				'mismatch'       => '_mhmrentiva_payment_mismatch',
			) as $name => $key
		) {
			$state[ $name ] = BookingMetaReader::one( $booking_id, $key, $lock );
		}

		$payment = \MHMRentiva\Admin\Payment\Core\PaymentState::forBooking( $booking_id, true );

		$state['orders']   = $payment->orders();
		$state['paid']     = $payment->paid();
		$state['refunded'] = $payment->refunded();

		return $state;
	}

	/**
	 * Why a booking in this status cannot be cancelled; null when it can.
	 */
	private static function status_refusal( string $status ): ?\WP_Error {
		if ( Status::CANCELLED === $status ) {
			return new \WP_Error(
				'already_cancelled',
				__( 'This booking is already cancelled.', 'mhm-rentiva' )
			);
		}

		if ( Status::COMPLETED === $status ) {
			return new \WP_Error(
				'booking_completed',
				__( 'Cannot cancel a completed booking.', 'mhm-rentiva' )
			);
		}

		if ( Status::REFUNDED === $status ) {
			return new \WP_Error(
				'booking_refunded',
				__( 'Cannot cancel a refunded booking.', 'mhm-rentiva' )
			);
		}

		return null;
	}

	/**
	 * Somebody else is deciding on the booking right now; nothing was changed.
	 */
	private static function busy_error(): \WP_Error {
		return new \WP_Error(
			'mhmrentiva_booking_busy',
			__( 'This booking is being updated right now, so it was not cancelled. Please try again in a moment.', 'mhm-rentiva' )
		);
	}

	/**
	 * The booking's status or payments changed between the request and the
	 * lock -- a payment arrived, another cancellation ran; nothing was changed.
	 */
	private static function changed_error(): \WP_Error {
		return new \WP_Error(
			'mhmrentiva_booking_changed',
			__( 'This booking or its payments changed while it was being cancelled, so it was not cancelled. Please check the booking and try again.', 'mhm-rentiva' )
		);
	}

	/**
	 * The booking's records could not be read; nothing was changed.
	 */
	private static function unreadable_error(): \WP_Error {
		return new \WP_Error(
			'cancellation_failed',
			__( 'The booking could not be read, so it was not cancelled. Please try again in a moment.', 'mhm-rentiva' )
		);
	}

	/**
	 * The transaction of a cancellation, with the booking's lock held.
	 *
	 * The first statement locks the booking's own row. A remaining payment
	 * settled inside a transaction that is still open elsewhere holds that row,
	 * so this waits for it to end and then reads what it committed: the status
	 * and payment facts are read again with locking reads and compared with
	 * what the request saw before the lock ($before). A plain read before the
	 * row lock would fix this transaction's view at the state before the wait.
	 * Any difference refuses the cancellation; the caller looks and asks again.
	 *
	 * The row wait is this session's innodb_lock_wait_timeout, lowered for the
	 * transaction and put back after it. A wait that runs out rolls the whole
	 * transaction back (the server only rolls the statement back) and answers
	 * that the booking is busy.
	 *
	 * While the transaction is open the vehicle and booking locks are told so
	 * (Locker::enterForeignTransaction()): the status change below runs its
	 * listeners before the commit, and one that asked for such a lock would
	 * otherwise commit this transaction half-way.
	 *
	 * @param array<string, mixed> $before decisive_state() as read before the lock.
	 * @return true|\WP_Error True once committed; WP_Error when nothing was changed.
	 */
	private static function cancel_under_lock( int $booking_id, int $user_id, string $reason, string $surface, array $before ) {
		global $wpdb;

		$session_wait = $wpdb->get_var( 'SELECT @@SESSION.innodb_lock_wait_timeout' );
		$wpdb->query( $wpdb->prepare( 'SET SESSION innodb_lock_wait_timeout = %d', BookingMutex::waitSeconds( $booking_id ) ) );
		$locker_flag = Locker::enterForeignTransaction();

		try {
			return self::cancel_in_transaction( $booking_id, $user_id, $reason, $surface, $before );
		} finally {
			Locker::leaveForeignTransaction( $locker_flag );
			if ( is_numeric( $session_wait ) ) {
				$wpdb->query( $wpdb->prepare( 'SET SESSION innodb_lock_wait_timeout = %d', (int) $session_wait ) );
			}
		}
	}

	/**
	 * The transaction of cancel_under_lock() itself.
	 *
	 * @param array<string, mixed> $before decisive_state() as read before the lock.
	 * @return true|\WP_Error
	 */
	private static function cancel_in_transaction( int $booking_id, int $user_id, string $reason, string $surface, array $before ) {
		global $wpdb;

		// Begin transaction-like operation
		$wpdb->query( 'START TRANSACTION' );

		try {
			// First statement of the transaction; see cancel_under_lock().
			if ( ! BookingMetaReader::lockBookingRow( $booking_id ) ) {
				$wpdb->query( 'ROLLBACK' );

				return new \WP_Error(
					'invalid_booking',
					__( 'Invalid booking ID.', 'mhm-rentiva' )
				);
			}

			$now     = self::decisive_state( $booking_id, true );
			$refusal = self::status_refusal( $now['status'] );
			if ( null === $refusal && $now !== $before ) {
				$refusal = self::changed_error();
			}
			// A cancellation for a remainder unpaid at its deadline is decided
			// once more here, on what the lock shows: a payment that arrived
			// just before the first look above reads the same before and after
			// it, and the booking it paid must stay.
			if ( null === $refusal
				&& \MHMRentiva\Admin\Payment\Remaining\RemainingSchedule::SURFACE === $surface
				&& \MHMRentiva\Admin\Payment\Remaining\RemainingPolicy::ONLINE === BookingMetaReader::one( $booking_id, \MHMRentiva\Admin\Payment\Remaining\RemainingPolicy::BOOKING_META, true )
				&& \MHMRentiva\Admin\Payment\Remaining\RemainingSchedule::CANCEL !== \MHMRentiva\Admin\Payment\Remaining\RemainingSchedule::verdict( $booking_id, true )
			) {
				$refusal = self::changed_error();
			}
			// An administrator's cancellation without refund, asked again on
			// what the lock shows: the customer's free cancellation must not
			// have opened in between.
			if ( null === $refusal && \MHMRentiva\Admin\Payment\Remaining\RemainingAdminCancel::SURFACE === $surface ) {
				$refusal = \MHMRentiva\Admin\Payment\Remaining\RemainingAdminCancel::refusal( $booking_id, true );
			}
			if ( null === $refusal ) {
				/**
				 * Filters whether a booking stays, asked last, with the booking
				 * locked and its transaction open: read, do not write, and take
				 * no lock. For what a caller decided on and this method does not
				 * know, such as the trip a passenger was on.
				 *
				 * @since 6.10.0
				 *
				 * @param \WP_Error|null $refusal    Why it is not cancelled; null cancels it.
				 * @param int            $booking_id The booking.
				 * @param string         $surface    Who asked for the cancellation (RefundStatus::SURFACES).
				 */
				$refusal = apply_filters( 'mhmrentiva_cancellation_refusal', null, $booking_id, $surface );
				$refusal = is_wp_error( $refusal ) ? $refusal : null;
			}
			if ( null !== $refusal ) {
				$wpdb->query( 'ROLLBACK' );

				return $refusal;
			}
		} catch ( BookingMutexBusy $e ) {
			$wpdb->query( 'ROLLBACK' );

			return self::busy_error();
		} catch ( \Throwable $e ) {
			// A failed read, or an extension that broke. The message is for the log alone.
			$wpdb->query( 'ROLLBACK' );
			\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::error_linked(
				sprintf(
					/* translators: %s: the full pre-commit throwable message. */
					__( 'Pre-commit failure cancelling booking: %s', 'mhm-rentiva' ),
					$e->getMessage()
				),
				$booking_id,
				array( 'error' => $e->getMessage() ),
				\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::CATEGORY_SYSTEM
			);

			return self::unreadable_error();
		}

		// The writes below go through the meta API, which reads the status it
		// replaces from the object cache.
		wp_cache_delete( $booking_id, 'post_meta' );

		$errors_before = self::database_error_count();
		// The probe transaction_stands() asks about.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- A class constant, not input; a savepoint name cannot be a placeholder.
		$wpdb->query( 'SAVEPOINT ' . self::SAVEPOINT );

		try {
			// Save cancellation metadata BEFORE status update so email hooks can read it
			// `cancelled_by` is 'admin' for a system call (user 0), kept for the
			// readers that expect it. The roles and the surface record the
			// capacity of the cancellation as it was then: an id outlives its
			// role, and a vendor cancelling their own rental from My Account is
			// a customer cancelling (Pro's reliability score and date blocker).
			$actor             = $user_id > 0 ? get_userdata( $user_id ) : false;
			$cancellation_data = array(
				'cancelled_at'        => current_time( 'mysql' ),
				'cancelled_by'        => $user_id > 0 ? $user_id : 'admin',
				'cancelled_by_roles'  => $actor ? array_values( array_map( 'strval', (array) $actor->roles ) ) : array(),
				'cancelled_via'       => $surface,
				'cancellation_reason' => $reason,
			);

			// Every caller passes an unslashed reason; the meta API unslashes
			// arrays deeply (backslash class).
			update_post_meta( $booking_id, '_mhmrentiva_cancellation_data', wp_slash( $cancellation_data ) );

			// Update booking status to cancelled (fires mhmrentiva_booking_status_changed)
			// The admin copy this handler sends after the commit owns the admin's
			// notice, so the status change does not add the generic one (G11b).
			// Only when that copy will go out: otherwise the generic one stays.
			$transition     = static fn() => Status::update_status( $booking_id, Status::CANCELLED, $user_id );
			$status_updated = self::admin_copy_goes_out( $booking_id )
				? \MHMRentiva\Admin\Emails\Notifications\BookingNotifications::with_admin_cancel_notice_owned( $booking_id, $transition )
				: $transition();

			// The listeners of the status change have run, and their writes
			// are not checked by anyone: ask before going on.
			if ( ! self::transaction_stands( $booking_id, $errors_before ) ) {
				return self::after_lost_transaction( $booking_id );
			}

			if ( ! $status_updated ) {
				throw new \Exception( __( 'Failed to update booking status.', 'mhm-rentiva' ) );
			}

			// Free up vehicle availability. Best-effort on purpose: this is
			// bookkeeping, and refusing to cancel a booking because its vehicle
			// meta is incomplete fails in the wrong direction -- the operator
			// asked for a cancellation, and the worst case of a skipped release
			// is that some dates stay blocked. Measured: dev bookings 9471 and
			// 9474 carry no pickup date, so throwing here turned the operator's
			// cancel button into "Cancellation failed: Invalid booking data for
			// availability update." Logged rather than swallowed.
			// A booking without a vehicle has none to release.
			$availability_freed = BookingResources::is_without_vehicle( $booking_id ) ? true : self::free_vehicle_availability( $booking_id );
			if ( is_wp_error( $availability_freed ) ) {
				\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::add(
					array(
						'gateway'    => 'cancellation',
						'action'     => 'availability_release',
						'status'     => 'error',
						'booking_id' => $booking_id,
						'message'    => sprintf(
							/* translators: %s placeholder. */
							__( 'Vehicle availability was not released for this cancellation: %s', 'mhm-rentiva' ),
							$availability_freed->get_error_message()
						),
					)
				);
			}

			// Clear cache
			if ( class_exists( 'MHMRentiva\Admin\Booking\Helpers\Cache' ) ) {
				$vehicle_id = (int) get_post_meta( $booking_id, '_mhmrentiva_vehicle_id', true );
				if ( $vehicle_id > 0 ) {
					Cache::invalidateVehicle( $vehicle_id );
				}
			}

			// Asked again right before the commit: a commit on a transaction
			// the server has already rolled back reports success and keeps
			// nothing.
			if ( ! self::transaction_stands( $booking_id, $errors_before ) ) {
				return self::after_lost_transaction( $booking_id );
			}

			// Commit changes. What follows a cancellation (the refund, the
			// e-mails, the order) must not follow one that was not kept.
			if ( false === $wpdb->query( 'COMMIT' ) || ! self::was_kept( $booking_id ) ) {
				return self::after_lost_transaction( $booking_id );
			}
		} catch ( \Throwable $e ) {
			// \Throwable, not \Exception: Status::update_status() above fires the
			// public mhmrentiva_booking_status_changed action BEFORE COMMIT, and
			// a third-party listener on it -- or a plain
			// TypeError -- can throw an \Error, which catch(\Exception) never
			// sees. Catching only \Exception would let an \Error skip ROLLBACK
			// entirely and fatal the request with the transaction left open;
			// the post-commit try below guards against the same defect class.
			// Rollback on error
			$wpdb->query( 'ROLLBACK' );
			// The meta API cached what the rolled-back writes wrote.
			wp_cache_delete( $booking_id, 'post_meta' );

			// Catching \Throwable here has two consequences. (a) This branch
			// must write to the Logs like every other failure branch, so it
			// calls error_linked(). (b)
			// $e->getMessage() below is echoed verbatim to whichever
			// caller asked, and on a customer-reachable endpoint
			// (AccountController::ajax_cancel_booking()) that was only
			// ever safe because it was always a plugin-authored
			// \Exception message. An \Error/\TypeError message is
			// ENGINE-generated and can carry absolute server paths --
			// before catch(\Throwable) existed, such an \Error fatalled to
			// a generic WordPress critical-error page instead of reaching
			// this return at all, so echoing it verbatim to the customer
			// would be a new disclosure. Logged here regardless of type (the full message is
			// safe in the admin-only Logs screen); returned to the caller
			// only when it is plugin-authored.
			\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::error_linked(
				sprintf(
					/* translators: %s: the full pre-commit throwable message. */
					__( 'Pre-commit failure cancelling booking: %s', 'mhm-rentiva' ),
					$e->getMessage()
				),
				$booking_id,
				array( 'error' => $e->getMessage() ),
				\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::CATEGORY_SYSTEM
			);

			return new \WP_Error(
				'cancellation_failed',
				$e instanceof \Exception
					? sprintf(
						/* translators: %s: a plugin-authored exception message, safe to show the caller. */
						__( 'Cancellation failed: %s', 'mhm-rentiva' ),
						$e->getMessage()
					)
					: __( 'Cancellation failed due to an unexpected error. The site administrator has been notified.', 'mhm-rentiva' )
			);
		}

		return true;
	}

	/**
	 * After the commit: does the database say the booking is cancelled? A read
	 * that fails says nothing against a commit that did not.
	 */
	private static function was_kept( int $booking_id ): bool {
		try {
			return Status::CANCELLED === BookingMetaReader::one( $booking_id, '_mhmrentiva_status' );
		} catch ( \RuntimeException $e ) {
			return true;
		}
	}

	/** The savepoint that tells whether the cancellation's transaction is still open. */
	private const SAVEPOINT = 'mhmrentiva_cancel';

	/**
	 * How many database errors this request has recorded so far (wpdb keeps
	 * every one, shown or not).
	 */
	private static function database_error_count(): int {
		global $EZSQL_ERROR;

		return is_array( $EZSQL_ERROR ) ? count( $EZSQL_ERROR ) : 0;
	}

	/**
	 * Is the cancellation's transaction still whole?
	 *
	 * Two things can take it away without anything in PHP noticing, because
	 * the statement that failed was a meta write whose result nobody reads (a
	 * listener's, or the vehicle's availability):
	 *
	 *  - a deadlock: the server rolls the whole transaction back and the
	 *    request carries on in autocommit, every later write kept on its own,
	 *    the commit a no-op. The savepoint set at the start is then gone, and
	 *    releasing it fails -- that is the probe, and it does not depend on
	 *    reading an error message;
	 *  - a lock wait that ran out: only that statement is rolled back and the
	 *    transaction stays open, one write short. Found in the errors wpdb
	 *    recorded since the transaction began, by the server's (English)
	 *    message.
	 *
	 * @phpstan-impure
	 * @param int $errors_before database_error_count() when the transaction began.
	 */
	private static function transaction_stands( int $booking_id, int $errors_before ): bool {
		global $wpdb, $EZSQL_ERROR;

		$suppress = $wpdb->suppress_errors( true );
		try {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- A class constant, not input; a savepoint name cannot be a placeholder.
			$released = $wpdb->query( 'RELEASE SAVEPOINT ' . self::SAVEPOINT );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- A class constant, not input; a savepoint name cannot be a placeholder.
			$open = false !== $released && false !== $wpdb->query( 'SAVEPOINT ' . self::SAVEPOINT );
		} finally {
			$wpdb->suppress_errors( $suppress );
		}
		if ( ! $open ) {
			return false;
		}

		foreach ( array_slice( is_array( $EZSQL_ERROR ) ? $EZSQL_ERROR : array(), $errors_before ) as $error ) {
			$message = (string) ( $error['error_str'] ?? '' );
			if ( false !== stripos( $message, 'Lock wait timeout' ) || false !== stripos( $message, 'Deadlock found' ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The cancellation's transaction did not survive its own writes
	 * (transaction_stands()). Whatever is left of it is rolled back, and the
	 * booking's row says which of two things happened:
	 *
	 *  - the booking is not cancelled: the server took the transaction away.
	 *    Nothing follows -- no e-mail, no refund, no cancelled action -- and
	 *    the caller hears that the booking is busy;
	 *  - the booking is cancelled: something a listener ran committed the
	 *    transaction half-way. The cancellation stands, so what follows a
	 *    cancellation must follow this one too, and the half that was cut off
	 *    is logged for a human.
	 *
	 * @return true|\WP_Error
	 */
	private static function after_lost_transaction( int $booking_id ) {
		global $wpdb;

		$wpdb->query( 'ROLLBACK' );
		wp_cache_delete( $booking_id, 'post_meta' );

		try {
			$cancelled = Status::CANCELLED === BookingMetaReader::one( $booking_id, '_mhmrentiva_status' );
		} catch ( \RuntimeException $e ) {
			$cancelled = false;
		}

		\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::error_linked(
			$cancelled
				? __( 'The cancellation of this booking was committed before it had finished (another transaction was opened while it ran). The booking is cancelled; check its vehicle availability and its order.', 'mhm-rentiva' )
				: __( 'The cancellation of this booking was rolled back by the database (a lock conflict with another change to the booking). The booking was not cancelled and nothing was sent.', 'mhm-rentiva' ),
			$booking_id,
			array( 'reason' => $cancelled ? 'cancel_committed_early' : 'cancel_transaction_lost' ),
			\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::CATEGORY_SYSTEM
		);

		return $cancelled ? true : self::busy_error();
	}

	/**
	 * What follows a committed cancellation: the admin copy, the refund and
	 * the cancelled action. Runs with the booking's lock released.
	 *
	 * @return array{cancelled: bool, problems: array<int, string>}
	 */
	private static function after_commit( int $booking_id, int $user_id, string $reason, string $surface ): array {
		// Past this line nothing may be rolled back: the booking IS
		// cancelled and the customer has been told. A failure in any of the
		// three steps below is "cancelled, with problems", never
		// "cancellation failed" -- ROLLBACK on an already-committed
		// transaction does nothing.
		//
		// Deliberately OUTSIDE the try/catch above: every
		// post-commit statement, INCLUDING this block's own recovery path a
		// few lines down, must sit outside the rollback-protected try. An
		// \Exception raised while HANDLING a post-commit problem is
		// genuinely reachable -- RefundStatus::transition() fires the
		// public mhmrentiva_refund_status_changed action, wp_mail() runs
		// phpmailer_init listeners and only catches PHPMailer's own
		// exception type, AdvancedLogger::add() inserts a post and fires
		// save_post -- and such an \Exception inside that try would be caught by
		// the ROLLBACK handler above and reported as "Cancellation failed"
		// about a booking that was already committed cancelled, while an
		// \Error there would be uncaught entirely. Neither outcome is
		// acceptable, so nothing post-COMMIT may sit inside that try.
		$problems = array();
		$refund   = null;

		try {
			// The admin copy of the cancellation (after commit to ensure data
			// consistency). The customer's notice is not sent here: the status
			// change above already sent it, as the `booking_cancelled`
			// template (BookingNotifications), and a second one from here was
			// the customer's second e-mail for one cancellation.
			self::send_cancellation_email( $booking_id, $reason, $user_id );

			// Process refund if payment was made. $system is deliberately NOT
			// carried past this point: it is attribution information about
			// cancel_booking() itself, not a bypass the money step accepts --
			// see process_refund() and MoneyAuthorization.
			$refund = self::process_refund( $booking_id, $user_id, $reason, $surface );

			// A non-null return is a refusal process_refund() could not even
			// start -- recorded here as a VALUE, precisely so it does NOT
			// abort this try the way a throw would. Aborting here would skip
			// do_action() below entirely, even though the cancellation had
			// already committed and other listeners (Pro's
			// VendorCancellationDateBlocker::maybe_block_dates() among them)
			// still need to run regardless of what happened to the refund.
			if ( null !== $refund ) {
				$problems[] = $refund;
			}

			// Trigger action for other plugins/integrations
			do_action( 'mhmrentiva_booking_cancelled', $booking_id, $user_id, $reason );
		} catch ( \Throwable $e ) {
			// \Throwable, not \Exception: catching only \Exception is the
			// defect this block exists to remove (see above).
			$problems[] = $e->getMessage();

			// The recovery itself gets its own try/catch:
			// none of RefundLock::acquire(), RefundStatus::transition(),
			// the logging calls, or send_refund_failed_email() may be
			// allowed to escape uncaught -- there is no outer catch left to
			// (mis)handle them any more, on purpose, so a throwable from in
			// here must be caught right here or it fatals the request just
			// like the defect this block exists to prevent.
			try {
				if ( \MHMRentiva\Admin\Payment\Core\RefundLock::acquire( $booking_id ) ) {
					try {
						$failed_recorded = \MHMRentiva\Admin\Payment\Core\RefundStatus::transition(
							$booking_id,
							\MHMRentiva\Admin\Payment\Core\RefundStatus::FAILED,
							array( 'reason' => 'post_commit_throwable' )
						);

						if ( ! $failed_recorded ) {
							// Matrix refused -- most
							// commonly because refund_status is still ''
							// (process_refund() never reached settle_refund()
							// at all, e.g. no money owed): matrix('')'s only
							// edges are to PENDING/NEEDS_REVIEW, never FAILED,
							// so this is an EXPECTED refusal on that shape,
							// not a bug -- but it must still be logged rather
							// than silently discarded, the same reasoning as
							// settle_refund()'s own PENDING-refusal guard
							// below.
							// Was error() + add() -- one call
							// now does both (booking-linked, LEVEL_ERROR).
							\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::error_linked(
								sprintf(
									/* translators: %s: the booking's current refund_status, which has no outgoing edge to FAILED. */
									__( "Post-commit FAILED status could not be recorded: current refund_status is '%s'. A post-commit cancellation problem occurred, but the refund status could not be updated to reflect it.", 'mhm-rentiva' ),
									\MHMRentiva\Admin\Payment\Core\RefundStatus::get( $booking_id )
								),
								$booking_id,
								array( 'reason' => 'post_commit_failed_not_recorded' ),
								\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::CATEGORY_SYSTEM
							);
						}
					} finally {
						\MHMRentiva\Admin\Payment\Core\RefundLock::release( $booking_id );
					}
				} else {
					// Lock refusal, previously silent.
					// Was error() + add(); merged.
					\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::error_linked(
						__( 'Refund lock refused while recording a post-commit failure. A post-commit cancellation problem occurred, but the refund lock could not be acquired to record it.', 'mhm-rentiva' ),
						$booking_id,
						array( 'reason' => 'lock_refused' ),
						\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::CATEGORY_SYSTEM
					);
				}

				// Was a standalone error() with no
				// booking_id (see the removed comment this method used to
				// carry about error() dropping the link); error_linked()
				// keeps this entry traceable like its siblings above.
				\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::error_linked(
					sprintf(
						/* translators: %s: the message thrown by the post-commit throwable this recovery is handling. */
						__( 'Post-commit failure cancelling booking: %s', 'mhm-rentiva' ),
						$e->getMessage()
					),
					$booking_id,
					array( 'error' => $e->getMessage() ),
					\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::CATEGORY_SYSTEM
				);

				// The operator e-mail on a full failure is gated on there
				// actually being money at stake: an unrelated post-commit throwable on a booking with
				// nothing owed must not tell the operator a refund is
				// missing when none was ever due.
				//
				// ownRefundable() is zeroed for a
				// mixed-currency booking, which is precisely the case where
				// money IS owed and a human IS needed -- without the
				// isMixedCurrency() disjunct this gate would silently drop
				// the operator e-mail for exactly the booking whose cancellation
				// must not close silently.
				$recovery_state = \MHMRentiva\Admin\Payment\Core\PaymentState::forBooking( $booking_id );

				if ( $recovery_state->ownRefundable() > 0 || $recovery_state->isMixedCurrency() ) {
					// Routed through send_refund_failed_email_once()
					// rather than the helper directly -- this branch and
					// settle_refund()'s PENDING-not-recorded refusal
					// both send this same e-mail on this same condition, and
					// both can fire in one cancel_booking() call.
					if ( ! self::send_refund_failed_email_once( $booking_id ) ) {
						// Was error() + add(), same pair and
						// same reasons as every other "the notification
						// itself may silently fail" branch in this codebase
						// (AutoCancel.php's send_refund_needs_review_email()
						// caller): a dropped bool here is a post-commit
						// problem nobody was told about.
						\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::error_linked(
							__( 'Refund-failed notification could not be sent. A post-commit cancellation problem occurred, but the operator notification e-mail could not be sent -- no one has been told.', 'mhm-rentiva' ),
							$booking_id,
							array( 'reason' => 'notification_failed' ),
							\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::CATEGORY_SYSTEM
						);
					}
				}
			} catch ( \Throwable $e2 ) {
				// The recovery itself failed -- recorded
				// like any other post-commit problem, never a WP_Error,
				// never left to propagate.
				$problems[] = $e2->getMessage();
			}
		}

		return array(
			'cancelled' => true,
			'problems'  => $problems,
		);
	}

	/**
	 * Check if booking can be cancelled based on deadline
	 *
	 * @param int $booking_id Booking ID
	 * @return true|\WP_Error True if can cancel, WP_Error if deadline passed
	 */
	public static function check_cancellation_deadline( int $booking_id ) {
		// A booking changed without the customer asking can be cancelled free
		// of charge past its own deadline (RemainingHold).
		if ( \MHMRentiva\Admin\Payment\Remaining\RemainingHold::free_cancel_open( $booking_id ) ) {
			return true;
		}

		$moment = CancellationWindow::for_booking( $booking_id );
		if ( is_wp_error( $moment ) ) {
			return $moment;
		}

		$deadline_hours = $moment['hours'];
		$now            = time();

		// Check if deadline has passed
		if ( $now > $moment['deadline'] ) {
			if ( CancellationWindow::has_base( $booking_id ) ) {
				return new \WP_Error( 'deadline_passed', self::missed_moment( $moment['deadline'] ) );
			}

			$hours_until_pickup = round( ( $moment['pickup'] - $now ) / 3600, 1 );

			return new \WP_Error(
				'deadline_passed',
				sprintf(
					/* translators: 1: required hours before pickup, 2: hours remaining until pickup. */
					_n(
						'Cancellation deadline has passed. Bookings must be cancelled at least %1$d hour before pickup. Only %2$.1f hours remaining.',
						'Cancellation deadline has passed. Bookings must be cancelled at least %1$d hours before pickup. Only %2$.1f hours remaining.',
						$deadline_hours,
						'mhm-rentiva'
					),
					$deadline_hours,
					max( 0, $hours_until_pickup )
				)
			);
		}

		return true;
	}

	/**
	 * The pickup time a booking's cancellation deadline counts from.
	 *
	 * One read order for every reader: `_mhmrentiva_start_time` (what the
	 * booking form and the manual booking screen write) -> `_mhmrentiva_pickup_time`
	 * -> `_mhmrentiva_booking_pickup_time` (legacy) -> 10:00. An empty or
	 * malformed value counts as missing. Reading only `_mhmrentiva_pickup_time`
	 * put a hand-entered 14:00 booking's deadline at 10:00.
	 *
	 * @return string `H:i`.
	 */
	public static function pickup_time_for( int $booking_id ): string {
		foreach ( array( '_mhmrentiva_start_time', '_mhmrentiva_pickup_time', '_mhmrentiva_booking_pickup_time' ) as $key ) {
			$time = CancellationWindow::pickup_time( (string) get_post_meta( $booking_id, $key, true ) );
			if ( null !== $time ) {
				return $time;
			}
		}

		return CancellationWindow::FALLBACK_PICKUP_TIME;
	}

	/**
	 * Free vehicle availability after cancellation
	 *
	 * @param int $booking_id Booking ID
	 * @return true|\WP_Error True on success, WP_Error on failure
	 */
	private static function free_vehicle_availability( int $booking_id ) {
		$vehicle_id   = (int) get_post_meta( $booking_id, '_mhmrentiva_vehicle_id', true );
		$pickup_date  = get_post_meta( $booking_id, '_mhmrentiva_pickup_date', true );
		$dropoff_date = get_post_meta( $booking_id, '_mhmrentiva_dropoff_date', true );

		if ( $vehicle_id === 0 || empty( $pickup_date ) || empty( $dropoff_date ) ) {
			return new \WP_Error(
				'invalid_booking_data',
				__( 'Invalid booking data for availability update.', 'mhm-rentiva' )
			);
		}

		// Get blocked dates
		$blocked_dates = get_post_meta( $vehicle_id, '_mhmrentiva_booking_blocked_dates', true );
		if ( ! is_array( $blocked_dates ) ) {
			$blocked_dates = array();
		}

		// Generate date range for this booking
		$start    = new \DateTime( $pickup_date );
		$end      = new \DateTime( $dropoff_date );
		$interval = new \DateInterval( 'P1D' );
		$period   = new \DatePeriod( $start, $interval, $end );

		// Remove dates from blocked list
		foreach ( $period as $date ) {
			$date_str = $date->format( 'Y-m-d' );
			$key      = array_search( $date_str, $blocked_dates );
			if ( $key !== false ) {
				unset( $blocked_dates[ $key ] );
			}
		}

		// Update vehicle meta
		update_post_meta( $vehicle_id, '_mhmrentiva_booking_blocked_dates', array_values( $blocked_dates ) );

		return true;
	}

	/**
	 * Will send_cancellation_email() send the admin copy? The same gates, read
	 * before the status change so it can own the admin's notice (G11b).
	 */
	private static function admin_copy_goes_out( int $booking_id ): bool {
		// Check if cancellation emails are enabled
		if ( ! SettingsCore::get( 'mhmrentiva_booking_send_confirmation_emails', '1' ) ) {
			return false;
		}

		// Unchanged gate: the admin copy has always gone out only for a
		// booking with a customer address on it.
		if ( empty( get_post_meta( $booking_id, '_mhmrentiva_customer_email', true ) ) ) {
			return false;
		}

		// Send copy to admin if admin notifications are enabled
		return '1' === SettingsCore::get( 'mhmrentiva_booking_admin_notifications', '1' );
	}

	/**
	 * Send the admin copy of a cancellation.
	 *
	 * This used to mail the customer too, with its own raw wp_mail() -- on top
	 * of the notice the status change sends, so every cancellation through
	 * this handler reached the customer twice, and switching the "Booking
	 * cancelled" template off left this one going out. The customer's notice
	 * now comes only from BookingNotifications (template `booking_cancelled`).
	 * The admin copy has its own body, written for the person running the
	 * site rather than the customer's greeting.
	 *
	 * @param int    $booking_id Booking ID
	 * @param string $reason Cancellation reason
	 * @param int    $user_id The user who cancelled; 0 for the system.
	 * @return bool True if the admin copy was sent, false otherwise
	 */
	private static function send_cancellation_email( int $booking_id, string $reason = '', int $user_id = 0 ): bool {
		if ( ! self::admin_copy_goes_out( $booking_id ) ) {
			return false;
		}

		$customer_email = get_post_meta( $booking_id, '_mhmrentiva_customer_email', true );

		$vehicle_id = (int) get_post_meta( $booking_id, '_mhmrentiva_vehicle_id', true );
		$booked     = BookingResources::label_of( $booking_id );
		$actor      = $user_id > 0 ? get_userdata( $user_id ) : false;

		$message = self::get_admin_cancellation_email_content(
			$booking_id,
			(string) get_post_meta( $booking_id, '_mhmrentiva_customer_name', true ),
			(string) $customer_email,
			$vehicle_id > 0 ? (string) get_the_title( $vehicle_id ) : $booked,
			(string) get_post_meta( $booking_id, '_mhmrentiva_pickup_date', true ),
			(string) get_post_meta( $booking_id, '_mhmrentiva_dropoff_date', true ),
			$reason,
			$actor ? (string) $actor->display_name : __( 'System', 'mhm-rentiva' ),
			'' !== $booked
		);

		$admin_email   = \MHMRentiva\Admin\Settings\Groups\EmailSettings::admin_delivery_address( 'booking' );
		$admin_subject = sprintf(
			/* translators: %d placeholder. */
			__( '[ADMIN] Booking Cancelled - #%d', 'mhm-rentiva' ),
			// The number the customer and every other email show.
			mhmrentiva_get_display_id( (int) $booking_id )
		);

		return wp_mail( $admin_email, $admin_subject, $message, array( 'Content-Type: text/html; charset=UTF-8' ) );
	}

	/**
	 * Body of the admin copy of a cancellation: who cancelled, which booking,
	 * the customer's contact details and a link to the booking in wp-admin.
	 *
	 * @param int    $booking_id     Booking ID
	 * @param string $customer_name  Customer name
	 * @param string $customer_email Customer e-mail
	 * @param string $vehicle_name   Vehicle name, or what was booked instead
	 * @param string $pickup_date    Pickup date
	 * @param string $dropoff_date   Dropoff date
	 * @param string $reason         Cancellation reason
	 * @param string $cancelled_by   Name of whoever cancelled
	 * @param bool   $is_service     Whether $vehicle_name names a service, not a vehicle
	 * @return string Email HTML content
	 */
	private static function get_admin_cancellation_email_content(
		int $booking_id,
		string $customer_name,
		string $customer_email,
		string $vehicle_name,
		string $pickup_date,
		string $dropoff_date,
		string $reason,
		string $cancelled_by,
		bool $is_service
	): string {
		$rows = array(
			array( __( 'Booking No:', 'mhm-rentiva' ), '#' . mhmrentiva_get_display_id( $booking_id ) ),
			array( __( 'Cancelled by:', 'mhm-rentiva' ), $cancelled_by ),
			array( __( 'Customer:', 'mhm-rentiva' ), $customer_name ),
			array( __( 'Email:', 'mhm-rentiva' ), $customer_email ),
			array( $is_service ? __( 'Booked service:', 'mhm-rentiva' ) : __( 'Vehicle:', 'mhm-rentiva' ), $vehicle_name ),
			array( __( 'Pickup Date:', 'mhm-rentiva' ), $pickup_date ),
			array( __( 'Dropoff Date:', 'mhm-rentiva' ), $dropoff_date ),
		);
		if ( '' !== $reason ) {
			$rows[] = array( __( 'Reason:', 'mhm-rentiva' ), $reason );
		}

		$link = get_edit_post_link( $booking_id, '' ) ?: admin_url( 'post.php?post=' . $booking_id . '&action=edit' );

		$html  = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body style="font-family: Arial, sans-serif; line-height: 1.6; color: #333;">';
		$html .= '<div style="max-width: 600px; margin: 0 auto; padding: 20px;">';
		$html .= '<p>' . esc_html__( 'A booking has been cancelled.', 'mhm-rentiva' ) . '</p>';
		$html .= '<h2 style="color: #555; border-bottom: 2px solid #eee; padding-bottom: 10px;">' . esc_html__( 'Booking Cancelled', 'mhm-rentiva' ) . '</h2>';
		$html .= '<table style="width: 100%; border-collapse: collapse; margin-bottom: 20px;">';
		foreach ( $rows as $row ) {
			$html .= '<tr><td style="padding: 10px 0; border-bottom: 1px solid #eee; color: #777; width: 40%;"><strong>' . esc_html( $row[0] ) . '</strong></td>';
			$html .= '<td style="padding: 10px 0; border-bottom: 1px solid #eee; text-align: right;">' . esc_html( $row[1] ) . '</td></tr>';
		}
		$html .= '</table>';
		$html .= '<div style="text-align: center; margin-top: 20px;"><a href="' . esc_url( $link ) . '" style="display: inline-block; background: #007bff; color: white; padding: 12px 24px; text-decoration: none; border-radius: 6px;">' . esc_html__( 'View Booking', 'mhm-rentiva' ) . '</a></div>';
		$html .= '</div></body></html>';

		return $html;
	}

	/**
	 * Sends the operator's refund-failed notification at most ONCE per
	 * booking per request. Wraps
	 * NotificationHelper::send_refund_failed_email() so the two independent
	 * branches that both decide to send it (settle_refund()'s
	 * PENDING-not-recorded refusal, and cancel_booking()'s own post-commit
	 * recovery block) cannot both succeed and land two identical e-mails
	 * for one cancellation -- see $refund_failed_email_sent's own docblock.
	 *
	 * Marks "sent" only on an actual successful send, deliberately: if the
	 * first attempt fails (a bad admin_email, a mail transport hiccup), a
	 * later independent branch retrying is a second CHANCE, not a second
	 * DELIVERED e-mail -- wp_mail() succeeding twice for one cancellation
	 * is the concrete thing this method makes impossible, not a second
	 * attempt after the first one never went anywhere.
	 *
	 * Considered moving the send itself outside settle_refund()'s
	 * RefundLock instead (the lock is released via `finally` before
	 * settle_refund() returns to process_refund(), so the caller already
	 * runs unlocked): rejected because settle_refund()
	 * returns a bare string for TWO different refusals (this one, the
	 * PENDING-not-recorded; and the FAILED-not-recorded, which must
	 * NOT send this e-mail), and telling them apart from process_refund()
	 * would mean widening the return contract -- a larger change than a
	 * duplicate-send bug calls for. The dedupe flag removes the double-send
	 * outright; the lock is still held a little longer on this one rare
	 * refusal path, not the common success path, which is accepted here
	 * rather than fixed.
	 */
	private static function send_refund_failed_email_once( int $booking_id ): bool {
		if ( ! empty( self::$refund_failed_email_sent[ $booking_id ] ) ) {
			return true;
		}

		$sent = \MHMRentiva\Helpers\NotificationHelper::send_refund_failed_email( $booking_id );

		if ( $sent ) {
			self::$refund_failed_email_sent[ $booking_id ] = true;
		}

		return $sent;
	}

	/**
	 * The money step of a cancellation.
	 *
	 * @param int    $booking_id Booking ID
	 * @param int    $user_id    The actor. There is no $system leg any more --
	 *                           no unattended path moves money at
	 *                           all, so an unattributed 0 actor is refused
	 *                           here regardless of how cancel_booking() was
	 *                           called (see MoneyAuthorization).
	 * @param string $reason     Cancellation reason, carried into the refund record
	 * @return string|null Null when nothing about the refund step itself
	 *                      needs to be surfaced to the caller (a refund
	 *                      actually completed, none was owed, or a
	 *                      pre-existing failure was already logged by
	 *                      settle_refund() through its own channel). A
	 *                      string when settle_refund() could not even
	 *                      record that a refund attempt started -- returned,
	 *                      not thrown, so cancel_booking()
	 *                      can add it to 'problems' AND still go on to fire
	 *                      mhmrentiva_booking_cancelled, which a throw here
	 *                      used to skip.
	 */
	private static function process_refund( int $booking_id, int $user_id, string $reason = '', string $surface = '' ): ?string {
		if ( ! \MHMRentiva\Admin\Payment\Core\MoneyAuthorization::mayMoveMoney( $booking_id, $user_id, 'refund' ) ) {
			\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::add(
				array(
					'gateway'    => 'cancellation',
					'action'     => 'refund',
					'status'     => 'error',
					'booking_id' => $booking_id,
					'message'    => __( 'Refund not attempted: the cancellation was not attributed to a user allowed to move money.', 'mhm-rentiva' ),
				)
			);

			return null;
		}

		$payment_status = (string) get_post_meta( $booking_id, '_mhmrentiva_payment_status', true );

		// The entry condition is the balance, not the status string. 'paid' is
		// kept as an OR rather than replaced: a booking whose meta claims a
		// payment no channel can see is a legacy shape, and narrowing the
		// extension point would take mhmrentiva_process_refund away from
		// integrators who fire on exactly that claim. It closes as
		// not_required below instead.
		//
		// isMixedCurrency() is ALSO an OR here, deliberately. paid()
		// is zeroed for a mixed-currency booking, so without this
		// disjunct a mixed booking whose payment_status meta is not
		// 'paid'/'partially_refunded' would never reach settle_refund() at
		// all -- and settle_refund()'s own mixed-currency guard, which is
		// what routes the booking to needs_review instead of a silent
		// not_required close, would never run.
		$payment_state = \MHMRentiva\Admin\Payment\Core\PaymentState::forBooking( $booking_id );

		$has_money = $payment_state->paid() > 0
			|| $payment_state->isMixedCurrency()
			|| in_array( $payment_status, array( 'paid', 'partially_refunded' ), true );

		if ( ! $has_money ) {
			return null;
		}

		$payment_gateway = (string) get_post_meta( $booking_id, '_mhmrentiva_payment_gateway', true );

		// Not part of the status machine -- audit metadata about the request
		// itself, not a state RefundStatus's matrix governs -- so it is
		// written here and does not need the lock settle_refund() is about to
		// take for the actual status write.
		update_post_meta( $booking_id, '_mhmrentiva_refund_requested_at', current_time( 'mysql' ) );
		update_post_meta( $booking_id, '_mhmrentiva_refund_requested_by', $user_id );

		// The surface travels from whoever asked for the cancellation, because
		// only they know it: the contract names five surfaces and they
		// describe where the ACTION came from, not which layer is executing it.
		// This used to pass the literal 'cancellation_handler' -- a layer name,
		// not one of the five -- which reached every refund_status_changed
		// listener as a value the contract does not define.
		return self::settle_refund( $booking_id, $reason, $user_id, $payment_gateway, $surface );
	}

	/**
	 * The settlement steps of the refund sequence, including the pending write
	 * and the integrator hook, both of which run inside the lock.
	 *
	 * RefundStatus::transition() refuses to write without the lock held, so
	 * the pending marker has to be set AFTER acquire(), not before it --
	 * writing it earlier (as this method used to, via process_refund()) meant
	 * it silently never landed, and every later transition then looked like it
	 * started from the empty string.
	 *
	 * Two different resolutions of PaymentState appear below, deliberately:
	 * the first, before the hook, feeds the mixed-currency guard,
	 * which needs to see the booking's currency shape before pending is even
	 * written. The second, after the hook, is what THIS method's own decision
	 * uses -- an integrator that made its own refund in mhmrentiva_process_refund
	 * has already lowered the balance, and deciding from the pre-hook snapshot
	 * would refund the same money twice.
	 *
	 * A balance of zero is not one fact but two, and they are recorded
	 * differently: money was taken and is no longer refundable through us
	 * (completed_externally -- including a refund made before this
	 * cancellation), or no money was ever taken (not_required). Collapsing them
	 * would hide a real transfer from the audit trail.
	 *
	 * @return string|null Null when nothing about the refund step needs
	 *                      surfacing to the caller: money moved, none was
	 *                      owed, or a failure is already visible through
	 *                      refund_status itself (the three surfaces that
	 *                      call this class check `RefundStatus::FAILED ===
	 *                      RefundStatus::get(...)` themselves). A string on
	 *                      every other early return: the PENDING transition
	 *                      itself could not be recorded,
	 *                      this booking's payment is split across
	 *                      currencies, the FAILED transition could
	 *                      not be recorded because the matrix genuinely
	 *                      refused it for another reason,
	 *                      or finish() had already written partial_failure
	 *                      for this exact failure
	 *                      (partial_failure has no matrix edge to failed,
	 *                      but IS a real failure the surfaces' `FAILED ===`
	 *                      check cannot see on its own). All of these return
	 *                      the refusal message as a VALUE rather than
	 *                      throwing it -- a throw here
	 *                      used to unwind past process_refund()'s return in
	 *                      cancel_booking(), skipping the public
	 *                      mhmrentiva_booking_cancelled action entirely (a
	 *                      live Pro consumer:
	 *                      VendorCancellationDateBlocker::maybe_block_dates())
	 *                      even though the cancellation itself had already
	 *                      committed and needed that hook to run regardless
	 *                      of what happened to the refund.
	 */
	private static function settle_refund( int $booking_id, string $reason, int $user_id, string $payment_gateway, string $surface ): ?string {
		if ( ! \MHMRentiva\Admin\Payment\Core\RefundLock::acquire( $booking_id ) ) {
			// The lock refusal branch: no lock, no operation, and no status
			// write either. RefundStatus::transition() refuses to write
			// without the lock held (its own isHeld() guard) -- a request
			// that never held it has no standing to describe the booking's
			// refund state; only the actual holder does. Reaching FAILED
			// from here would mean two writers can disagree about this
			// booking's status, exactly the class of defect the single
			// lock-holding writer exists to prevent. _mhmrentiva_refund_status is left untouched: '' if
			// this is the booking's first attempt, or whatever terminal
			// value the actual holder already wrote if it finished first.
			//
			// The refusal is not silent even though the meta stays
			// untouched: logged here, with the actor, so a stale/orphaned
			// lock does not produce a cancellation whose refund was refused
			// and which nothing records.
			//
			// error(), not warning(): AdvancedLogger::should_skip_log()
			// compares against mhmrentiva_log_level, which defaults to
			// 'error' on every install (LogsSettings.php, SettingsSanitizer.php)
			// -- a 'warning'-level call is silently dropped under that
			// default, which is exactly the "nothing records it" failure
			// this call exists to prevent. Verified empirically: the
			// intended assertion in CancellationInitiatesRefundTest found no
			// log post until this was switched from warning() to error().
			// Was error() + add(), merged into one call.
			// The message no longer asserts a cause
			// RefundLock::acquire() cannot actually tell apart -- a lock
			// refusal means either a genuinely running refund OR a lock a
			// dead request left behind that has not hit RefundLock's own
			// TTL yet (up to 5 minutes), and "another refund is already
			// running" stated the first as fact regardless of which it was.
			\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::error_linked(
				sprintf(
					/* translators: 1: booking id, 2: the user id attempting the refund. */
					__( "Refund lock refused for booking #%1\$d (actor #%2\$d): another refund attempt holds this booking's lock -- refund not attempted.", 'mhm-rentiva' ),
					$booking_id,
					$user_id
				),
				$booking_id,
				array( 'reason' => 'lock_refused' ),
				\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::CATEGORY_SYSTEM
			);

			return null;
		}

		try {
			// Freshness first (RefundStatus::transition does this too, but the
			// mixed-currency read below is not a transition).
			wp_cache_delete( $booking_id, 'post_meta' );

			$state = \MHMRentiva\Admin\Payment\Core\PaymentState::forBooking( $booking_id );

			// BEFORE pending and before every zero-balance
			// branch, because ownRefundable() returns the same 0 for "mixed
			// currency" and "nothing to refund" -- and closing a mixed-currency
			// booking as not_required is exactly the silent close this guard
			// exists to prevent.
			if ( $state->isMixedCurrency() ) {
				// Before pending, deliberately: the matrix has no
				// pending -> needs_review edge, and adding one would grow the
				// machine for a case that never starts an operation at all.
				// '' -> needs_review is already an edge, so this lands
				// cleanly -- verified against RefundStatus::matrix(): this call
				// sits inside RefundLock's own try block, after acquire() above
				// already succeeded, so
				// RefundStatus::transition()'s isHeld() guard is satisfied.
				//
				// Mirrors AutoCancel::cancel_booking_with_orders()'s own
				// park branch (the sibling pattern): the notification
				// is only attempted once the transition itself is recorded,
				// and its bool is never discarded -- a dropped notification
				// here would leave a mixed-currency booking parked in
				// needs_review with no one told it is holding money across
				// more than one currency.
				$mixed_currency_recorded = \MHMRentiva\Admin\Payment\Core\RefundStatus::transition(
					$booking_id,
					\MHMRentiva\Admin\Payment\Core\RefundStatus::NEEDS_REVIEW,
					array(
						'reason'  => 'mixed_currency',
						'surface' => $surface,
					)
				);

				if ( $mixed_currency_recorded ) {
					// NOT send_refund_needs_review_email().
					// That helper's wording is AutoCancel's own -- "left it
					// alone, did not cancel the booking" and "AutoCancel
					// found" are both FALSE on this path (the booking IS
					// cancelled; auto-cancel was never involved) -- and it
					// prints Money::toMajor($state->paid()), which is
					// exactly the meaningless-if-summed figure
					// isMixedCurrency() exists to warn against.
					// send_refund_mixed_currency_review_email() tells this
					// path's own true story and prints no amount at all.
					if ( ! \MHMRentiva\Helpers\NotificationHelper::send_refund_mixed_currency_review_email( $booking_id ) ) {
						\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::error_linked(
							sprintf(
								/* translators: %d: booking id. */
								__( 'Mixed-currency refund review notification could not be sent for booking #%d: the booking is parked in needs_review, but no one has been told it is holding money across more than one currency.', 'mhm-rentiva' ),
								$booking_id
							),
							$booking_id,
							array(
								'surface' => $surface,
								'reason'  => 'notification_failed',
							),
							\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::CATEGORY_SYSTEM
						);
					}
				} else {
					// Returning silently here would discard the refusal. The
					// matrix refusing NEEDS_REVIEW means this booking's CURRENT
					// refund_status has no outgoing edge to
					// it from here -- e.g. a concurrent request already moved
					// it to pending/failed/a terminal value, or this is a
					// second cancellation attempt on a booking already
					// parked. Mirrors RefundReview::park_locked()'s
					// own matrix-refusal log and
					// this same method's PENDING-not-recorded branch twenty
					// lines below -- neither of those is allowed to discard
					// a refusal, so this one may not either.
					\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::error_linked(
						sprintf(
							/* translators: 1: booking id, 2: the booking's current refund_status, which has no outgoing edge to needs_review. */
							__( "Mixed-currency NEEDS_REVIEW could not be recorded for booking #%1\$d: current refund_status is '%2\$s'.", 'mhm-rentiva' ),
							$booking_id,
							\MHMRentiva\Admin\Payment\Core\RefundStatus::get( $booking_id )
						),
						$booking_id,
						array(
							'surface' => $surface,
							'reason'  => 'mixed_currency_not_recorded',
						),
						\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::CATEGORY_SYSTEM
					);
				}

				// settle_refund()'s contract is ?string, not bool -- null means
				// "nothing to surface", a non-empty string is a problem
				// cancel_booking() appends to 'problems'. None of the three
				// AJAX surfaces actually display this text (each emits its own fixed
				// sentence once 'problems' is non-empty) -- the BEHAVIOURAL
				// half still matters (a non-null return flips which sentence
				// a surface shows), so this still returns a real string
				// rather than a bare false the caller cannot act on, even
				// though the string itself has no display path today.
				return __( "Refund not attempted: this booking's payment is split across more than one currency and cannot be totalled automatically. It has been flagged for manual review.", 'mhm-rentiva' );
			}

			// Before pending, for the same reason as the currency guard above:
			// a booking whose share of a shared order is not certain is parked
			// for a human (needs_review is reachable from the empty status only)
			// and nothing is refunded. The cancellation itself has committed
			// already. One that waits for review already stays there, unless its
			// own "Cancel and start the refund" button asked.
			$unattributable = \MHMRentiva\Admin\Payment\Refunds\Service::refuseUnattributable( $booking_id, $surface, 'review_action' === $surface );
			if ( null !== $unattributable ) {
				return $unattributable->get_error_message();
			}

			$pending_recorded = \MHMRentiva\Admin\Payment\Core\RefundStatus::transition( $booking_id, \MHMRentiva\Admin\Payment\Core\RefundStatus::PENDING, array( 'surface' => $surface ) );

			if ( ! $pending_recorded ) {
				// The matrix refused: this booking's CURRENT refund_status
				// has no outgoing edge to PENDING -- e.g. a concurrent
				// review_dismiss() already closed it as not_required, or
				// another request already finished the whole refund and
				// reached a terminal status of its own. Before this guard,
				// the return value was discarded and this method pressed on
				// into the money step regardless: money would move while
				// _mhmrentiva_refund_status stayed at whatever terminal
				// value it already held, silently disagreeing with what
				// just happened. If nothing recorded that a refund attempt
				// even started, the money step has no terminal status left
				// to land in, so it must not run at all -- the single-writer
				// discipline this class exists for (RefundStatus's own
				// docblock).
				// Was error() + add(), merged into one call.
				\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::error_linked(
					sprintf(
						/* translators: 1: the surface that attempted this refund, 2: the booking's current refund_status, which has no outgoing edge to PENDING. */
						__( "Refund PENDING could not be recorded (surface: %1\$s): current refund_status is '%2\$s'. Refund not attempted: this booking's refund status changed before the refund could start.", 'mhm-rentiva' ),
						$surface,
						\MHMRentiva\Admin\Payment\Core\RefundStatus::get( $booking_id )
					),
					$booking_id,
					array(
						'surface' => $surface,
						'reason'  => 'pending_not_recorded',
					),
					\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::CATEGORY_SYSTEM
				);

				// A throw here would land in cancel_booking()'s post-commit
				// recovery block, which sends the operator
				// send_refund_failed_email() whenever ownRefundable() > 0. This
				// refusal is a returned value instead, precisely so it does
				// not skip do_action('mhmrentiva_booking_cancelled', ...) --
				// but that also means it never reaches that recovery block,
				// so without a send here only the customer, reading
				// 'problems' below, would ever learn money was still owed on
				// a terminal refund_status. The e-mail is therefore sent here
				// directly, on the same condition the recovery block uses. $state is
				// still the fresh pre-hook snapshot read a few lines above --
				// nothing between there and here can have changed it, since
				// this branch returns before the hook ever fires.
				//
				// Because this branch RETURNS rather than
				// throws, execution still reaches do_action() below and, if
				// a LATER listener on it throws, cancel_booking()'s own
				// post-commit recovery block -- which checks this identical
				// ownRefundable() > 0 condition -- would send the SAME e-mail
				// again. send_refund_failed_email_once() makes that
				// impossible rather than merely unlikely.
				if ( $state->ownRefundable() > 0 ) {
					if ( ! self::send_refund_failed_email_once( $booking_id ) ) {
						\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::error_linked(
							__( 'Refund-failed notification could not be sent for a refused PENDING transition -- no one has been told.', 'mhm-rentiva' ),
							$booking_id,
							array(
								'surface' => $surface,
								'reason'  => 'notification_failed',
							),
							\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::CATEGORY_SYSTEM
						);
					}
				}

				// RETURNED as a value, not thrown. A throw here would report
				// the refusal but also unwind past process_refund()'s own return
				// inside cancel_booking()'s try -- skipping do_action(
				// 'mhmrentiva_booking_cancelled', ... )
				// entirely, even though the cancellation itself had already
				// committed and other listeners (Pro's
				// VendorCancellationDateBlocker::maybe_block_dates() among
				// them) still need to run regardless of what happened to the
				// refund. Returning lets the caller decide what to do with
				// the refusal -- add it to 'problems' -- without aborting
				// anything that comes after it. finally below still
				// releases the lock.
				return __( "Refund not attempted: this booking's refund status changed before the refund could start.", 'mhm-rentiva' );
			}

			// The integrator hook runs INSIDE the lock. Its
			// stated purpose -- a refund the listener makes is visible to the
			// decision below -- is satisfied equally here, and outside the lock
			// two concurrent requests could run two listeners at once while the
			// mutex taken afterwards serialised nothing.
			try {
				do_action( 'mhmrentiva_process_refund', $booking_id, $payment_gateway, $user_id );
			} catch ( \Throwable $e ) {
				// Was error() + add() -- error() alone used
				// to drop this entry's booking linkage (AdvancedLogger::error()
				// takes no booking_id and never passes one to log(), which
				// only writes _mhmrentiva_log_booking_id when
				// $args['booking_id'] is set, the meta the admin Logs list
				// table's Booking column reads), and add() was kept
				// alongside it purely to supply that link. One call now
				// does both.
				\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::error_linked(
					sprintf(
						/* translators: %s: the message thrown by a mhmrentiva_process_refund listener. */
						__( 'A mhmrentiva_process_refund listener failed: %s', 'mhm-rentiva' ),
						$e->getMessage()
					),
					$booking_id,
					array( 'error' => $e->getMessage() ),
					\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::CATEGORY_SYSTEM
				);
			}

			// Resolved again, deliberately: $state above is the pre-hook
			// snapshot the mixed-currency guard needs. This decision
			// must not reuse it -- see the method docblock.
			wp_cache_delete( $booking_id, 'post_meta' );
			$state = \MHMRentiva\Admin\Payment\Core\PaymentState::forBooking( $booking_id );

			// The booking's own share: a shared order still holds the others' money.
			if ( $state->ownRefundable() <= 0 ) {
				$externally_refunded = $state->ownPaid() > 0;

				\MHMRentiva\Admin\Payment\Core\RefundStatus::transition(
					$booking_id,
					$externally_refunded ? \MHMRentiva\Admin\Payment\Core\RefundStatus::COMPLETED_EXTERNALLY : \MHMRentiva\Admin\Payment\Core\RefundStatus::NOT_REQUIRED,
					array( 'surface' => $surface )
				);

				return null;
			}

			$result = \MHMRentiva\Admin\Payment\Refunds\Service::processFullRefund( $booking_id, $reason, $user_id, $surface );

			// The unattributable refusal was asked before pending above; this
			// only meets a booking that became so in between. Nothing moved, so
			// the pending marker closes as failed rather than standing.
			if ( is_wp_error( $result ) ) {
				\MHMRentiva\Admin\Payment\Core\RefundStatus::transition(
					$booking_id,
					\MHMRentiva\Admin\Payment\Core\RefundStatus::FAILED,
					array(
						'reason'  => $result->get_error_code(),
						'surface' => $surface,
					)
				);

				return $result->get_error_message();
			}

			$success = '1' === ( $result['mhmrentiva_refund'] ?? '0' );

			// processFullRefund() returns early -- before finish() -- when
			// RefundValidator refuses the request (empty/pending/failed/refunded
			// payment status). That early return now closes
			// its own pending marker and logs the refusal's own words
			// (Service::closeRefusedByValidator()), because withLock() raises
			// the marker for direct callers too and those had no second layer
			// to clean up after them. So on the validator path this call finds
			// FAILED already standing and the else branch's first case
			// ("finish() already wrote FAILED") ends the work -- this block
			// stays as the guard for a FAILED write Service could not land at
			// all. RefundStatus's own
			// matrix is the guard now, in place of the read-back this used to
			// do by hand: 'failed' is reachable only from 'pending', so a
			// finish() that already wrote a terminal status (completed/failed/
			// partial_failure) cannot be overwritten by this call, and
			// transition()'s return value says whether this call was the one
			// that actually recorded something.
			if ( ! $success ) {
				$recorded = \MHMRentiva\Admin\Payment\Core\RefundStatus::transition( $booking_id, \MHMRentiva\Admin\Payment\Core\RefundStatus::FAILED, array( 'reason' => 'validator_refused' ) );

				if ( $recorded ) {
					// Was add() -- the only remaining place
					// in this if/else pair still logging through the
					// deprecated API while its own `else` sibling already uses
					// error_linked(). Converged onto the same call so one
					// if/else does not log through two different
					// mechanisms, one of them deprecated.
					\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::error_linked(
						$result['mhmrentiva_refund_msg'] ?? '',
						$booking_id,
						array( 'reason' => 'validator_refused' ),
						\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::CATEGORY_SYSTEM
					);
				} else {
					// transition() to FAILED returns
					// false for TWO unrelated reasons, and this branch used
					// to treat them as one. Reason one is the genuine race:
					// something else moved
					// refund_status to an unrelated terminal value between
					// the PENDING write above and this point. Reason two is
					// not a race at all -- Service::finish() (inside
					// processFullRefund(), a few lines above, in this SAME
					// request) already wrote this exact gateway failure as
					// FAILED or PARTIAL_FAILURE itself, so this attempt to
					// ALSO write FAILED was always going to be refused:
					// either $from === $to (finish() wrote FAILED, refunded
					// === 0) or partial_failure's only matrix edge leads back
					// to pending, never to failed (finish() wrote
					// PARTIAL_FAILURE, refunded > 0). Logging "could not be
					// recorded" and returning "status changed before the
					// failure could be recorded" for reason two is false on
					// its face -- for the $from === $to case it is also
					// self-contradicting, naming 'failed' as both the status
					// that could not be recorded and the value already
					// standing.
					$post_finish_status = \MHMRentiva\Admin\Payment\Core\RefundStatus::get( $booking_id );

					if ( \MHMRentiva\Admin\Payment\Core\RefundStatus::FAILED === $post_finish_status ) {
						// Nothing is wrong, and nothing new needs recording:
						// finish() already wrote FAILED for this exact
						// failure. All three surfaces read refund_status
						// themselves (`RefundStatus::FAILED ===
						// RefundStatus::get(...)`, DepositManagementAjax.php
						// :303/:684, AccountController.php:1157) alongside
						// 'problems', so they already see this failure
						// without help from a 'problems' entry here -- same
						// as the $recorded === true branch above, which
						// relies on the same fact.
						return null;
					}

					if ( \MHMRentiva\Admin\Payment\Core\RefundStatus::PARTIAL_FAILURE === $post_finish_status ) {
						// Also nothing wrong -- but unlike plain FAILED,
						// partial_failure is NOT what the three surfaces'
						// `FAILED ===` check looks for, so this case DOES
						// still need a 'problems' entry, or the fact that
						// only part of the money went back reaches nobody.
						// $result['mhmrentiva_refund_msg'] already carries
						// finish()'s own true accounting of what happened
						// (the "%1$s was already refunded before this
						// failed: %2$s" message, Service.php's finish()) --
						// reused rather than composing a second, competing
						// description of the same event.
						return $result['mhmrentiva_refund_msg']
							?? __( 'Refund partially failed; the rest did not go back.', 'mhm-rentiva' );
					}

					// The real race: the matrix
					// refused the FAILED write for a reason OTHER than
					// finish() having already recorded this exact failure --
					// e.g. a mhmrentiva_process_refund listener moved
					// refund_status to an unrelated terminal value (without
					// actually resolving the balance) between the PENDING
					// write above and this point. This branch must not do
					// nothing: without a log, and without $success's own
					// failure reaching 'problems', all
					// three AJAX surfaces would keep reading "cancelled
					// successfully" while the money never moved and nothing
					// anywhere said a refund had even been attempted here.
					\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::error_linked(
						sprintf(
							/* translators: %s: the booking's current refund_status, which has no outgoing edge to FAILED. */
							__( "Refund FAILED status could not be recorded: current refund_status is '%s'.", 'mhm-rentiva' ),
							$post_finish_status
						),
						$booking_id,
						array( 'reason' => 'failed_not_recorded' ),
						\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::CATEGORY_SYSTEM
					);

					return __( "Refund failed, but this booking's refund status changed before the failure could be recorded.", 'mhm-rentiva' );
				}
			}

			// $success already drove the FAILED transition and its log entry
			// above. A validator refusal here is read back from
			// _mhmrentiva_refund_status by every consumer that cares (the
			// AJAX surfaces' FAILED check), so it does not also need a
			// 'problems' entry; only the PENDING-not-recorded refusal above,
			// and the $recorded === false branch just above, do.
			return null;
		} finally {
			\MHMRentiva\Admin\Payment\Core\RefundLock::release( $booking_id );
			// Staff may have given the rest back from the order's screen while
			// the record was locked here.
			\MHMRentiva\Admin\Payment\Refunds\Service::settleOutside( $booking_id );
		}
	}

	/**
	 * Check if user can cancel booking
	 *
	 * @param int $booking_id Booking ID
	 * @param int $user_id User ID (0 for current user)
	 * @return bool True if can cancel, false otherwise
	 */
	/**
	 * The account a booking belongs to.
	 *
	 * Both call sites used to read `_mhmrentiva_customer_id` directly. Nothing in
	 * either edition has ever written that key: every writer uses
	 * `_mhmrentiva_customer_user_id`, and so does every other reader
	 * (AccountController::can_access_receipt(), the receipt handlers,
	 * RemainingPaymentHandler). The read returned '' -> 0, matched no real user,
	 * and customer self-cancellation was refused for everyone -- a feature that
	 * had never worked rather than a hole, since it failed closed.
	 *
	 * That key is NOT read as a fallback. Ownership is an authorization answer,
	 * and reading it from a shape no writer produces hands ownership to anything
	 * that can put the key there by another route -- an import, a sibling plugin,
	 * a hand-edited row -- with no writer of ours to audit against. The usual
	 * argument for a legacy fallback is existing data, and there is none:
	 * measured on 2026-08-16 the key had zero writers in the tree, no migration
	 * step, and zero rows in the database.
	 *
	 * This conclusion is pinned in
	 * CancellationOwnershipTest::test_the_gate_reads_the_key_that_is_actually_written().
	 */
	private static function resolve_booking_customer_id( int $booking_id ): int {
		return (int) get_post_meta( $booking_id, '_mhmrentiva_customer_user_id', true );
	}

	public static function user_can_cancel( int $booking_id, int $user_id = 0 ): bool {
		if ( $user_id === 0 ) {
			$user_id = get_current_user_id();
		}

		// Admins can always cancel. Asks the $user_id argument, not the
		// ambient request -- this was the same defect
		// class MoneyAuthorization exists to remove one method below,
		// reached from the UI-gate side instead of the money side. The
		// single production caller (templates/account/booking-detail.php)
		// never passes an explicit actor, so $user_id is always the current
		// user there and this changes nothing for it; it matters the moment
		// any caller asks on another actor's behalf.
		if ( user_can( $user_id, 'manage_options' ) ) {
			return true;
		}

		// Check if user owns the booking.
		//
		// Ownership has to be an identity, not the absence of one: a booking
		// with no owner meta resolves to 0 and a logged-out visitor is also 0,
		// so a bare `!==` let two zeros stand in for a match and the ownership
		// question was never asked. Both sides must name a real user first.
		$booking_customer_id = self::resolve_booking_customer_id( $booking_id );
		if ( $booking_customer_id <= 0 || $user_id <= 0 || $booking_customer_id !== $user_id ) {
			return false;
		}

		// Check status
		$current_status = Status::get( $booking_id );
		if ( in_array( $current_status, array( Status::CANCELLED, Status::COMPLETED, Status::REFUNDED ), true ) ) {
			return false;
		}

		// Check deadline
		$deadline_check = self::check_cancellation_deadline( $booking_id );

		return ! is_wp_error( $deadline_check );
	}

	/** The refusal of a booking whose deadline has a base of its own. */
	private static function missed_moment( int $deadline ): string {
		return sprintf(
			/* translators: %s: the date and time until which cancellation was free. */
			__( 'The time to cancel has passed. This booking could be cancelled until %s.', 'mhm-rentiva' ),
			wp_date( 'Y-m-d H:i', $deadline )
		);
	}

	/**
	 * Get cancellation deadline info for display
	 *
	 * Same deadline as check_cancellation_deadline() (CancellationWindow::for_booking()).
	 * `deadline_ts` (Unix timestamp, null when unknown) was added in 6.4.0;
	 * the other keys are unchanged.
	 *
	 * @param int $booking_id Booking ID
	 * @return array{can_cancel: bool, deadline: string, deadline_ts: ?int, hours_remaining: float, message: string}
	 */
	public static function get_cancellation_info( int $booking_id ): array {
		$moment = CancellationWindow::for_booking( $booking_id );

		if ( is_wp_error( $moment ) ) {
			return array(
				'can_cancel'      => false,
				'deadline'        => '',
				'deadline_ts'     => null,
				'hours_remaining' => 0,
				'message'         => 'invalid_booking_data' === $moment->get_error_code()
					? __( 'Invalid booking data.', 'mhm-rentiva' )
					: __( 'Invalid pickup date/time format.', 'mhm-rentiva' ),
			);
		}

		$deadline_hours  = $moment['hours'];
		$hours_remaining = ( $moment['deadline'] - time() ) / 3600;
		$can_cancel      = $hours_remaining >= 0;
		$deadline_local  = wp_date( 'Y-m-d H:i', $moment['deadline'] );

		// Past its own deadline, and open again through a hold (see
		// check_cancellation_deadline()).
		if ( ! $can_cancel && \MHMRentiva\Admin\Payment\Remaining\RemainingHold::free_cancel_open( $booking_id ) ) {
			return array(
				'can_cancel'      => true,
				'deadline'        => (string) $deadline_local,
				'deadline_ts'     => $moment['deadline'],
				'hours_remaining' => round( $hours_remaining, 1 ),
				'message'         => __( 'This booking was changed by us, so you can cancel it free of charge.', 'mhm-rentiva' ),
			);
		}

		if ( CancellationWindow::has_base( $booking_id ) ) {
			$message = $can_cancel
				/* translators: %s: the deadline date and time. */
				? sprintf( __( 'You can cancel until %s.', 'mhm-rentiva' ), $deadline_local )
				: self::missed_moment( $moment['deadline'] );
		} elseif ( $can_cancel ) {
			$message = sprintf(
				/* translators: 1: the deadline date and time; 2: how many hours before pickup that is. */
				_n(
					'You can cancel until %1$s (%2$d hour before pickup)',
					'You can cancel until %1$s (%2$d hours before pickup)',
					$deadline_hours,
					'mhm-rentiva'
				),
				$deadline_local,
				$deadline_hours
			);
		} else {
			$message = sprintf(
				/* translators: %d: how many hours before pickup a booking must be cancelled. */
				_n(
					'Cancellation deadline has passed. Bookings must be cancelled at least %d hour before pickup.',
					'Cancellation deadline has passed. Bookings must be cancelled at least %d hours before pickup.',
					$deadline_hours,
					'mhm-rentiva'
				),
				$deadline_hours
			);
		}

		return array(
			'can_cancel'      => $can_cancel,
			'deadline'        => (string) $deadline_local,
			'deadline_ts'     => $moment['deadline'],
			'hours_remaining' => round( $hours_remaining, 1 ),
			'message'         => $message,
		);
	}
}
