<?php

declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\WooCommerce;

use Automattic\WooCommerce\Utilities\OrderUtil;
use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Helpers\BookingMetaReader;
use MHMRentiva\Admin\Booking\Helpers\BookingMutex;
use MHMRentiva\Admin\Booking\Helpers\Locker;
use MHMRentiva\Admin\Booking\Meta\BookingMeta;
use MHMRentiva\Admin\Core\Utilities\BookingQueryHelper;
use MHMRentiva\Admin\Payment\Core\Money;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\PickupPayment;
use MHMRentiva\Admin\Payment\Pickup\RequestExpiry;
use MHMRentiva\Admin\Payment\Pickup\RequestOrder;
use MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger;
use MHMRentiva\Admin\PostTypes\Maintenance\AutoCancel;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * An unpaid order that holds more than one thing, when one of its bookings
 * closes: the closed booking's line comes off, and the others go on owing
 * exactly what they owed.
 *
 * Taking the line off is one database transaction. Either the line, the fee,
 * the total, the links and the to-do mark all change, or none of them does;
 * there is no half-done state to resume. What failed is started over from the
 * mark.
 */
final class SharedUnpaidOrder {


	/** A booking in one of these no longer owes its line. */
	public const CLOSED = array( Status::CANCELLED, Status::NO_SHOW, Status::REFUNDED );

	/** On the booking until its order is settled: JSON with order, tries, tried_at. */
	public const PENDING_META = '_mhmrentiva_detach_pending';

	/** The order the booking was taken off, and what its line came to there (minor units). */
	public const DETACHED_ORDER_META = '_mhmrentiva_detached_order_id';
	public const DETACHED_SHARE_META = '_mhmrentiva_detached_share';

	/** The booking is not closed any more. */
	public const REOPENED = 'reopened';
	/** The order is paid, or not waiting for a payment. */
	public const NOT_OURS = 'not_ours';
	/** Nothing else lives on the order; the caller decides about it, the mark stays. */
	public const ALONE = 'alone';
	/** The line could not be told apart or must not move; a note says so. */
	public const LEFT = 'left';
	/** The line is off the order. */
	public const DETACHED = 'detached';
	/** Nothing was changed; the mark stays for the next attempt. */
	public const FAILED = 'failed';

	/**
	 * An order in one of these is over. Any other one without a paid date waits
	 * for its money, cash on delivery (`processing`) included.
	 */
	private const OVER = array( 'cancelled', 'refunded', 'completed', 'trash' );

	/** On an order that another one replaced in part: the numbers of those orders. */
	public const LINES_REPLACED_BY = '_mhmrentiva_lines_replaced_by';

	private const SAVEPOINT = 'mhmrentiva_shared_order';

	/** Attempts after which the staff is told and the next ones wait an hour. */
	private const PATIENCE = 5;

	/** Marks looked at in one run of the scheduled task. */
	private const BATCH = 50;

	/**
	 * Closed inside somebody else's transaction, settled once it has ended.
	 *
	 * @var array<int, int> Booking => order.
	 */
	private static array $deferred = array();

	/** @var array<int, true> Orders cancel_empty() is cancelling right now. */
	private static array $closing = array();

	/** @var array<int, true> Orders that are to go with every booking on them. */
	private static array $whole = array();

	public static function register(): void
	{
		add_action(AutoCancel::EVENT, array( self::class, 'finish_interrupted' ));
		// For a transaction whose owner does not call run_deferred() itself.
		add_action('shutdown', array( self::class, 'run_deferred' ), 5);
	}

	/**
	 * A booking closed: settle its order if it shares an unpaid one.
	 *
	 * The mark is written first, in the closing's own transaction when there is
	 * one, so whatever happens next the scheduled task knows of it.
	 *
	 * @return bool False when the order is not shared: the caller goes on as for any order.
	 */
	public static function on_booking_closed(int $booking_id, int $order_id): bool
	{
		try {
			$order = self::stored($order_id, array(), $booking_id);
			if (null === $order || ! self::waits_for_money($order) || ! self::is_shared($order, $booking_id)) {
				return false;
			}
		} catch (\RuntimeException $e) {
			// Not known: better a line that comes off a little later than a
			// live booking cancelled now.
			unset($e);
		}

		self::mark($booking_id, $order_id);
		if (Locker::isTransactionOpen()) {
			self::$deferred[ $booking_id ] = $order_id;
		} else {
			self::finish_or_tell($booking_id, $order_id);
		}

		return true;
	}

	/** Settle now. What failed is started over from the mark; without one, only staff can. */
	private static function finish_or_tell(int $booking_id, int $order_id): void
	{
		if (self::FAILED !== self::finish($booking_id, $order_id)) {
			return;
		}
		try {
			$lost = array() === BookingMetaReader::rows($booking_id, self::PENDING_META)
				&& in_array(BookingMetaReader::one($booking_id, '_mhmrentiva_status'), self::CLOSED, true);
		} catch (\RuntimeException $e) {
			$lost = true;
		}
		if ($lost) {
			self::tell_staff($booking_id, $order_id);
		}
	}

	/**
	 * Taken off its order when it closed another way (a no-show) and cancelled
	 * only now: money it says it holds is asked about as for any cancellation.
	 */
	public static function on_detached_cancelled(int $booking_id): void
	{
		$order_id = (int) get_post_meta($booking_id, self::DETACHED_ORDER_META, true);
		$order    = $order_id > 0 ? wc_get_order($order_id) : false;
		if ($order instanceof \WC_Order && ! CancelledOrderRefundReview::on_order_going_on_without($booking_id, $order)) {
			// The scheduled task asks again.
			self::mark($booking_id, $order_id);
		}
	}

