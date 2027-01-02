<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Meta;

if (!defined('ABSPATH')) {
    exit;
}

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use MHMRentiva\Admin\Payment\Core\Money;
use MHMRentiva\Admin\Payment\Core\MoneyAuthorization;
use MHMRentiva\Admin\Payment\Core\RefundStatus;

final class BookingRefundMetaBox {


	public static function register(): void {
		add_action( 'add_meta_boxes', array( self::class, 'add' ) );
	}

	public static function add(): void {
		add_meta_box(
			'mhmrentiva_booking_refund',
			__( 'Refund', 'mhm-rentiva' ),
			array( self::class, 'render' ),
			'mhmrentiva_booking',
			'side',
			'high'
		);
	}

	public static function render( \WP_Post $post ): void {
		$bid = (int) $post->ID;

		// Before the early return, deliberately. The guard below zeroes
		// $remaining for every WooCommerce-order booking and for an offline
		// booking whose manual refund was already recorded -- which is exactly
		// the set that produces manual_pending, partial_failure and
		// needs_review. Rendered after it, this row would be invisible on
		// every booking that needs it.
		self::render_status_row( $bid );

		// Same reasoning, same placement, for the same reason
		// render_status_row() sits above the early return: a manual_pending
		// booking always hits $remaining = 0 below, either because it has a
		// WooCommerce order at all (the ternary's first branch zeroes
		// $remaining unconditionally, before refund status ever enters it),
		// or -- the pure-offline case -- because Refunds\Service already
		// recorded the manual amount into _mhmrentiva_refunded_amount.
		// That second write is gated on the refund's CHANNEL being offline
		// (Service.php:440), not on its MODE being manual (Service.php:436,
		// a different variable) -- a manual_pending booking backed by a real
		// WooCommerce order whose gateway simply cannot auto-refund never
		// takes that write at all, and does not need to: it is already
		// covered by the first branch. Either way, a control gated only on
		// status would never reach the page if it sat after the guard below.
		self::render_manual_close_control( $bid );

		// Same placement, same reason: needs_review is produced by
		// cancel_booking_with_orders() finding a paid WooCommerce order
		// (the guard), which is exactly the shape that zeroes
		// $remaining below. A control gated only on status would never reach
		// the page if it sat after the early return.
		self::render_needs_review_controls( $bid );

		// A remaining payment that arrived after the cancellation waits here
		// for one of two decisions: refund that order, or reopen the booking.
		\MHMRentiva\Admin\Payment\Remaining\LatePayment::render_controls( $bid );

		// The refund action itself (it lives in this box, not in
		// Payment Management). Same placement as the controls above and for a
		// sharper reason: the early return below fires for EVERY booking with a
		// WooCommerce order, and the gateway refund of a cancelled, paid
		// WooCommerce booking is exactly what this button triggers. Rendered
		// after the return, that refund would have no button anywhere.
		$refund_button = BookingDepositMetaBox::refund_button_shows( $bid );
		if ( $refund_button ) {
			echo '<p class="mhm-refund-action">';
			BookingDepositMetaBox::render_refund_button( $bid );
			echo '</p>';
		}

		$state = \MHMRentiva\Admin\Payment\Core\PaymentState::forBooking( $bid );

		// The offline summary below is for offline money only. A booking whose
		// money sits in a WooCommerce order shows no offline figures: its own
		// order screen is where WooCommerce keeps them.
		$remaining = array() === $state->orders() ? $state->refundableManual() : 0;
		$currency  = $state->currency() ?: (string) \MHMRentiva\Admin\Settings\Core\SettingsCore::get( 'mhmrentiva_currency', 'USD' );

		if ( $remaining <= 0 ) {
			if ( $state->refundSentUnrecorded() ) {
				echo '<p class="description">' . esc_html__( 'The payment method sent the refund of this booking, but the order has no record of it. Do not refund it again: check it with the payment method, then record it by hand on the order.', 'mhm-rentiva' ) . '</p>';
				return;
			}
			if ( $state->ownRefundable() > 0 ) {
				// This booking's money is genuinely refundable; "no refundable
				// payment found" would be false. With the button above the
				// fact is enough; without it (a paid booking not cancelled yet)
				// WooCommerce's own order screen is the route that works.
				echo '<p class="description">';
				if ( $refund_button && $state->sharesAnOrder() ) {
					echo esc_html(
						sprintf(
							/* translators: %s: amount with currency. */
							__( 'This booking shares its order with other items. The refund gives back only the share of this booking: %s.', 'mhm-rentiva' ),
							number_format_i18n( (float) Money::toMajor( $state->ownRefundable() ), Money::decimals() ) . ' ' . strtoupper( $currency )
						)
					);
				} else {
					echo esc_html__( 'This booking has a refundable WooCommerce payment.', 'mhm-rentiva' );
				}
				if ( ! $refund_button ) {
					echo ' ' . esc_html__( 'It can be refunded from the WooCommerce order screen.', 'mhm-rentiva' );
				}
				echo '</p>';
			} else {
				echo '<p class="description">' . esc_html__( 'No refundable payment found for this booking.', 'mhm-rentiva' ) . '</p>';
			}
			return;
		}

		echo '<p><strong>' . esc_html__( 'Channel', 'mhm-rentiva' ) . ':</strong> ' . esc_html__( 'Offline', 'mhm-rentiva' ) . '</p>';
		echo '<p><strong>' . esc_html__( 'Paid', 'mhm-rentiva' ) . ':</strong> ' . esc_html( number_format_i18n( (float) Money::toMajor( $state->paid() ), Money::decimals() ) . ' ' . strtoupper( $currency ) ) . '</p>';
		echo '<p><strong>' . esc_html__( 'Already refunded', 'mhm-rentiva' ) . ':</strong> ' . esc_html( number_format_i18n( (float) Money::toMajor( $state->refunded() ), Money::decimals() ) . ' ' . strtoupper( $currency ) ) . '</p>';
		echo '<p><strong>' . esc_html__( 'Remaining refundable', 'mhm-rentiva' ) . ':</strong> ' . esc_html( number_format_i18n( (float) Money::toMajor( $remaining ), Money::decimals() ) . ' ' . strtoupper( $currency ) ) . '</p>';
	}

