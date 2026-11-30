<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\Remaining;

use MHMRentiva\Admin\Booking\Meta\BookingMeta;
use MHMRentiva\Admin\Emails\Core\Mailer;
use MHMRentiva\Admin\Payment\WooCommerce\RemainingPaymentHandler;
use MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * A booking with an online remainder that the system must not cancel on its
 * own.
 *
 * The deadline for the remainder is a promise made to the customer when they
 * booked. A change they did not ask for -- the site moved the pickup, re-priced
 * the booking, or reopened it after a cancellation -- can leave them less than
 * a day to pay, or owing an amount they never agreed to. Such a booking is
 * held: the automatic cancellation at the deadline does not run, the customer
 * is told at once and has at least 24 hours from that e-mail both to pay and
 * to cancel free of charge. A debt the change itself created is refunded with
 * the rest whenever the booking is cancelled. After the 24 hours the decision
 * is the site's.
 *
 * A booking whose payments cannot be told apart (an order shared with other
 * items, payments in two currencies, records that disagree) is held as well,
 * with nothing sent to the customer: nothing changed for them, and the site
 * settles it by hand.
 *
 * The hold ends when the booking's orders have paid its total.
 */
final class RemainingHold {

	public const HOLD_META  = '_mhmrentiva_remaining_admin_hold';
	public const SINCE_META = '_mhmrentiva_remaining_admin_hold_since';
	public const CAUSE_META = '_mhmrentiva_remaining_admin_hold_cause';

	public const CAUSE_ADMIN_DATE   = 'admin_date';
	public const CAUSE_ADMIN_PRICE  = 'admin_price';
	public const CAUSE_SYSTEM_PRICE = 'system_price';
	public const CAUSE_REOPEN       = 'reopen';
	public const CAUSE_RECORDS      = 'records';

	/** The time the customer has, from the e-mail, to pay or to cancel free of charge. */
	public const CUSTOMER_SPAN = DAY_IN_SECONDS;

	/**
	 * Bookings held during this request.
	 *
	 * @var array<int, true>
	 */
	private static array $placed = array();

	public static function register(): void
	{
		// After the order-status handler that settles the payment (priority 10).
		add_action('woocommerce_order_status_changed', array( self::class, 'clear_when_paid' ), 20, 4);
	}

	/**
	 * Hold a booking and tell whoever has to act.
	 *
	 * @param string $cause One of the CAUSE_* constants: what happened to the booking.
	 */
	public static function place(int $booking_id, string $cause): void
	{
		if (RemainingPolicy::ONLINE !== RemainingPolicy::of_booking($booking_id)) {
			return;
		}
		if (! in_array($cause, array( self::CAUSE_ADMIN_DATE, self::CAUSE_ADMIN_PRICE, self::CAUSE_SYSTEM_PRICE, self::CAUSE_REOPEN, self::CAUSE_RECORDS ), true)) {
			return;
		}

		// Payments that cannot be told apart stay the site's to settle: no
		// later change turns that hold into one the customer is told to pay.
		$held_for = self::cause($booking_id);
		if (self::CAUSE_RECORDS === $held_for && self::CAUSE_RECORDS !== $cause) {
			return;
		}
		// One edit can move the date and then the price: the debt the change
		// created is the stronger reason, whichever came first.
		if (isset(self::$placed[ $booking_id ]) && self::debt_from_change($booking_id) && self::CAUSE_RECORDS !== $cause) {
			$cause = $held_for;
		}

		self::$placed[ $booking_id ] = true;
		update_post_meta($booking_id, self::HOLD_META, '1');
		update_post_meta($booking_id, self::SINCE_META, gmdate('Y-m-d H:i:s'));
		update_post_meta($booking_id, self::CAUSE_META, $cause);

		if (self::CAUSE_RECORDS === $cause) {
			$message = __('This booking\'s remaining payment could not be checked against its orders (an order shared with other items, payments in more than one currency, or records that do not agree), so it was not cancelled at its payment deadline. Settle it in WooCommerce, then cancel or keep the booking yourself.', 'mhm-rentiva');
			BookingMeta::add_history_note($booking_id, $message, 'payment_update');
			AdvancedLogger::error_linked(
				$message,
				$booking_id,
				array(
					'surface' => RemainingSchedule::SURFACE,
					'reason'  => 'remaining_hold_records',
				),
				AdvancedLogger::CATEGORY_PAYMENT
			);

			return;
		}

		self::announce($booking_id, self::ANNOUNCE_HOLD);
	}

	private const ANNOUNCE_HOLD   = 'hold';
	private const ANNOUNCE_NOTICE = 'notice';

	/**
	 * What the customer is still to be told, per booking, once the booking's
	 * Update has finished.
	 *
	 * @var array<int, string>
	 */
	private static array $to_announce = array();

	private static bool $announce_hooked = false;

