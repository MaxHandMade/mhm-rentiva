<?php
/**
 * Pay at pickup: what a screen or an e-mail says about a request's money.
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\Pickup;

if (! defined('ABSPATH')) {
	exit;
}

use MHMRentiva\Admin\Booking\Core\PaymentView;
use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Resource\BookingResources;
use MHMRentiva\Admin\Core\CurrencyHelper;
use MHMRentiva\Admin\Core\Utilities\BookingQueryHelper;
use MHMRentiva\Admin\Core\Utilities\SiteLocaleString;
use MHMRentiva\Admin\Frontend\Account\BookingTimeline;
use MHMRentiva\Admin\Payment\Core\Money;
use MHMRentiva\Admin\Payment\WooCommerce\SharedUnpaidOrder;

/**
 * Where a marked booking stands, worked out from its status, its payment and
 * its planned pickup each time it is asked. Nothing here is stored: the states
 * are for people to read, not a payment status of their own.
 */
final class PickupView {

	/** The request waits for the business. */
	public const WAITING = 'waiting';
	/** Approved; the money is due when the vehicle is handed over. */
	public const DUE = 'due';
	/** The pickup is behind us and nobody said the money was received. */
	public const UNMARKED = 'unmarked';
	/** Paid, but the request could not be approved. */
	public const STUCK = 'stuck';
	/** Closed while the business still has the money. */
	public const KEPT = 'kept';
	/** Paid, and the rental stands. */
	public const COLLECTED = 'collected';
	/** Closed, nothing was paid. */
	public const CLOSED = 'closed';
	/** All of it was given back. */
	public const REFUNDED = 'refunded';

	/** @return string One of the constants; '' for a booking that is no request. */
	public static function state(int $booking_id): string
	{
		if (! PayAtPickup::is_marked($booking_id)) {
			return '';
		}
		$status  = Status::get($booking_id);
		$payment = (string) get_post_meta($booking_id, '_mhmrentiva_payment_status', true);

		if ('refunded' === $payment) {
			return self::REFUNDED;
		}
		if (in_array($payment, array( 'paid', 'partially_refunded' ), true)) {
			return match ($status) {
				Status::PENDING => self::STUCK,
				Status::CANCELLED, Status::NO_SHOW => self::KEPT,
				default => self::COLLECTED,
			};
		}
		if (in_array($status, array( Status::CANCELLED, Status::NO_SHOW, Status::REFUNDED ), true)) {
			return self::CLOSED;
		}
		if (Status::PENDING === $status) {
			return self::WAITING;
		}
		$pickup = BookingTimeline::planned($booking_id)['pickup'];

		return null !== $pickup && $pickup <= time() && in_array($status, array( Status::CONFIRMED, Status::IN_PROGRESS, Status::COMPLETED ), true)
			? self::UNMARKED
			: self::DUE;
	}

	/** Is the whole amount still to be paid at pickup? */
	public static function owes(int $booking_id): bool
	{
		return in_array(self::state($booking_id), array( self::WAITING, self::DUE, self::UNMARKED ), true);
	}

	/**
	 * What to call the payment in this state; '' where the ordinary label is right.
	 *
	 * @param string $kind What the booking is (PickupWords::of_booking()).
	 */
	public static function payment_label(string $state, string $kind = PickupWords::RENTAL): string
	{
		return match ($state) {
			self::WAITING, self::DUE => PickupWords::due($kind),
			self::UNMARKED => __('Payment not marked', 'mhm-rentiva'),
			// One vehicle of several may be closed while the payment of the order waits.
			self::CLOSED => PaymentView::label('cancelled'),
			default => '',
		};
	}

	/** What is paid at pickup, in the order's currency. Plain text. */
	public static function due_text(int $booking_id): string
	{
		return self::amount(PickupPayment::due_minor($booking_id), self::currency_of($booking_id));
	}

	/** What was received at pickup. Plain text. */
	public static function received_text(int $booking_id): string
	{
		return self::amount( (int) get_post_meta($booking_id, PickupPayment::COLLECTED_META, true), self::currency_of($booking_id));
	}

	/** What was given back since; '' when nothing was. Plain text. */
	public static function refunded_text(int $booking_id): string
	{
		$minor = (int) get_post_meta($booking_id, '_mhmrentiva_refunded_amount', true);

		return $minor > 0 ? self::amount($minor, self::currency_of($booking_id)) : '';
	}

	private static function currency_of(int $booking_id): ?string
	{
		$order = self::order_of($booking_id);

		return null === $order ? null : $order->get_currency();
	}

	private static function order_of(int $booking_id): ?\WC_Order
	{
		$order_id = BookingQueryHelper::reference_order_id($booking_id);
		$order    = $order_id > 0 && function_exists('wc_get_order') ? wc_get_order($order_id) : null;

		return $order instanceof \WC_Order ? $order : null;
	}

	/**
	 * Is the time to answer this request over while its order reads as paid?
	 * It is not closed by itself then (RequestExpiry::is_due()).
	 */
	public static function lapsed_but_paid(int $booking_id): bool
	{
		$deadline = (string) get_post_meta($booking_id, '_mhmrentiva_payment_deadline', true);
		if ('' === $deadline || $deadline > gmdate('Y-m-d H:i:s') || self::WAITING !== self::state($booking_id)) {
			return false;
		}
		$order = self::order_of($booking_id);

		return null !== $order && ( null !== $order->get_date_paid() || RequestOrder::is_paid_status($order) );
	}

	public static function lapsed_but_paid_text(): string
	{
		return __('The answer time is over, but the order reads as paid. Approve or reject the request.', 'mhm-rentiva');
	}

