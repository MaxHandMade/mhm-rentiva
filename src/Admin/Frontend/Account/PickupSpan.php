<?php

declare(strict_types=1);

namespace MHMRentiva\Admin\Frontend\Account;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * The time between which a customer is picked up, when an add-on promises a
 * span instead of the booking's own start: a shared ride meets a flight some
 * time after it lands.
 *
 * Only what the customer reads follows it. The calendar, availability and the
 * payment reminders keep the booking's own start (BookingTimeline::planned()).
 *
 * @since 6.10.0
 */
final class PickupSpan {
	/**
	 * @param int                  $booking_id   Booking post ID, 0 while there is only a cart line.
	 * @param array<string, mixed> $booking_data The cart or order line's booking data, empty when the booking is asked about.
	 * @return array{from: int, to: int, note: string}|null Null: print the booking's own start.
	 */
	public static function of(int $booking_id, array $booking_data = array()): ?array
	{
		/**
		 * Filters the span in which a customer is picked up, printed instead
		 * of the booking's start at the checkout, on the order received page,
		 * in My Account and in the booking e-mails. The calendar does not ask.
		 *
		 * @param array{from: int, to: int, note?: string}|null $span         Unix timestamps, `to` not before `from` (the same moment prints one time), and
		 *                                                                    a plain sentence for the booking's own page. Null, or anything else, keeps the booking's start.
		 * @param int                                           $booking_id   Booking post ID, 0 while there is only a cart line.
		 * @param array<string, mixed>                          $booking_data The cart or order line's booking data, empty when the booking is asked about.
		 */
		$span = apply_filters('mhmrentiva_booking_pickup_span', null, $booking_id, $booking_data);
		$from = is_array($span) ? ( $span['from'] ?? null ) : null;
		$to   = is_array($span) ? ( $span['to'] ?? null ) : null;
		if (! is_int($from) || ! is_int($to) || $from <= 0 || $to < $from) {
			return null;
		}

		return array(
			'from' => $from,
			'to'   => $to,
			'note' => is_string($span['note'] ?? null) ? trim($span['note']) : '',
		);
	}

	/**
	 * The span in the site's timezone and date format: the day once when both
	 * ends are on it.
	 *
	 * @param array{from: int, to: int, note: string} $span        of().
	 * @param string                                  $between     What stands between a date and its time on that page.
	 * @param string                                  $time_format '' for the site's own.
	 */
	public static function text(array $span, string $between = ' · ', string $time_format = ''): string
	{
		$days  = (string) get_option('date_format');
		$times = '' !== $time_format ? $time_format : (string) get_option('time_format');
		$from  = wp_date($days, $span['from']) . $between . wp_date($times, $span['from']);
		if ($span['from'] === $span['to']) {
			return $from;
		}
		$same_day = wp_date('Y-m-d', $span['from']) === wp_date('Y-m-d', $span['to']);

		return $from . ' – ' . ( $same_day ? '' : wp_date($days, $span['to']) . $between ) . wp_date($times, $span['to']);
	}

	/**
	 * A booking's pick-up as My Account prints it: the promised span, else the
	 * booking's own start.
	 */
	public static function or_start(int $booking_id, ?int $start): string
	{
		$span = self::of($booking_id);

		return null !== $span ? self::text($span) : BookingTimeline::moment_text($start);
	}
}