	/**
	 * Tell the customer, once. While a booking is being saved several writers
	 * run one after the other (the dates, then the price): the e-mail waits
	 * for the end of the request and carries what the booking owes then.
	 */
	private static function announce(int $booking_id, string $what): void
	{
		if (! doing_action('save_post')) {
			unset(self::$to_announce[ $booking_id ]);
			self::tell($booking_id, $what);

			return;
		}

		if (self::ANNOUNCE_HOLD === $what || ! isset(self::$to_announce[ $booking_id ])) {
			self::$to_announce[ $booking_id ] = $what;
		}
		if (! self::$announce_hooked) {
			add_action('shutdown', array( self::class, 'flush_announcements' ), 0);
			self::$announce_hooked = true;
		}
	}

	/**
	 * Send the e-mails announce() kept back.
	 */
	public static function flush_announcements(): void
	{
		$waiting           = self::$to_announce;
		self::$to_announce = array();

		foreach ($waiting as $booking_id => $what) {
			wp_cache_delete($booking_id, 'post_meta');
			self::tell($booking_id, $what);
		}
	}

	/**
	 * The e-mail itself, from the booking as it stands now: a booking held in
	 * the meantime gets the hold's e-mail, not the plain notice.
	 */
	private static function tell(int $booking_id, string $what): void
	{
		// Payments that cannot be checked are the site's to settle: no mail
		// asks the customer to pay, and it would carry no payment button.
		if (self::CAUSE_RECORDS === self::cause($booking_id)) {
			return;
		}

		$until = self::free_cancel_until($booking_id);
		if (null === $until) {
			if (self::ANNOUNCE_NOTICE === $what) {
				self::notify_deadline_change($booking_id);
			}

			return;
		}

		$mailed = self::mail_customer($booking_id, self::pay_until($booking_id), $until);

		BookingMeta::add_history_note(
			$booking_id,
			sprintf(
				$mailed
					/* translators: %s: date and time. */
					? __('The booking changed without the customer asking: it will not be cancelled automatically for an unpaid remainder. The customer was e-mailed and can pay or cancel free of charge until %s.', 'mhm-rentiva')
					/* translators: %s: date and time. */
					: __('The booking changed without the customer asking: it will not be cancelled automatically for an unpaid remainder. The e-mail to the customer could not be sent; they can pay or cancel free of charge until %s.', 'mhm-rentiva'),
				wp_date(self::date_format(), $until)
			),
			'payment_update'
		);
	}

	/**
	 * The deadline moved and no hold is needed: tell the customer, at the end
	 * of the Update when one is running.
	 */
	public static function announce_deadline_change(int $booking_id): void
	{
		self::announce($booking_id, self::ANNOUNCE_NOTICE);
	}

	/**
	 * Tell the customer the payment deadline moved, when no hold is needed:
	 * more than a day is still left.
	 */
	public static function notify_deadline_change(int $booking_id): bool
	{
		$deadline = RemainingSchedule::deadline_ts($booking_id);
		if (null === $deadline) {
			return false;
		}

		return self::mail_customer($booking_id, $deadline, $deadline);
	}

	/**
	 * Was the booking held during this request? One edit can move both the
	 * date and the price; the customer is told once.
	 */
	public static function placed_now(int $booking_id): bool
	{
		return isset(self::$placed[ $booking_id ]);
	}

	/**
	 * @param bool $lock Inside a booking's transaction: a locking read of the
	 *                   database, never the object cache.
	 */
	public static function is_held(int $booking_id, bool $lock = false): bool
	{
		return '' !== self::read($booking_id, self::HOLD_META, $lock);
	}

	/** @param bool $lock See is_held(). */
	public static function cause(int $booking_id, bool $lock = false): string
	{
		return self::is_held($booking_id, $lock) ? self::read($booking_id, self::CAUSE_META, $lock) : '';
	}

	/**
	 * One hold meta: through the meta API, or under a lock straight from the
	 * database (BookingMetaReader), which may throw.
	 */
	private static function read(int $booking_id, string $key, bool $lock): string
	{
		return $lock
			? \MHMRentiva\Admin\Booking\Helpers\BookingMetaReader::one($booking_id, $key, true)
			: (string) get_post_meta($booking_id, $key, true);
	}

	/**
	 * End of the 24 hours the hold's e-mail gave the customer; null without a
	 * hold that was announced to them.
	 */
	public static function free_cancel_until(int $booking_id, bool $lock = false): ?int
	{
		if (! self::is_held($booking_id, $lock) || self::CAUSE_RECORDS === self::cause($booking_id, $lock)) {
			return null;
		}

		$since = strtotime(self::read($booking_id, self::SINCE_META, $lock) . ' UTC');

		// A hold whose start cannot be read has not run out.
		return ( false === $since ? time() : $since ) + self::CUSTOMER_SPAN;
	}

	/**
	 * Until when a held booking may be paid before the site decides: the
	 * booking's own deadline, and never less than 24 hours from the e-mail.
	 */
	public static function pay_until(int $booking_id): int
	{
		$deadline = RemainingSchedule::deadline_ts($booking_id) ?? 0;

		return max($deadline, (int) self::free_cancel_until($booking_id));
	}

