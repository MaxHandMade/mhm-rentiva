<?php
/**
 * Pay at pickup: until when a rental request waits for an answer.
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\Pickup;

if (! defined('ABSPATH')) {
	exit;
}

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Helpers\BookingMetaReader;
use MHMRentiva\Admin\Booking\Helpers\BookingMutex;
use MHMRentiva\Admin\Booking\Helpers\Locker;
use MHMRentiva\Admin\Core\Utilities\BookingQueryHelper;
use MHMRentiva\Admin\Payment\Core\PaymentDeadline;
use MHMRentiva\Admin\Payment\WooCommerce\SharedUnpaidOrder;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger;
use MHMRentiva\Admin\Settings\Core\SettingsCore;

/**
 * The deadline of a request is kept where every booking keeps its payment
 * deadline: availability lets go of the vehicle by that same field.
 *
 * Every booking of an order whose time is up is closed by itself first; what
 * happens to the order is decided once, afterwards. An order nobody is left on
 * goes as a whole, its other products included. Otherwise the closed rentals'
 * lines come off (SharedUnpaidOrder). A run that breaks off in between is
 * finished by the scheduled task from the mark each closed booking carries.
 */
final class RequestExpiry {

	/** Why such a booking was cancelled, as it is stored. RequestLimit counts by it. */
	public const LAPSED_REASON = 'The request was not answered in time';

	/** A payment that has not come yet. */
	private const AWAITING_PAYMENT = array( 'pending', 'unpaid', 'pending_verification', '' );

	/** The order needs nothing more: cancelled, over already, or paid meanwhile. */
	private const SETTLED = 'settled';

	/** Somebody is still on the order: only the closed rentals leave it. */
	private const KEPT = 'kept';

	/** Nothing was changed; the scheduled task tries again. */
	private const FAILED = 'failed';

	/** @var array<int, true> Orders whose rentals this class is closing right now. */
	private static array $closing = array();

	/** Hours the business has to answer: 24 unless the site says otherwise, 1 to 720. */
	public static function hours(): int
	{
		return max(1, min(720, (int) SettingsCore::get(PayAtPickup::HOURS_OPTION_KEY, 24)));
	}

	/**
	 * The approval time from now, or the pickup when that comes first. Unix time.
	 *
	 * @param int $promised The time the customer was already given, if any: a
	 *                      setting made shorter since then does not take it back.
	 */
	public static function deadline(int $now, int $start_ts, int $promised = 0): int
	{
		$deadline = max($now + self::hours() * HOUR_IN_SECONDS, $promised);

		return $start_ts > $now ? min($deadline, $start_ts) : $deadline;
	}

	/**
	 * The deadline and the minutes it leaves, as a booking stores them.
	 *
	 * @return array<string, string>
	 */
	public static function values(int $now, int $start_ts, int $promised = 0): array
	{
		$deadline = self::deadline($now, $start_ts, $promised);

		return array(
			'_mhmrentiva_payment_deadline' => gmdate('Y-m-d H:i:s', $deadline),
			PaymentDeadline::WINDOW_META   => (string) (int) ceil( ( $deadline - $now ) / MINUTE_IN_SECONDS ),
		);
	}

	/**
	 * Give a waiting booking its deadline, inside the caller's transaction. One
	 * entered by staff has none: nobody promised its customer an answer.
	 *
	 * @throws \RuntimeException When it could not be stored.
	 */
	public static function write(int $booking_id, int $now): void
	{
		if ('admin_manual' === (string) get_post_meta($booking_id, '_mhmrentiva_created_via', true)) {
			return;
		}
		RequestGate::store($booking_id, self::values($now, WooCommerceBridge::booking_window($booking_id)[1]));
	}

