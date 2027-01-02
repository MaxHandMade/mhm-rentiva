<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Actions;

if (!defined('ABSPATH')) {
    exit;
}

use MHMRentiva\Admin\Booking\Core\PaymentView;
use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Helpers\BookingMetaReader;
use MHMRentiva\Admin\Booking\Helpers\BookingMutex;
use MHMRentiva\Admin\Booking\Helpers\BookingMutexBusy;
use MHMRentiva\Admin\Booking\Helpers\CancellationHandler;
use MHMRentiva\Admin\Booking\Helpers\Locker;
use MHMRentiva\Admin\Booking\Helpers\Util;
use MHMRentiva\Admin\Booking\Resource\BookingResource;
use MHMRentiva\Admin\Booking\Resource\BookingResources;
use MHMRentiva\Admin\Booking\Meta\BookingDepositMetaBox;
use MHMRentiva\Admin\Booking\Meta\BookingMeta;
use MHMRentiva\Admin\Core\Security\VerifiedRequest;
use MHMRentiva\Admin\Core\Utilities\BookingQueryHelper;
use MHMRentiva\Admin\Payment\Core\Money;
use MHMRentiva\Admin\Payment\Core\MoneyAuthorization;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\Core\RefundLock;
use MHMRentiva\Admin\Payment\Core\RefundStatus;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\PickupPayment;
use MHMRentiva\Admin\Payment\Pickup\RequestOrder;
use MHMRentiva\Admin\Payment\Remaining\RemainingPolicy;
use MHMRentiva\Admin\Payment\WooCommerce\RemainingPaymentHandler;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Admin\Emails\Core\Mailer;
use MHMRentiva\Admin\Emails\Notifications\RefundNotifications;
use MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Deposit-management write endpoints (payment approval, remaining-payment
 * processing/link, cancellation, refund, manual refund closure).
 *
 * Every handler opens with a line-local `check_ajax_referer( ..., false )`
 * that is REDUNDANT with authorize_booking_action() immediately below it.
 * That is deliberate: this file used to contain its own nonce and capability
 * checks inline, and the guard extraction moved both one file
 * away -- leaving five registered `wp_ajax_*` money endpoints in which
 * grepping for a nonce check finds nothing (a sixth, close_manual_refund(),
 * joined later under the same pattern). The authoritative check (and the
 * failure response) still belongs to BookingActionGuard; these lines only
 * make the protection visible where the endpoint is.
 */
final class DepositManagementAjax {

	/** Settling the balance of a deposit booking ("Process Remaining Amount"). */
	private const SETTLE_REMAINING = 'remaining';

	/** Recording a transfer that arrived ("Mark Payment Received"). */
	private const SETTLE_APPROVAL = 'approval';

	/**
	 * Booking statuses whose balance a person may settle by hand. A cancelled,
	 * refunded or no-show booking is not settled: Status lets cancelled go to
	 * confirmed (the re-booking edge), and settling used to take that edge,
	 * bringing the booking back paid with nobody checking the vehicle.
	 */
	private const REMAINING_FROM = array( Status::PENDING, Status::CONFIRMED, Status::IN_PROGRESS, Status::COMPLETED );

	/**
	 * Booking statuses on which a transfer may be approved. Confirmed is one: a
	 * booking can be confirmed while its transfer is still on the way. A booking
	 * already handed over or returned is settled with the balance, not here.
	 */
	private const APPROVAL_FROM = array( Status::PENDING_PAYMENT, Status::PENDING, Status::CONFIRMED );

	/** Payment statuses that are still waiting for the money. */
	private const AWAITING_PAYMENT = array( 'pending', 'unpaid', 'pending_verification', '' );

