<?php
/**
 * Pay at pickup: the e-mails of a rental request.
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\Pickup;

if (! defined('ABSPATH')) {
	exit;
}

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Emails\Core\Mailer;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use MHMRentiva\Admin\Settings\Groups\EmailSettings;

/**
 * A customer who sent a request hears three things: it arrived, it is
 * approved, or it is not. Each takes the place of the ordinary e-mail of the
 * same event, and WooCommerce's e-mails about the order's payment stay quiet:
 * nothing is paid through the order.
 *
 * A booking entered by staff was not sent by its customer, so it keeps the
 * ordinary e-mails; the amount due at pickup is added to them.
 */
final class RequestMails {

	public const RECEIVED = 'request_received_customer';
	public const APPROVED = 'request_approved_customer';
	public const DECLINED = 'request_declined_customer';

	public const KEYS = array( self::RECEIVED, self::APPROVED, self::DECLINED );

	/** Posted by the template screen when it drew the three sections: an unticked box is not posted at all. */
	public const SHOWN_FIELD = 'mhmrentiva_request_mails_shown';

	/** WooCommerce's e-mails to the customer about how the order's payment goes. */
	private const WOOCOMMERCE_MAILS = array(
		'customer_on_hold_order',
		'customer_processing_order',
		'customer_completed_order',
		'customer_cancelled_order',
		'customer_failed_order',
	);

	public static function register(): void
	{
		foreach (self::WOOCOMMERCE_MAILS as $id) {
			add_filter('woocommerce_email_enabled_' . $id, array( self::class, 'refuse_for_a_request' ), 10, 2);
		}
	}

	/**
	 * @param mixed $enabled
	 * @param mixed $order Null on WooCommerce's settings screens.
	 * @return mixed
	 */
	public static function refuse_for_a_request($enabled, $order = null)
	{
		return $order instanceof \WC_Order
			&& ( PayAtPickup::GATEWAY_ID === $order->get_payment_method() || RequestOrder::names_a_request($order) )
				? false
				: $enabled;
	}

	/**
	 * Which template tells the customer of this change of a booking; '' leaves
	 * the ordinary one.
	 *
	 * @param string $from '' for a booking that was just made.
	 */
	public static function template_for(int $booking_id, string $from, string $to): string
	{
		if (! PayAtPickup::is_marked($booking_id) || self::is_made_by_hand($booking_id)) {
			return '';
		}
		if ('' === $from) {
			return self::RECEIVED;
		}
		if (Status::CONFIRMED === $to && in_array($from, array( Status::PENDING, Status::CANCELLED ), true)) {
			return self::APPROVED;
		}

		return Status::PENDING === $from && Status::CANCELLED === $to && ! self::is_cancelled_by_customer($booking_id) ? self::DECLINED : '';
	}

	/**
	 * Which of the three the settings stop. A customer's own preference is not
	 * asked: that is one customer, not the site.
	 *
	 * @return list<string>
	 */
	public static function silenced(): array
	{
		if ('' !== self::silencing_tab()) {
			return self::KEYS;
		}

		return array_values(array_filter(self::KEYS, static fn (string $key): bool => ! Mailer::is_template_enabled($key)));
	}

	/**
	 * The settings tab that holds the switch stopping all three, '' when none
	 * does. The last one is what BookingNotifications asks before every
	 * customer e-mail of a booking, whatever its label says.
	 */
	public static function silencing_tab(): string
	{
		if (! EmailSettings::is_send_enabled() || ! EmailSettings::is_auto_send_enabled() || ! Mailer::is_booking_notifications_enabled()) {
			return 'email';
		}

		return '1' === SettingsCore::get('mhmrentiva_booking_send_confirmation_emails', '1') ? '' : 'booking';
	}

	private static function is_made_by_hand(int $booking_id): bool
	{
		return 'admin_manual' === (string) get_post_meta($booking_id, '_mhmrentiva_created_via', true);
	}

	/** Its record is written before the change, and removed when the booking is opened again. */
	private static function is_cancelled_by_customer(int $booking_id): bool
	{
		$data = get_post_meta($booking_id, '_mhmrentiva_cancellation_data', true);

		return is_array($data) && 'customer_account' === ( $data['cancelled_via'] ?? '' );
	}

	/**
	 * The box under an ordinary e-mail about a request, added after the body so
	 * that one the business wrote itself keeps it: to the business, that the
	 * request waits and until when; to the customer of a booking entered by
	 * staff, what is due at pickup.
	 *
	 * @param array<string, mixed> $context The e-mail's context.
	 */
	public static function notice(string $key, array $context): string
	{
		$booking_id = (int) ( $context['booking']['id'] ?? 0 );
		$by_hand    = in_array($key, array( 'booking_created_customer', 'booking_status_changed_customer' ), true);
		if ($booking_id <= 0 || ( ! $by_hand && 'booking_created_admin' !== $key )) {
			return '';
		}
		$state = PickupView::state($booking_id);
		if (! in_array($state, array( PickupView::WAITING, PickupView::DUE, PickupView::UNMARKED ), true) || $by_hand !== self::is_made_by_hand($booking_id)) {
			return '';
		}

		$deadline = PickupView::WAITING === $state ? PickupView::deadline_text($booking_id) : '';
		$due      = PickupView::due_text($booking_id);
		$text     = $by_hand || '' === $deadline
			/* translators: %s: an amount of money. */
			? sprintf(__('%s is due at pickup.', 'mhm-rentiva'), $due)
			/* translators: 1: date and time, 2: an amount of money. */
			: sprintf(__('This request is waiting for your approval. Answer it by %1$s, or it is cancelled. %2$s is due at pickup.', 'mhm-rentiva'), $deadline, $due);

		return '
<div style="background: #fff8e1; padding: 15px; border-radius: 6px; border-left: 4px solid #f9a825; margin: 20px 0;">
    <p style="margin: 0;">' . esc_html($text) . '</p>
</div>';
	}
}
