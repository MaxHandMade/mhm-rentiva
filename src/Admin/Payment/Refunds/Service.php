<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\Refunds;

if (!defined('ABSPATH')) {
    exit;
}

use MHMRentiva\Admin\Booking\Core\PaymentView;
use MHMRentiva\Admin\Core\CurrencyHelper;
use MHMRentiva\Admin\Emails\Notifications\RefundNotifications;
use MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger as Logger;
use MHMRentiva\Admin\Payment\Core\Money;
use MHMRentiva\Admin\Payment\Core\MoneyAuthorization;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\Core\RefundLock;
use MHMRentiva\Admin\Payment\Core\RefundStatus;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\PickupPayment;
use MHMRentiva\Admin\Payment\Remaining\LatePayment;
use MHMRentiva\Admin\Payment\Remaining\RemainingPolicy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Service {

	/**
	 * Bookings whose refund operation is currently running, keyed by id.
	 *
	 * Per booking, not global: a cron pass can refund several bookings inside
	 * one request, and a single boolean would silence every booking after the
	 * first. Always released in a finally block -- a flag left standing after
	 * an exception makes every later refund in the request go out with no
	 * e-mail at all, which is the failure mode nobody notices.
	 *
	 * @var array<int, true>
	 */
	private static array $inFlight = array();

	/**
	 * Bookings whose money step this request is in, from the lock to its
	 * release (withLock()).
	 *
	 * @var array<int, bool>
	 */
	private static array $locked = array();

	/**
	 * Is a Service-driven refund operation running for this booking right now?
	 *
	 * WooCommerceBridge::handle_order_refunded() asks this to decide whether it
	 * owns the customer e-mail. When the answer is yes, Service sends one
	 * e-mail at the end of the whole operation; when it is no -- an admin
	 * refunding from WooCommerce's own order screen -- the hook sends it.
	 */
	public static function isRefundInFlight( int $bookingId ): bool {
		return isset( self::$inFlight[ $bookingId ] );
	}

	/**
	 * Refund an amount of a booking's money.
	 *
	 * @return array{mhmrentiva_refund: string, mhmrentiva_refund_msg: string}|\WP_Error
	 *         WP_Error `mhmrentiva_refund_unattributable` when the booking's
	 *         share of its order is not certain (refuseUnattributable());
	 *         `mhmrentiva_refund_parked_payment` while a payment that arrived
	 *         after the cancellation waits for review (refuseParkedLatePayment()).
	 */
	public static function process( int $bookingId, int $amountKurus, string $reason, int $actorId, string $surface = '' ): array|\WP_Error {
		// First statement, on purpose: every caller of this method
		// inherits the gate whether it remembers to ask or not. Before this
		// task the question lived at each call site instead, and one of them
		// -- Actions::refund_booking() -- never asked at all.
		//
		// Always asks as 'service', regardless of who is calling -- even when
		// the caller is CancellationHandler::process_refund(), which already
		// asked the SAME actor one layer up as 'refund' (or cancel_booking()'s
		// own outer gate, as 'cancel'). That is a deliberate double-ask, not a
		// redundant one: by the time this ask runs, the outer ask has already
		// let settle_refund() take RefundLock and write the 'pending' status.
		// A future surface-aware filter that allows the outer ask and refuses
		// this one would refuse here AFTER that lock and write already
		// happened -- and the caller-side code records that as
		// 'reason' => 'validator_refused', a label that would then describe a
		// permission refusal, not a validator one. Threading
		// the caller's own surface through this ask was judged out of this
		// task's scope; a surface-aware filter has to account for the
		// two-ask sequence itself.
		if ( ! MoneyAuthorization::mayMoveMoney( $bookingId, $actorId, 'service' ) ) {
			self::logRefusedMoneyMove( $bookingId );

			return array(
				'mhmrentiva_refund'     => '0',
				'mhmrentiva_refund_msg' => __( 'You do not have permission to move money on this booking.', 'mhm-rentiva' ),
			);
		}

		$parked = self::refuseParkedLatePayment( $bookingId );
		if ( null !== $parked ) {
			return $parked;
		}

		$unattributable = self::refuseUnattributable( $bookingId, $surface );
		if ( null !== $unattributable ) {
			return $unattributable;
		}

		// Payment-history scope (PaymentView) around the locked refund; the
		// WooCommerce refund hook it fires stays inside (one row).
		$scope = PaymentView::begin( $bookingId );
		try {
			return self::withLock(
				$bookingId,
				static function () use ( $bookingId, $amountKurus, $reason, $surface ): array {
					// The flag goes up before validation, not after. Validation resolves a
					// PaymentState and touches WooCommerce objects, so it is part of the
					// operation this booking owns; a throw there has to unwind the flag
					// exactly like a throw in the refund loop. Raising it after validation
					// leaves a window the finally block does not cover.
					self::$inFlight[ $bookingId ] = true;

					try {
						$validation = RefundValidator::validatePartialRefund( $bookingId, $amountKurus );

						if ( ! $validation['valid'] ) {
							self::closeRefusedByValidator( $bookingId, $validation['message'], $surface );

							return array(
								'mhmrentiva_refund'     => '0',
								'mhmrentiva_refund_msg' => $validation['message'],
							);
						}

						$operation = self::runOperation( $bookingId, $validation['amount'], $reason, $surface );
					} finally {
						unset( self::$inFlight[ $bookingId ] );
					}

					return self::finish( $bookingId, $operation, $reason, $surface );
				},
				$surface
			);
		} finally {
			PaymentView::end( $scope );
		}
	}

	/**
	 * Refund everything still refundable on a booking.
	 *
	 * @return array{mhmrentiva_refund: string, mhmrentiva_refund_msg: string}|\WP_Error
	 *         WP_Error `mhmrentiva_refund_unattributable` or
	 *         `mhmrentiva_refund_parked_payment`, as process().
	 */
	public static function processFullRefund( int $bookingId, string $reason, int $actorId, string $surface = '' ): array|\WP_Error {
		// See process() above -- the same gate, the same reason it is the
		// first statement, the same 'service' surface, and the same
		// two-ask-sequence note.
		if ( ! MoneyAuthorization::mayMoveMoney( $bookingId, $actorId, 'service' ) ) {
			self::logRefusedMoneyMove( $bookingId );

			return array(
				'mhmrentiva_refund'     => '0',
				'mhmrentiva_refund_msg' => __( 'You do not have permission to move money on this booking.', 'mhm-rentiva' ),
			);
		}

		$parked = self::refuseParkedLatePayment( $bookingId );
		if ( null !== $parked ) {
			return $parked;
		}

		$unattributable = self::refuseUnattributable( $bookingId, $surface );
		if ( null !== $unattributable ) {
			return $unattributable;
		}

		// Payment-history scope (PaymentView) around the locked refund; the
		// WooCommerce refund hook it fires stays inside (one row).
		$scope = PaymentView::begin( $bookingId );
		try {
			return self::withLock(
				$bookingId,
				static function () use ( $bookingId, $reason, $surface ): array {
					self::$inFlight[ $bookingId ] = true;

					try {
						$validation = RefundValidator::validateFullRefund( $bookingId );

						if ( ! $validation['valid'] ) {
							self::closeRefusedByValidator( $bookingId, $validation['message'], $surface );

							return array(
								'mhmrentiva_refund'     => '0',
								'mhmrentiva_refund_msg' => $validation['message'],
							);
						}

						$operation = self::runOperation( $bookingId, $validation['amount'], $reason, $surface );
					} finally {
						unset( self::$inFlight[ $bookingId ] );
					}

					return self::finish( $bookingId, $operation, $reason, $surface );
				},
				$surface
			);
		} finally {
			PaymentView::end( $scope );
		}
	}

	/**
	 * Refund an amount of one order of a booking, and only of that order.
	 *
	 * Where process() takes the amount from the booking's paid orders in turn,
	 * the first one first, a payment that has to go back on its own -- a
	 * remainder paid after the booking was cancelled, while the deposit is
	 * kept -- names its order here instead. Refused, with nothing refunded: an order that is
	 * not this booking's (neither a line nor the order itself carries its id),
	 * one that was never paid, one that carries another booking or another
	 * product (its total is not this booking's money alone: refund it by hand
	 * from the order), and an amount above what that order can still give
	 * back -- the rest is never taken from another order.
	 *
	 * The same gate, lock, status record and single e-mail as process() --
	 * and stricter in one respect: when the booking's refund record cannot
	 * move to pending, nothing is refunded at all.
	 *
	 * @return array{mhmrentiva_refund: string, mhmrentiva_refund_msg: string}
	 */
	public static function processOrder( int $bookingId, int $orderId, int $amountKurus, string $reason, int $actorId, string $surface = '' ): array {
		// See process(): the gate is the first statement, asked as 'service'.
		if ( ! MoneyAuthorization::mayMoveMoney( $bookingId, $actorId, 'service' ) ) {
			self::logRefusedMoneyMove( $bookingId );

			return array(
				'mhmrentiva_refund'     => '0',
				'mhmrentiva_refund_msg' => __( 'You do not have permission to move money on this booking.', 'mhm-rentiva' ),
			);
		}

		$scope = PaymentView::begin( $bookingId );
		try {
			return self::withLock(
				$bookingId,
				static function () use ( $bookingId, $orderId, $amountKurus, $reason, $surface ): array {
					// withLock() has asked for pending. A refund record that has
					// no edge to it (a closed one, or a hand transfer still
					// waiting) could not record what follows either, and a
					// refund nobody recorded tells the operator nothing about
					// money still to be handed over. Nothing moves then.
					$recorded = RefundStatus::get( $bookingId );
					if ( RefundStatus::PENDING !== $recorded ) {
						return array(
							'mhmrentiva_refund'     => '0',
							'mhmrentiva_refund_msg' => self::recordRefusal( $recorded, $orderId ),
						);
					}

					self::$inFlight[ $bookingId ] = true;

					try {
						$refusal = self::orderTargetRefusal( $bookingId, $orderId, $amountKurus );

						if ( null !== $refusal ) {
							self::closeRefusedByValidator( $bookingId, $refusal, $surface );

							return array(
								'mhmrentiva_refund'     => '0',
								'mhmrentiva_refund_msg' => $refusal,
							);
						}

						$operation = self::runOperation( $bookingId, $amountKurus, $reason, $surface, array( $orderId ) );
					} finally {
						unset( self::$inFlight[ $bookingId ] );
					}

					return self::finish( $bookingId, $operation, $reason, $surface );
				},
				$surface
			);
		} finally {
			PaymentView::end( $scope );
		}
	}

	/**
	 * Why this order cannot be refunded for this booking; null when it can.
	 * Asked under the refund lock, with the order read from the database.
	 */
	private static function orderTargetRefusal( int $bookingId, int $orderId, int $amountKurus ): ?string {
		$booking = RefundValidator::validateBooking( $bookingId );
		if ( ! $booking['valid'] ) {
			return (string) $booking['message'];
		}

		if ( $amountKurus <= 0 ) {
			return __( 'Invalid refund amount', 'mhm-rentiva' );
		}

		PaymentState::forgetLoadedOrders( array( $orderId ) );
		$order = $orderId > 0 && function_exists( 'wc_get_order' ) ? wc_get_order( $orderId ) : false;

		$belongs = false;
		if ( $order instanceof \WC_Order && 'shop_order' === $order->get_type() ) {
			$belongs = (int) $order->get_meta( '_mhmrentiva_booking_id', true ) === $bookingId;
			foreach ( $order->get_items() as $item ) {
				if ( (int) $item->get_meta( '_mhmrentiva_booking_id', true ) === $bookingId ) {
					$belongs = true;
				}
			}
		}
		if ( ! $order instanceof \WC_Order || ! $belongs ) {
			return sprintf(
				/* translators: %d: the WooCommerce order id. */
				__( 'Order #%d is not an order of this booking, so it was not refunded.', 'mhm-rentiva' ),
				$orderId
			);
		}

		if ( null === $order->get_date_paid() ) {
			return sprintf(
				/* translators: %d: the WooCommerce order id. */
				__( 'Order #%d was never paid, so there is nothing to refund on it.', 'mhm-rentiva' ),
				$orderId
			);
		}

		if ( PaymentState::orderCarriesOtherItems( $order, $bookingId ) ) {
			return sprintf(
				/* translators: %d: the WooCommerce order id. */
				__( 'Order #%d also contains other items, so the share of this booking cannot be refunded automatically. Refund it by hand from the order.', 'mhm-rentiva' ),
				$orderId
			);
		}

		$available = Money::toMinor( $order->get_remaining_refund_amount() );
		if ( $available <= 0 ) {
			return __( 'No amount left to refund', 'mhm-rentiva' );
		}
		if ( $amountKurus > $available ) {
			return sprintf(
				/* translators: %d: the WooCommerce order id. */
				__( 'The refund amount is more than order #%d can still give back.', 'mhm-rentiva' ),
				$orderId
			);
		}

		return null;
	}

	/**
	 * Refuse the general refund of a booking that has a payment waiting which
	 * arrived after its cancellation (LatePayment).
	 *
	 * The general refund takes its amount from the booking's paid orders in
	 * turn, the first one first: asked to give back the late payment, it would
	 * return the deposit the cancellation kept. While that payment waits, its
	 * own two actions are the only way money moves on the booking -- refund
	 * that order (processOrder()) or reopen the booking. Nothing is written
	 * and the refund record is left as it is. Only a booking whose remainder
	 * is collected online can have such a payment waiting.
	 */
	public static function refuseParkedLatePayment( int $bookingId ): ?\WP_Error {
		wp_cache_delete( $bookingId, 'post_meta' );

		if ( LatePayment::parked_order_id( $bookingId ) <= 0 ) {
			return null;
		}

		return new \WP_Error(
			'mhmrentiva_refund_parked_payment',
			__( 'This booking has a late payment waiting for review. Use the late payment actions to refund or reopen it.', 'mhm-rentiva' )
		);
	}

	/**
	 * Refuse an automatic refund of a booking paid in an order with other
	 * items, unless its own share of that order is certain.
	 *
	 * Another booking's line or another product's sits in the same order. The
	 * share goes back on the booking's own lines (runOperation()); whenever it
	 * cannot be told for certain (PaymentState::ownShareRefusal()), nothing is
	 * refunded, the booking is parked for a human (needs_review) and the
	 * refusal is logged with its reason. A booking collected at pickup is
	 * refused only while its share still holds money: with none left there is
	 * nothing to settle by hand.
	 *
	 * Decided under the refund lock, on fresh meta; the lock is re-entrant, so
	 * a caller already holding it (the cancellation flow) asks the same way.
	 * The park lands from an empty refund status -- the cancellation flow asks
	 * before it writes pending -- or from an earlier "no refund is due". When the lock cannot be taken, null: the
	 * refund path that follows reports the held lock itself.
	 *
	 * @param bool $fromReview May a booking that waits for review be refunded?
	 *                         Its money may have been given back by hand, so
	 *                         only an operator who asks for the refund itself
	 *                         takes it out of there, never a cancellation.
	 */
	public static function refuseUnattributable( int $bookingId, string $surface = '', bool $fromReview = true ): ?\WP_Error {
		wp_cache_delete( $bookingId, 'post_meta' );
		$online = RemainingPolicy::ONLINE === RemainingPolicy::of_booking( $bookingId );
		// Whether a paid order is shared does not change under the lock.
		if ( ! $online && ! PaymentState::forBooking( $bookingId )->sharesAnOrder() ) {
			return null;
		}

		if ( ! RefundLock::acquire( $bookingId ) ) {
			return null;
		}

		try {
			wp_cache_delete( $bookingId, 'post_meta' );

			$state = PaymentState::forBooking( $bookingId, true );
			if ( $online ? ! $state->isUnattributable() : $state->ownRefundable() <= 0 ) {
				return null;
			}

			$refusal = $state->ownShareRefusal();
			if ( '' === $refusal && ! $fromReview && RefundStatus::NEEDS_REVIEW === RefundStatus::get( $bookingId ) ) {
				$refusal = 'in_review';
			}
			if ( '' === $refusal ) {
				return null;
			}

			$message = 'in_review' === $refusal
				? __( 'This booking was already waiting for a refund review, so nothing was refunded automatically. Open the booking and finish the review there.', 'mhm-rentiva' )
				: __( 'This booking was paid in an order with other items, so its share cannot be refunded automatically. Refund it by hand from the order.', 'mhm-rentiva' );

			$parked = RefundStatus::transition(
				$bookingId,
				RefundStatus::NEEDS_REVIEW,
				array(
					'reason'  => RefundStatus::REASON_UNATTRIBUTABLE,
					'surface' => $surface,
				)
			);

			// Any other status has no edge to needs_review. When the matrix
			// refused, the booking is not parked -- unless an earlier try parked
			// it already: say which status blocked it, in the log and in what
			// the caller shows.
			$parked = $parked || RefundStatus::NEEDS_REVIEW === RefundStatus::get( $bookingId );
			if ( ! $parked ) {
				$message = sprintf(
					/* translators: %s: the booking's current refund status, which has no edge to needs_review. */
					__( "This booking was paid in an order with other items, so its share cannot be refunded automatically, and it could not be flagged for review: its refund status is '%s'. Refund it by hand from the order.", 'mhm-rentiva' ),
					RefundStatus::get( $bookingId )
				);
			}
			if ( $state->refundSentUnrecorded() ) {
				$message = self::sentUnrecordedMessage();
			}

			Logger::error_linked(
				$message,
				$bookingId,
				array(
					'surface' => $surface,
					'reason'  => $parked ? 'refund_unattributable' : 'refund_unattributable_not_parked',
					'refusal' => $refusal,
				),
				Logger::CATEGORY_SYSTEM
			);

			return new \WP_Error( 'mhmrentiva_refund_unattributable', $message );
		} finally {
			RefundLock::release( $bookingId );
		}
	}

	/**
	 * A refused money-move attempt is exactly the event an operator needs
	 * after the fact -- this task's whole point is that a caller (like
	 * Actions::refund_booking()) can now reach this refusal having never
	 * asked the question itself, so nothing else in the tree is guaranteed
	 * to have logged the attempt. Mirrors the shape
	 * CancellationHandler::process_refund()'s own refusal branch already
	 * uses, one layer up.
	 */
	private static function logRefusedMoneyMove( int $bookingId ): void {
		Logger::add(
			array(
				'gateway'    => 'refund_service',
				'action'     => 'refund',
				'status'     => 'error',
				'booking_id' => $bookingId,
				'message'    => __( 'Refund not attempted: this request was not attributed to a user allowed to move money.', 'mhm-rentiva' ),
			)
		);
	}

	/**
	 * Serialise the money step per booking.
	 *
	 * The in-flight flag above and this lock answer different questions and
	 * both stay: $inFlight decides who owns the customer e-mail inside ONE
	 * request, the lock decides whether a SECOND request may run at all.
	 *
	 * @param callable(): array{mhmrentiva_refund: string, mhmrentiva_refund_msg: string} $operation
	 * @return array{mhmrentiva_refund: string, mhmrentiva_refund_msg: string}
	 */
	private static function withLock( int $bookingId, callable $operation, string $surface = '' ): array {
		// The lock is re-entrant, so it does not stop a listener that asks for
		// the same refund while this one is still being decided or written.
		if ( isset( self::$locked[ $bookingId ] ) || ! RefundLock::acquire( $bookingId ) ) {
			// Was "another refund is already running",
			// stated as fact. RefundLock::acquire() cannot tell that apart
			// from an orphaned lock a dead request left behind (RefundLock.php's
			// own "steal" branch) -- the same fix as the two AJAX surfaces
			// in DepositManagementAjax.php that return this exact string.
			// The wait bound is DERIVED from
			// RefundLock::TTL_SECONDS, not a hardcoded "5 minutes" that
			// would silently go stale the moment the TTL changes.
			// Hoisted, and it has to stay hoisted: `wp i18n make-pot` silently
			// drops an i18n call whose argument list contains a cast applied to
			// a parenthesised expression -- `(int) ( a / b )`. Measured
			// 2026-08-24 against the generator: the same _n() extracts with
			// `$var`, with `(int) ceil( a / b )`, with a bare constant and with
			// a class constant, and vanishes with `(int) ( a / b )`. No warning
			// is printed, so the string ships with no catalog entry and the
			// i18n gate stays green.
			$lock_minutes = (int) ( RefundLock::TTL_SECONDS / MINUTE_IN_SECONDS );

			return array(
				'mhmrentiva_refund'     => '0',
				'mhmrentiva_refund_msg' => sprintf(
					/* translators: %d: minutes until an orphaned refund lock clears on its own. */
					_n(
						"This booking's refund lock is already held by another attempt. If that attempt is still running it will finish shortly; if it failed without releasing the lock, this becomes available again within %d minute.",
						"This booking's refund lock is already held by another attempt. If that attempt is still running it will finish shortly; if it failed without releasing the lock, this becomes available again within %d minutes.",
						$lock_minutes,
						'mhm-rentiva'
					),
					$lock_minutes
				),
			);
		}

		// Waiting for the lock is only half of it: $operation() (the validator,
		// via PaymentState::forBooking()) is about to read booking meta that a
		// concurrent request may just have written and committed. WordPress's
		// request-local post_meta cache does not know that -- it can still be
		// serving a snapshot taken before this acquire() succeeded. Without
		// this, the critical section decides on data that predates the lock it
		// just waited for. Same fix, same reasoning, as
		// RemainingPaymentHandler::resolve_remaining_order(): "Serialisation
		// without freshness is not mutual exclusion."
		wp_cache_delete( $bookingId, 'post_meta' );

		// finish() below writes a terminal status through RefundStatus::transition(),
		// and the matrix only reaches completed/manual_pending/partial_failure/failed
		// FROM pending -- never directly from the empty string. CancellationHandler
		// already writes pending before it ever calls in here, so for that caller
		// this is a same-value no-op (transition() reports "nothing changed" and
		// skips the hook). For a caller that reaches this class directly --
		// DepositManagementAjax, Actions.php, a future integration -- this is the
		// only place that establishes the precondition finish() now depends on;
		// without it, a direct caller's terminal write would be silently refused
		// by the matrix and the booking would carry no record at all of what its
		// own refund operation just did.
		self::$locked[ $bookingId ] = true;
		try {
			RefundStatus::transition( $bookingId, RefundStatus::PENDING, array( 'surface' => $surface ) );

			$result = $operation();
		} finally {
			unset( self::$locked[ $bookingId ] );
			RefundLock::release( $bookingId );
		}

		// Staff may have given the rest back from the order's screen meanwhile,
		// and could not write the record while it was locked here. Who locked it
		// before this asks once they have let go (CancellationHandler).
		if ( ! RefundLock::isHeld( $bookingId ) ) {
			self::settleOutside( $bookingId );
		}

		return $result;
	}

	/**
	 * Staff gave the rest back from the order's own screen after a refund here
	 * broke off. Nothing is left to refund, and what this plugin had recorded
	 * before still has to be handed over: the record asks for that now.
	 * While a refund runs here the record is pending, and this does nothing.
	 *
	 * Called while WooCommerce still writes the refund that gave it back, and
	 * WooCommerce deletes a refund whose listeners throw: nothing leaves here.
	 * When another request holds the lock, that request asks again once it has
	 * let go (withLock(), CancellationHandler).
	 */
	public static function settleOutside( int $bookingId ): void {
		try {
			if ( ! self::onlyHandTransferIsLeft( $bookingId ) || ! RefundLock::acquire( $bookingId ) ) {
				return;
			}
		} catch ( \Throwable $e ) {
			self::logSettleFailure( $bookingId, $e );
			return;
		}

		try {
			wp_cache_delete( $bookingId, 'post_meta' );
			if ( ! self::onlyHandTransferIsLeft( $bookingId ) ) {
				return;
			}

			foreach ( array( RefundStatus::PENDING, RefundStatus::MANUAL_PENDING ) as $status ) {
				try {
					RefundStatus::transition( $bookingId, $status );
				} catch ( \Throwable $e ) {
					// The status is written before its listeners hear of it, so
					// one that fails must not leave the record on pending.
					self::logSettleFailure( $bookingId, $e );
				}
			}
		} catch ( \Throwable $e ) {
			self::logSettleFailure( $bookingId, $e );
		} finally {
			RefundLock::release( $bookingId );
		}
	}

	/** @phpstan-impure Asked again under the lock: another request may have written since. */
	private static function onlyHandTransferIsLeft( int $bookingId ): bool {
		return in_array( RefundStatus::get( $bookingId ), array( RefundStatus::PARTIAL_FAILURE, RefundStatus::FAILED ), true )
			&& PaymentState::forBooking( $bookingId, true )->isOwnFullyRefunded()
			&& PaymentState::byHand( $bookingId ) > 0;
	}

	private static function logSettleFailure( int $bookingId, \Throwable $e ): void {
		try {
			Logger::add(
				array(
					'gateway'    => 'refund_service',
					'action'     => 'refund_settled_outside',
					'status'     => 'error',
					'booking_id' => $bookingId,
					'message'    => $e->getMessage(),
				)
			);
		} catch ( \Throwable $unlogged ) {
			unset( $unlogged ); // The log is a post with listeners of its own; the refund's record matters more.
		}
	}

	/**
	 * Close the pending marker withLock() raised, on the one path that never
	 * reaches finish().
	 *
	 * The marker goes up unconditionally; validation refuses conditionally.
	 * Between those two facts sits a booking that says "Refund
	 * in progress" about an operation that was refused before it ran, on a
	 * path where nothing else will ever write a terminal status. Spec v3
	 * section 7.5 hangs the stuck-pending rule on the write rather than on
	 * the flow, so it belongs to every path that raises the marker -- not
	 * just to CancellationHandler, which has closed this shape one layer up.
	 *
	 * The log lives here rather than at the caller because this is where the
	 * refusal's own words are: a caller that only sees a false return cannot
	 * say why the refund was refused.
	 */
	private static function closeRefusedByValidator( int $bookingId, string $message, string $surface = '' ): void {
		$recorded = RefundStatus::transition(
			$bookingId,
			RefundStatus::FAILED,
			array(
				'surface' => $surface,
				'reason'  => 'validator_refused',
			)
		);

		if ( ! $recorded ) {
			// The matrix refused FAILED, so refund_status already holds a
			// terminal value someone else wrote -- there is no stuck pending
			// to close and no new fact to record.
			return;
		}

		Logger::error_linked(
			$message,
			$bookingId,
			array( 'reason' => 'validator_refused' ),
			Logger::CATEGORY_SYSTEM
		);
	}

	/**
	 * Refund an amount across the booking's paid orders, original first.
	 *
	 * Each order is refunded by at most its own remaining balance, so the
	 * operation never asks WooCommerce for more than one order can give back
	 * (wc_create_refund() rejects that outright, WC 11.0.1 :584-586). The
	 * refund_payment flag is decided per order rather than per booking: a
	 * deposit paid by card and a remainder paid by transfer are two different
	 * answers, and collapsing them to "manual" would record a refund for the
	 * card without moving the money.
	 *
	 * auto_refunded and manual_refunded (both minor units, summing to
	 * 'refunded') carry the same per-order split forward: 'mode' alone
	 * collapses a mixed operation to a single word, which is exactly the
	 * messaging defect -- an operator told "transfer the amount above
	 * manually" for the WHOLE total when only part of it never touched a
	 * gateway. RefundNotifications::notify() reads these two to tell the
	 * two amounts apart.
	 *
	 * With $onlyOrders the amount is taken from those orders and no other
	 * (processOrder()): the caller has established that they are this
	 * booking's and paid.
	 *
	 * When one of the orders is shared, each order gives back the booking's own
	 * part of it and no more, a shared one on the booking's own lines. The
	 * orders are read from the database, and all of them must be able to pay
	 * before the first one does.
	 *
	 * @param int[]|null $onlyOrders
	 * @return array{ok: bool, refunded: int, auto_refunded: int, manual_refunded: int, mode: string, txn_ids: array<int, string>, channel: string, message: string, order_refunds: array<int, string>}
	 */
	private static function runOperation( int $bookingId, int $amountKurus, string $reason, string $surface = '', ?array $onlyOrders = null ): array {
		$state   = PaymentState::forBooking( $bookingId, true );
		$orders  = $onlyOrders ?? $state->orders();
		$own     = null === $onlyOrders && $state->sharesAnOrder();
		$channel = array() === $orders
			? RefundValidator::CHANNEL_OFFLINE
			: RefundValidator::CHANNEL_WOOCOMMERCE;

		if ( RefundValidator::CHANNEL_OFFLINE === $channel ) {
			// Nothing to call: there is no gateway behind offline money. The
			// refund is a bookkeeping record and the success path writes it.
			return array(
				'ok'              => true,
				'refunded'        => $amountKurus,
				'auto_refunded'   => 0,
				'manual_refunded' => $amountKurus,
				'mode'            => RefundValidator::MODE_MANUAL,
				'txn_ids'         => array( 'manual_' . wp_generate_uuid4() ),
				'channel'         => $channel,
				'message'         => '',
				'order_refunds'   => array(),
			);
		}

		// The caller read the booking before the lock. A review closed since then
		// may mean the share was given back by hand, and nothing on the order
		// says so (BookingDepositMetaBox::can_refund_from_deposit_screen()).
		if ( $own && RefundStatus::NOT_REQUIRED === RefundStatus::get( $bookingId ) ) {
			return self::nothingMoved( $channel, self::recordRefusal( RefundStatus::NOT_REQUIRED, (int) reset( $orders ) ) );
		}

		// Whoever asks, and however much of it: that money has left already. A
		// shared order is asked below (PaymentState::ownShareRefusal()).
		foreach ( $own ? array() : $orders as $orderId ) {
			$order = wc_get_order( $orderId );
			if ( $order instanceof \WC_Order && PaymentState::missesARefund( $order ) ) {
				return self::nothingMoved( $channel, self::sentUnrecordedMessage() );
			}
		}

		if ( $own && ( '' !== $state->ownShareRefusal() || $amountKurus > $state->ownRefundable() ) ) {
			return self::nothingMoved( $channel, __( 'The order of this booking changed while the refund was being prepared, so nothing was refunded. Check the order, then try again.', 'mhm-rentiva' ) );
		}

		$outstanding    = $amountKurus;
		$refunded       = 0;
		$autoRefunded   = 0;
		$manualRefunded = 0;
		$txnIds         = array();
		$orderRefunds   = array();
		$allAuto        = true;

		foreach ( $orders as $orderId ) {
			if ( $outstanding <= 0 ) {
				break;
			}

			if ( $own ) {
				// An earlier leg ran a payment method and its listeners.
				PaymentState::forgetLoadedOrders( array( $orderId ) );
			}
			$order = wc_get_order( $orderId );

			if ( ! $order instanceof \WC_Order ) {
				continue;
			}

			$share     = $own ? PaymentState::shareOf( $order, $bookingId ) : array();
			$available = $share['left'] ?? Money::toMinor( $order->get_remaining_refund_amount() );

			if ( $available <= 0 ) {
				continue;
			}

			$leg   = min( $outstanding, $available );
			$lines = array();
			if ( $share['shared'] ?? false ) {
				$lines = PaymentState::refundLinesOf( $order, $bookingId, $leg );
				if ( null === $lines ) {
					// It could pay a moment ago. The amount stays outstanding.
					break;
				}
			}
			$mode = RefundValidator::modeForOrder( $order );

			if ( RefundValidator::MODE_AUTO !== $mode ) {
				$allAuto = false;
			}

			// WooCommerce deletes the refund when a listener throws after the
			// payment method has sent the money (wc_create_refund()). It marks
			// the refund as paid right after the method answered, and saves it:
			// asked before that save, on this very refund and no other.
			$sent = false;
			$ours = null;
			$name = static function ( $created, $args ) use ( &$ours, $bookingId, $mode ): void {
				if ( is_array( $args ) && ( $args['mhmrentiva_booking_id'] ?? 0 ) === $bookingId ) {
					$ours = $created;
					if ( RefundValidator::MODE_AUTO !== $mode ) {
						$created->update_meta_data( PaymentState::META_BY_HAND, (string) $bookingId );
					}
				}
			};
			$note = static function ( $saved ) use ( &$sent, &$ours ): void {
				if ( null !== $ours && $saved === $ours && $saved->get_refunded_payment() ) {
					$sent = true;
				}
			};
			add_action( 'woocommerce_create_refund', $name, PHP_INT_MIN, 2 );
			add_action( 'woocommerce_before_order_refund_object_save', $note, PHP_INT_MIN );

			$mark = PaymentState::sentMark( $order, $bookingId, $leg );
			try {
				$refund = wc_create_refund(
					array(
						'order_id'              => $orderId,
						'amount'                => Money::toMajor( $leg ),
						'reason'                => '' !== $reason ? $reason : __( 'Refund processed from MHM Rentiva panel', 'mhm-rentiva' ),
						'refund_payment'        => RefundValidator::MODE_AUTO === $mode,
						'line_items'            => $lines,
						'mhmrentiva_booking_id' => $bookingId,
					)
				);
			} finally {
				remove_action( 'woocommerce_create_refund', $name, PHP_INT_MIN );
				remove_action( 'woocommerce_before_order_refund_object_save', $note, PHP_INT_MIN );
			}

			// A refund without an id was not saved, and its payment was not asked for.
			if ( is_wp_error( $refund ) || $refund->get_id() <= 0 ) {
				$message = is_wp_error( $refund ) ? $refund->get_error_message() : '';
				// WooCommerce 11.5 keeps that refund and its error says what
				// happened; a deleted one has lost its id.
				$kept = null !== $ours && $ours->get_id() > 0;
				if ( $sent && ! $kept ) {
					// The cached order still counts the refund that was deleted.
					PaymentState::forgetLoadedOrders( array( $orderId ) );
					$fresh   = wc_get_order( $orderId );
					$message = self::keepSentUnrecorded( $fresh instanceof \WC_Order ? $fresh : $order, $bookingId, $leg, $mark );
				}
				// The flow stops here. Refunds already made are NOT rolled back
				// -- WooCommerce has no such operation -- so the caller records
				// a partial failure and the operator retries the rest. The
				// subtotals reflect only the legs that actually succeeded
				// before this one failed, same as 'refunded' does.
				return array(
					'ok'              => false,
					'refunded'        => $refunded,
					'auto_refunded'   => $autoRefunded,
					'manual_refunded' => $manualRefunded,
					'mode'            => $allAuto ? RefundValidator::MODE_AUTO : RefundValidator::MODE_MANUAL,
					'txn_ids'         => $txnIds,
					// Correction #5: only a leg that ACTUALLY moved money votes
					// here -- the leg that just failed never reached $autoRefunded
					// / $manualRefunded, so this reflects the legs that succeeded
					// before it, not what was attempted.
					'channel'         => ( $autoRefunded > 0 && $manualRefunded > 0 ) ? RefundValidator::CHANNEL_MIXED : $channel,
					'message'         => $message ?: __( 'Failed to create WooCommerce refund', 'mhm-rentiva' ),
					'order_refunds'   => $orderRefunds,
				);
			}

			if ( RefundValidator::MODE_AUTO === $mode ) {
				$autoRefunded += $leg;
			} else {
				$manualRefunded += $leg;
			}

			$txnIds[]                 = (string) $refund->get_id();
			$orderRefunds[ $orderId ] = (string) $refund->get_id();
			$refunded                += $leg;
			$outstanding             -= $leg;

			if ( $share['shared'] ?? false ) {
				self::noteExtras( $orderId, $bookingId );
			}
		}

		if ( 0 === $refunded ) {
			return self::nothingMoved( $channel, __( 'No amount left to refund', 'mhm-rentiva' ) );
		}

		return array(
			'ok'              => $outstanding <= 0,
			'refunded'        => $refunded,
			'auto_refunded'   => $autoRefunded,
			'manual_refunded' => $manualRefunded,
			'mode'            => $allAuto ? RefundValidator::MODE_AUTO : RefundValidator::MODE_MANUAL,
			'txn_ids'         => $txnIds,
			// Both legs genuinely moved money, one auto, one manual: neither
			// CHANNEL_WOOCOMMERCE nor CHANNEL_OFFLINE alone tells a listener
			// that. The offline ledger at CHANNEL_OFFLINE === channel below
			// (finish()) is untouched by this value -- 'mixed' never equals
			// CHANNEL_OFFLINE, so a mixed operation cannot fall into that
			// branch and double-count money PaymentState already sees through
			// the WooCommerce orders themselves.
			'channel'         => ( $autoRefunded > 0 && $manualRefunded > 0 ) ? RefundValidator::CHANNEL_MIXED : $channel,
			'message'         => $outstanding <= 0 ? '' : __( 'Refund could not be completed in full', 'mhm-rentiva' ),
			'order_refunds'   => $orderRefunds,
		);
	}

	/**
	 * The payment method sent the money and the record is gone. Marks the
	 * order, so nothing of it goes back again by itself
	 * (PaymentState::META_SENT_UNRECORDED), and returns what staff must know.
	 *
	 * @param string $mark PaymentState::sentMark() before this refund.
	 */
	private static function keepSentUnrecorded( \WC_Order $order, int $bookingId, int $amount, string $mark ): string {
		$message = sprintf(
			/* translators: 1: amount with currency, 2: booking id. */
			__( 'The payment method sent %1$s back for booking #%2$d, but the refund could not be saved on the order. Do not refund it again: check it with the payment method, then record it by hand on the order.', 'mhm-rentiva' ),
			CurrencyHelper::format_price( (float) Money::toMajor( $amount ), Money::decimals(), $order->get_currency() ),
			$bookingId
		);

		$order->update_meta_data( PaymentState::META_SENT_UNRECORDED, $mark );
		$order->save_meta_data();
		$order->add_order_note( $message );

		return $message;
	}

	/** Why nothing of an order goes back while it misses the record of a refund. */
	private static function sentUnrecordedMessage(): string {
		return __( 'The payment method sent the refund of this booking, but the order has no record of it. Do not refund it again: check it with the payment method, then record it by hand on the order.', 'mhm-rentiva' );
	}

	/** Fees and shipping are no booking's share: the order says they stay. */
	private static function noteExtras( int $orderId, int $bookingId ): void {
		PaymentState::forgetLoadedOrders( array( $orderId ) );
		$order = wc_get_order( $orderId );
		$left  = $order instanceof \WC_Order ? PaymentState::extrasLeft( $order ) : 0;
		if ( $left <= 0 ) {
			return;
		}

		$order->add_order_note(
			sprintf(
				/* translators: 1: booking id, 2: amount with currency. */
				__( 'Booking #%1$d got its own share of this order back. The fees and shipping of the order (%2$s) were not refunded.', 'mhm-rentiva' ),
				$bookingId,
				CurrencyHelper::format_price( (float) Money::toMajor( $left ), Money::decimals(), $order->get_currency() )
			)
		);
	}

	/** What the operator reads when the refund record takes no further refund. */
	private static function recordRefusal( string $recorded, int $orderId ): string {
		return sprintf(
			/* translators: 1: the booking's current refund status, 2: the WooCommerce order id. */
			__( "The refund record of this booking ('%1\$s') cannot take another refund, so nothing was refunded. Refund order #%2\$d from its WooCommerce order screen.", 'mhm-rentiva' ),
			$recorded,
			$orderId
		);
	}

	/**
	 * The result of an operation that ended before any money moved.
	 *
	 * @return array{ok: bool, refunded: int, auto_refunded: int, manual_refunded: int, mode: string, txn_ids: array<int, string>, channel: string, message: string, order_refunds: array<int, string>}
	 */
	private static function nothingMoved( string $channel, string $message ): array {
		return array(
			'ok'              => false,
			'refunded'        => 0,
			'auto_refunded'   => 0,
			'manual_refunded' => 0,
			'mode'            => RefundValidator::MODE_MANUAL,
			'txn_ids'         => array(),
			'channel'         => $channel,
			'message'         => $message,
			'order_refunds'   => array(),
		);
	}

	/**
	 * Close the operation: log it, record it, tell the customer once.
	 *
	 * It exists so the two entry points have one exit, not two.
	 *
	 * @param array{ok: bool, refunded: int, auto_refunded: int, manual_refunded: int, mode: string, txn_ids: array<int, string>, channel: string, message: string, order_refunds: array<int, string>} $operation
	 */
	private static function finish( int $bookingId, array $operation, string $reason, string $surface = '' ): array {
		$atPickup = RefundValidator::CHANNEL_OFFLINE === $operation['channel'] && PayAtPickup::is_marked( $bookingId );
		// Written before anything is said about it: a refund the booking could
		// not record has not happened, and staff can enter it again.
		if ( $atPickup && $operation['ok'] && ! PickupPayment::add_refund( $bookingId, (int) $operation['refunded'], $operation['txn_ids'] ) ) {
			$operation = array(
				'ok'              => false,
				'refunded'        => 0,
				'manual_refunded' => 0,
				'txn_ids'         => array(),
				'message'         => __( 'The refund could not be saved, so nothing was recorded. Please try again in a moment.', 'mhm-rentiva' ),
			) + $operation;
		}

		Logger::add(
			array(
				'gateway'      => $operation['channel'],
				'action'       => 'refund',
				'status'       => $operation['ok'] ? 'success' : 'error',
				'booking_id'   => $bookingId,
				'amount_kurus' => $operation['refunded'],
				'message'      => $operation['ok']
					? __( 'Refund successful', 'mhm-rentiva' )
					: $operation['message'],
				'context'      => array(
					'mode'    => $operation['mode'],
					'txn_ids' => $operation['txn_ids'],
				),
			)
		);

		if ( ! $operation['ok'] ) {
			$message = $operation['message'];
			$state   = PaymentState::forBooking( $bookingId );

			if ( $operation['refunded'] > 0 ) {
				// A retry cannot over-refund -- the validator recomputes a
				// shrunken refundable() against what already moved -- so this
				// is not a money defect. But "refund failed" alone, after a
				// real leg already succeeded, hides that money already left
				// the account; the operator needs both facts in one place.
				$message = sprintf(
					/* translators: 1: the amount already refunded before the failure, 2: the underlying error that stopped the rest */
					__( '%1$s was already refunded before this failed: %2$s', 'mhm-rentiva' ),
					CurrencyHelper::format_price(
						(float) Money::toMajor( $operation['refunded'] ),
						Money::decimals(),
						$state->currency()
					),
					$operation['message']
				);

				// The operation still speaks exactly once, even when it fails
				// partway through: a leg already succeeded, real money already
				// left the account, and the customer must hear about THAT
				// amount -- not zero, and not the amount that was requested.
				// Returning here without this call was the worse defect:
				// "exactly one mail" read as license to send none, on the
				// money path, in the failure case least likely to be
				// exercised before a real customer hit it.
				self::announce( $bookingId, $operation, $state );
			}

			// partial_failure and failed are different facts: the first means
			// money has already left and the operator must finish the job by
			// hand, the second means nothing moved. Collapsing them would hide
			// a real transfer behind the word "failed".
			$refundStatus = $operation['refunded'] > 0 ? RefundStatus::PARTIAL_FAILURE : RefundStatus::FAILED;

			// transition() reports false, and writes nothing, when $bookingId's
			// CURRENT status has no matrix edge to $refundStatus -- reachable
			// today: a booking with two orders whose first leg was already
			// hand-closed to completed_manually (terminal) before a second
			// operation runs on its still-refundable second leg. The payload
			// must report what the store actually holds, never what this call
			// merely attempted -- RefundStatus::get() is the
			// fallback for exactly that refusal.
			$transitioned = RefundStatus::transition(
				$bookingId,
				$refundStatus,
				array(
					'channel' => $operation['channel'],
					'surface' => $surface,
				)
			);

			self::announceCompletion(
				$bookingId,
				$operation + array(
					'refund_status' => $transitioned ? $refundStatus : RefundStatus::get( $bookingId ),
					'currency'      => self::resolveCurrency( $state ),
				)
			);

			// What THIS operation moved, in minor units: a caller tells a
			// partial refund from none by it (the message alone is prose).
			return array(
				'mhmrentiva_refund'                => '0',
				'mhmrentiva_refund_msg'            => $message,
				'mhmrentiva_refunded_minor'        => (int) $operation['refunded'],
				'mhmrentiva_auto_refunded_minor'   => (int) $operation['auto_refunded'],
				'mhmrentiva_manual_refunded_minor' => (int) $operation['manual_refunded'],
			);
		}

		// 'completed' is a claim that the money has already gone back. Only the
		// gateway path can make it: a manual refund is a bookkeeping record and
		// the operator still has to transfer the money by hand. Neither can an
		// operation that finished what an earlier one had begun: that one may
		// have left a part to be transferred.
		$byHand       = RefundValidator::MODE_MANUAL === $operation['mode'] || PaymentState::byHand( $bookingId ) > 0;
		$refundStatus = $byHand ? RefundStatus::MANUAL_PENDING : RefundStatus::COMPLETED;

		// See the failure branch's own comment on $transitioned: the same refusal is reachable here too, when a second
		// operation on this booking runs after an earlier one already
		// reached a DIFFERENT terminal status by another path
		// (completed_manually, completed_externally, not_required).
		$transitioned = RefundStatus::transition(
			$bookingId,
			$refundStatus,
			array( 'channel' => $operation['channel'] )
		);

		$state = PaymentState::forBooking( $bookingId );

		if ( RefundValidator::CHANNEL_OFFLINE === $operation['channel'] && ! $atPickup ) {
			// The one place in the plugin that adds rather than sets. Offline
			// money has no WC_Order_Refund behind it, so no hook fired and this
			// meta is the entire record of what has been given back. Every
			// other write of this key -- the WooCommerce channel's -- is
			// absolute and derived from PaymentState.
			$previous = max( 0, (int) get_post_meta( $bookingId, '_mhmrentiva_refunded_amount', true ) );

			update_post_meta( $bookingId, '_mhmrentiva_refunded_amount', $previous + $operation['refunded'] );

			// Freshness: the write above is exactly what PaymentState's
			// offline channel reads (resolveOfflineChannel()), so the
			// instance resolved above cannot answer isFullyRefunded()
			// correctly until it is resolved again.
			$state = PaymentState::forBooking( $bookingId );

			update_post_meta(
				$bookingId,
				'_mhmrentiva_payment_status',
				$state->isFullyRefunded() ? 'refunded' : 'partially_refunded'
			);

			foreach ( $operation['txn_ids'] as $txnId ) {
				add_post_meta( $bookingId, '_mhmrentiva_refund_txn_id', $txnId );
			}
		}

		self::announce( $bookingId, $operation, $state );

		self::announceCompletion(
			$bookingId,
			$operation + array(
				'refund_status' => $transitioned ? $refundStatus : RefundStatus::get( $bookingId ),
				'currency'      => self::resolveCurrency( $state ),
			)
		);

		return array(
			'mhmrentiva_refund'     => '1',
			'mhmrentiva_refund_msg' => '',
		);
	}

	/**
	 * Fire mhmrentiva_refund_completed, isolated from the operation's own outcome.
	 *
	 * Before this branch, the hook had zero listeners; nothing could reach this
	 * throw. Now a broken third-party listener must not undo work finish() has
	 * already committed -- the terminal status is written, the log row exists,
	 * and the customer mail (if any) has already gone out by the time this
	 * fires.
	 *
	 * The trigger is the money, not the status. runOperation() decides
	 * refund_payment per order, so a card deposit can genuinely come back
	 * while a bank-transfer remainder waits on a human -- an operation whose
	 * overall status is manual_pending but in which gateway money really did
	 * return. Binding this to a terminal-status label hid that from anything
	 * tracking money. finish() calls this from two places (its failure branch
	 * and its success branch); this guard is what both of them share, so a
	 * plain 'failed' operation (nothing moved) does not announce, while a
	 * 'partial_failure' operation that moved gateway money before the failing
	 * leg still does.
	 *
	 * @param array{ok: bool, refunded: int, auto_refunded: int, manual_refunded: int, mode: string, txn_ids: array<int, string>, channel: string, message: string, order_refunds: array<int, string>, refund_status: string, currency: string} $operation
	 */
	private static function announceCompletion( int $bookingId, array $operation ): void {
		if ( ( $operation['auto_refunded'] ?? 0 ) <= 0 ) {
			return;
		}

		try {
			do_action( 'mhmrentiva_refund_completed', $bookingId, $operation );
		} catch ( \Throwable $e ) {
			Logger::add(
				array(
					'gateway'    => $operation['channel'],
					'action'     => 'refund_completed_hook',
					'status'     => 'error',
					'booking_id' => $bookingId,
					'message'    => __( 'A mhmrentiva_refund_completed listener failed:', 'mhm-rentiva' ) . ' ' . $e->getMessage(),
				)
			);
		}
	}

	/**
	 * The currency a refund event should carry: PaymentState's own reading
	 * when it has one, the store's configured currency otherwise.
	 *
	 * Extracted so every caller asks this exact question once, rather than
	 * copying the fallback inline. Takes an already-resolved PaymentState
	 * rather than a booking id: PaymentState::forBooking()
	 * is uncached and walks every paid order via wc_get_order() +
	 * get_remaining_refund_amount() -- inside the refund lock. finish()
	 * already resolves one instance per branch for isFullyRefunded()/its
	 * failure message; resolving a second one here for the same booking,
	 * on every operation including the ones announceCompletion() returns
	 * from immediately, would trade one duplicated predicate for a
	 * duplicated query under the lock.
	 */
	private static function resolveCurrency( PaymentState $state ): string {
		$currency = $state->currency();

		return '' !== $currency
			? $currency
			: (string) \MHMRentiva\Admin\Settings\Core\SettingsCore::get( 'mhmrentiva_currency', 'USD' );
	}

	/**
	 * The operation's single customer + admin e-mail.
	 *
	 * One per operation, not one per WooCommerce refund object: a deposit
	 * booking refunded in full creates two refunds and fired the hook twice,
	 * so the customer received two mails for one event. handle_order_refunded()
	 * now defers to isRefundInFlight() and this method is the only sender while
	 * an operation is running.
	 *
	 * WooCommerce's own "Refunded order" customer e-mail is deliberately NOT
	 * suppressed: it fires for every manual refund made from the WooCommerce
	 * order screen too, and silencing a core customer mail is a larger change
	 * than is warranted here. The mode-specific sentence lives in ours.
	 *
	 * @param array{ok: bool, refunded: int, auto_refunded: int, manual_refunded: int, mode: string, txn_ids: array<int, string>, channel: string, message: string, order_refunds: array<int, string>} $operation
	 */
	private static function announce( int $bookingId, array $operation, PaymentState $state ): void {
		try {
			RefundNotifications::notify(
				$bookingId,
				$operation['refunded'],
				self::resolveCurrency( $state ),
				$state->isOwnFullyRefunded() ? 'refunded' : 'partially_refunded',
				'',
				$operation['mode'],
				// 'mode' alone collapses a mixed
				// operation (a deposit paid by card, a remainder paid by
				// transfer) to a single word, and the old message named the
				// OPERATION TOTAL regardless -- an operator told to
				// hand-transfer money the gateway already returned. These two
				// subtotals let notify() tell the two amounts apart; they are
				// 0/0 for every pure-mode operation runOperation() already
				// produced, which keeps those sentences byte-for-byte
				// unchanged.
				$operation['auto_refunded'] ?? 0,
				$operation['manual_refunded'] ?? 0
			);
		} catch ( \Throwable $e ) {
			Logger::add(
				array(
					// Without 'gateway', AdvancedLogger::add() (:585-588) returns 0
					// and writes nothing -- this catch block exists specifically to
					// record that notify() failed, so a log call that is itself
					// silently discarded reproduces the exact silent failure it was
					// written to prevent. $operation['channel'] is in scope and is
					// what every other Logger::add() call in this file passes.
					'gateway'    => $operation['channel'],
					'action'     => 'refund_notification',
					'status'     => 'error',
					'booking_id' => $bookingId,
					'message'    => __( 'Refund notification could not be sent:', 'mhm-rentiva' ) . ' ' . $e->getMessage(),
				)
			);
		}
	}
}