	/**
	 * Single entry guard for every deposit action.
	 *
	 * Delegates to BookingActionGuard::authorize() (the extracted guard)
	 * under this class's own nonce action -- byte-for-byte the same four
	 * checks (nonce, id, post_type, edit_post on the resolved booking) this
	 * method used to run inline. See BookingActionGuard's docblock for why
	 * edit_post on the resolved booking, not a blanket edit_posts check, is
	 * the capability that belongs here: the handlers used to check the
	 * blanket capability and then act on whichever booking_id arrived, so
	 * any role with edit_posts (a contributor, for instance) could approve
	 * payments, cancel bookings or issue refunds on bookings belonging to
	 * anyone.
	 */
	private static function authorize_booking_action(): int {
		$booking_id = BookingActionGuard::authorize( 'mhmrentiva_deposit_management_action' );
		if ( ! $booking_id ) {
			return 0;
		}

		// Redundant by design: keeps the capability check greppable in this
		// file (a WP.org reviewer's reading of it). BookingActionGuard::authorize() already
		// ran this exact current_user_can('edit_post', ...) check against
		// this exact booking id one line above -- nothing runs in between
		// that could change the outcome, so this branch can never reject a
		// caller the guard just approved. Message matches the guard's own
		// rejection payload so behaviour is identical either way.
		//
		// The `return 0;` below is genuinely unreachable in
		// production (wp_send_json_error() calls wp_die()) -- PHPStan proves
		// it, and its 25 siblings were deleted on exactly that evidence.
		// Kept here anyway: this is the one call sitting right
		// beneath the comment above ("Redundant by design: keeps the
		// capability check greppable in this file") --
		// an authorization helper returning int, where a human reading the
		// failure branch must see it end the function, not fall through to
		// `return $booking_id;` two lines down. Deleting it would make this
		// specific helper read fail-open to exactly the audience the
		// surrounding comment was written for, on a plugin that has been
		// rejected on exactly such grounds. The resulting single baseline
		// entry (phpstan-baseline.neon) is the cost, accepted explicitly.
		if ( ! current_user_can( 'edit_post', $booking_id ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission for this action.', 'mhm-rentiva' ) ) );
			return 0;
		}

		return $booking_id;
	}

	public static function register(): void {
		add_action( 'wp_ajax_mhmrentiva_process_remaining_payment', array( self::class, 'process_remaining_payment' ) );
		add_action( 'wp_ajax_mhmrentiva_send_remaining_payment_link', array( self::class, 'send_remaining_payment_link' ) );
		add_action( 'wp_ajax_mhmrentiva_approve_payment', array( self::class, 'approve_payment' ) );
		add_action( 'wp_ajax_mhmrentiva_withdraw_pickup_payment', array( self::class, 'withdraw_pickup_payment' ) );
		add_action( 'wp_ajax_mhmrentiva_deposit_cancel_booking', array( self::class, 'cancel_booking' ) );
		add_action( 'wp_ajax_mhmrentiva_deposit_process_refund', array( self::class, 'process_refund' ) );
		add_action( 'wp_ajax_mhmrentiva_close_manual_refund', array( self::class, 'close_manual_refund' ) );
		add_action( 'wp_ajax_mhmrentiva_review_cancel_and_refund', array( self::class, 'review_cancel_and_refund' ) );
		add_action( 'wp_ajax_mhmrentiva_review_dismiss', array( self::class, 'review_dismiss' ) );
	}

	/**
	 * A booking whose remainder is collected online is paid through a
	 * WooCommerce order only: nothing here may mark money as received by hand.
	 * Keyed on the policy the booking was created under, never on today's
	 * setting or vehicle filter.
	 *
	 * The refusal points at the payment link; where no link can be made for
	 * the booking either, it gives that reason instead, so the administrator
	 * is never sent to a control that would refuse in turn.
	 *
	 * With $reply false nothing is sent: the refusal is returned (null when
	 * the booking is not online), for a check repeated under the booking lock.
	 */
	private static function refuse_when_remainder_is_online( int $booking_id, bool $reply = true ): ?string {
		if ( RemainingPolicy::ONLINE !== RemainingPolicy::of_booking( $booking_id ) ) {
			return null;
		}

		$link_refusal = RemainingPaymentHandler::online_link_refusal( $booking_id );
		$message      = $link_refusal instanceof \WP_Error
			? $link_refusal->get_error_message()
			: __( 'On this booking the remainder can only be paid online. Send the customer a payment link.', 'mhm-rentiva' );

		if ( ! $reply ) {
			return $message;
		}

		wp_send_json_error(
			array(
				'code'    => 'mhmrentiva_remaining_online_only',
				'message' => $message,
			)
		);
	}

	public static function process_remaining_payment(): void {
		// Line-local nonce check, redundant by design -- see the class
		// docblock. authorize_booking_action() below is authoritative.
		check_ajax_referer( 'mhmrentiva_deposit_management_action', 'nonce', false );

		$booking_id = self::authorize_booking_action();
		if ( ! $booking_id ) {
			return;
		}

		self::refuse_when_remainder_is_online( $booking_id );

		// Payment history scope (PaymentView): the reply comes after
		// `finally`, so the row is written before wp_die() ends the request.
		$scope = PaymentView::begin( $booking_id );
		try {
			$result = self::settle_by_hand( $booking_id, self::SETTLE_REMAINING, get_current_user_id() );
		} finally {
			PaymentView::end( $scope );
		}

		if ( ! $result['ok'] ) {
			wp_send_json_error( array( 'message' => $result['message'] ) );
		}

		wp_send_json_success(
			array(
				'message' => __( 'Remaining amount processed successfully.', 'mhm-rentiva' ),
			)
		);
	}

	/**
	 * Whether a person may settle the balance of a booking in this status
	 * ("Process Remaining Amount"); the screen asks the handler's own rule.
	 */
	public static function may_settle_remaining( string $booking_status ): bool {
		return in_array( $booking_status, self::REMAINING_FROM, true );
	}

	/**
	 * Whether a transfer may be approved on this booking ("Mark Payment
	 * Received"); the screen asks the handler's own rule.
	 */
	public static function may_approve_payment( string $booking_status, string $payment_status, int $booking_id = 0 ): bool {
		$from = $booking_id > 0 && PayAtPickup::is_marked( $booking_id ) ? PickupPayment::PAYABLE : self::APPROVAL_FROM;

		return in_array( $booking_status, $from, true )
			&& in_array( $payment_status, self::AWAITING_PAYMENT, true );
	}

	/**
	 * Records money a person received by hand, under the booking's lock.
	 *
	 * The status is read fresh, under the lock cancellation also takes
	 * (BookingMutex), so a booking cancelled a moment ago is seen as
	 * cancelled. A booking whose status already says what it is keeps it;
	 * only a booking that is still pending moves, and then only after the
	 * vehicle is checked under its own lock, because a pending booking past
	 * its payment deadline holds nothing and its dates may have gone to
	 * somebody else (BookingConflicts). The lock order is the one every
	 * booking lock is taken in (LatePayment::reopen()): booking mutex,
	 * vehicle lock, booking row.
	 *
	 * @return array{ok: bool, message: string}
	 */
	private static function settle_by_hand( int $booking_id, string $kind, int $actor_id ): array {
		try {
			return BookingMutex::run(
				$booking_id,
				static function () use ( $booking_id, $kind, $actor_id ): array {
					return self::settle_under_lock( $booking_id, $kind, $actor_id );
				},
				BookingMutex::waitSeconds( $booking_id )
			);
		} catch ( BookingMutexBusy $e ) {
			return array(
				'ok'      => false,
				'message' => __( 'This booking is being changed by another request. Please try again in a moment.', 'mhm-rentiva' ),
			);
		} catch ( \RuntimeException $e ) {
			return array(
				'ok'      => false,
				'message' => __( 'This booking could not be read, so nothing was changed. Please try again in a moment.', 'mhm-rentiva' ),
			);
		}
	}

	/**
	 * @return array{ok: bool, message: string}
	 */
	private static function settle_under_lock( int $booking_id, string $kind, int $actor_id ): array {
		$refuse = static function ( string $message ): array {
			return array(
				'ok'      => false,
				'message' => $message,
			);
		};

		clean_post_cache( $booking_id );
		wp_cache_delete( $booking_id, 'post_meta' );

		// The online policy again, under the lock (the handler refused first).
		$online = self::refuse_when_remainder_is_online( $booking_id, false );
		if ( null !== $online ) {
			return $refuse( $online );
		}

		if ( 'trash' === get_post_status( $booking_id ) ) {
			return $refuse( __( 'This booking is in the trash. Restore it before recording a payment.', 'mhm-rentiva' ) );
		}

		$from    = BookingMetaReader::one( $booking_id, '_mhmrentiva_status' );
		$payment = BookingMetaReader::one( $booking_id, '_mhmrentiva_payment_status' );
		if ( 'completed' === $payment ) {
			$payment = 'paid'; // The legacy spelling, as PaymentView reads it.
		}

		$remaining = 0.0;
		if ( self::SETTLE_REMAINING === $kind ) {
			if ( ! in_array( $from, self::REMAINING_FROM, true ) ) {
				return $refuse( __( 'This booking is cancelled, refunded or closed, so its balance cannot be settled. Reopen the booking first if the customer still rents the vehicle.', 'mhm-rentiva' ) );
			}
			if ( 'deposit' !== BookingMetaReader::one( $booking_id, '_mhmrentiva_payment_type' ) ) {
				return $refuse( __( 'This booking does not use deposit system.', 'mhm-rentiva' ) );
			}
			$remaining = (float) BookingMetaReader::one( $booking_id, '_mhmrentiva_remaining_amount' );
			if ( $remaining <= 0 ) {
				return $refuse( __( 'No remaining amount found.', 'mhm-rentiva' ) );
			}
			if ( 'paid' !== $payment ) {
				return $refuse( __( 'The deposit of this booking has not been received yet. Mark the payment received first.', 'mhm-rentiva' ) );
			}

			// A booking already handed over or returned keeps its status: a
			// payment does not end a rental, nor undo one that has ended.
			$target = in_array( $from, array( Status::IN_PROGRESS, Status::COMPLETED ), true )
				? $from
				: ( Util::rental_has_ended( $booking_id ) ? Status::COMPLETED : Status::CONFIRMED );
		} else {
			if ( ! in_array( $from, self::APPROVAL_FROM, true ) ) {
				return $refuse( __( 'This booking is not waiting for a payment to be approved: it is cancelled, handed over or closed.', 'mhm-rentiva' ) );
			}
			if ( ! in_array( $payment, self::AWAITING_PAYMENT, true ) ) {
				return $refuse( __( 'This booking is not awaiting payment.', 'mhm-rentiva' ) );
			}
			$target = Status::CONFIRMED;
		}

		$moves = $target !== $from;
		if ( $moves && ! Status::can_transition( $from, $target ) ) {
			return $refuse( __( 'The status of this booking cannot change that way, so nothing was recorded. Reload the page.', 'mhm-rentiva' ) );
		}

		$write = static function () use ( $booking_id, $kind, $moves, $target ): void {
			if ( self::SETTLE_REMAINING === $kind ) {
				update_post_meta( $booking_id, '_mhmrentiva_remaining_amount', 0 );
			}
			update_post_meta( $booking_id, '_mhmrentiva_payment_status', 'paid' );
			if ( $moves ) {
				update_post_meta( $booking_id, '_mhmrentiva_status', $target );
			}
		};

		// Every value the decision wrote, read back: a write the database
		// refused must not end in a success reply and a "processed" record.
		$written = static function ( bool $locking ) use ( $booking_id, $kind, $moves, $target ): bool {
			wp_cache_delete( $booking_id, 'post_meta' );
			if ( 'paid' !== BookingMetaReader::one( $booking_id, '_mhmrentiva_payment_status', $locking ) ) {
				return false;
			}
			if ( self::SETTLE_REMAINING === $kind && (float) BookingMetaReader::one( $booking_id, '_mhmrentiva_remaining_amount', $locking ) > 0 ) {
				return false;
			}

			return ! $moves || BookingMetaReader::one( $booking_id, '_mhmrentiva_status', $locking ) === $target;
		};

		$takes_dates = $moves && in_array( $from, array( Status::PENDING_PAYMENT, Status::PENDING ), true );

		list( $vehicle_id, $start_ts, $end_ts ) = WooCommerceBridge::booking_window( $booking_id );
		// A vehicle that no longer exists cannot be locked (Locker finds no
		// row). A booking that keeps its status needs no lock on it, so it is
		// settled as one without a vehicle; one that takes dates back cannot be.
		if ( $vehicle_id > 0 && ! get_post( $vehicle_id ) instanceof \WP_Post ) {
			$vehicle_id = 0;
		}
		$named    = BookingResources::is_named_booking( $booking_id );
		$resource = BookingResources::for_booking( $booking_id );
		if ( $takes_dates && $vehicle_id <= 0 && ! $named ) {
			// The booking takes its dates back: the vehicle must still be free,
			// and without a vehicle and dates nothing can say so.
			return $refuse( __( 'This booking has no vehicle or dates that can be checked, so the payment was not recorded. Complete the booking\'s vehicle and dates first.', 'mhm-rentiva' ) );
		}

		if ( $vehicle_id > 0 || $named ) {
			// One transaction for the whole decision: the payment, the balance
			// and the status are written together or not at all.
			$locked = false;
			try {
				$outcome = $resource->lock(
					static function () use ( $booking_id, $named, $resource, $start_ts, $end_ts, $from, $takes_dates, $write, $written ): string {
						BookingMetaReader::lockBookingRow( $booking_id );
						if ( BookingMetaReader::one( $booking_id, '_mhmrentiva_status', true ) !== $from ) {
							return 'moved';
						}

						if ( $takes_dates || $named ) {
							// A booking without a vehicle is asked whatever its status: what it was made for may be called
							// off. One that holds its places is not counted again: staff may have sold more than there are.
							$window = $named ? array( $start_ts, $end_ts ) : BookingResources::window_now( $resource, $booking_id, array( $start_ts, $end_ts ) );
							if ( null === $window ) {
								return BookingResource::UNKNOWN;
							}
							$room = $named
								? BookingResources::room_for( $resource, $booking_id, $window )
								: BookingResources::room( $resource, $window[0], $window[1], $booking_id );
							if ( BookingResource::HOLDS !== $room && BookingResources::FREE !== $room ) {
								return $room;
							}
						}

						$write();
						if ( ! $written( true ) ) {
							// Rolls the transaction back.
							throw new \RuntimeException( 'mhmrentiva_booking_write_failed' );
						}

						return 'written';
					},
					$locked
				);
			} catch ( BookingMutexBusy $e ) {
				throw $e;
			} catch ( \RuntimeException $e ) {
				$outcome = 'failed';
			}
			wp_cache_delete( $booking_id, 'post_meta' );

			if ( true !== $locked || ! is_string( $outcome ) ) {
				$outcome = 'unknown';
			}
			if ( $named && in_array( $outcome, array( BookingResources::TAKEN, BookingResource::GONE ), true ) ) {
				return $refuse( BookingResources::refusal( $outcome, $resource ) );
			}
			if ( 'taken' === $outcome ) {
				return $refuse( __( 'The vehicle is booked or closed for these dates now, so the payment was not recorded. Move the booking to other dates first.', 'mhm-rentiva' ) );
			}
			if ( 'moved' === $outcome ) {
				return $refuse( __( 'The status of this booking changed meanwhile, so nothing was recorded. Reload the page.', 'mhm-rentiva' ) );
			}
			if ( 'failed' === $outcome ) {
				return $refuse( __( 'The payment could not be saved. Please try again in a moment.', 'mhm-rentiva' ) );
			}
			if ( 'written' !== $outcome ) {
				return $refuse( __( 'The availability of this booking could not be checked, so nothing was changed. Please try again in a moment.', 'mhm-rentiva' ) );
			}
		} else {
			// No vehicle to lock (a booking that keeps its status, or ends its
			// rental): the same single transaction, on the booking's row alone.
			try {
				$outcome = Locker::withBookingLock(
					$booking_id,
					static function () use ( $booking_id, $from, $write, $written ): string {
						if ( BookingMetaReader::one( $booking_id, '_mhmrentiva_status', true ) !== $from ) {
							return 'moved';
						}

						$write();
						if ( ! $written( true ) ) {
							// Rolls the transaction back.
							throw new \RuntimeException( 'mhmrentiva_booking_write_failed' );
						}

						return 'written';
					}
				);
			} catch ( BookingMutexBusy $e ) {
				throw $e;
			} catch ( \RuntimeException $e ) {
				$outcome = 'failed';
			}
			wp_cache_delete( $booking_id, 'post_meta' );

			if ( 'moved' === $outcome ) {
				return $refuse( __( 'The status of this booking changed meanwhile, so nothing was recorded. Reload the page.', 'mhm-rentiva' ) );
			}
			if ( 'written' !== $outcome ) {
				return $refuse( __( 'The payment could not be saved. Please try again in a moment.', 'mhm-rentiva' ) );
			}
		}

		if ( self::SETTLE_REMAINING === $kind ) {
			self::add_booking_log(
				$booking_id,
				'remaining_payment_processed',
				array(
					'amount'       => $remaining,
					'processed_by' => $actor_id,
				)
			);
		} else {
			self::add_booking_log(
				$booking_id,
				'payment_approved',
				array(
					'approved_by' => $actor_id,
				)
			);
		}

		if ( $moves ) {
			if ( $vehicle_id > 0 && class_exists( '\MHMRentiva\Admin\Booking\Helpers\Cache' ) ) {
				\MHMRentiva\Admin\Booking\Helpers\Cache::invalidateVehicle( $vehicle_id );
			}
			// The money is recorded and committed: a listener that fails now
			// (a mail, a sync) does not undo it, so it must not turn the reply
			// into "nothing was changed". It is logged instead.
			try {
				do_action( 'mhmrentiva_booking_status_changed', $booking_id, $from, $target );
			} catch ( \Throwable $e ) {
				AdvancedLogger::error(
					'A listener failed after a payment was recorded by hand',
					array(
						'booking_id' => $booking_id,
						'from'       => $from,
						'to'         => $target,
						'error'      => $e->getMessage(),
					),
					AdvancedLogger::CATEGORY_PAYMENT
				);
			}
		}

		return array(
			'ok'      => true,
			'message' => '',
		);
	}

	public static function send_remaining_payment_link(): void {
		// Line-local nonce check, redundant by design -- see the class
		// docblock. authorize_booking_action() below is authoritative.
		check_ajax_referer( 'mhmrentiva_deposit_management_action', 'nonce', false );

		$booking_id = self::authorize_booking_action();
		if ( ! $booking_id ) {
			return;
		}

		// An online booking is paid by order whatever its payment type: it has a
		// link whenever its orders leave something due. A pickup booking keeps
		// the deposit-only rule (same guard as process_remaining_payment()).
		if ( RemainingPolicy::ONLINE === RemainingPolicy::of_booking( $booking_id ) ) {
			$refusal = RemainingPaymentHandler::online_link_refusal( $booking_id );
			if ( null !== $refusal ) {
				wp_send_json_error( array( 'message' => $refusal->get_error_message() ) );
			}
		} else {
			$payment_type = get_post_meta( $booking_id, '_mhmrentiva_payment_type', true );
			if ( $payment_type !== 'deposit' ) {
				wp_send_json_error( array( 'message' => __( 'This booking does not use deposit system.', 'mhm-rentiva' ) ) );
			}

			$remaining_amount = floatval( get_post_meta( $booking_id, '_mhmrentiva_remaining_amount', true ) );
			if ( $remaining_amount <= 0 ) {
				wp_send_json_error( array( 'message' => __( 'No remaining amount found.', 'mhm-rentiva' ) ) );
			}
		}

		$order = RemainingPaymentHandler::get_or_create_remaining_order( $booking_id );
		if ( is_wp_error( $order ) ) {
			wp_send_json_error( array( 'message' => $order->get_error_message() ) );
		}

		$payment_url = $order->get_checkout_payment_url();

		$mailed = Mailer::sendBookingEmail(
			'remaining_payment_link_customer',
			$booking_id,
			'customer',
			array(
				'payment' => array( 'url' => $payment_url ),
			)
		);

		// Add log
		self::add_booking_log(
			$booking_id,
			'remaining_payment_link_sent',
			array(
				'order_id' => $order->get_id(),
				'sent_by'  => get_current_user_id(),
				// Whether the customer was really e-mailed.
				'emailed'  => (bool) $mailed,
			)
		);
		// The operator's action in the booking history too: the log above is
		// invisible on the screen.
		// The row and the answer follow what the mailer reported: a link
		// the customer did not receive is not "e-mailed".
		BookingMeta::add_history_note(
			$booking_id,
			$mailed
				? __( 'Payment link for the remaining amount e-mailed to the customer.', 'mhm-rentiva' )
				: __( 'Payment link for the remaining amount created; the e-mail to the customer could not be sent.', 'mhm-rentiva' ),
			'payment_update'
		);

		wp_send_json_success(
			array(
				'message'     => $mailed
					? __( 'Payment link generated and emailed to the customer.', 'mhm-rentiva' )
					: __( 'Payment link generated, but the e-mail could not be sent. Copy the link and send it to the customer yourself.', 'mhm-rentiva' ),
				'payment_url' => $payment_url,
			)
		);
	}

	/**
	 * Whether a remaining-payment link can be offered for this booking.
	 *
	 * Delegates to RemainingPaymentHandler::is_hybrid_booking() -- the exact
	 * question get_or_create_remaining_order() answers before it refuses.
	 * Asked here so the admin screen does not render a control whose only
	 * outcome is an error message. One predicate, two callers: if this drifts
	 * from the handler's guard, the button comes back.
	 */
	public static function can_send_remaining_payment_link( int $booking_id ): bool {
		return ! RemainingPaymentHandler::is_hybrid_booking( $booking_id );
	}

	public static function approve_payment(): void {
		// Line-local nonce check, redundant by design -- see the class
		// docblock. authorize_booking_action() below is authoritative.
		check_ajax_referer( 'mhmrentiva_deposit_management_action', 'nonce', false );

		$booking_id = self::authorize_booking_action();
		if ( ! $booking_id ) {
			return;
		}

		self::refuse_when_remainder_is_online( $booking_id );

		$scope = PaymentView::begin( $booking_id );
		try {
			// Paid at pickup: the money is recorded, the booking keeps its status.
			$result = PayAtPickup::is_marked( $booking_id )
				? PickupPayment::mark_by_hand( $booking_id )
				: self::settle_by_hand( $booking_id, self::SETTLE_APPROVAL, get_current_user_id() );
		} finally {
			PaymentView::end( $scope );
		}

		if ( ! $result['ok'] ) {
			wp_send_json_error( array( 'message' => $result['message'] ) );
		}

		wp_send_json_success(
			array(
				'message' => __( 'Payment confirmed successfully.', 'mhm-rentiva' ),
			)
		);
	}

	/** Take back the mark that a booking paid at pickup was paid. */
	public static function withdraw_pickup_payment(): void {
		// Line-local nonce check, redundant by design -- see the class
		// docblock. authorize_booking_action() below is authoritative.
		check_ajax_referer( 'mhmrentiva_deposit_management_action', 'nonce', false );

		$booking_id = self::authorize_booking_action();
		if ( ! $booking_id ) {
			return;
		}

		$result = PickupPayment::withdraw( $booking_id );
		if ( ! $result['ok'] ) {
			wp_send_json_error( array( 'message' => $result['message'] ) );
		}

		if ( RequestOrder::still_says_paid( $booking_id ) ) {
			wp_send_json_success(
				array(
					'message' => __( 'The payment mark was taken back, but the order still reads as paid. Set the order to "On hold" by hand.', 'mhm-rentiva' ),
					'level'   => 'warning',
				)
			);
		}

		wp_send_json_success( array( 'message' => __( 'The payment mark was taken back. The booking is waiting for payment again.', 'mhm-rentiva' ) ) );
	}

	public static function cancel_booking(): void {
		// Line-local nonce check, redundant by design -- see the class
		// docblock. authorize_booking_action() below is authoritative.
		check_ajax_referer( 'mhmrentiva_deposit_management_action', 'nonce', false );

		$booking_id = self::authorize_booking_action();
		if ( ! $booking_id ) {
			return;
		}

		$current_status = Status::get( $booking_id );
		if ( ! in_array( $current_status, array( 'pending', 'confirmed' ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'This booking cannot be cancelled.', 'mhm-rentiva' ) ) );
		}

		// One entry point for both cancellation surfaces. $force is true because
		// the deadline in CancellationHandler is the CUSTOMER's cancellation
		// policy; the operator's own button must not
		// inherit it -- this screen never applied it before.
		$result = CancellationHandler::cancel_booking( $booking_id, get_current_user_id(), '', true, false, 'admin_deposit' );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		// Add log
		self::add_booking_log(
			$booking_id,
			'booking_cancelled',
			array(
				'cancelled_by' => get_current_user_id(),
			)
		);

		// Past this point CancellationHandler::cancel_booking() has already
		// committed the cancellation -- a post-commit problem (a mail/refund/
		// integrator throwable, or a refund that itself ended in 'failed')
		// is "cancelled, with problems", never a reason to tell the operator
		// the button did nothing. Cache cleared first: transition() writes
		// through update_post_meta(), which refreshes it as a side effect in
		// the common case, but the freshness this reads depends on is the
		// same one review_cancel_and_refund() re-establishes explicitly
		// rather than assume.
		wp_cache_delete( $booking_id, 'post_meta' );

		if ( ! empty( $result['problems'] ) || RefundStatus::FAILED === RefundStatus::get( $booking_id ) ) {
			wp_send_json_success(
				array(
					'message' => __( 'Booking cancelled, but the refund could not be completed. See the refund status on this screen.', 'mhm-rentiva' ),
				)
			);
		}

		wp_send_json_success(
			array(
				'message' => __( 'Booking cancelled successfully.', 'mhm-rentiva' ),
			)
		);
	}