	/**
	 * May the customer cancel free of charge although the booking's own
	 * deadline has passed? Yes for 24 hours after a hold was announced, and
	 * for as long as the hold stands when the debt came from the change
	 * itself: nobody loses a deposit over an amount they did not choose.
	 */
	public static function free_cancel_open(int $booking_id): bool
	{
		$until = self::free_cancel_until($booking_id);
		if (null === $until) {
			return false;
		}

		return self::debt_from_change($booking_id) || time() <= $until;
	}

	/**
	 * May the site cancel this booking and keep what was paid? Not during the
	 * 24 hours the customer was given, and never while the debt on hold is one
	 * the change created.
	 *
	 * @param bool $lock See is_held().
	 */
	public static function cancel_allowed_without_refund(int $booking_id, bool $lock = false): bool
	{
		$until = self::free_cancel_until($booking_id, $lock);
		if (null === $until) {
			return true;
		}

		return ! self::debt_from_change($booking_id, $lock) && time() > $until;
	}

	/**
	 * A payment arrived on an order: a held booking whose orders now cover its
	 * total is no longer held.
	 *
	 * @param int|string $order_id
	 * @param mixed      $old_status
	 * @param mixed      $new_status
	 * @param mixed      $order
	 */
	public static function clear_when_paid($order_id, $old_status = '', $new_status = '', $order = null): void
	{
		if (! $order instanceof \WC_Order && function_exists('wc_get_order')) {
			$order = wc_get_order( (int) $order_id);
		}
		if (! $order instanceof \WC_Order || ! in_array( (string) $new_status, array( 'processing', 'completed' ), true)) {
			return;
		}

		$booking_ids = array( (int) $order->get_meta('_mhmrentiva_booking_id', true) );
		foreach ($order->get_items() as $item) {
			$booking_ids[] = (int) $item->get_meta('_mhmrentiva_booking_id', true);
		}

		foreach (array_unique(array_filter($booking_ids)) as $booking_id) {
			wp_cache_delete($booking_id, 'post_meta');
			if (! self::is_held($booking_id) || RemainingPolicy::ONLINE !== RemainingPolicy::of_booking($booking_id)) {
				continue;
			}

			$state = \MHMRentiva\Admin\Payment\Core\PaymentState::forBooking($booking_id, true);
			if ($state->isUnattributable() || $state->isMixedCurrency() || RemainingPaymentHandler::online_due_minor($booking_id) > 0) {
				continue;
			}

			self::clear($booking_id);
		}
	}

	public static function clear(int $booking_id): void
	{
		delete_post_meta($booking_id, self::HOLD_META);
		delete_post_meta($booking_id, self::SINCE_META);
		delete_post_meta($booking_id, self::CAUSE_META);
	}

	private static function debt_from_change(int $booking_id, bool $lock = false): bool
	{
		return in_array(self::cause($booking_id, $lock), array( self::CAUSE_ADMIN_PRICE, self::CAUSE_SYSTEM_PRICE ), true);
	}

	private static function date_format(): string
	{
		return get_option('date_format', 'Y-m-d') . ' ' . get_option('time_format', 'H:i');
	}

	/**
	 * The "your booking changed" e-mail: what is due, by when, the payment
	 * link, and until when the booking can be cancelled free of charge.
	 */
	private static function mail_customer(int $booking_id, int $pay_until, int $cancel_until): bool
	{
		return Mailer::sendBookingEmail(
			'remaining_hold_customer',
			$booking_id,
			'customer',
			array(
				'payment'   => array( 'url' => self::payment_url($booking_id) ),
				'remaining' => self::mail_context($booking_id, $pay_until, $cancel_until),
			)
		);
	}

	/**
	 * What the remainder e-mails say about the debt.
	 *
	 * @return array{amount: float, deadline: string, deadline_ts: int, hold_until: string, hold_until_ts: int}
	 */
	public static function mail_context(int $booking_id, int $pay_until, int $cancel_until = 0): array
	{
		return array(
			'amount'        => RemainingPaymentHandler::online_due_minor($booking_id) / ( 10 ** RemainingPaymentHandler::debt_decimals() ),
			'deadline'      => (string) wp_date(self::date_format(), $pay_until),
			'deadline_ts'   => $pay_until,
			'hold_until'    => $cancel_until > 0 ? (string) wp_date(self::date_format(), $cancel_until) : '',
			'hold_until_ts' => $cancel_until,
		);
	}

	/**
	 * The address where the customer pays what is due; '' when no payment
	 * order can be made for the booking right now.
	 */
	public static function payment_url(int $booking_id): string
	{
		if (null !== RemainingPaymentHandler::online_link_refusal($booking_id)) {
			return '';
		}

		$order = RemainingPaymentHandler::get_or_create_remaining_order($booking_id);

		return $order instanceof \WC_Order ? (string) $order->get_checkout_payment_url() : '';
	}
}