	private static function render_status_row( int $booking_id ): void {
		$status = RefundStatus::get( $booking_id );
		$labels = RefundStatus::labels();

		// The meta can hold a legacy or foreign value; never echo it raw.
		$label = $labels[ $status ] ?? __( 'Unrecognised refund status', 'mhm-rentiva' );

		// These say how the review or the attempt went, not what happened to the money
		// since. "No money moved" beside a refund that was made invites a
		// second one, out of the other bookings of a shared order.
		if ( in_array( $status, array( RefundStatus::NEEDS_REVIEW, RefundStatus::NOT_REQUIRED, RefundStatus::FAILED ), true ) ) {
			$state = \MHMRentiva\Admin\Payment\Core\PaymentState::forBooking( $booking_id );
			if ( $state->isOwnFullyRefunded() ) {
				$label = RefundStatus::NEEDS_REVIEW === $status
					? __( 'Needs review — the payment of this booking was refunded', 'mhm-rentiva' )
					: __( 'The payment of this booking was refunded', 'mhm-rentiva' );
				if ( RefundStatus::NEEDS_REVIEW === $status && self::unsent_refund( $state, $booking_id ) > 0 ) {
					$label = __( 'Needs review — the refund is recorded; check that the money was sent', 'mhm-rentiva' );
				}
			}
		}

		if ( in_array( $status, array( RefundStatus::FAILED, RefundStatus::PARTIAL_FAILURE ), true ) && \MHMRentiva\Admin\Payment\Core\PaymentState::forBooking( $booking_id )->refundSentUnrecorded() ) {
			$label = __( 'The refund was sent, but the order has no record of it', 'mhm-rentiva' );
		}

		echo '<p class="mhm-refund-status"><strong>'
			. esc_html__( 'Refund status:', 'mhm-rentiva' ) . '</strong> '
			. esc_html( $label ) . '</p>';
	}