	/**
	 * The start of a waiting request was moved, a delayed flight for one: work
	 * its deadline out again from the moment it came in, so that it neither ends
	 * at the old start nor outlasts the new one. A request whose time is over
	 * stays so: its vehicle may be somebody else's by now.
	 *
	 * @return bool False when the deadline should have moved and did not: the
	 *              request would still end at its old start. True when there was
	 *              nothing to move as well.
	 */
	public static function reschedule(int $booking_id): bool
	{
		if (! PayAtPickup::is_marked($booking_id)) {
			return true;
		}

		try {
			if (Locker::isTransactionOpen()) {
				throw new \RuntimeException('Another transaction is open.');
			}
			BookingMutex::run(
				$booking_id,
				static function () use ($booking_id): void {
					if (null === Locker::withBookingLock($booking_id, static fn(): bool => self::reschedule_locked($booking_id))) {
						throw new \RuntimeException('The booking could not be locked.');
					}
				},
				BookingMutex::waitSeconds($booking_id)
			);

			return true;
		} catch (\RuntimeException $e) {
			AdvancedLogger::error_linked(
				'The start of a request was moved, but the time to answer it could not be worked out again.',
				$booking_id,
				array( 'error' => $e->getMessage() ),
				AdvancedLogger::CATEGORY_SYSTEM
			);

			return false;
		} finally {
			wp_cache_delete($booking_id, 'post_meta');
		}
	}

	/**
	 * @return bool Whether there was a deadline to move.
	 * @throws \RuntimeException When it could not be read or stored.
	 */
	private static function reschedule_locked(int $booking_id): bool
	{
		$stored = BookingMetaReader::one($booking_id, '_mhmrentiva_payment_deadline', true);
		$window = (int) BookingMetaReader::one($booking_id, PaymentDeadline::WINDOW_META, true);
		$until  = '' === $stored ? false : strtotime($stored . ' UTC');
		if (false === $until || $until <= time() || $window <= 0 || Status::PENDING !== BookingMetaReader::one($booking_id, '_mhmrentiva_status', true)) {
			return false;
		}
		wp_cache_delete($booking_id, 'post_meta');
		RequestGate::store($booking_id, self::values($until - $window * MINUTE_IN_SECONDS, WooCommerceBridge::booking_window($booking_id)[1], $until));

		return true;
	}

	/**
	 * Did the time to answer this request run out, unanswered and unpaid? Read
	 * from the database; what cannot be read is not due.
	 *
	 * @param bool $lock Inside the caller's transaction, with locking reads.
	 */
	public static function is_due(int $booking_id, bool $lock = false): bool
	{
		try {
			$deadline = BookingMetaReader::one($booking_id, '_mhmrentiva_payment_deadline', $lock);
			if ('' === $deadline || $deadline > gmdate('Y-m-d H:i:s')
				|| PayAtPickup::VALUE !== BookingMetaReader::one($booking_id, PayAtPickup::META, $lock)
				|| Status::PENDING !== BookingMetaReader::one($booking_id, '_mhmrentiva_status', $lock)
				|| ! in_array(BookingMetaReader::one($booking_id, '_mhmrentiva_payment_status', $lock), self::AWAITING_PAYMENT, true)
				// Its order was paid, and that is still being written.
				|| '' !== BookingMetaReader::one($booking_id, RequestOrder::CATCH_UP_META, $lock)) {
				return false;
			}
		} catch (\RuntimeException $e) {
			return false;
		}

		$order_id = self::order_of($booking_id);
		if ($order_id <= 0) {
			return true;
		}
		if (! function_exists('wc_get_order')) {
			return false;
		}
		$order = SharedUnpaidOrder::stored($order_id, array(), $booking_id);

		// Staff can empty the date of a payment; a paid status still says the money is here.
		return null === $order || ( null === $order->get_date_paid() && ! RequestOrder::is_paid_status($order) );
	}