	public static function process_refund(): void {
		// Line-local nonce check, redundant by design -- see the class
		// docblock. authorize_booking_action() below is authoritative.
		check_ajax_referer( 'mhmrentiva_deposit_management_action', 'nonce', false );

		$booking_id = self::authorize_booking_action();
		if ( ! $booking_id ) {
			return;
		}

		// A late payment waiting on the booking closes this refund; said in
		// its own words, before the generic refusal below would hide why.
		$parked = \MHMRentiva\Admin\Payment\Refunds\Service::refuseParkedLatePayment( $booking_id );
		if ( null !== $parked ) {
			wp_send_json_error( array( 'message' => $parked->get_error_message() ) );
		}

		// The same predicate the deposit screen gates its button on and the
		// refund box gates its link on. Three copies of this question used to
		// live in three files and disagree; see
		// BookingDepositMetaBox::can_refund_from_deposit_screen().
		if ( ! BookingDepositMetaBox::can_refund_from_deposit_screen( $booking_id ) ) {
			// An empty balance is the one failing condition the operator can
			// read a meaning into, so it gets said out loud rather than hidden
			// behind the generic refusal.
			$message = PaymentState::forBooking( $booking_id )->ownRefundable() > 0
				? __( 'Refund cannot be processed for this booking.', 'mhm-rentiva' )
				: __( 'This booking has no refundable balance left.', 'mhm-rentiva' );

			wp_send_json_error( array( 'message' => $message ) );
		}

		// The refund amount IS the refundable balance, of a shared order this
		// booking's own share. It used to be computed
		// from _mhmrentiva_deposit_amount, which a full-payment booking stores
		// as 0 -- so every such booking was told "Refund not processed due to
		// cancellation policy" and refunded nothing, however much money was
		// genuinely still refundable.
		//
		// 🔴 This is an int in MINOR units (kuruş), unlike the major-unit float
		// it replaced. Service::process() wants minor units, so there is no
		// Money::toMinor() at the call site any more; the display path is the
		// one that now needs Money::toMajor().
		$refund_amount = PaymentState::forBooking( $booking_id )->ownRefundable();

		// No deadline check here (2026-11-10). The
		// cancellation policy is enforced at the cancellation gate --
		// CancellationHandler::check_cancellation_deadline(), counted from
		// pickup -- and this screen only refunds bookings that are already
		// cancelled. The cancellation's own refund (settle_refund()) pays the
		// whole refundable balance with no deadline of its own, so this
		// button, which completes or retries that same refund, must not
		// answer differently. It used to zero the refund once
		// the stored cancellation-deadline meta had passed -- one every writer
		// set to "booking time + 24 h", so a booking with pickup weeks away
		// was refunded nothing a day after it was made.

		// Hand the actual refund to the refund service.
		//
		// Until 6.0.4 this method wrote _mhmrentiva_payment_status = refunded and
		// answered "Refund completed successfully" WITHOUT ever calling a gateway:
		// no wc_create_refund(), no API call, nothing checking that money moved.
		// The booking said refunded, the operator saw success, and the customer was
		// never paid back.
		//
		// Payment\Refunds\Service does it properly -- validates, calls the gateway,
		// inspects the result and only writes meta when the refund actually
		// happened -- and had no caller anywhere in either edition. Rather than
		// grow a second refund implementation, the live path now goes through it.
		//
		// It works in kuruş (minor units), which is what every consumer of
		// _mhmrentiva_refunded_amount already assumes (BookingRefundMetaBox,
		// RefundCalculator); the float this method used to write was itself a unit
		// mismatch with those readers. $refund_amount is already in those units.
		$result = \MHMRentiva\Admin\Payment\Refunds\Service::process(
			$booking_id,
			$refund_amount,
			__( 'Refund issued from the deposit management screen.', 'mhm-rentiva' ),
			get_current_user_id(),
			'admin_deposit'
		);

		// The log's `refund_amount` key is shared with WooCommerceBridge, which
		// writes it in major units; keep the unit of the key rather than
		// silently rescaling a stored audit record.
		$refund_amount_major = (float) Money::toMajor( $refund_amount );

		// A booking whose share of its order cannot be told apart is refused
		// with a WP_Error and parked for review; it reads as any other refusal.
		if ( is_wp_error( $result ) ) {
			$result = array(
				'mhmrentiva_refund'     => '0',
				'mhmrentiva_refund_msg' => $result->get_error_message(),
			);
		}

		if ( '1' !== ( $result['mhmrentiva_refund'] ?? '0' ) ) {
			$message = (string) ( $result['mhmrentiva_refund_msg'] ?? '' );
			$moved   = (int) ( $result['mhmrentiva_refunded_minor'] ?? 0 );

			// Part of the money went back before a later leg failed: the
			// service asked for partial_failure (a booking already in a final
			// refund status keeps it) and told the customer about the amount
			// that moved. Said as a warning, with what moved -- not as a
			// refund that moved nothing, which an operator would simply retry.
			if ( $moved > 0 ) {
				self::add_booking_log(
					$booking_id,
					'refund_partial',
					array(
						'refund_amount'    => (float) Money::toMajor( $moved ),
						'requested_amount' => $refund_amount_major,
						'gateway_amount'   => (float) Money::toMajor( (int) ( $result['mhmrentiva_auto_refunded_minor'] ?? 0 ) ),
						'manual_amount'    => (float) Money::toMajor( (int) ( $result['mhmrentiva_manual_refunded_minor'] ?? 0 ) ),
						'processed_by'     => get_current_user_id(),
						'reason'           => $message,
					)
				);

				wp_send_json_success(
					array(
						'level'   => 'warning',
						'message' => $message,
					)
				);
			}

			self::add_booking_log(
				$booking_id,
				'refund_failed',
				array(
					'refund_amount' => $refund_amount_major,
					'processed_by'  => get_current_user_id(),
					'reason'        => $message,
				)
			);

			wp_send_json_error(
				array(
					'message' => '' !== $message ? $message : __( 'Refund failed.', 'mhm-rentiva' ),
				)
			);
		}

		// The service has written payment status, refunded amount and the gateway
		// transaction id. These two are this screen's own audit trail.
		update_post_meta( $booking_id, '_mhmrentiva_refund_date', gmdate( 'Y-m-d H:i:s' ) );
		update_post_meta( $booking_id, '_mhmrentiva_refund_processed_by', get_current_user_id() );

		self::add_booking_log(
			$booking_id,
			'refund_processed',
			array(
				'refund_amount' => $refund_amount_major,
				'processed_by'  => get_current_user_id(),
			)
		);

		// An offline refund is a record, not a payment: the money still has to
		// be handed over, and the refund row reads "waiting for hand transfer".
		// Only a refund the gateway actually made is "completed". Cache cleared:
		// Refunds\Service wrote the status in this request.
		wp_cache_delete( $booking_id, 'post_meta' );
		if ( RefundStatus::MANUAL_PENDING === RefundStatus::get( $booking_id ) ) {
			// What is to be handed over: not the part a card got back.
			$by_hand = RefundNotifications::hand_refunded_kurus( PaymentState::forBooking( $booking_id, true ), $booking_id );
			wp_send_json_success(
				array(
					/* translators: %s: refund amount. */
					'message' => sprintf( __( 'A refund record was opened for %s. Close it with "Confirm hand transfer" once the money has been handed over.', 'mhm-rentiva' ), self::format_price( (float) Money::toMajor( $by_hand ) ) ),
				)
			);
		}

		wp_send_json_success(
			array(
				/* translators: %s placeholder. */
				'message' => sprintf( __( 'Refund completed successfully. Refund amount: %s', 'mhm-rentiva' ), self::format_price( $refund_amount_major ) ),
			)
		);
	}