	/**
	 * The control that lets an authorised actor attest a hand transfer.
	 *
	 * Kept separate from render_status_row() rather than folded into it:
	 * that method is deliberately a pure information line, visible to
	 * anyone who can open this box at all. This one
	 * is a money action -- gated on MoneyAuthorization::mayMoveMoney(), the
	 * same predicate the deposit-screen's button and this
	 * box's own link use, asked with the same $surface convention
	 * ('manual_close', matching DepositManagementAjax::close_manual_refund()'s
	 * own call) so the two halves of this feature cannot drift apart the way
	 * the button and the link once did (see RefundGateAgreementTest).
	 *
	 * The nonce this control's button needs is NOT a new wp_nonce_field
	 * here: deposit-management.js is already enqueued on this same booking
	 * edit screen by BookingDepositMetaBox::enqueue_scripts() and already
	 * carries mhmDepositManagement.nonce, created under this exact action
	 * ('mhmrentiva_deposit_management_action'). A second nonce field in this
	 * box would be redundant at best and a second, driftable source of
	 * truth at worst.
	 */
	private static function render_manual_close_control( int $booking_id ): void {
		if ( RefundStatus::MANUAL_PENDING !== RefundStatus::get( $booking_id ) ) {
			return;
		}

		if ( ! MoneyAuthorization::mayMoveMoney( $booking_id, get_current_user_id(), 'manual_close' ) ) {
			return;
		}

		echo '<p><label for="manual-refund-reference">' . esc_html__( 'Payment reference (optional)', 'mhm-rentiva' ) . '</label><br />'
			. '<input type="text" id="manual-refund-reference" class="widefat" /></p>';
		echo '<p><button type="button" class="button button-primary" id="close-manual-refund" data-booking-id="' . esc_attr( (string) $booking_id ) . '">'
			. esc_html__( 'Confirm hand transfer', 'mhm-rentiva' ) . '</button></p>';
	}