	/** The booking is on again: nothing is to be taken off. */
	public static function on_booking_reopened(int $booking_id): void
	{
		self::drop_deferred($booking_id);
		self::unmark($booking_id);
	}

	/**
	 * Settle the order, and cancel it when a cancellation left nobody on it.
	 * Never throws: the booking is closed whatever happens to its order here.
	 *
	 * @return string One of the constants above; ALONE when the order was left to the staff or cancelled.
	 */
	public static function finish(int $booking_id, int $order_id): string
	{
		try {
			$answer = BookingMutex::run_named(
				'order',
				$order_id,
				static function () use ($booking_id, $order_id): string {
					if (! self::ask_for_review($booking_id, $order_id)) {
						return self::FAILED;
					}

					$answer = self::settle_closed($booking_id, $order_id);
					if (self::ALONE !== $answer) {
						return $answer;
					}

					if (Status::CANCELLED === BookingMetaReader::one($booking_id, '_mhmrentiva_status')) {
						$order = self::stored($order_id, array(), $booking_id);
						if (null !== $order && ! self::cancel_empty($order, $booking_id, __('The booking was cancelled, so its order is cancelled too.', 'mhm-rentiva'))) {
							return self::FAILED;
						}
					}
					self::unmark($booking_id);

					return self::ALONE;
				},
				BookingMutex::waitSeconds($booking_id)
			);
		} catch (\Throwable $e) {
			self::log_failure($e, $booking_id, $order_id);

			return self::FAILED;
		}
		if (in_array($answer, array( self::DETACHED, self::LEFT ), true)) {
			// The others on it may be over and paid already.
			RequestOrder::complete_if_done($order_id);
		}

		return $answer;
	}

	/**
	 * Money the cancelled booking itself says it holds goes to refund review,
	 * before the booking loses its link to the order. Asked again it does
	 * nothing: the booking is in review then.
	 *
	 * @throws \RuntimeException When the booking or the order could not be read.
	 */
	private static function ask_for_review(int $booking_id, int $order_id): bool
	{
		if (Status::CANCELLED !== BookingMetaReader::one($booking_id, '_mhmrentiva_status')) {
			return true;
		}
		$order = self::stored($order_id, array(), $booking_id);
		// Off the order already, what the others do with it changes nothing.
		$asked = null !== $order
			&& ( self::waits_for_money($order) || (string) $order_id === BookingMetaReader::one($booking_id, self::DETACHED_ORDER_META) );

		return ! $asked || CancelledOrderRefundReview::on_order_going_on_without($booking_id, $order);
	}

	/**
	 * Cancel an unpaid order nobody is left on, without touching any booking:
	 * none was living, and one that is opened again meanwhile stays open.
	 *
	 * A no-show still on it is the staff's to decide, so the order then stays.
	 *
	 * @return bool False when the order should have been cancelled and was not.
	 * @throws \RuntimeException When the bookings could not be read.
	 */
	public static function cancel_empty(\WC_Order $order, int $booking_id, string $note): bool
	{
		$order_id = $order->get_id();
		if (! self::waits_for_money($order) || self::holds_others($order, $booking_id) || self::holds_a_no_show($order)) {
			return true;
		}

		self::$closing[ $order_id ] = true;
		try {
			$order->update_status('cancelled', $note);
		} finally {
			unset(self::$closing[ $order_id ]);
		}

		$stored = self::stored($order_id, array(), $booking_id);

		return null === $stored || ! self::waits_for_money($stored);
	}