	/**
	 * Close the requests whose time is up, order by order.
	 *
	 * @param int $limit Bookings after which no other order is started.
	 * @return int How many bookings were closed.
	 */
	public static function sweep(int $limit = 50): int
	{
		if (Locker::isTransactionOpen()) {
			return 0;
		}

		$count = 0;
		$seen  = array();
		foreach (self::candidates() as $booking_id) {
			if ($count >= $limit) {
				break;
			}
			if (isset($seen[ $booking_id ])) {
				continue;
			}
			try {
				$count += self::close_due($booking_id, $seen);
			} catch (\Throwable $e) {
				// One that breaks holds up neither the others nor the sweeps after this one.
				self::log_broken($booking_id, $e);
			}
		}
		RequestLimit::forget_old_addresses();

		return $count;
	}

	/**
	 * Close this request, if it is due, with the others on its order that are.
	 *
	 * @param array<int, true> $seen The bookings that need not be asked about again.
	 * @return int How many were closed.
	 */
	private static function close_due(int $booking_id, array &$seen): int
	{
		if (! self::is_due($booking_id)) {
			return 0;
		}

		$order_id = self::order_of($booking_id);
		$closed   = array();
		foreach (self::due_together($booking_id, $order_id) as $id) {
			$seen[ $id ] = true;
			try {
				if (RequestGate::lapse($id, self::LAPSED_REASON)) {
					$closed[] = $id;
				}
			} catch (\Throwable $e) {
				self::log_broken($id, $e);
			}
		}
		// One that was busy just now is closed by the next run, and the order then goes whole.
		if ($order_id > 0 && array() !== $closed && self::KEPT === self::settle($order_id) && ! self::will_close_whole($order_id)) {
			foreach ($closed as $id) {
				SharedUnpaidOrder::finish($id, $order_id);
			}
		}

		return count($closed);
	}

	private static function log_broken(int $booking_id, \Throwable $e): void
	{
		AdvancedLogger::error_linked(
			'A rental request that was not answered in time could not be closed. It will be tried again.',
			$booking_id,
			array( 'error' => $e->getMessage() ),
			AdvancedLogger::CATEGORY_SYSTEM
		);
	}

	/** Are this order's rentals being closed right now? What happens to the order is decided after them. */
	public static function is_closing(int $order_id): bool
	{
		return isset(self::$closing[ $order_id ]);
	}

	/**
	 * Run something that closes a rental of this order without the order
	 * following it.
	 *
	 * @return mixed What the callback returned.
	 */
	public static function closing(int $order_id, callable $run): mixed
	{
		if ($order_id <= 0 || self::is_closing($order_id)) {
			return $run();
		}

		self::$closing[ $order_id ] = true;
		try {
			return $run();
		} finally {
			unset(self::$closing[ $order_id ]);
		}
	}

	/** Will the next sweep close everything that is still on this unpaid order? */
	public static function will_close_whole(int $order_id): bool
	{
		try {
			$order  = SharedUnpaidOrder::stored($order_id, array(), 0);
			$living = null === $order || null !== $order->get_date_paid() ? array() : SharedUnpaidOrder::living_beside($order, 0);
		} catch (\RuntimeException $e) {
			return false;
		}
		foreach ($living as $id) {
			if (! self::is_due($id)) {
				return false;
			}
		}

		return array() !== $living;
	}

	/** Cancel an unpaid order whose rentals are all closed, as a whole. True when it needs nothing more. */
	public static function close_order(int $order_id): bool
	{
		return self::SETTLED === self::settle($order_id);
	}

	/**
	 * For the scheduled task: does this closed booking wait for its order to go
	 * as a whole, or has it just gone? False: its line is to come off.
	 */
	public static function goes_with_its_order(int $booking_id, int $order_id): bool
	{
		try {
			if (! PayAtPickup::is_marked($booking_id) || '' === BookingMetaReader::one($booking_id, '_mhmrentiva_auto_cancelled')) {
				return false;
			}
		} catch (\RuntimeException $e) {
			return true;
		}

		return self::KEPT !== self::settle($order_id) || self::will_close_whole($order_id);
	}