	/**
	 * The two operator exits from needs_review.
	 *
	 * Kept as its own method for the same reason render_manual_close_control()
	 * is: render_status_row() is deliberately a pure information line, visible
	 * to anyone who can open this box at all, and these two buttons are money
	 * decisions -- gated on MoneyAuthorization::mayMoveMoney(), asked with
	 * $surface = 'review_action' to match DepositManagementAjax::
	 * review_cancel_and_refund()/review_dismiss()'s own calls.
	 *
	 * Rendered independently of BookingDepositMetaBox::
	 * can_refund_from_deposit_screen(): that predicate requires the booking
	 * status to already be CANCELLED, and a needs_review booking is, by
	 * construction, one AutoCancel parked WITHOUT touching the booking status
	 * at all (cancel_booking_with_orders()'s docblock: "a park writes only
	 * _mhmrentiva_refund_status"). Gating these controls on that predicate
	 * too would hide them on exactly the bookings they exist for.
	 *
	 * The nonce these buttons need is the same mhmDepositManagement.nonce
	 * render_manual_close_control() relies on -- see that method's docblock
	 * for why no second wp_nonce_field() belongs here.
	 */
	private static function render_needs_review_controls( int $booking_id ): void {
		if ( RefundStatus::NEEDS_REVIEW !== RefundStatus::get( $booking_id ) ) {
			return;
		}

		// A review opened by a payment that arrived after the cancellation has
		// its own two controls (LatePayment::render_controls()), and they are
		// the single place to act: "No refund is due" here would close the
		// record while that payment still waits.
		if ( \MHMRentiva\Admin\Payment\Remaining\LatePayment::parked_order_id( $booking_id ) > 0 ) {
			return;
		}

		if ( ! MoneyAuthorization::mayMoveMoney( $booking_id, get_current_user_id(), 'review_action' ) ) {
			return;
		}

		// "Cancel and start the refund" delegates to
		// CancellationHandler::cancel_booking(), which refuses outright --
		// WP_Error( 'already_cancelled' ) at CancellationHandler.php:115 --
		// the moment this booking's OWN status is already CANCELLED. Both of
		// needs_review's real producers can leave a booking in exactly that
		// shape: the mixed-currency guard inside settle_refund() runs AFTER
		// COMMIT (cancel_booking()'s own docblock -- "past this line nothing
		// may be rolled back"), and AutoCancel::sync_orphan_wc_orders() only
		// ever parks a booking its own WP_Query already selected on
		// `_mhmrentiva_status = 'cancelled'`. Offering this button there
		// offers a dead action -- worse, on that same shape the deposit
		// screen offers nothing either (can_refund_from_deposit_screen()
		// demands ownRefundable() > 0, which is 0 for exactly the
		// mixed-currency booking the first producer requires), so "No
		// refund is due" was the operator's only working button, and it
		// writes a terminal not_required onto a booking that demonstrably
		// still holds money. Gated and worded the same way render()'s own
		// WooCommerce-order sentence already is, a few lines above this
		// method's own render() caller: point at the path that actually
		// moves money instead of offering one that cannot. No new refund
		// path is invented here -- WooCommerce's own order screen already
		// does this, and remains how the money actually moves.
		$state = \MHMRentiva\Admin\Payment\Core\PaymentState::forBooking( $booking_id );
		self::render_unassigned_refunds( $state );
		$money_is_back = $state->isOwnFullyRefunded();
		$unsent        = $money_is_back ? self::unsent_refund( $state, $booking_id ) : 0;
		if ( $unsent > 0 ) {
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: %s: amount with currency. */
					__( 'The refund of this booking is recorded on its order, but WooCommerce did not send the money itself. Check that %s has reached the customer; if it has not, transfer it by hand. Then write a short note and close the review. Do not record the refund again.', 'mhm-rentiva' ),
					number_format_i18n( (float) Money::toMajor( $unsent ), Money::decimals() ) . ' ' . strtoupper( $state->currency() )
				)
			) . '</p>';
		} elseif ( $money_is_back ) {
			echo '<p class="description">' . esc_html__( 'The payment of this booking was refunded; do not refund it again. Write a short note and close the review.', 'mhm-rentiva' ) . '</p>';
		} elseif ( \MHMRentiva\Admin\Booking\Core\Status::CANCELLED === \MHMRentiva\Admin\Booking\Core\Status::get( $booking_id ) && $state->sharesAnOrder() ) {
			// The order holds someone else's money too. When the share is
			// certain, the refund button below gives it back; the review may
			// have been answered by hand already, so say when not to press it.
			// Otherwise name this booking's part of each order, never "its paid
			// order". Once that is back there is only the review left to close.
			if ( BookingDepositMetaBox::refund_button_shows( $booking_id ) ) {
				echo '<p class="description">' . esc_html__( 'This booking is cancelled, and its share can be given back with the "Process Refund" button below. If you have already given this money back by hand, do not use the button: write a short note and close the review.', 'mhm-rentiva' ) . '</p>';
			} elseif ( $state->ownRefundable() > 0 ) {
				self::render_own_parts( $state );
			}
		} elseif ( \MHMRentiva\Admin\Booking\Core\Status::CANCELLED === \MHMRentiva\Admin\Booking\Core\Status::get( $booking_id ) ) {
			echo '<p class="description">' . esc_html__( 'This booking is already cancelled. Refund its paid order from the WooCommerce order screen, then close this review below once the money has actually moved.', 'mhm-rentiva' ) . '</p>';
		} else {
			echo '<p><button type="button" class="button button-primary" id="review-cancel-and-refund" data-booking-id="' . esc_attr( (string) $booking_id ) . '">'
				. esc_html__( 'Cancel and start the refund', 'mhm-rentiva' ) . '</button></p>';
		}

		echo '<p><label for="refund-review-dismiss-reason">' . esc_html( $money_is_back ? __( 'Note', 'mhm-rentiva' ) : __( 'Why is no refund due?', 'mhm-rentiva' ) ) . '</label><br />'
			. '<textarea id="refund-review-dismiss-reason" class="widefat" rows="2"></textarea></p>';
		$question = __( 'Confirm no refund is due for this booking?', 'mhm-rentiva' );
		if ( $money_is_back ) {
			$question = $unsent > 0
				? __( 'Confirm this refund was handed over and is complete?', 'mhm-rentiva' )
				: __( 'Close this review? The payment of this booking was refunded.', 'mhm-rentiva' );
		}
		echo '<p><button type="button" class="button" id="review-dismiss" data-booking-id="' . esc_attr( (string) $booking_id ) . '" data-confirm="' . esc_attr( $question ) . '">'
			. esc_html( $money_is_back ? __( 'Close the review', 'mhm-rentiva' ) : __( 'No refund is due', 'mhm-rentiva' ) ) . '</button></p>';
	}

	/**
	 * What was refunded on this booking without WooCommerce sending it, in
	 * minor units. That is a bank transfer still to be made, one made already,
	 * or a refund from the payment provider's own panel: WooCommerce cannot
	 * tell, so the box asks instead of saying the money is back.
	 */
	private static function unsent_refund( \MHMRentiva\Admin\Payment\Core\PaymentState $state, int $booking_id ): int {
		return \MHMRentiva\Admin\Emails\Notifications\RefundNotifications::hand_refunded_kurus( $state, $booking_id );
	}

	/**
	 * Money already left a shared order and no line says whose it was: say it
	 * before the box asks for a refund, or the same money is sent twice.
	 */
	private static function render_unassigned_refunds( \MHMRentiva\Admin\Payment\Core\PaymentState $state ): void {
		foreach ( $state->ownByOrder() as $order_id => $part ) {
			$order      = $part['shared'] && $part['left'] > 0 ? wc_get_order( $order_id ) : null;
			$unassigned = $order instanceof \WC_Order ? \MHMRentiva\Admin\Payment\Core\PaymentState::unassignedRefund( $order ) : 0;
			if ( $unassigned <= 0 ) {
				continue;
			}

			echo '<p><strong>' . esc_html(
				sprintf(
					/* translators: 1: amount with currency, 2: WooCommerce order id. */
					__( '%1$s was already refunded on order #%2$s without an order line, so it is recorded on no booking. Check whether it was for this booking before you refund anything.', 'mhm-rentiva' ),
					number_format_i18n( (float) Money::toMajor( $unassigned ), Money::decimals() ) . ' ' . strtoupper( $state->currency() ),
					$order_id
				)
			) . '</strong></p>';
		}
	}

	/**
	 * What to give back by hand for a cancelled booking in a shared order,
	 * order by order: its line in the shared one, all of an order of its own.
	 */
	private static function render_own_parts( \MHMRentiva\Admin\Payment\Core\PaymentState $state ): void {
		echo '<p class="description">' . esc_html__( 'This booking is cancelled, but its order also holds other items. On the WooCommerce order screen, refund only what belongs to this booking, then close this review below once the money has actually moved.', 'mhm-rentiva' ) . '</p><ul>';

		foreach ( $state->ownByOrder() as $order_id => $part ) {
			if ( $part['left'] <= 0 ) {
				continue;
			}

			$amount = number_format_i18n( (float) Money::toMajor( $part['left'] ), Money::decimals() ) . ' ' . strtoupper( $state->currency() );
			if ( ! $part['known'] ) {
				/* translators: %s: WooCommerce order id. */
				$text = sprintf( __( 'Order #%s: the order does not record which amount belongs to this booking.', 'mhm-rentiva' ), $order_id );
			} elseif ( $part['shared'] ) {
				/* translators: 1: WooCommerce order id, 2: amount. */
				$text = sprintf( __( 'Order #%1$s, only the line of this booking: %2$s', 'mhm-rentiva' ), $order_id, $amount );
			} else {
				/* translators: 1: WooCommerce order id, 2: amount. */
				$text = sprintf( __( 'Order #%1$s: %2$s', 'mhm-rentiva' ), $order_id, $amount );
			}

			$order = wc_get_order( $order_id );
			echo '<li><a href="' . esc_url( $order instanceof \WC_Order ? $order->get_edit_order_url() : '' ) . '">' . esc_html( $text ) . '</a></li>';
		}

		echo '</ul>';
	}
}