	/** An amount as the screens and e-mails of a request print it. Plain text. */
	public static function amount(int $minor, ?string $currency = null): string
	{
		return CurrencyHelper::format_price( (float) Money::toMajor($minor), Money::decimals(), $currency);
	}

	/** Until when the request is to be answered, in the site's time and format; '' when it has no deadline. */
	public static function deadline_text(int $booking_id): string
	{
		$stored = (string) get_post_meta($booking_id, '_mhmrentiva_payment_deadline', true);
		$time   = 1 === preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $stored) ? strtotime($stored . ' UTC') : false;

		return false === $time ? '' : self::moment($time);
	}

	/** A moment in the site's time and format. */
	public static function moment(int $time): string
	{
		return (string) wp_date(get_option('date_format') . ' ' . get_option('time_format'), $time);
	}

	/**
	 * What the e-mails about a request print, in the site's language. The
	 * sentences that depend on the payment are whole values, so a body the
	 * business wrote itself follows it too.
	 *
	 * @return array<string, string> Empty for a booking that is no request.
	 */
	public static function mail_context(int $booking_id): array
	{
		$state = self::state($booking_id);
		if ('' === $state) {
			return array();
		}

		return SiteLocaleString::in_site_locale(
			static fn (): array => self::texts($state, self::deadline_text($booking_id), self::due_text($booking_id), self::reference($booking_id), 0 === PickupPayment::due_minor($booking_id), PickupWords::of_booking($booking_id))
		);
	}

	/**
	 * The same for the preview's sample booking.
	 *
	 * @return array<string, string>
	 */
	public static function sample_context(string $reference, float $amount, string $kind = PickupWords::RENTAL): array
	{
		return self::texts(self::WAITING, self::moment(time() + DAY_IN_SECONDS), self::amount(Money::toMinor($amount)), $reference, false, $kind);
	}

	/** Told instead of "you pay the whole amount" when a coupon covers it all. */
	public static function free_text(): string
	{
		return __('No payment is needed for this booking.', 'mhm-rentiva');
	}

	/** @return array<string, string> */
	private static function texts(string $state, string $deadline, string $due, string $reference, bool $free = false, string $kind = PickupWords::RENTAL): array
	{
		$notes = array( '', '', '' );
		$label = '';
		if (in_array($state, array( self::STUCK, self::KEPT, self::COLLECTED ), true)) {
			$received = __('We have received your payment.', 'mhm-rentiva');
			$notes    = array( $received, $received, __('We will contact you about the refund of your payment.', 'mhm-rentiva') );
			$label    = __('Paid', 'mhm-rentiva');
		} elseif (self::REFUNDED !== $state) {
			$notes = array(
				$free ? self::free_text() : __('There is nothing to pay now.', 'mhm-rentiva'),
				$free ? self::free_text() : PickupWords::pay_whole($kind),
				__('No payment was taken from you.', 'mhm-rentiva'),
			);
			$label = self::CLOSED === $state ? '' : PickupWords::due($kind);
		}
		if (self::WAITING === $state && '' !== $deadline) {
			/* translators: %s: date and time. */
			$notes[0] = sprintf(__('You will have our answer by %s.', 'mhm-rentiva'), $deadline) . ' ' . $notes[0];
		}

		return array(
			'note_received' => $notes[0],
			'note_approved' => $notes[1],
			'note_declined' => $notes[2],
			'deadline'      => $deadline,
			'due_label'     => $label,
			'due'           => '' === $label ? '' : $due,
			'reference'     => $reference,
			// Not printed: which of the default texts the e-mail takes.
			'kind'          => $kind,
		);
	}

	/**
	 * The number the customer knows the booking by. Several vehicles sent
	 * together share it, so the vehicle is named beside it, and its own number
	 * when two of them have the same name. A vehicle that left the order since
	 * still counts: the customer has e-mails about both.
	 */
	public static function reference(int $booking_id): string
	{
		$number = (string) mhmrentiva_get_display_id($booking_id);
		$others = array_diff(self::sent_together($booking_id), array( $booking_id ));

		return array() === $others ? $number : $number . ', ' . self::vehicle_among($booking_id, $others);
	}

	/**
	 * The vehicle of this booking, or what was booked instead of one, with the booking's own number when one of
	 * the others has a vehicle of the same name.
	 *
	 * @param int[] $others Bookings it stands beside.
	 */
	public static function vehicle_among(int $booking_id, array $others): string
	{
		$name = self::vehicle_name($booking_id);
		$same = in_array($name, array_map(self::vehicle_name(...), array_diff($others, array( $booking_id ))), true);

		return trim($name . ( $same ? ' #' . $booking_id : '' ));
	}

	private static function vehicle_name(int $booking_id): string
	{
		$vehicle_id = (int) get_post_meta($booking_id, '_mhmrentiva_vehicle_id', true);

		return $vehicle_id > 0 ? trim(html_entity_decode(wp_strip_all_tags(get_the_title($vehicle_id)), ENT_QUOTES, 'UTF-8')) : BookingResources::label_of($booking_id);
	}

	/** @return int[] */
	private static function sent_together(int $booking_id): array
	{
		$order = self::order_of($booking_id);
		if (null === $order) {
			return array();
		}
		try {
			return array_values(array_unique(array_merge(SharedUnpaidOrder::bookings_on($order), SharedUnpaidOrder::taken_off($order->get_id()))));
		} catch (\RuntimeException $e) {
			// Not read: the number alone is still right.
			return array();
		}
	}
}