	/** @return string SETTLED, KEPT or FAILED. */
	private static function settle(int $order_id): string
	{
		try {
			return BookingMutex::run_named(
				'order',
				$order_id,
				static fn(): string => self::closing($order_id, static fn(): string => self::settle_locked($order_id)),
				BookingMutex::waitSeconds(0)
			);
		} catch (\Throwable $e) {
			AdvancedLogger::error_linked(
				'The order of rental requests that were not answered in time could not be cancelled. It will be tried again.',
				0,
				array(
					'order_id' => $order_id,
					'error'    => $e->getMessage(),
				),
				AdvancedLogger::CATEGORY_PAYMENT
			);

			return self::FAILED;
		}
	}

	/** @throws \RuntimeException When the order's bookings could not be read. */
	private static function settle_locked(int $order_id): string
	{
		$order = SharedUnpaidOrder::stored($order_id, array(), 0);
		if (null === $order || array() !== SharedUnpaidOrder::living_beside($order, 0)) {
			return self::KEPT;
		}

		if (null !== $order->get_date_paid()) {
			$order->add_order_note(PickupWords::ran_out_with_a_payment(PickupWords::of_order($order)));
		} elseif (SharedUnpaidOrder::waits_for_money($order)) {
			if (SharedUnpaidOrder::holds_a_no_show($order)) {
				$order->add_order_note(PickupWords::ran_out_beside_a_no_show(PickupWords::of_order($order)));

				return self::KEPT;
			}

			$order->update_status('cancelled', __('Reservation time expired.', 'mhm-rentiva'));
			$order = SharedUnpaidOrder::stored($order_id, array(), 0);
			if (null === $order || SharedUnpaidOrder::waits_for_money($order)) {
				return self::FAILED;
			}
			if (null !== $order->get_date_paid()) {
				$order->add_order_note(PickupWords::ran_out_while_paid(PickupWords::of_order($order)));
			}
		}

		foreach (SharedUnpaidOrder::bookings_on($order) as $id) {
			SharedUnpaidOrder::unmark($id);
		}

		return self::SETTLED;
	}

	/**
	 * This booking and the others on its order whose time is up too, so that no
	 * order is taken apart because a batch ended.
	 *
	 * @return list<int>
	 */
	private static function due_together(int $booking_id, int $order_id): array
	{
		$ids = array( $booking_id );
		try {
			$order = $order_id > 0 ? SharedUnpaidOrder::stored($order_id, array(), $booking_id) : null;
			if (null !== $order) {
				$ids = array_merge($ids, array_filter(SharedUnpaidOrder::living_beside($order, $booking_id), array( self::class, 'is_due' )));
			}
		} catch (\RuntimeException $e) {
			// The one that was asked about is known; the rest is asked again later.
			unset($e);
		}
		sort($ids);

		return $ids;
	}

	private static function order_of(int $booking_id): int
	{
		wp_cache_delete($booking_id, 'post_meta');

		return BookingQueryHelper::resolve_wc_order_id($booking_id);
	}

	/** @return list<int> Waiting requests past their deadline, oldest first. is_due() asks about their payment. */
	private static function candidates(): array
	{
		$query = new \WP_Query(
			array(
				'post_type'      => 'mhmrentiva_booking',
				'post_status'    => 'any',
				'fields'         => 'ids',
				// All of them: those left alone (a paid order) must not fill a batch.
				'posts_per_page' => -1,
				'no_found_rows'  => true,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Waiting requests past their deadline only, every five minutes.
					array(
						'key'   => PayAtPickup::META,
						'value' => PayAtPickup::VALUE,
					),
					array(
						'key'   => '_mhmrentiva_status',
						'value' => Status::PENDING,
					),
					// GMT text compared as text; an empty value sorts before every date.
					array(
						'key'     => '_mhmrentiva_payment_deadline',
						'value'   => array( '0', gmdate('Y-m-d H:i:s') ),
						'compare' => 'BETWEEN',
						'type'    => 'CHAR',
					),
				),
			)
		);

		return array_map('intval', $query->posts);
	}
}
