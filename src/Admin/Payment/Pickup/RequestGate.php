<?php
/**
 * Pay at pickup: how the status of a rental request may change.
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
use MHMRentiva\Admin\Booking\Helpers\BookingMetaReader;
use MHMRentiva\Admin\Booking\Helpers\BookingMutex;
use MHMRentiva\Admin\Booking\Helpers\BookingMutexBusy;
use MHMRentiva\Admin\Booking\Helpers\Cache;
use MHMRentiva\Admin\Booking\Helpers\Locker;
use MHMRentiva\Admin\Booking\Helpers\Util;
use MHMRentiva\Admin\Booking\Meta\BookingEditNotice;
use MHMRentiva\Admin\Booking\Resource\BookingResource;
use MHMRentiva\Admin\Booking\Resource\BookingResources;
use MHMRentiva\Admin\Core\Utilities\BookingQueryHelper;
use MHMRentiva\Admin\Payment\Core\PaymentDeadline;
use MHMRentiva\Admin\Payment\WooCommerce\SharedUnpaidOrder;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger;
use MHMRentiva\Admin\PostTypes\Maintenance\AutoCancel;

/**
 * The one place that approves or reopens a marked booking, whatever screen
 * asked: Status::update_status() sends those changes here. No payment confirms
 * a request, so the person who approves it must be told when the vehicle has
 * gone to somebody else meanwhile.
 *
 * The status, the deadline and a payment that waits again are decided and
 * written in one transaction, under the booking's lock, then the vehicle's,
 * then the booking's row. Listeners run after the commit and outside the lock.
 */
final class RequestGate {

	/** The statuses that let a booking hold its vehicle again. */
	private const TAKES_DATES = array( Status::PENDING, Status::CONFIRMED );

	/** @var array<int, string> Why the latest change of a booking was refused in this request. */
	private static array $refusals = array();

	/** Whether this change of a marked booking is decided here. Cancelling and handing over are not. */
	public static function covers(int $booking_id, string $from, string $to): bool
	{
		$decided = Status::PENDING_PAYMENT === $to
			|| ( Status::PENDING === $from && in_array($to, array( Status::CONFIRMED, Status::COMPLETED ), true) )
			|| ( Status::CONFIRMED === $from && Status::PENDING === $to )
			|| ( Status::CANCELLED === $from && in_array($to, self::TAKES_DATES, true) );

		return $decided && PayAtPickup::is_marked($booking_id);
	}

	/** Decide and write the change. False when it was refused; refusal() says why. */
	public static function change(int $booking_id, string $to): bool
	{
		unset(self::$refusals[ $booking_id ]);
		if (Locker::isTransactionOpen()) {
			return self::refuse($booking_id, self::busy_message());
		}

		$from     = Status::get($booking_id);
		$left     = false;
		$order_id = BookingQueryHelper::resolve_wc_order_id($booking_id);
		$scope    = PaymentView::begin($booking_id);
		try {
			$refusal = BookingMutex::run(
				$booking_id,
				static function () use ($booking_id, $from, $to, &$left): string {
					return self::decide($booking_id, $from, $to, $left);
				},
				BookingMutex::waitSeconds($booking_id)
			);
		} catch (BookingMutexBusy $e) {
			$refusal = self::busy_message();
		} catch (\RuntimeException $e) {
			$refusal = 'mhmrentiva_booking_write_failed' === $e->getMessage()
				? self::not_written_message()
				: self::unknown_message();
		} finally {
			wp_cache_delete($booking_id, 'post_meta');
			PaymentView::end($scope);
		}
		if ('' !== $refusal) {
			return self::refuse($booking_id, $refusal);
		}

		if ($left) {
			SharedUnpaidOrder::clean_closed_order($booking_id, $order_id);
		}
		Cache::invalidateVehicle( (int) get_post_meta($booking_id, '_mhmrentiva_vehicle_id', true));
		do_action('mhmrentiva_booking_status_changed', $booking_id, $from, $to);

		return true;
	}