	/**
	 * The order was cancelled: does this booking keep its status all the same?
	 *
	 * It does when the order was cancelled for being empty, and on an unpaid
	 * order when the customer did not show up or the booking has moved to
	 * another order.
	 */
	public static function outlives_its_order(int $booking_id, \WC_Order $order): bool
	{
		if (isset(self::$closing[ $order->get_id() ]) || RequestExpiry::is_closing($order->get_id())) {
			return true;
		}
		if (null !== $order->get_date_paid()) {
			return false;
		}

		try {
			$status = BookingMetaReader::one($booking_id, '_mhmrentiva_status');
			$stays  = Status::NO_SHOW === $status || ( self::lives($booking_id) && self::has_moved($booking_id, $order->get_id()) );
		} catch (\RuntimeException $e) {
			return false;
		}
		if ($stays) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: the booking number, 2: the booking status it keeps. */
					__('This order was cancelled. Booking #%1$d keeps its status (%2$s).', 'mhm-rentiva'),
					$booking_id,
					Status::get_label($status)
				)
			);
		}

		return $stays;
	}

	/**
	 * Run something that closes bookings of this order without taking their
	 * lines off: the order goes as a whole, and a late payment can still bring
	 * all of them back.
	 *
	 * @return mixed What the callback returned.
	 */
	public static function cancelling_whole(int $order_id, callable $run): mixed
	{
		self::$whole[ $order_id ] = true;
		try {
			return $run();
		} finally {
			unset(self::$whole[ $order_id ]);
		}
	}

	/** Settle what closed inside a transaction, now that it has ended. */
	public static function run_deferred(): void
	{
		if (array() === self::$deferred || Locker::isTransactionOpen()) {
			return;
		}
		while (array() !== self::$deferred) {
			$booking_id = (int) array_key_first(self::$deferred);
			$order_id   = self::$deferred[ $booking_id ];
			unset(self::$deferred[ $booking_id ]);
			self::finish_or_tell($booking_id, $order_id);
		}
	}

	/** The closing was rolled back. */
	public static function drop_deferred(int $booking_id): void
	{
		unset(self::$deferred[ $booking_id ]);
	}

	/**
	 * The scheduled task: start over what did not go through, longest waiting
	 * first. It does not ask whether automatic cancellation is switched on --
	 * these bookings are closed already.
	 */
	public static function finish_interrupted(): void
	{
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A to-do list that has to be read as it is now.
		$rows = $wpdb->get_results($wpdb->prepare("SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", self::PENDING_META));

		$due = array();
		foreach ( (array) $rows as $row) {
			$mark     = (array) json_decode( (string) $row->meta_value, true);
			$tries    = (int) ( $mark['tries'] ?? 0 );
			$tried_at = (int) ( $mark['tried_at'] ?? 0 );
			if ($tries >= self::PATIENCE && $tried_at > time() - HOUR_IN_SECONDS) {
				continue;
			}
			$due[] = array( $tried_at, (int) $row->post_id, (int) ( $mark['order'] ?? 0 ), $tries );
		}
		sort($due);

		foreach (array_slice($due, 0, self::BATCH) as list( , $booking_id, $order_id, $tries )) {
			++$tries;
			// Counted before the attempt: one that ends the request counts too.
			self::mark($booking_id, $order_id, $tries, time());
			// A request that lapsed with everything else on its order goes with
			// all of it. Waiting for that is an attempt too, so it ends.
			if ($tries < self::PATIENCE && RequestExpiry::goes_with_its_order($booking_id, $order_id)) {
				continue;
			}
			if (self::FAILED === self::finish($booking_id, $order_id) && self::PATIENCE === $tries) {
				self::tell_staff($booking_id, $order_id);
			}
		}
	}

	private static function tell_staff(int $booking_id, int $order_id): void
	{
		$order = wc_get_order($order_id);
		if ($order instanceof \WC_Order) {
			$order->add_order_note(
				sprintf(
					/* translators: %d: the booking number. */
					__('Booking #%d is closed, but its line could not be taken off this order after several attempts. Check the order total before you accept a payment.', 'mhm-rentiva'),
					$booking_id
				)
			);
		}
	}

	/**
	 * Write down that this closed booking's order has to be settled.
	 */
	public static function mark(int $booking_id, int $order_id, int $tries = 0, int $tried_at = 0): void
	{
		update_post_meta($booking_id, self::PENDING_META, self::mark_value($order_id, $tries, $tried_at));
	}

	/** The mark as it is stored, for a caller that writes it with the closing itself. */
	public static function mark_value(int $order_id, int $tries = 0, int $tried_at = 0): string
	{
		return (string) wp_json_encode(
			array(
				'order'    => $order_id,
				'tries'    => $tries,
				'tried_at' => $tried_at,
			)
		);
	}

	/**
	 * Does anybody besides this booking still need the order: a booking that is
	 * not closed, or a line of another product?
	 *
	 * A rental line that does not say whose it is (orders from before line ids)
	 * is nobody's by itself. The bookings that point at the order speak for it.
	 *
	 * @throws \RuntimeException When the bookings could not be read.
	 */
	public static function holds_others(\WC_Order $order, int $booking_id): bool
	{
		return self::holds_another_product($order) || self::holds_another_booking($order, $booking_id);
	}

	/**
	 * Is another booking on this order still on, this one aside?
	 *
	 * @throws \RuntimeException When the bookings could not be read.
	 */
	public static function holds_another_booking(\WC_Order $order, int $booking_id): bool
	{
		return array() !== self::living_beside($order, $booking_id);
	}

	/**
	 * The other bookings of this order that are still on.
	 *
	 * @return list<int>
	 * @throws \RuntimeException When the bookings could not be read.
	 */
	public static function living_beside(\WC_Order $order, int $booking_id): array
	{
		return array_values(
			array_filter(
				self::bookings_on($order),
				static fn(int $id): bool => $id !== $booking_id && self::lives($id) && ! self::has_moved($id, $order->get_id())
			)
		);
	}

	/** Has this order ever held anything besides this booking, closed ones included? */
	private static function is_shared(\WC_Order $order, int $booking_id): bool
	{
		// Every line was booked again on another order; this one goes as a whole.
		if (isset(self::$whole[ $order->get_id() ]) || (int) $order->get_meta(WooCommerceBridge::REPLACED_BY_ORDER, true) > 0) {
			return false;
		}

		return array() !== array_diff(self::bookings_on($order), array( $booking_id )) || self::holds_another_product($order);
	}

	private static function holds_another_product(\WC_Order $order): bool
	{
		foreach ($order->get_items() as $item) {
			if ( (int) $item->get_meta('_mhmrentiva_booking_id', true) <= 0 && ! self::is_rental_line($item)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Is a booking on this order whose customer did not show up?
	 *
	 * @throws \RuntimeException When the bookings could not be read.
	 */
	public static function holds_a_no_show(\WC_Order $order): bool
	{
		foreach (self::bookings_on($order) as $id) {
			if (Status::NO_SHOW === BookingMetaReader::one($id, '_mhmrentiva_status') && ! self::has_moved($id, $order->get_id())) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The bookings its lines name, and those that point at it.
	 *
	 * @internal
	 *
	 * @return int[]
	 * @throws \RuntimeException When they could not be read.
	 */
	public static function bookings_on(\WC_Order $order): array
	{
		$ids = self::bookings_pointing_at($order->get_id());
		foreach ($order->get_items() as $item) {
			$ids[] = (int) $item->get_meta('_mhmrentiva_booking_id', true);
		}

		return array_values(
			array_filter(
				array_unique(array_filter($ids)),
				static fn(int $id): bool => ! self::has_left($id, $order->get_id())
			)
		);
	}

	/**
	 * The bookings that were taken off this order when they closed.
	 *
	 * @internal
	 *
	 * @return int[]
	 * @throws \RuntimeException When they could not be read.
	 */
	public static function taken_off(int $order_id): array
	{
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The booking may have left a moment ago, in this request.
		$ids = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s", self::DETACHED_ORDER_META, (string) $order_id));
		if ('' !== (string) $wpdb->last_error) {
			throw new \RuntimeException('mhmrentiva_booking_read_failed');
		}

		return array_map('intval', $ids);
	}

	/**
	 * Was this booking taken off this order for good? Its own side says so and
	 * is enough: a line that still names it (its order could not be saved) does
	 * not bring it back.
	 *
	 * @throws \RuntimeException When the booking could not be read.
	 */
	public static function has_left(int $booking_id, int $order_id): bool
	{
		if (! in_array( (string) $order_id, BookingMetaReader::rows($booking_id, self::DETACHED_ORDER_META), true)) {
			return false;
		}
		foreach (BookingQueryHelper::wc_order_id_keys() as $key) {
			if (in_array( (string) $order_id, BookingMetaReader::rows($booking_id, $key), true)) {
				return false;
			}
		}

		return true;
	}

	/**
	 * A cancelled request is about to be opened again: what it owed on an order
	 * that is over, in minor units.
	 *
	 * @return int|null Null when there is nothing to cut: no order, or one that goes on.
	 */
	public static function share_left_on_closed_order(int $booking_id): ?int
	{
		$order_id = BookingQueryHelper::resolve_wc_order_id($booking_id);
		if ($order_id <= 0 || ! function_exists('wc_get_order')) {
			return null;
		}
		$order = self::stored($order_id, array(), $booking_id);
		if (null !== $order && ! $order->has_status(array( 'cancelled', 'refunded', 'trash' ))) {
			return null;
		}

		$share = null === $order ? null : PaymentState::shareOf($order, $booking_id);
		return null !== $share && $share['known']
			? max(0, $share['paid'])
			: Money::toMinor( (float) get_post_meta($booking_id, '_mhmrentiva_total_price', true));
	}

	/**
	 * The order's side of a booking that was opened again without it, after the
	 * booking's own side was committed. Its line stays as history and no longer
	 * names the booking. When this fails, has_left() still answers.
	 */
	public static function clean_closed_order(int $booking_id, int $order_id): void
	{
		try {
			BookingMutex::run_named(
				'order',
				$order_id,
				static function () use ($booking_id, $order_id): void {
					$order = self::stored($order_id, array(), $booking_id);
					if (null === $order) {
						return;
					}
					foreach ($order->get_items() as $item) {
						if ($booking_id === (int) $item->get_meta('_mhmrentiva_booking_id', true)) {
							$item->delete_meta_data('_mhmrentiva_booking_id');
							$item->save();
						}
					}
					if ($booking_id === (int) $order->get_meta('_mhmrentiva_booking_id', true)) {
						$heir = self::last_booking_on($order);
						if ($heir > 0) {
							$order->update_meta_data('_mhmrentiva_booking_id', (string) $heir);
						} else {
							$order->delete_meta_data('_mhmrentiva_booking_id');
						}
						$order->save();
					}
					$order->add_order_note(
						sprintf(
							/* translators: %d: the booking number. */
							__('A booking of this closed order goes on without it: booking #%d was opened again. This order no longer changes it.', 'mhm-rentiva'),
							$booking_id
						)
					);
				},
				BookingMutex::waitSeconds(0)
			);
		} catch (\Throwable $e) {
			AdvancedLogger::error_linked(
				'A booking was opened again without its closed order, but the order could not be updated: its line still names the booking. The booking does not follow it any more.',
				$booking_id,
				array(
					'order_id' => $order_id,
					'error'    => $e->getMessage(),
				),
				AdvancedLogger::CATEGORY_PAYMENT
			);
		}
		BookingMeta::add_history_note(
			$booking_id,
			sprintf(
				/* translators: %d: the WooCommerce order number. */
				__('This booking was opened again. Its order #%d is closed and stays as it is; the booking goes on without it.', 'mhm-rentiva'),
				$order_id
			),
			'system'
		);
	}

	/** @internal */
	public static function waits_for_money(\WC_Order $order): bool
	{
		return null === $order->get_date_paid() && ! $order->has_status(self::OVER);
	}

	/**
	 * Did this booking move on to another order? None of its links names this
	 * one and at least one names another. The separate order of a remaining
	 * payment is not a move.
	 *
	 * @throws \RuntimeException When the booking could not be read.
	 */
	public static function has_moved(int $booking_id, int $order_id): bool
	{
		$elsewhere = false;
		foreach (BookingQueryHelper::wc_order_id_keys() as $key) {
			foreach (BookingMetaReader::rows($booking_id, $key) as $value) {
				if ( (int) $value === $order_id) {
					return false;
				}
				$elsewhere = $elsewhere || (int) $value > 0;
			}
		}

		return $elsewhere;
	}

	/**
	 * Settle an unpaid order with one of its bookings closed.
	 *
	 * @return string One of the constants above.
	 */
	public static function settle_closed(int $booking_id, int $order_id): string
	{
		// A START TRANSACTION in here would commit the one that is open.
		if (Locker::isTransactionOpen()) {
			return self::FAILED;
		}

		$item_ids = array();
		try {
			$answer = BookingMutex::run_named(
				'order',
				$order_id,
				static function () use ($booking_id, $order_id, &$item_ids): string {
					return self::in_sealed_transaction(
						$booking_id,
						static function () use ($booking_id, $order_id, &$item_ids): string {
							return self::settle($booking_id, $order_id, $item_ids);
						}
					);
				},
				BookingMutex::waitSeconds($booking_id)
			);
		} catch (\Throwable $e) {
			self::forget($order_id, $item_ids, $booking_id);
			self::log_failure($e, $booking_id, $order_id);

			return self::FAILED;
		}

		if (self::DETACHED === $answer) {
			self::warn_if_paid_meanwhile($booking_id, $order_id, $item_ids);
		}

		return $answer;
	}

	private static function log_failure(\Throwable $e, int $booking_id, int $order_id): void
	{
		AdvancedLogger::error_linked(
			'The unpaid order of a closed booking could not be settled. It will be tried again.',
			$booking_id,
			array(
				'order_id' => $order_id,
				'error'    => $e->getMessage(),
			),
			AdvancedLogger::CATEGORY_PAYMENT
		);
	}

	/**
	 * The decision and its writes, inside the transaction.
	 *
	 * @param int[] $item_ids Set to the order's item ids, for the caches a rollback has to empty.
	 * @throws \RuntimeException When anything did not go as written; the transaction is rolled back.
	 */
	private static function settle(int $booking_id, int $order_id, array &$item_ids): string
	{
		// Locking reads first: a plain read would fix the transaction's view
		// at the state before a wait.
		BookingMetaReader::lockBookingRow($booking_id);
		$status = BookingMetaReader::one($booking_id, '_mhmrentiva_status', true);
		self::lock_order_row($order_id);

		$order    = self::stored($order_id, array(), $booking_id);
		$item_ids = null === $order ? array() : array_map('intval', array_keys($order->get_items(array( 'line_item', 'fee', 'tax', 'shipping', 'coupon' ))));

		if (! in_array($status, self::CLOSED, true)) {
			self::unmark($booking_id);
			return self::REOPENED;
		}
		// The last two: it went on to another order, or another request settled
		// it while this one waited.
		if (null === $order || ! self::waits_for_money($order) || self::has_moved($booking_id, $order_id) || ! in_array($booking_id, self::bookings_on($order), true)) {
			self::unmark($booking_id);
			return self::NOT_OURS;
		}
		if (! self::holds_others($order, $booking_id)) {
			return self::ALONE;
		}

		$reason = self::why_it_stays($order, $booking_id);
		if ('' !== $reason) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: the booking number, 2: why the line stays. */
					__('Booking #%1$d was closed, but its line stays on this order: %2$s.', 'mhm-rentiva'),
					$booking_id,
					$reason
				)
			);
			self::unmark($booking_id);
			return self::LEFT;
		}

		self::detach($order, $booking_id, $item_ids);

		return self::DETACHED;
	}

	/** Why the line cannot come off; '' when it can. */
	private static function why_it_stays(\WC_Order $order, int $booking_id): string
	{
		if (array() !== $order->get_refunds()) {
			return __('the order carries a refund', 'mhm-rentiva');
		}

		// Not shared by its lines: another booking points at the order and has no
		// line on it, so what this one owes cannot be told from the total.
		$share = PaymentState::shareOf($order, $booking_id);
		$own   = $share['shared'] && $share['known'] && array() !== self::lines_of($order, $booking_id);
		foreach ($order->get_items() as $item) {
			$own = $own && ( (int) $item->get_meta('_mhmrentiva_booking_id', true) > 0 || ! self::is_rental_line($item) );
		}

		return $own ? '' : __('the order does not say which line is whose', 'mhm-rentiva');
	}

	/**
	 * @param int[] $item_ids
	 * @throws \RuntimeException When a write did not arrive.
	 */
	private static function detach(\WC_Order $order, int $booking_id, array $item_ids): void
	{
		$order_id = $order->get_id();
		if (PayAtPickup::is_marked($booking_id)) {
			// Its line is about to go: what it owes is still worked out from it.
			PickupPayment::keep_price_base($booking_id, $order);
		}
		$share  = PaymentState::shareOf($order, $booking_id)['paid'];
		$target = max(0, Money::toMinor($order->get_total()) - $share);
		$number = $order->get_order_number();

		$saves = self::watch_saves($order_id);
		try {
			self::shrink_discount_fees($order, $booking_id);
			foreach (self::lines_of($order, $booking_id) as $item_id) {
				$order->remove_item($item_id);
			}
			$order->update_taxes();
			$order->calculate_totals(false);
			// A discount written on the order's total alone is in no line.
			if (Money::toMinor($order->get_total()) !== $target) {
				$order->set_total(Money::toMajor($target));
			}
			if ($booking_id === (int) $order->get_meta('_mhmrentiva_booking_id', true)) {
				$heir = self::last_booking_on($order);
				if ($heir > 0) {
					$order->update_meta_data('_mhmrentiva_booking_id', (string) $heir);
				} else {
					$order->delete_meta_data('_mhmrentiva_booking_id');
				}
			}
			$order->save();
		} finally {
			$broken = $saves();
		}
		if ($broken) {
			// WC_Order::save() keeps what goes wrong inside it to itself.
			throw new \RuntimeException('mhmrentiva_order_save_failed');
		}

		$order->add_order_note(
			sprintf(
				/* translators: 1: the booking number, 2: the amount of its line. */
				__('Booking #%1$d was closed, so its line (%2$s) was taken off this unpaid order. A payment the customer had already started may still be for the previous amount: compare before you accept it.', 'mhm-rentiva'),
				$booking_id,
				wp_strip_all_tags(wc_price( (float) Money::toMajor($share), array( 'currency' => $order->get_currency() )))
			)
		);

		update_post_meta($booking_id, self::DETACHED_ORDER_META, $order_id);
		update_post_meta($booking_id, self::DETACHED_SHARE_META, $share);
		foreach (BookingQueryHelper::wc_order_id_keys() as $key) {
			if (in_array( (string) $order_id, BookingMetaReader::rows($booking_id, $key), true)) {
				delete_post_meta($booking_id, $key, (string) $order_id);
			}
		}
		BookingMeta::add_history_note(
			$booking_id,
			sprintf(
				/* translators: %s: the WooCommerce order number. */
				__('This booking was closed, so it was taken off the unpaid order #%s. The order goes on for the rest of it.', 'mhm-rentiva'),
				$number
			),
			'system'
		);
		self::unmark($booking_id);

		self::verify($order, $booking_id, $share, $item_ids);
	}

	/**
	 * Give the closed booking's part of the negative fees back to nobody: what
	 * is left of them is exactly the others' part, by the same rounding their
	 * shares are read with (PaymentState::shareOf()).
	 */
	private static function shrink_discount_fees(\WC_Order $order, int $booking_id): void
	{
		$fees  = array();
		$given = 0;
		foreach ($order->get_fees() as $fee) {
			$amount = -PaymentState::chargedOnLine($fee);
			if ($amount > 0) {
				$fees[] = array( $fee, $amount );
				$given += $amount;
			}
		}
		if ($given <= 0) {
			return;
		}

		$lines = array();
		foreach ($order->get_items() as $item) {
			if ($item instanceof \WC_Order_Item_Product) {
				$lines[ (int) $item->get_id() ] = max(0, PaymentState::chargedOnLine($item));
			}
		}
		$discount = min( (int) array_sum($lines), $given);
		$closed   = self::lines_of($order, $booking_id);
		$own      = array_intersect_key(PaymentState::spread($lines, $discount), array_flip($closed));
		$left     = max(0, $discount - (int) array_sum($own));

		$running = 0;
		$placed  = 0;
		foreach ($fees as list( $fee, $amount )) {
			$running += $amount;
			$new      = (int) round($left * $running / $given) - $placed;
			$placed  += $new;
			if ($new <= 0) {
				$order->remove_item($fee->get_id());
				continue;
			}

			// Each tax shrinks as the lines charged at its rate did, so no tax
			// stays at a rate nothing on the order has; the net amount takes the
			// rounding.
			$tax   = 0;
			$taxes = array();
			foreach ( (array) ( $fee->get_taxes()['total'] ?? array() ) as $rate_id => $value) {
				$kept              = self::part_of_rate_left($order, (int) $rate_id, $closed) ?? $new / $amount;
				$part              = (int) round(Money::toMinor( (float) $value) * $kept);
				$tax              += $part;
				$taxes[ $rate_id ] = Money::toMajor($part);
			}
			$net = Money::toMajor(-$new - $tax);
			if ('' !== (string) $fee->get_amount()) {
				$fee->set_amount($net);
			}
			$fee->set_total($net);
			$fee->set_taxes(array( 'total' => $taxes ));
		}
	}

	/**
	 * How much of the tax the lines carry at one rate stays when the closed
	 * ones go, from 0 to 1; null when no line carries any.
	 *
	 * @param int[] $closed Item ids.
	 */
	private static function part_of_rate_left(\WC_Order $order, int $rate_id, array $closed): ?float
	{
		$all  = 0.0;
		$left = 0.0;
		foreach ($order->get_items() as $item) {
			$tax   = $item instanceof \WC_Order_Item_Product ? (float) ( $item->get_taxes()['total'][ $rate_id ] ?? 0 ) : 0.0;
			$all  += $tax;
			$left += in_array( (int) $item->get_id(), $closed, true) ? 0.0 : $tax;
		}

		return $all > 0.0 ? $left / $all : null;
	}

	/**
	 * Before the commit: is what the database holds what was written? A write
	 * can be lost without an exception.
	 *
	 * @param int[] $item_ids
	 * @throws \RuntimeException When it is not.
	 */
	private static function verify(\WC_Order $order, int $booking_id, int $share, array $item_ids): void
	{
		$stored = self::stored($order->get_id(), $item_ids, $booking_id);

		$whole = null !== $stored
			&& self::figures($stored) === self::figures($order)
			&& array() === self::lines_of($stored, $booking_id)
			&& (string) $order->get_id() === BookingMetaReader::one($booking_id, self::DETACHED_ORDER_META)
			&& (string) $share === BookingMetaReader::one($booking_id, self::DETACHED_SHARE_META)
			&& array() === BookingMetaReader::rows($booking_id, self::PENDING_META);
		foreach (BookingQueryHelper::wc_order_id_keys() as $key) {
			$whole = $whole && ! in_array( (string) $order->get_id(), BookingMetaReader::rows($booking_id, $key), true);
		}

		if (! $whole) {
			throw new \RuntimeException('mhmrentiva_order_write_lost');
		}
	}

	/**
	 * What an order says about its money and its bookings, to compare the one
	 * in memory with the stored one.
	 *
	 * @return array<string, mixed>
	 */
	private static function figures(\WC_Order $order): array
	{
		$items = array();
		$taxed = 0.0;
		foreach ($order->get_items(array( 'line_item', 'fee' )) as $item) {
			if ($item instanceof \WC_Order_Item_Product || $item instanceof \WC_Order_Item_Fee) {
				$items[ (int) $item->get_id() ] = array(
					Money::toMinor( (float) $item->get_total()),
					Money::toMinor( (float) $item->get_total_tax()),
				);
			}
		}
		foreach ($order->get_taxes() as $tax) {
			$taxed += (float) $tax->get_tax_total() + (float) $tax->get_shipping_tax_total();
		}
		ksort($items);

		return array(
			'items'   => $items,
			'total'   => Money::toMinor( (float) $order->get_total()),
			'tax'     => Money::toMinor( (float) $order->get_total_tax()),
			'taxed'   => Money::toMinor($taxed),
			'booking' => (int) $order->get_meta('_mhmrentiva_booking_id', true),
		);
	}

	/**
	 * Run the callback in a transaction nothing can leave half of behind.
	 *
	 * Two things would: wpdb reconnects when the connection drops and repeats
	 * the statement outside the lost transaction, and after the server itself
	 * rolled a transaction back (a deadlock) every later statement commits on
	 * its own. So neither is allowed while it runs. The order of the clean-up
	 * matters: turning autocommit on commits a transaction that is still open.
	 *
	 * @throws \Throwable What the callback threw, or that the transaction was lost; everything is rolled back.
	 */
	private static function in_sealed_transaction(int $booking_id, callable $callback): string
	{
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Session settings and transaction control, not data; the savepoint name is a class constant.
		$retries    = $wpdb->reconnect_retries;
		$autocommit = $wpdb->get_var('SELECT @@SESSION.autocommit');
		$row_wait   = $wpdb->get_var('SELECT @@SESSION.innodb_lock_wait_timeout');
		if (! is_numeric($autocommit) || ! is_numeric($row_wait)) {
			// What cannot be put back is not changed.
			throw new \RuntimeException('mhmrentiva_transaction_not_started');
		}
		$flag       = Locker::enterForeignTransaction();
		$done       = false;

		$wpdb->reconnect_retries = 0;

		try {
			if (false === $wpdb->query('SET SESSION autocommit = 0')) {
				throw new \RuntimeException('mhmrentiva_transaction_not_started');
			}
			$wpdb->query($wpdb->prepare('SET SESSION innodb_lock_wait_timeout = %d', BookingMutex::waitSeconds($booking_id)));
			if (false === $wpdb->query('START TRANSACTION') || false === $wpdb->query('SAVEPOINT ' . self::SAVEPOINT)) {
				throw new \RuntimeException('mhmrentiva_transaction_not_started');
			}

			$answer = $callback();

			// Gone with the transaction when the server or a listener ended it.
			$suppress = $wpdb->suppress_errors(true);
			$stands   = $wpdb->query('RELEASE SAVEPOINT ' . self::SAVEPOINT);
			$wpdb->suppress_errors($suppress);
			if (false === $stands) {
				throw new \RuntimeException('mhmrentiva_transaction_lost');
			}
			if (false === $wpdb->query('COMMIT')) {
				throw new \RuntimeException('mhmrentiva_commit_failed');
			}
			$done = true;

			return $answer;
		} finally {
			if (! $done) {
				$wpdb->query('ROLLBACK');
			}
			$wpdb->query($wpdb->prepare('SET SESSION innodb_lock_wait_timeout = %d', (int) $row_wait));
			$wpdb->query($wpdb->prepare('SET SESSION autocommit = %d', (int) $autocommit));
			$wpdb->reconnect_retries = $retries;
			Locker::leaveForeignTransaction($flag);
		}
		// phpcs:enable
	}

	/**
	 * Count this order's saves that started and did not get to their end.
	 *
	 * @return callable(): bool Stops watching; true when a save broke off.
	 */
	private static function watch_saves(int $order_id): callable
	{
		$open  = 0;
		$start = static function ($order) use (&$open, $order_id): void {
			$open += $order instanceof \WC_Order && $order->get_id() === $order_id ? 1 : 0;
		};
		$end   = static function ($order) use (&$open, $order_id): void {
			$open -= $order instanceof \WC_Order && $order->get_id() === $order_id ? 1 : 0;
		};
		add_action('woocommerce_before_order_object_save', $start, PHP_INT_MIN);
		add_action('woocommerce_after_order_object_save', $end, PHP_INT_MIN);

		return static function () use (&$open, $start, $end): bool {
			remove_action('woocommerce_before_order_object_save', $start, PHP_INT_MIN);
			remove_action('woocommerce_after_order_object_save', $end, PHP_INT_MIN);

			return 0 !== $open;
		};
	}

	/**
	 * A payment that waited for the transaction lands right after it, with the
	 * amount the customer saw before.
	 *
	 * @param int[] $item_ids
	 */
	private static function warn_if_paid_meanwhile(int $booking_id, int $order_id, array $item_ids): void
	{
		$order = self::stored($order_id, $item_ids, $booking_id);
		if (null === $order || null === $order->get_date_paid()) {
			return;
		}

		$order->add_order_note(
			sprintf(
				/* translators: %d: the booking number. */
				__('This order was paid at the moment booking #%d was taken off it. Compare the amount received with the order total.', 'mhm-rentiva'),
				$booking_id
			)
		);
		AdvancedLogger::error_linked(
			'An order was paid while a closed booking was being taken off it. Compare the amount received with the order total.',
			$booking_id,
			array( 'order_id' => $order_id ),
			AdvancedLogger::CATEGORY_PAYMENT
		);
	}

	/** @internal */
	public static function unmark(int $booking_id): void
	{
		if (metadata_exists('post', $booking_id, self::PENDING_META)) {
			delete_post_meta($booking_id, self::PENDING_META);
		}
	}

	/** @throws \RuntimeException When the row could not be locked. */
	private static function lock_order_row(int $order_id): void
	{
		global $wpdb;

		$table = OrderUtil::custom_orders_table_usage_is_enabled() ? OrderUtil::get_table_for_orders() : $wpdb->posts;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A row lock, not data.
		if (false === $wpdb->query($wpdb->prepare('SELECT id FROM %i WHERE id = %d FOR UPDATE', $table, $order_id))) {
			throw new \RuntimeException('mhmrentiva_order_not_locked');
		}
	}

	/**
	 * The order as the database has it.
	 *
	 * @internal
	 *
	 * @param int[] $item_ids
	 */
	public static function stored(int $order_id, array $item_ids, int $booking_id): ?\WC_Order
	{
		self::forget($order_id, $item_ids, $booking_id);
		$order = wc_get_order($order_id);

		return $order instanceof \WC_Order ? $order : null;
	}

	/**
	 * Drop what this request and the object cache remember of the order, its
	 * items and the booking.
	 *
	 * @param int[] $item_ids
	 */
	private static function forget(int $order_id, array $item_ids, int $booking_id): void
	{
		PaymentState::forgetLoadedOrders(array( $order_id ));
		PaymentState::flushCache();
		clean_post_cache($order_id);
		wp_cache_delete($booking_id, 'post_meta');
		wp_cache_delete('order-items-' . $order_id, 'orders');
		wp_cache_delete(\WC_Data::generate_meta_cache_key($order_id, 'orders'), 'orders');
		foreach ($item_ids as $item_id) {
			wp_cache_delete('item-' . $item_id, 'order-items');
			wp_cache_delete($item_id, 'order_item_meta');
			wp_cache_delete(\WC_Data::generate_meta_cache_key($item_id, 'order-items'), 'order-items');
		}
	}

	/** @return int[] The ids of the order's lines that name this booking. */
	private static function lines_of(\WC_Order $order, int $booking_id): array
	{
		$ids = array();
		foreach ($order->get_items() as $item) {
			if ( (int) $item->get_meta('_mhmrentiva_booking_id', true) === $booking_id) {
				$ids[] = (int) $item->get_id();
			}
		}

		return $ids;
	}

	/** The booking of the last line that names one, as checkout picks it; 0 for none. */
	private static function last_booking_on(\WC_Order $order): int
	{
		$last = 0;
		foreach ($order->get_items() as $item) {
			$id   = (int) $item->get_meta('_mhmrentiva_booking_id', true);
			$last = $id > 0 ? $id : $last;
		}

		return $last;
	}

	private static function is_rental_line(\WC_Order_Item $item): bool
	{
		$product = $item instanceof \WC_Order_Item_Product ? $item->get_product() : false;

		return $product instanceof \WC_Product && WooCommerceBridge::PRODUCT_SKU === $product->get_sku();
	}

	/**
	 * Is this a booking that is still on: there, not in the bin, not closed?
	 *
	 * @throws \RuntimeException When the booking could not be read.
	 */
	private static function lives(int $booking_id): bool
	{
		$post = get_post($booking_id);

		return $post instanceof \WP_Post
			&& 'mhmrentiva_booking' === $post->post_type
			&& 'trash' !== $post->post_status
			&& ! in_array(BookingMetaReader::one($booking_id, '_mhmrentiva_status'), self::CLOSED, true);
	}

	/**
	 * @return int[]
	 * @throws \RuntimeException When the read failed.
	 */
	private static function bookings_pointing_at(int $order_id): array
	{
		global $wpdb;

		$keys = BookingQueryHelper::wc_order_id_keys();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Who is on the order right now; a stale answer would cancel a live booking.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s, %s, %s) AND meta_value = %s",
				$keys[0],
				$keys[1],
				$keys[2],
				$keys[3],
				(string) $order_id
			)
		);
		if ('' !== (string) $wpdb->last_error) {
			throw new \RuntimeException('mhmrentiva_booking_read_failed');
		}

		return array_map('intval', $ids);
	}
}