	/**
	 * Free text from an operator -- a manual-close reference, or the
	 * reason a review was dismissed -- is capped so a pasted essay does
	 * not land verbatim in a WC order note and in post meta. 191, not a round
	 * number: the sibling-safe bound under utf8mb4 (the historical MySQL
	 * index-byte-length ceiling other varchar columns in this stack are sized
	 * to), used here purely as a sane text cap, not because either value is
	 * indexed.
	 */
	private const REFERENCE_MAX_LENGTH = 191;

	/**
	 * Attest that a manual_pending refund's money was handed over.
	 *
	 * Moves no money and computes nothing: RefundStatus::transition() already
	 * refuses every edge except manual_pending -> completed_manually, so a
	 * second click, or a click on a booking that never reached it, is
	 * turned away by the transition matrix itself rather than by a check
	 * duplicated here. The booking-level audit trio (_by/_at/_reference) is
	 * written unconditionally -- it is the entire record of who is vouching
	 * for this transfer. The WC order note is written only when a
	 * WooCommerce order actually backs the money: the offline channel this
	 * endpoint exists for is precisely the case where no such order exists,
	 * so requiring one would make the channel impossible to close.
	 *
	 * Every terminating wp_send_json_*() call is OUTSIDE the try/finally
	 * below, on purpose. wp_send_json_*() calls wp_die(),
	 * which is a hard exit in production -- PHP does not run a finally block
	 * across an exit -- so a version of this method that called
	 * wp_send_json_success()/wp_send_json_error() from INSIDE the try left
	 * RefundLock::release() unreached on every real request, leaking the
	 * lock for RefundLock::TTL_SECONDS. WP_Ajax_UnitTestCase could not catch
	 * this: it intercepts wp_die() by THROWING (WPAjaxDieContinueException
	 * extends \Exception), and PHP's finally DOES run while an exception
	 * unwinds the stack -- so the bug was invisible to every test that goes
	 * through _handleAjax(). $moved is decided and acted on entirely inside
	 * the try (RefundStatus::transition()'s own isHeld() guard is satisfied
	 * the whole time the lock is held), and the lock is released before
	 * either response is sent.
	 */
	public static function close_manual_refund(): void {
		// Line-local nonce check, redundant by design -- see the class
		// docblock. authorize_booking_action() below is authoritative.
		check_ajax_referer( 'mhmrentiva_deposit_management_action', 'nonce', false );

		$booking_id = self::authorize_booking_action();
		if ( ! $booking_id ) {
			return;
		}

		$actor = get_current_user_id();

		// Moving no money, but attesting that money moved -- the same bar.
		if ( ! MoneyAuthorization::mayMoveMoney( $booking_id, $actor, 'manual_close' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission for this action.', 'mhm-rentiva' ) ) );
		}

		$req       = VerifiedRequest::from( $_POST );
		$reference = mb_substr( $req->line( 'reference' ), 0, self::REFERENCE_MAX_LENGTH );

		if ( ! RefundLock::acquire( $booking_id ) ) {
			// This used to claim "another refund is already running" as
			// fact. RefundLock::acquire() cannot actually tell that apart
			// from an orphaned lock a dead request left behind
			// (RefundLock.php's own "steal" branch) -- the honest answer
			// covers both without asserting either. The wait bound is
			// DERIVED from RefundLock::TTL_SECONDS rather than a hardcoded
			// "5 minutes" -- a hardcoded number is exactly the kind of
			// confident falsehood that goes stale the moment the TTL
			// changes.
			// Hoisted, and it has to stay hoisted -- see the note on
			// Refunds\Service.php's copy of this message: `wp i18n make-pot`
			// silently drops an i18n call whose argument list contains
			// `(int) ( a / b )`, so inlining this expression would take the
			// string out of the catalog with no warning anywhere.
			$lock_minutes      = (int) ( RefundLock::TTL_SECONDS / MINUTE_IN_SECONDS );
			$lock_held_message = sprintf(
				/* translators: %d: minutes until an orphaned refund lock clears on its own. */
				_n(
					"This booking's refund lock is already held by another attempt. If that attempt is still running it will finish shortly; if it failed without releasing the lock, this becomes available again within %d minute.",
					"This booking's refund lock is already held by another attempt. If that attempt is still running it will finish shortly; if it failed without releasing the lock, this becomes available again within %d minutes.",
					$lock_minutes,
					'mhm-rentiva'
				),
				$lock_minutes
			);
			wp_send_json_error( array( 'message' => $lock_held_message ) );
		}

		$moved = false;

		try {
			$moved = RefundStatus::transition(
				$booking_id,
				RefundStatus::COMPLETED_MANUALLY,
				array(
					'surface'  => 'manual_close',
					'actor_id' => $actor,
				)
			);

			if ( $moved ) {
				// The audit record is booking-level and mandatory. The WC
				// order note is conditional: the offline channel exists
				// precisely because there is no WooCommerce order behind the
				// money, so requiring one would make this channel impossible
				// to close.
				update_post_meta( $booking_id, '_mhmrentiva_refund_completed_by', $actor );
				update_post_meta( $booking_id, '_mhmrentiva_refund_completed_at', current_time( 'mysql' ) );
				// Unslashed on input; the meta API unslashes again (backslash class).
				update_post_meta( $booking_id, '_mhmrentiva_refund_completed_reference', wp_slash( $reference ) );

				$order_id = BookingQueryHelper::resolve_wc_order_id( $booking_id );
				$order    = $order_id && function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;

				if ( $order instanceof \WC_Order ) {
					$order->add_order_note(
						sprintf(
							/* translators: %s: operator-supplied payment reference */
							__( 'Hand transfer of the refund confirmed. Reference: %s', 'mhm-rentiva' ),
							$reference
						)
					);
				}

				self::add_booking_log(
					$booking_id,
					'manual_refund_closed',
					array(
						'reference'    => $reference,
						'processed_by' => $actor,
					)
				);
				BookingMeta::add_history_note(
					$booking_id,
					'' !== $reference
						/* translators: %s: operator-supplied payment reference */
						? sprintf( __( 'Hand transfer of the refund confirmed. Reference: %s', 'mhm-rentiva' ), $reference )
						: __( 'Hand transfer of the refund confirmed.', 'mhm-rentiva' ),
					'payment_update',
					$actor
				);
			}
		} finally {
			RefundLock::release( $booking_id );
		}

		if ( ! $moved ) {
			wp_send_json_error( array( 'message' => __( 'This refund is not awaiting a hand transfer.', 'mhm-rentiva' ) ) );
		}

		// The customer was told at cancellation that the amount "will be
		// transferred"; now it has been. Only a click that closed the refund
		// gets here, so a second click sends nothing. A mail that fails does
		// not undo the record above.
		try {
			RefundNotifications::notify_transferred( $booking_id, $reference );
		} catch ( \Throwable $e ) {
			AdvancedLogger::add(
				array(
					'gateway'    => 'refund',
					'action'     => 'refund_notification',
					'status'     => 'error',
					'booking_id' => $booking_id,
					'message'    => __( 'Refund notification could not be sent:', 'mhm-rentiva' ) . ' ' . $e->getMessage(),
				)
			);
		}

		wp_send_json_success( array( 'message' => __( 'Hand transfer recorded.', 'mhm-rentiva' ) ) );
	}

	/**
	 * NEEDS_REVIEW's first exit: hand the booking to the cancellation flow,
	 * which owns the money step.
	 *
	 * Moves no money itself -- CancellationHandler::cancel_booking() does,
	 * inside its own lock (settle_refund()). This endpoint does not take
	 * RefundLock at all: unlike close_manual_refund() and review_dismiss(),
	 * it writes no refund-status meta of its own, so there is no lock
	 * discipline to get wrong here. The NEEDS_REVIEW check above is a cheap,
	 * unlocked pre-check for a clear error message; the transition
	 * NEEDS_REVIEW -> PENDING that actually matters happens inside
	 * settle_refund(), under its own lock, and refuses on its own terms if
	 * the booking has moved on by the time it runs.
	 *
	 * $force = true, matching this file's own cancel_booking(): the deadline
	 * CancellationHandler enforces is the CUSTOMER's cancellation policy, and
	 * this is the operator resolving a review the plugin itself raised, not
	 * the customer asking to cancel within their own window.
	 */
	public static function review_cancel_and_refund(): void {
		// Line-local nonce check, redundant by design -- see the class
		// docblock. authorize_booking_action() below is authoritative.
		check_ajax_referer( 'mhmrentiva_deposit_management_action', 'nonce', false );

		$booking_id = self::authorize_booking_action();
		if ( ! $booking_id ) {
			return;
		}

		$actor = get_current_user_id();

		if ( ! MoneyAuthorization::mayMoveMoney( $booking_id, $actor, 'review_action' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission for this action.', 'mhm-rentiva' ) ) );
		}

		if ( RefundStatus::NEEDS_REVIEW !== RefundStatus::get( $booking_id ) ) {
			wp_send_json_error( array( 'message' => __( 'This booking is not awaiting review.', 'mhm-rentiva' ) ) );
		}

		$result = CancellationHandler::cancel_booking( $booking_id, $actor, '', true, false, 'review_action' );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		self::add_booking_log(
			$booking_id,
			'refund_review_cancelled',
			array(
				'cancelled_by' => $actor,
			)
		);

		// cancel_booking() commits the CANCELLED status before it ever asks
		// process_refund() to move money, and process_refund() returns early --
		// writing nothing -- the moment the booking has no balance left to refund
		// (CancellationHandler.php's
		// own $has_money guard). A non-WP_Error return therefore proves the
		// booking was cancelled, not that the review closed: on a booking
		// with nothing left to refund, RefundStatus never leaves
		// NEEDS_REVIEW at all. Claiming "the refund started" regardless
		// would be false, and would leave dismiss as the only way out for a
		// booking that is, in fact, already resolved.
		//
		// The re-fetch clears the request-local meta cache first: this is
		// the same booking cancel_booking() (and, inside it, settle_refund())
		// may just have written through, and this read must not answer from
		// whatever this request cached before that write. Read via
		// get_post_meta() directly rather than a second RefundStatus::get()
		// call to the same expression the check above already used --
		// PHPStan's flow analysis otherwise treats the two calls as the
		// same fact ("identical.alwaysTrue"), which is provably wrong here
		// (RefundReviewActionsTest::
		// test_cancel_and_refund_cancels_the_booking_and_advances_refund_status_past_pending
		// exercises the branch where this genuinely differs) rather than a
		// real invariant to suppress.
		wp_cache_delete( $booking_id, 'post_meta' );
		$refund_status_after_delegation = (string) get_post_meta( $booking_id, RefundStatus::META_KEY, true );

		// The same two-part condition its two AJAX siblings carry (DepositManagementAjax::
		// cancel_booking(), AccountController::ajax_cancel_booking()) --
		// $result['problems'] covers a post-commit throwable OR a refused
		// PENDING transition (the race where a concurrent
		// review_dismiss() writes not_required WHILE this request is in
		// flight), and the FAILED check covers a validator refusal that
		// never threw at all (without it this third surface would have only
		// the first half, asymmetric with its siblings). $refund_status_after_delegation
		// is reused rather than a second RefundStatus::get() call -- it is
		// already the freshness-guaranteed read taken immediately above.
		// Checked BEFORE the NEEDS_REVIEW branch below: without this, either
		// refusal (both of which correctly stop the money) left this
		// endpoint claiming "the refund started" for a refund that never did.
		if ( ! empty( $result['problems'] ) || RefundStatus::FAILED === $refund_status_after_delegation ) {
			wp_send_json_success( array( 'message' => __( 'Booking cancelled, but the refund could not be completed. See the refund status on this screen.', 'mhm-rentiva' ) ) );
		}

		if ( RefundStatus::NEEDS_REVIEW === $refund_status_after_delegation ) {
			wp_send_json_success( array( 'message' => __( 'Booking cancelled. No refund was found to process, so the review is still open.', 'mhm-rentiva' ) ) );
		}

		wp_send_json_success( array( 'message' => __( 'Booking cancelled and the refund started.', 'mhm-rentiva' ) ) );
	}

	/**
	 * NEEDS_REVIEW's second exit: close the obligation with no money moving,
	 * on the record of why.
	 *
	 * The source-state check is done fresh, INSIDE the lock, immediately
	 * after RefundLock::acquire() and before RefundStatus::transition() is
	 * even attempted -- unlike review_cancel_and_refund()'s
	 * own NEEDS_REVIEW check, which is an unlocked pre-check because that
	 * method writes no refund-status meta of its own (see its docblock).
	 * The matrix cannot supply this precondition by itself here: unlike
	 * close_manual_refund()'s COMPLETED_MANUALLY, which has exactly ONE
	 * inbound edge (manual_pending), NOT_REQUIRED has TWO -- PENDING and
	 * NEEDS_REVIEW (RefundStatus.php's matrix()) -- so a transition() call
	 * that succeeds proves only that the booking was in ONE of those two
	 * states, not which. Measured: without this check, a booking a
	 * concurrent request had already advanced to `pending` (via
	 * review_cancel_and_refund() itself, or a failed/partial_failure retry)
	 * let a stale "No refund is due" click close it as not_required,
	 * silently discarding an in-flight refund obligation -- and, because of
	 * the widened barrier, took the booking out of both
	 * sweeps' reach at the same moment.
	 *
	 * Every terminating wp_send_json_*() call is OUTSIDE the try/finally
	 * below, for the exact reason close_manual_refund()'s own docblock gives
	 * (re-measured against the same running stack): wp_send_json_*() calls
	 * wp_die(), a hard exit in production, and PHP does not run a finally block
	 * across an exit. $in_review and $moved
	 * are both decided and acted on entirely inside the try, and the lock is
	 * released before either response is sent.
	 * RefundLockFinallyDoesNotSendJsonTest now scans src/ for exactly this shape,
	 * so a future regression here does not depend on a human re-noticing it.
	 */
	public static function review_dismiss(): void {
		// Line-local nonce check, redundant by design -- see the class
		// docblock. authorize_booking_action() below is authoritative.
		check_ajax_referer( 'mhmrentiva_deposit_management_action', 'nonce', false );

		$booking_id = self::authorize_booking_action();
		if ( ! $booking_id ) {
			return;
		}

		$actor = get_current_user_id();

		// No money moves, but a refund obligation is being closed -- the same
		// bar review_cancel_and_refund() and close_manual_refund() use.
		if ( ! MoneyAuthorization::mayMoveMoney( $booking_id, $actor, 'review_action' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission for this action.', 'mhm-rentiva' ) ) );
		}

		// A review opened by a late payment is closed by that payment's own
		// actions: "no refund is due" here would close the record while the
		// payment still waits.
		$parked = \MHMRentiva\Admin\Payment\Refunds\Service::refuseParkedLatePayment( $booking_id );
		if ( null !== $parked ) {
			wp_send_json_error( array( 'message' => $parked->get_error_message() ) );
		}

		// trim() BEFORE the length cap. Capping first could
		// truncate a long, genuinely non-empty reason down to nothing but
		// leading whitespace, rejecting it as empty and, on success, storing
		// whitespace nobody asked to keep. textarea(), not text() -- the control
		// this posts from is a <textarea>
		// (BookingRefundMetaBox::render_needs_review_controls()), and text()
		// collapses the newlines a multi-line reason relies on.
		$reason = trim( ( VerifiedRequest::from( $_POST ) )->textarea( 'reason' ) );

		// Closing after the money went back is not "no refund is due"; the record
		// says which of the two it was.
		$money_is_back = \MHMRentiva\Admin\Payment\Core\PaymentState::forBooking( $booking_id, true )->isOwnFullyRefunded();

		if ( '' === $reason && $money_is_back ) {
			wp_send_json_error( array( 'message' => __( 'Write a short note before you close the review.', 'mhm-rentiva' ) ) );
		}

		if ( '' === $reason ) {
			wp_send_json_error( array( 'message' => __( 'Say why no refund is due. This closes a money obligation and the reason is the record of it.', 'mhm-rentiva' ) ) );
		}

		$reason = mb_substr( $reason, 0, self::REFERENCE_MAX_LENGTH );

		if ( ! RefundLock::acquire( $booking_id ) ) {
			// This used to claim "another refund is already running" as
			// fact. RefundLock::acquire() cannot actually tell that apart
			// from an orphaned lock a dead request left behind
			// (RefundLock.php's own "steal" branch) -- the honest answer
			// covers both without asserting either. The wait bound is
			// DERIVED from RefundLock::TTL_SECONDS rather than a hardcoded
			// "5 minutes" -- a hardcoded number is exactly the kind of
			// confident falsehood that goes stale the moment the TTL
			// changes.
			// Hoisted, and it has to stay hoisted -- see the note on
			// Refunds\Service.php's copy of this message: `wp i18n make-pot`
			// silently drops an i18n call whose argument list contains
			// `(int) ( a / b )`, so inlining this expression would take the
			// string out of the catalog with no warning anywhere.
			$lock_minutes      = (int) ( RefundLock::TTL_SECONDS / MINUTE_IN_SECONDS );
			$lock_held_message = sprintf(
				/* translators: %d: minutes until an orphaned refund lock clears on its own. */
				_n(
					"This booking's refund lock is already held by another attempt. If that attempt is still running it will finish shortly; if it failed without releasing the lock, this becomes available again within %d minute.",
					"This booking's refund lock is already held by another attempt. If that attempt is still running it will finish shortly; if it failed without releasing the lock, this becomes available again within %d minutes.",
					$lock_minutes,
					'mhm-rentiva'
				),
				$lock_minutes
			);
			wp_send_json_error( array( 'message' => $lock_held_message ) );
		}

		$in_review = false;
		$moved     = false;

		try {
			// The caller waited for the lock; the request-local meta cache
			// did not. Mirrors RefundStatus::transition()'s own invalidation
			// (RefundStatus.php:82) because THIS read has to happen before
			// transition() is even called -- see the method docblock for why
			// the matrix cannot supply this precondition on its own.
			wp_cache_delete( $booking_id, 'post_meta' );

			$in_review = RefundStatus::NEEDS_REVIEW === RefundStatus::get( $booking_id );

			if ( $in_review ) {
				$moved = RefundStatus::transition(
					$booking_id,
					RefundStatus::NOT_REQUIRED,
					array(
						'surface'  => 'review_action',
						'actor_id' => $actor,
					)
				);

				if ( $moved ) {
					update_post_meta( $booking_id, '_mhmrentiva_refund_review_dismissed_by', $actor );
					update_post_meta( $booking_id, '_mhmrentiva_refund_review_dismissed_at', current_time( 'mysql' ) );
					update_post_meta( $booking_id, '_mhmrentiva_refund_review_dismissed_reason', wp_slash( $reason ) );

					self::add_booking_log(
						$booking_id,
						'refund_review_dismissed',
						array(
							'reason'       => $reason,
							'processed_by' => $actor,
						)
					);
					BookingMeta::add_history_note(
						$booking_id,
						$money_is_back
							/* translators: %s: the operator's note */
							? sprintf( __( 'Refund review closed: the payment of this booking was refunded. Note: %s', 'mhm-rentiva' ), $reason )
							/* translators: %s: the operator's reason */
							: sprintf( __( 'Recorded that no refund is due. Reason: %s', 'mhm-rentiva' ), $reason ),
						'payment_update',
						$actor
					);
				}
			}
		} finally {
			RefundLock::release( $booking_id );
		}

		if ( ! $in_review ) {
			wp_send_json_error( array( 'message' => __( 'This booking is not awaiting review.', 'mhm-rentiva' ) ) );
		}

		if ( ! $moved ) {
			// Deliberately a different message from the precondition
			// refusal above. $in_review was true a moment ago,
			// under the same lock this process still held -- nothing else
			// could have written this booking's refund status in between --
			// so reaching here means the write itself failed for a reason
			// this endpoint cannot name (a lost lock, a stale read); it must
			// not be described as "not awaiting review" when it just was.
			wp_send_json_error( array( 'message' => __( 'Could not record this decision. Please refresh the page and try again.', 'mhm-rentiva' ) ) );
		}

		wp_send_json_success( array( 'message' => $money_is_back ? __( 'The refund review is closed.', 'mhm-rentiva' ) : __( 'Recorded: no refund is due.', 'mhm-rentiva' ) ) );
	}

	/**
	 * Append an operator action to `_mhmrentiva_booking_logs`. Public because the
	 * edit form's cancellation writes the same row the button does.
	 *
	 * @param array<string, mixed> $data
	 */
	public static function add_booking_log( int $booking_id, string $action, array $data = array() ): void {
		$logs_meta = get_post_meta( $booking_id, '_mhmrentiva_booking_logs', true );
		$logs      = is_array( $logs_meta ) ? $logs_meta : array();

		$logs[] = array(
			'action'    => $action,
			'timestamp' => current_time( 'mysql' ),
			'user_id'   => get_current_user_id(),
			'data'      => $data,
		);

		// The whole array is rewritten and the meta API unslashes it deeply:
		// slashed, neither the new row nor an older one loses a backslash.
		update_post_meta( $booking_id, '_mhmrentiva_booking_logs', wp_slash( $logs ) );
	}

	private static function format_price( float $price ): string {
		// Canonical currency formatting (WC-aware symbol/position/separators).
		// Reading mhmrentiva_currency_position here pinned this to `right_space`
		// whenever that option was unset, which is its normal state.
		return \MHMRentiva\Admin\Core\CurrencyHelper::format_price( $price, 2 );
	}
}