	/**
	 * Close a request whose time to be answered ran out, if that is still so
	 * under the lock. The status, the payment, the trace of the automatic
	 * cancellation and the order that is to be settled next are one write; the
	 * customer is told once, after it. The order is the caller's.
	 */
	public static function lapse(int $booking_id, string $reason): bool
	{
		if (Locker::isTransactionOpen()) {
			return false;
		}

		$order_id = BookingQueryHelper::resolve_wc_order_id($booking_id);
		$scope    = PaymentView::begin($booking_id);
		try {
			$lapsed = BookingMutex::run(
				$booking_id,
				static fn(): bool => true === Locker::withBookingLock(
					$booking_id,
					static function () use ($booking_id, $order_id, $reason): bool {
						if (! RequestExpiry::is_due($booking_id, true)) {
							return false;
						}
						self::store(
							$booking_id,
							array(
								'_mhmrentiva_status' => Status::CANCELLED,
								'_mhmrentiva_payment_status' => 'cancelled',
								'_mhmrentiva_auto_cancelled' => (string) current_time('timestamp'), // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- What the other automatic cancellations store.
								'_mhmrentiva_auto_cancelled_reason' => $reason,
							)
							+ ( $order_id > 0 ? array( SharedUnpaidOrder::PENDING_META => SharedUnpaidOrder::mark_value($order_id) ) : array() )
						);

						return true;
					}
				),
				BookingMutex::waitSeconds($booking_id)
			);
		} catch (\RuntimeException $e) {
			// Busy or not written: the next run asks again.
			$lapsed = false;
		} finally {
			wp_cache_delete($booking_id, 'post_meta');
			PaymentView::end($scope);
		}
		if ($lapsed) {
			RequestExpiry::closing($order_id, static fn() => self::announce_lapse($booking_id, $reason));
		}

		return $lapsed;
	}

	/** Listeners and the customer hear of it. The booking is closed whatever they do. */
	private static function announce_lapse(int $booking_id, string $reason): void
	{
		try {
			// The customer's one e-mail comes from this change (RequestMails), whether
			// or not unpaid bookings have an automatic cancellation e-mail.
			do_action('mhmrentiva_booking_status_changed', $booking_id, Status::PENDING, Status::CANCELLED);
			AutoCancel::announce_cancelled($booking_id, $reason);
		} catch (\Throwable $e) {
			AdvancedLogger::error_linked(
				'A rental request was cancelled because it was not answered in time, but not everybody could be told.',
				$booking_id,
				array( 'error' => $e->getMessage() ),
				AdvancedLogger::CATEGORY_SYSTEM
			);
		}
	}

	/**
	 * A change the table of statuses does not know: say so wherever a refusal
	 * is shown. Asking for the status the booking has is no change to refuse.
	 */
	public static function refuse_by_table(int $booking_id, string $from, string $to): void
	{
		unset(self::$refusals[ $booking_id ]);
		if ($from !== $to) {
			self::refuse(
				$booking_id,
				sprintf(
					/* translators: 1: the status the booking has, 2: the status that was asked for. */
					__('A booking that is "%1$s" cannot be set to "%2$s".', 'mhm-rentiva'),
					Status::get_label($from),
					Status::get_label($to)
				)
			);
		}
	}

	/** Why the latest change of this booking was refused in this request; '' when it was not. */
	public static function refusal(int $booking_id): string
	{
		return self::$refusals[ $booking_id ] ?? '';
	}

	/** Whether that refusal says nothing about the booking itself, so asking again may succeed. */
	public static function refused_for_now(int $booking_id): bool
	{
		return in_array(
			self::refusal($booking_id),
			array( self::busy_message(), self::unknown_message(), self::not_written_message(), self::changed_message() ),
			true
		);
	}

	/** Show the refusal on the booking's edit screen. Two savers ask per Update; it is said once. */
	public static function tell_editor(int $booking_id): void
	{
		$message = self::refusal($booking_id);
		$earlier = BookingEditNotice::peek($booking_id);
		if ('' === $message || str_contains($earlier, $message)) {
			return;
		}
		BookingEditNotice::queue($booking_id, trim($earlier . ' ' . $message), 'warning');
	}

	/** Said wherever something needs an approved booking first. */
	public static function approve_first_message(): string
	{
		return __('Approve the request first.', 'mhm-rentiva');
	}

