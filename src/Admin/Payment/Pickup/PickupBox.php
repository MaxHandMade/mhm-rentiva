<?php
/**
 * Pay at pickup: the "Payment Management" box of a rental request.
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\Pickup;

if (! defined('ABSPATH')) {
	exit;
}

use MHMRentiva\Admin\Booking\Actions\DepositManagementAjax;
use MHMRentiva\Admin\Booking\Core\PaymentView;
use MHMRentiva\Admin\Booking\Meta\BookingDepositMetaBox;
use MHMRentiva\Admin\Booking\Meta\BookingMeta;
use MHMRentiva\Admin\Frontend\Account\BookingTimeline;
use MHMRentiva\Admin\Payment\Core\MoneyAuthorization;
use MHMRentiva\Admin\Payment\Core\PaymentMethodLabel;

/**
 * A booking paid at pickup has no deposit, no payment deadline and no payment
 * to follow. The box says what the business does next, in the words of the
 * state the booking is in (PickupView), and offers only what it can do now.
 * assets/js/admin/deposit-management.js binds the buttons by their ids.
 */
final class PickupBox {

	private const TAGS = array( 'strong' => array() );

	public static function render(\WP_Post $booking): void
	{
		$booking_id = (int) $booking->ID;
		$state      = PickupView::state($booking_id);

		echo '<div class="deposit-management-metabox mhm-pickup-box">';
		self::render_facts($booking_id, $state);
		self::render_status($booking_id, $state);
		self::render_next($booking_id, $state);
		BookingDepositMetaBox::render_cancellation_policy($booking_id);
		BookingMeta::render_history_section($booking);
		echo '</div>';
	}

	private static function render_facts(int $booking_id, string $state): void
	{
		$facts = array(
			__('Payment Type', 'mhm-rentiva') => PaymentMethodLabel::for_booking($booking_id)['label'],
			__('Total Amount', 'mhm-rentiva') => BookingDepositMetaBox::format_price( (float) get_post_meta($booking_id, '_mhmrentiva_total_price', true)),
		);
		$days  = (int) get_post_meta($booking_id, '_mhmrentiva_rental_days', true);
		if ($days > 0) {
			/* translators: %d: number of rental days */
			$facts[ __('Rental Days', 'mhm-rentiva') ] = sprintf(_n('%d day', '%d days', $days, 'mhm-rentiva'), $days);
		}
		if (PickupView::owes($booking_id)) {
			$facts[ __('To collect at pickup', 'mhm-rentiva') ] = PickupView::due_text($booking_id);
		} elseif (PickupView::CLOSED !== $state) {
			$facts[ __('Received', 'mhm-rentiva') ] = PickupView::received_text($booking_id);
			$returned                               = PickupView::refunded_text($booking_id);
			if ('' !== $returned) {
				$facts[ __('Refunded', 'mhm-rentiva') ] = $returned;
			}
		}

		echo '<div class="deposit-info-grid">';
		foreach ($facts as $label => $value) {
			echo '<div class="deposit-info-item"><div class="deposit-info-label">' . esc_html($label) . '</div><div class="deposit-info-value">' . esc_html($value) . '</div></div>';
		}
		echo '</div>';
	}

	private static function render_status(int $booking_id, string $state): void
	{
		$view  = PaymentView::status($booking_id);
		$label = PickupView::payment_label($state);
		$look  = match ($state) {
			PickupView::WAITING, PickupView::DUE => 'pending',
			PickupView::UNMARKED => 'failed',
			PickupView::CLOSED => 'cancelled',
			default => $view,
		};

		echo '<div class="mhm-pickup-status"><h4>' . esc_html__('Payment Status', 'mhm-rentiva') . '</h4> ';
		echo '<span class="payment-status-indicator ' . esc_attr($look) . '">' . esc_html('' !== $label ? $label : PaymentView::label($view)) . '</span></div>';
	}