	public static function received_message(): string
	{
		return __('The payment of this booking was received. Take the payment mark back first.', 'mhm-rentiva');
	}

	public static function refunded_message(): string
	{
		return __('This booking was refunded. Create a new booking instead.', 'mhm-rentiva');
	}

	public static function busy_message(): string
	{
		return __('This booking is being changed by another request. Please try again in a moment.', 'mhm-rentiva');
	}

	/**
	 * What a booking that is opened again must no longer carry: a payment the
	 * expiry closed waits again, and nobody cancelled the booking. What is left
	 * of an earlier cancellation would name its author for the next one too.
	 *
	 * @return array<string, string|null> Values for store().
	 */
	public static function reopened_values(int $booking_id): array
	{
		$values = array(
			'_mhmrentiva_auto_cancelled'        => null,
			'_mhmrentiva_auto_cancelled_reason' => null,
			'_mhmrentiva_cancellation_data'     => null,
		);
		if ('cancelled' === BookingMetaReader::one($booking_id, '_mhmrentiva_payment_status')) {
			$values['_mhmrentiva_payment_status'] = 'pending';
		}

		return $values;
	}

	/**
	 * Write booking metas inside the caller's transaction and read each back:
	 * one that does not hold throws, so that the transaction rolls back whole.
	 *
	 * @internal For the classes of this namespace and the order's own steps.
	 *
	 * @param array<string, string|int|array<string, mixed>|null> $values Null removes the key.
	 * @throws \RuntimeException When a value did not hold ('mhmrentiva_booking_write_failed').
	 */
	public static function store(int $booking_id, array $values): void
	{
		foreach ($values as $key => $value) {
			$value = is_int($value) ? (string) $value : $value;
			// The meta API compares with the cached value first and skips the write.
			wp_cache_delete($booking_id, 'post_meta');
			if (null === $value) {
				delete_post_meta($booking_id, $key);
			} else {
				update_post_meta($booking_id, $key, wp_slash($value));
			}
			wp_cache_delete($booking_id, 'post_meta');
			$expected = null === $value ? array() : array( maybe_serialize($value) );
			if (array_values(array_unique(BookingMetaReader::rows($booking_id, $key, true))) !== $expected) {
				throw new \RuntimeException('mhmrentiva_booking_write_failed');
			}
		}
	}

	/**
	 * @param bool $left Set when the booking was opened again without its closed order.
	 * @return string '' when the change was written, else the refusal.
	 */
	private static function decide(int $booking_id, string $from, string $to, bool &$left): string
	{
		clean_post_cache($booking_id);
		wp_cache_delete($booking_id, 'post_meta');

		list($vehicle_id) = WooCommerceBridge::booking_window($booking_id);
		if ($vehicle_id > 0 && ! get_post($vehicle_id) instanceof \WP_Post) {
			$vehicle_id = 0;
		}

		// The order is read before the transaction; only the booking is written in it.
		$share  = Status::CANCELLED === $from ? SharedUnpaidOrder::share_left_on_closed_order($booking_id) : null;
		$order  = null === $share ? null : SharedUnpaidOrder::stored(BookingQueryHelper::resolve_wc_order_id($booking_id), array(), $booking_id);
		$left   = null !== $share;
		$named  = BookingResources::is_named_booking($booking_id) ? BookingResources::for_booking($booking_id) : null;
		$decide = static fn(): string => self::decide_locked($booking_id, $vehicle_id, $named, $from, $to, $share, $order);
		if ($vehicle_id > 0 || null !== $named) {
			$locked  = false;
			$refusal = null !== $named ? $named->lock($decide, $locked) : Locker::withLock($vehicle_id, $decide, $locked);

			return true === $locked && is_string($refusal) ? $refusal : self::unknown_message();
		}

		// Nothing to look up on a calendar: only a change that asks for no dates passes.
		$refusal = Locker::withBookingLock($booking_id, $decide);

		return is_string($refusal) ? $refusal : self::unknown_message();
	}