	/** What the business does next: a sentence or two, and the buttons for it. */
	private static function render_next(int $booking_id, string $state): void
	{
		$title   = '';
		$text    = '';
		$buttons = array();
		$due     = PickupView::due_text($booking_id);

		switch ($state) {
			case PickupView::WAITING:
				$title    = __('This request is waiting for your approval', 'mhm-rentiva');
				$deadline = PickupView::deadline_text($booking_id);
				if (PickupView::lapsed_but_paid($booking_id)) {
					$text = PickupView::lapsed_but_paid_text();
				} elseif ('' !== $deadline) {
					$text = sprintf(
						/* translators: %s: date and time. */
						esc_html__('Answer by: %s. If it is not approved by then, the request is cancelled, the vehicle can be rented again and the customer gets an e-mail.', 'mhm-rentiva'),
						'<strong>' . esc_html($deadline) . '</strong>'
					);
				}
				$buttons = self::answers($booking_id);
				break;

			case PickupView::DUE:
				$text = sprintf(
					/* translators: %s: amount with currency. */
					esc_html__('Take %s from the customer when you hand over the vehicle, then mark it here. The booking is not cancelled because it is unpaid.', 'mhm-rentiva'),
					'<strong>' . esc_html($due) . '</strong>'
				);
				$buttons = self::received($booking_id, $due);
				break;

			case PickupView::UNMARKED:
				$text = sprintf(
					/* translators: 1: date and time of the pickup, 2: amount with currency. */
					esc_html__('The pickup was planned for %1$s and %2$s is not marked as received yet. If you received the money, mark it; it does not count as revenue until you do.', 'mhm-rentiva'),
					'<strong>' . esc_html(PickupView::moment( (int) BookingTimeline::planned($booking_id)['pickup'])) . '</strong>',
					esc_html($due)
				);
				$buttons = self::received($booking_id, $due);
				break;

			case PickupView::STUCK:
				$text    = __('The payment was received, but the request could not be approved: its dates may be taken. Change the dates or the vehicle for the same price and approve it, or reject it and give the money back by hand.', 'mhm-rentiva');
				$buttons = array_merge(self::answers($booking_id), self::withdraw($booking_id, $state));
				break;

			case PickupView::KEPT:
				$text    = __('This booking is closed, but its payment is still with you. Give it back by hand if it is owed.', 'mhm-rentiva');
				$buttons = self::withdraw($booking_id, $state);
				break;

			case PickupView::COLLECTED:
				$buttons = self::withdraw($booking_id, $state);
				break;
		}

		if ('' === $title . $text && array() === $buttons) {
			return;
		}

		echo '<div class="mhm-pickup-next' . ( PickupView::UNMARKED === $state ? ' is-alert' : '' ) . '">';
		if ('' !== $title) {
			echo '<h4>' . esc_html($title) . '</h4>';
		}
		if ('' !== $text) {
			echo '<p>' . wp_kses($text, self::TAGS) . '</p>';
		}
		if (array() !== $buttons) {
			echo '<div class="deposit-actions">';
			foreach ($buttons as $id => list( $label, $look, $question )) {
				printf(
					'<button type="button" class="deposit-action-btn %1$s" id="%2$s" data-booking-id="%3$d" data-confirm="%4$s">%5$s</button>',
					esc_attr($look),
					esc_attr($id),
					absint($booking_id),
					esc_attr($question),
					esc_html($label)
				);
			}
			echo '</div>';
		}
		echo '</div>';
	}

	/** @return array<string, array{0: string, 1: string, 2: string}> Button id => label, look, question asked first. */
	private static function answers(int $booking_id): array
	{
		$buttons = array( 'approve-request' => array( __('Approve request', 'mhm-rentiva'), 'primary', '' ) );
		if (self::may_reject($booking_id)) {
			$buttons['reject-request'] = array( __('Reject request', 'mhm-rentiva'), 'danger-outline', self::reject_question() );
		}

		return $buttons;
	}

	/** @return array<string, array{0: string, 1: string, 2: string}> */
	private static function received(int $booking_id, string $due): array
	{
		$status  = (string) get_post_meta($booking_id, '_mhmrentiva_status', true);
		$payment = (string) get_post_meta($booking_id, '_mhmrentiva_payment_status', true);
		if (! DepositManagementAjax::may_approve_payment($status, $payment, $booking_id)) {
			return array();
		}

		/* translators: %s: amount with currency. */
		return array( 'approve-payment' => array( __('Mark Payment Received', 'mhm-rentiva'), 'primary', sprintf(__('Did you receive %s from the customer?', 'mhm-rentiva'), $due) ) );
	}

	/** @return array<string, array{0: string, 1: string, 2: string}> */
	private static function withdraw(int $booking_id, string $state): array
	{
		if (! PickupPayment::can_withdraw($booking_id)) {
			return array();
		}
		$question = PickupView::KEPT === $state
			? __('Take the payment mark back? The booking stays closed and no longer reads as paid.', 'mhm-rentiva')
			: __('Take the payment mark back? The booking waits for its payment again and leaves the revenue.', 'mhm-rentiva');

		return array( 'withdraw-pickup-payment' => array( __('Take the payment mark back', 'mhm-rentiva'), 'outline', $question ) );
	}

	/** Rejecting cancels the booking, so it takes the same right. */
	public static function may_reject(int $booking_id): bool
	{
		return MoneyAuthorization::mayMoveMoney($booking_id, get_current_user_id(), 'cancel');
	}

	public static function reject_question(): string
	{
		return __('Reject this request? It is cancelled and the customer gets an e-mail.', 'mhm-rentiva');
	}
}