	/**
	 * @param BookingResource|null $named What the booking takes when it is no vehicle.
	 * @param int|null             $share What it owed on the closed order it is to leave; null when it leaves none.
	 */
	private static function decide_locked(int $booking_id, int $vehicle_id, ?BookingResource $named, string $from, string $to, ?int $share, ?\WC_Order $order): string
	{
		BookingMetaReader::lockBookingRow($booking_id);
		$stored = BookingMetaReader::one($booking_id, '_mhmrentiva_status', true);
		wp_cache_delete($booking_id, 'post_meta');
		$window = WooCommerceBridge::booking_window($booking_id);
		$status = in_array($stored, Status::allowed(), true) ? $stored : Status::PENDING;
		if ($status !== $from || ( $vehicle_id > 0 && $window[0] !== $vehicle_id )) {
			return self::changed_message();
		}

		if (Status::PENDING_PAYMENT === $to) {
			return PickupWords::no_online_payment(PickupWords::of_booking($booking_id));
		}
		if (Status::PENDING === $from && Status::COMPLETED === $to) {
			return self::approve_first_message();
		}

		$payment = BookingMetaReader::one($booking_id, '_mhmrentiva_payment_status', true);
		// A debt that was given back cannot be owed again.
		if (in_array($payment, array( 'refunded', 'partially_refunded' ), true) && ( Status::CANCELLED === $from || Status::PENDING === $to )) {
			return self::refunded_message();
		}
		if ('paid' === $payment && Status::PENDING === $to) {
			return self::received_message();
		}

		if (null !== $named) {
			// Also while it holds: what it was made for may be called off.
			$room = BookingResources::room_for($named, $booking_id, array( $window[1], $window[2] ));
			if (BookingResource::UNKNOWN === $room) {
				return self::unknown_message();
			}
			if (BookingResources::TAKEN === $room || BookingResource::GONE === $room) {
				return BookingResources::refusal($room, $named);
			}
		} elseif (Status::CANCELLED === $from || ( Status::PENDING === $from && self::deadline_passed($booking_id) )) {
			// It let go of its dates (BookingConflicts), so they must still be free.
			if ($vehicle_id <= 0) {
				return __('This booking has no vehicle or dates that can be checked. Complete its vehicle and dates first.', 'mhm-rentiva');
			}
			$overlaps = Util::count_overlaps_locked($vehicle_id, $window[1], $window[2], $booking_id);
			if (null === $overlaps) {
				return self::unknown_message();
			}
			if ($overlaps > 0) {
				return __('The vehicle is booked or closed for these dates now, so the request was not approved. Move the booking to other dates or another vehicle first.', 'mhm-rentiva');
			}
		}

		$values = Status::CANCELLED === $from ? self::reopened_values($booking_id) : array();
		if (Status::CONFIRMED === $to) {
			$values += array(
				'_mhmrentiva_payment_deadline' => null,
				PaymentDeadline::WINDOW_META   => null,
			);
		}
		if (null !== $share) {
			PickupPayment::keep_price_base_after($booking_id, $order);
			$values += array(
				SharedUnpaidOrder::DETACHED_ORDER_META => BookingQueryHelper::resolve_wc_order_id($booking_id),
				SharedUnpaidOrder::DETACHED_SHARE_META => $share,
			) + array_fill_keys(BookingQueryHelper::wc_order_id_keys(), null);
		}
		self::store($booking_id, $values + array( '_mhmrentiva_status' => $to ));
		if (Status::PENDING === $to) {
			RequestExpiry::write($booking_id, time());
		}

		return '';
	}

	private static function deadline_passed(int $booking_id): bool
	{
		$deadline = BookingMetaReader::one($booking_id, '_mhmrentiva_payment_deadline', true);

		return '' !== $deadline && $deadline <= gmdate('Y-m-d H:i:s');
	}

	private static function refuse(int $booking_id, string $message): bool
	{
		self::$refusals[ $booking_id ] = $message;

		return false;
	}

	private static function not_written_message(): string
	{
		return __('The booking could not be updated, so nothing was changed. Please try again in a moment.', 'mhm-rentiva');
	}

	private static function changed_message(): string
	{
		return __('The status of this booking changed meanwhile, so nothing was recorded. Reload the page.', 'mhm-rentiva');
	}

	private static function unknown_message(): string
	{
		return __('The availability of this booking could not be checked, so nothing was changed. Please try again in a moment.', 'mhm-rentiva');
	}
}
