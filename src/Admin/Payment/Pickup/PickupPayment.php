<?php
/**
 * Pay at pickup: what a rental owes, and the mark that it was paid.
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\Pickup;

if (! defined('ABSPATH')) {
	exit;
}

use MHMRentiva\Admin\Booking\Core\Hooks;
use MHMRentiva\Admin\Booking\Core\PaymentView;
use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Helpers\BookingMetaReader;
use MHMRentiva\Admin\Booking\Helpers\BookingMutex;
use MHMRentiva\Admin\Booking\Helpers\BookingMutexBusy;
use MHMRentiva\Admin\Booking\Helpers\Locker;
use MHMRentiva\Admin\Booking\Meta\BookingMeta;
use MHMRentiva\Admin\Core\Utilities\BookingQueryHelper;
use MHMRentiva\Admin\Emails\Notifications\BookingNotifications;
use MHMRentiva\Admin\Payment\Core\Money;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\Core\RefundStatus;
use MHMRentiva\Admin\Payment\WooCommerce\SharedUnpaidOrder;
use MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger;

/**
 * The money of a marked booking is taken by the business itself. The booking
 * says how much was taken and who said so: a person on the booking, or the
 * WooCommerce order when staff moved it to a paid status. Its order is never
 * counted beside that (PaymentState), so one booking has one record of its
 * money. All amounts here are integers in minor units.
 *
 * Marking and taking the mark back never change the booking's status, so they
 * announce themselves with `mhmrentiva_pickup_payment_changed`.
 */
final class PickupPayment {

	public const COLLECTED_META = '_mhmrentiva_collected_amount';
	public const VIA_META       = '_mhmrentiva_collected_via';
	/** The booking's total and its order line when the price last matched the line. */
	public const PRICED_META      = '_mhmrentiva_order_priced_total';
	public const PRICED_LINE_META = '_mhmrentiva_order_priced_line';

	public const RECORDED = 'recorded';
	public const ALREADY  = 'already';
	public const FAILED   = 'failed';

	/** The refund still counts: it was not deleted, or the whole order went. */
	private const KEPT = 'kept';

	public const VIA_HAND  = 'hand';
	public const VIA_ORDER = 'order';

	private const TXN_META = '_mhmrentiva_refund_txn_id';

	/** One row for each refund, as it was given back: "refund id on the order, 0 by hand|minor units". */
	public const ORDER_REFUND_META = '_mhmrentiva_order_refund_share';

	private const SAVEPOINT = 'mhmrentiva_pickup_refund';

	/** One event per deleted refund a booking still counts: its id on the order, and which attempt it is. */
	public const RETRY_HOOK = 'mhmrentiva_pickup_refund_retry';

	private const RETRY_CAP = 5;

	private const RETRY_DELAY = 5 * MINUTE_IN_SECONDS;

	private const AWAITING_PAYMENT = array( 'pending', 'unpaid', 'pending_verification', '' );

	/** Approved, and not closed without a rental. */
	public const PAYABLE = array( Status::CONFIRMED, Status::IN_PROGRESS, Status::COMPLETED );

	/** @var array<int, true> Orders WooCommerce is deleting right now, their refunds first. */
	private static array $orders_going = array();

	/** @var array<int, int> Refunds deleted while somebody's transaction was open => which attempt that was. */
	private static array $deferred = array();

	public static function register(): void
	{
		// Every deletion fires this one; woocommerce_refund_deleted is only the order screen's.
		add_action('woocommerce_delete_order_refund', array( self::class, 'on_refund_deleted' ), 10, 1);
		add_action('woocommerce_before_delete_order', array( self::class, 'on_order_going' ), 10, 1);
		add_action('woocommerce_delete_order', array( self::class, 'on_order_gone' ), 10, 1);
		// Before RequestOrder::run_deferred(): the order is asked after its bookings.
		add_action('shutdown', array( self::class, 'run_deferred' ), 5);
		add_action(self::RETRY_HOOK, array( self::class, 'on_refund_deleted' ), 10, 2);
	}

	/**
	 * What the customer owes for this booking, tax and discounts included.
	 *
	 * It is the booking's part of its order. The order is not rewritten when
	 * the booking is priced anew; the booking's own line then counts in
	 * proportion to the new total, and what stands beside it (a fee, another
	 * product, a discount written as a fee) as it is. A line that staff
	 * corrected afterwards is the price they agreed on.
	 */
	public static function due_minor(int $booking_id): int
	{
		$total = self::total($booking_id);
		$pair  = self::priced($booking_id);

		$order = self::order_of($booking_id);
		if (null !== $order) {
			$share = PaymentState::shareOf($order, $booking_id);
			$line  = PaymentState::lineOf($order, $booking_id);
			if (! $share['known'] || null === $line) {
				return $total;
			}

			return null === $pair || $pair['line'] !== $line ? max(0, $share['paid']) : self::scaled($pair, $total, $share['paid'] - $line);
		}

		$share = (string) get_post_meta($booking_id, SharedUnpaidOrder::DETACHED_SHARE_META, true);
		if ('' === $share) {
			return $total;
		}

		return null === $pair ? max(0, (int) $share) : self::scaled($pair, $total, (int) $share - $pair['line']);
	}

	/** @param array{total: int, line: int} $pair */
	private static function scaled(array $pair, int $total, int $rest): int
	{
		return 0 === $pair['total'] ? $total : max(0, (int) round($pair['line'] * $total / $pair['total']) + $rest);
	}

	/**
	 * Before the booking's total changes, or its line leaves the order: keep
	 * what the line was worth at which total. A pair whose line still stands is
	 * kept, so that prices can go up and down without losing a cent.
	 *
	 * @internal
	 * @throws \RuntimeException When it could not be stored.
	 */
	public static function keep_price_base(int $booking_id, ?\WC_Order $order = null): void
	{
		$order ??= self::order_of($booking_id);
		$line    = null === $order ? null : PaymentState::lineOf($order, $booking_id);
		$pair    = self::priced($booking_id);
		if (null === $line || ( null !== $pair && $pair['line'] === $line )) {
			return;
		}

		RequestGate::store(
			$booking_id,
			array(
				self::PRICED_META      => self::total($booking_id),
				self::PRICED_LINE_META => $line,
			)
		);
	}

	/**
	 * The same when the booking leaves an order that is over. One that was
	 * deleted, or does not say which line is whose, leaves the booking's own
	 * total as the price.
	 *
	 * @internal
	 * @throws \RuntimeException When it could not be stored.
	 */
	public static function keep_price_base_after(int $booking_id, ?\WC_Order $order): void
	{
		if (null !== $order && PaymentState::shareOf($order, $booking_id)['known'] && null !== PaymentState::lineOf($order, $booking_id)) {
			self::keep_price_base($booking_id, $order);

			return;
		}

		$total = self::total($booking_id);
		RequestGate::store(
			$booking_id,
			array(
				self::PRICED_META      => $total,
				self::PRICED_LINE_META => $total,
			)
		);
	}

	/** The booking was priced anew: its order still shows the old amount, so say what is due. */
	public static function tell_new_debt(int $booking_id): void
	{
		$order = self::order_of($booking_id);
		$note  = sprintf(
			/* translators: 1: the booking number, 2: amount with currency. */
			__('The price of booking #%1$d changed. Due at pickup for it now: %2$s.', 'mhm-rentiva'),
			$booking_id,
			self::money(self::due_minor($booking_id), $order)
		);
		BookingMeta::add_history_note($booking_id, $note, 'payment_update');
		if (null !== $order) {
			$order->add_order_note($note);
		}
	}

	/**
	 * Staff received the money. The booking keeps its status.
	 *
	 * @return array{ok: bool, message: string}
	 */
	public static function mark_by_hand(int $booking_id): array
	{
		$answer = self::collect($booking_id, self::VIA_HAND, self::PAYABLE);

		return array(
			'ok'      => self::RECORDED === $answer['outcome'],
			'message' => $answer['message'],
		);
	}

	/**
	 * Staff moved the booking's order to a paid status.
	 *
	 * @return string RECORDED, ALREADY (nothing was owed on it) or FAILED.
	 */
	public static function record_from_order(int $booking_id): string
	{
		return self::collect($booking_id, self::VIA_ORDER, array_merge(array( Status::PENDING ), self::PAYABLE))['outcome'];
	}

	/**
	 * @param string[] $from Booking statuses in which the money may be recorded.
	 * @return array{outcome: string, message: string}
	 */
	private static function collect(int $booking_id, string $via, array $from): array
	{
		$answer = self::under_lock(
			$booking_id,
			static function () use ($booking_id, $via, $from): array {
				if ('trash' === get_post_status($booking_id)) {
					return self::answer(self::ALREADY, __('This booking is in the trash. Restore it before recording a payment.', 'mhm-rentiva'));
				}
				$status = BookingMetaReader::one($booking_id, '_mhmrentiva_status', true);
				if (! in_array($status, $from, true)) {
					return self::answer(
						self::ALREADY,
						Status::PENDING === $status
							? RequestGate::approve_first_message()
							: __('This booking is cancelled, refunded or closed, so its balance cannot be settled. Reopen the booking first if the customer still rents the vehicle.', 'mhm-rentiva')
					);
				}
				if (! in_array(BookingMetaReader::one($booking_id, '_mhmrentiva_payment_status', true), self::AWAITING_PAYMENT, true)) {
					return self::answer(self::ALREADY, __('This booking is not awaiting payment.', 'mhm-rentiva'));
				}
				if (self::VIA_ORDER === $via) {
					// WooCommerce announces a status it could not save, and staff
					// may have moved the order back while this waited for the lock.
					$order = self::order_of($booking_id);
					if (null === $order || ! RequestOrder::is_paid_status($order)) {
						return self::answer(null === $order ? self::FAILED : self::ALREADY);
					}
				}

				$values   = array(
					self::COLLECTED_META => self::due_minor($booking_id),
					self::VIA_META       => $via,
					PayAtPickup::IP_META => null,
				);
				$deadline = BookingMetaReader::one($booking_id, '_mhmrentiva_payment_deadline', true);
				if (Status::PENDING === $status && $deadline > gmdate('Y-m-d H:i:s')) {
					// Availability lets go of the vehicle by this field, paid or
					// not. One that has passed stays: the dates may be somebody
					// else's already, and approving asks about them.
					$values += array(
						'_mhmrentiva_payment_deadline' => null,
						\MHMRentiva\Admin\Payment\Core\PaymentDeadline::WINDOW_META => null,
					);
				}
				RequestGate::store($booking_id, $values + array( '_mhmrentiva_payment_status' => 'paid' ));

				return self::answer(self::RECORDED);
			}
		);
		if (self::RECORDED === $answer['outcome']) {
			self::announce($booking_id, true, $via);
		}

		return $answer;
	}

	/** Would withdraw() take the mark back? For the screen; withdraw() asks again under the lock. */
	public static function can_withdraw(int $booking_id): bool
	{
		return PayAtPickup::is_marked($booking_id)
			&& 'paid' === get_post_meta($booking_id, '_mhmrentiva_payment_status', true)
			&& 0 >= (int) get_post_meta($booking_id, '_mhmrentiva_refunded_amount', true)
			&& '' === (string) get_post_meta($booking_id, RefundStatus::META_KEY, true);
	}

	/**
	 * Take the mark back: the money is owed again. The booking keeps its status.
	 *
	 * @param string $only_via Only a mark set this way ('' for either).
	 * @return array{ok: bool, message: string}
	 */
	public static function withdraw(int $booking_id, string $only_via = ''): array
	{
		$via    = '';
		$answer = self::under_lock(
			$booking_id,
			static function () use ($booking_id, $only_via, &$via): array {
				$payment = BookingMetaReader::one($booking_id, '_mhmrentiva_payment_status', true);
				$via     = BookingMetaReader::one($booking_id, self::VIA_META, true);
				if ( (int) BookingMetaReader::one($booking_id, '_mhmrentiva_refunded_amount', true) > 0 || in_array($payment, array( 'refunded', 'partially_refunded' ), true)) {
					return self::answer(self::ALREADY, RequestGate::refunded_message());
				}
				if (! PayAtPickup::is_marked($booking_id) || 'paid' !== $payment || ( '' !== $only_via && $only_via !== $via )) {
					return self::answer(self::ALREADY, __('This booking is not marked as paid.', 'mhm-rentiva'));
				}
				if ('' !== BookingMetaReader::one($booking_id, RefundStatus::META_KEY, true)) {
					return self::answer(self::ALREADY, __('A refund of this booking is being handled, so its payment mark cannot be taken back.', 'mhm-rentiva'));
				}
				if (self::VIA_ORDER === $only_via) {
					// The order was to go back: could that be saved?
					$order = self::order_of($booking_id);
					if (null === $order || RequestOrder::is_paid_status($order)) {
						return self::answer(null === $order ? self::FAILED : self::ALREADY);
					}
				}

				RequestGate::store(
					$booking_id,
					array(
						self::COLLECTED_META         => null,
						self::VIA_META               => null,
						'_mhmrentiva_payment_status' => 'pending',
					)
				);
				if (Status::PENDING === BookingMetaReader::one($booking_id, '_mhmrentiva_status', true)
					&& '' === BookingMetaReader::one($booking_id, '_mhmrentiva_payment_deadline', true)) {
					RequestExpiry::write($booking_id, time());
				}

				return self::answer(self::RECORDED);
			}
		);
		if (self::RECORDED === $answer['outcome']) {
			self::announce($booking_id, false, $via);
		}

		return array(
			'ok'      => self::RECORDED === $answer['outcome'],
			'message' => $answer['message'],
		);
	}

	/**
	 * Money was given back, by hand or on the order: added to what is recorded
	 * now, never above what was collected. A refund that was deleted from the
	 * order since no longer counts, and a rental that it alone had closed is
	 * completed again. The amount, the status and the ids are stored together or
	 * not at all.
	 *
	 * @param string[] $txn_ids   Ids of this refund; one that is recorded already adds nothing.
	 * @param int      $refund_id The refund on the order; 0 for one given back by hand.
	 * @return bool Whether the booking's record holds this refund.
	 */
	public static function add_refund(int $booking_id, int $minor, array $txn_ids, int $refund_id = 0): bool
	{
		$reopened = false;
		$write    = static function () use ($booking_id, $minor, $txn_ids, $refund_id, &$reopened): bool {
			BookingMetaReader::lockBookingRow($booking_id);
			if (! in_array(BookingMetaReader::one($booking_id, '_mhmrentiva_payment_status', true), array( 'paid', 'partially_refunded', 'refunded' ), true)) {
				// The mark was taken back meanwhile: nothing was collected.
				return false;
			}
			$known = BookingMetaReader::rows($booking_id, self::TXN_META, true);
			$new   = array_values(array_diff(array_map('strval', $txn_ids), $known));
			if (array() === $new) {
				return true;
			}

			$collected = self::collected($booking_id);
			$minor     = max(0, $minor);
			$deleted   = self::deleted_order_refunds($booking_id);
			$refunded  = self::refunded_after($booking_id, $deleted, $minor);
			$payment   = $refunded >= $collected ? 'refunded' : 'partially_refunded';
			$reopened  = array() !== $deleted && self::reopens($booking_id, $payment);
			RequestGate::store(
				$booking_id,
				array(
					'_mhmrentiva_refunded_amount' => $refunded,
					'_mhmrentiva_payment_status'  => $payment,
				)
				+ ( $reopened ? array( '_mhmrentiva_status' => Status::COMPLETED ) : array() )
			);
			self::delete_rows($booking_id, $deleted);
			foreach ($new as $id) {
				add_post_meta($booking_id, self::TXN_META, $id);
			}
			$share = $refund_id . '|' . $minor;
			add_post_meta($booking_id, self::ORDER_REFUND_META, $share);
			if (array() !== array_diff($new, BookingMetaReader::rows($booking_id, self::TXN_META, true))
				|| array() !== self::deleted_order_refunds($booking_id)
				|| ! in_array($share, BookingMetaReader::rows($booking_id, self::ORDER_REFUND_META, true), true)) {
				throw new \RuntimeException('mhmrentiva_booking_write_failed');
			}

			return true;
		};

		$scope = PaymentView::begin($booking_id);
		try {
			$done = self::write_whole($booking_id, $write);
		} catch (\Throwable $e) {
			$done = false;
		} finally {
			wp_cache_delete($booking_id, 'post_meta');
			PaymentView::end($scope);
			// What the customer spent changes, and the booking's status may not.
			Hooks::invalidate_customer_figures();
		}
		if ($done && $reopened) {
			self::announce_reopened($booking_id);
		}

		return $done;
	}

	/**
	 * Did a refund that is gone close this rental? Only the refund of everything
	 * does. Status::can_transition() ends at "refunded", for every booking; only
	 * a deleted refund leads back.
	 *
	 * @param string $payment What its payment status is about to be.
	 */
	private static function reopens(int $booking_id, string $payment): bool
	{
		return 'refunded' !== $payment
			&& 'refunded' === BookingMetaReader::one($booking_id, '_mhmrentiva_payment_status', true)
			&& Status::REFUNDED === BookingMetaReader::one($booking_id, '_mhmrentiva_status', true);
	}

	/** The customer heard of the refund, not of the mistake. */
	private static function announce_reopened(int $booking_id): void
	{
		BookingNotifications::without_customer_mail(
			$booking_id,
			static function () use ($booking_id): void {
				do_action('mhmrentiva_booking_status_changed', $booking_id, Status::REFUNDED, Status::COMPLETED);
			}
		);
	}

	/**
	 * Write under the booking's row lock, all of it or nothing.
	 *
	 * @param callable(): bool $write
	 * @throws \Throwable What the callback threw, after what it wrote was taken back.
	 */
	private static function write_whole(int $booking_id, callable $write): bool
	{
		global $wpdb;

		if (! Locker::isTransactionOpen()) {
			return true === Locker::withBookingLock($booking_id, $write);
		}

		// Somebody else's transaction: it is theirs to end, so only what is
		// written here is taken back.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Transaction control, not data; the name is a class constant.
		if (false === $wpdb->query('SAVEPOINT ' . self::SAVEPOINT)) {
			return false;
		}
		try {
			$written = $write();
		} catch (\Throwable $e) {
			$wpdb->query('ROLLBACK TO SAVEPOINT ' . self::SAVEPOINT);
			throw $e;
		}

		return false !== $wpdb->query('RELEASE SAVEPOINT ' . self::SAVEPOINT) && $written;
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * What will have been given back once these refunds are gone and this much
	 * was added. The rows are what was given back, the recorded sum stops at
	 * what was collected: they are added up anew, with what has no row. Asked
	 * while the rows of $gone still stand.
	 *
	 * @param array<int, int> $gone Refund id => its minor units.
	 */
	private static function refunded_after(int $booking_id, array $gone, int $added): int
	{
		$rows     = array_sum(array_column(self::refund_rows($booking_id), 1));
		$recorded = max(0, (int) BookingMetaReader::one($booking_id, '_mhmrentiva_refunded_amount', true));

		return min(self::collected($booking_id), $rows - array_sum($gone) + max(0, $recorded - $rows) + $added);
	}

	private static function collected(int $booking_id): int
	{
		return max(0, (int) BookingMetaReader::one($booking_id, self::COLLECTED_META, true));
	}

	/** @param array<int, int> $refunds Refund id => its minor units. */
	private static function delete_rows(int $booking_id, array $refunds): void
	{
		foreach ($refunds as $id => $amount) {
			delete_post_meta($booking_id, self::TXN_META, (string) $id);
			delete_post_meta($booking_id, self::ORDER_REFUND_META, $id . '|' . $amount);
		}
	}

	/** @return list<array{0: int, 1: int}> The refund's id on the order (0: by hand) and its minor units. */
	private static function refund_rows(int $booking_id): array
	{
		return array_map(
			static function (string $row): array {
				list( $id, $minor ) = explode('|', $row . '|0');

				return array( (int) $id, (int) $minor );
			},
			array_values(BookingMetaReader::rows($booking_id, self::ORDER_REFUND_META, true))
		);
	}

	/**
	 * Refunds entered on the order and deleted from it since. An order that is
	 * gone, or going, took its refunds with it: nobody said that the money was
	 * not given back.
	 *
	 * @return array<int, int> Refund id => what it had given back for this booking.
	 */
	private static function deleted_order_refunds(int $booking_id): array
	{
		$on_order = array_filter(self::refund_rows($booking_id), static fn (array $row): bool => $row[0] > 0);
		$order    = array() === $on_order ? null : self::order_of($booking_id);
		if (null === $order || isset(self::$orders_going[ $order->get_id() ])) {
			return array();
		}

		$deleted = array();
		foreach ($on_order as list( $id, $amount )) {
			PaymentState::forgetLoadedOrders(array( $id ));
			if (! wc_get_order($id) instanceof \WC_Order_Refund) {
				$deleted[ $id ] = $amount;
			}
		}

		return $deleted;
	}

	/** @param mixed $order_id */
	public static function on_order_going($order_id): void
	{
		self::$orders_going[ (int) $order_id ] = true;
	}

	/** @param mixed $order_id */
	public static function on_order_gone($order_id): void
	{
		unset(self::$orders_going[ (int) $order_id ]);
	}

	/**
	 * A refund was deleted from an order, on whatever screen or route.
	 *
	 * @param mixed $refund_id
	 * @param mixed $attempt   0 when it was deleted just now, else which retry this is.
	 */
	public static function on_refund_deleted($refund_id, $attempt = 0): void
	{
		$refund_id = is_numeric($refund_id) ? (int) $refund_id : 0;
		$attempt   = is_numeric($attempt) ? (int) $attempt : 0;
		$bookings  = $refund_id > 0 ? self::bookings_with_refund($refund_id) : array();
		if (null === $bookings) {
			self::retry_later($refund_id, $attempt + 1);

			return;
		}
		if (array() !== $bookings && Locker::isTransactionOpen()) {
			// It may still be rolled back, and then the refund stands.
			self::$deferred[ $refund_id ] = $attempt;

			return;
		}
		foreach ($bookings as $booking_id) {
			self::drop_refund($booking_id, $refund_id, $attempt);
		}
	}

	/** @param int $attempt Which retry this will be; none after RETRY_CAP. */
	private static function retry_later(int $refund_id, int $attempt): void
	{
		$args = array( $refund_id, $attempt );
		if ($attempt <= self::RETRY_CAP && false === wp_next_scheduled(self::RETRY_HOOK, $args)) {
			wp_schedule_single_event(time() + self::RETRY_DELAY, self::RETRY_HOOK, $args);
		}
	}

	/** What was deleted inside a transaction, now that it has ended. */
	public static function run_deferred(): void
	{
		if (array() === self::$deferred) {
			return;
		}
		if (Locker::isTransactionOpen()) {
			// Written inside it: the event stands or falls with the deletion.
			foreach (self::$deferred as $refund_id => $attempt) {
				self::retry_later($refund_id, $attempt + 1);
			}

			return;
		}
		$waiting        = self::$deferred;
		self::$deferred = array();
		foreach ($waiting as $refund_id => $attempt) {
			self::on_refund_deleted($refund_id, $attempt);
		}
	}

	/** @return list<int>|null The bookings that count this refund; null when they could not be read. */
	private static function bookings_with_refund(int $refund_id): ?array
	{
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Asked once for each refund that is deleted; nothing says which booking it was for.
		$ids = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s ORDER BY post_id", self::ORDER_REFUND_META, $refund_id . '|%'));
		if ('' !== (string) $wpdb->last_error) {
			AdvancedLogger::error_linked(
				'A refund was deleted from an order, but the bookings it was for could not be read.',
				0,
				array( 'refund_id' => $refund_id ),
				AdvancedLogger::CATEGORY_PAYMENT
			);

			return null;
		}

		return array_values(array_map('intval', (array) $ids));
	}

	/**
	 * A refund that was deleted from the order was not given: the booking no
	 * longer counts it. A rental that was over is completed again. One the
	 * refund cancelled stays cancelled, its vehicle may be somebody else's by
	 * now. The order keeps its status, as WooCommerce leaves it.
	 *
	 * @param int $attempt 0 for the first; one that fails is followed by a retry, up to RETRY_CAP.
	 * @return bool Whether the booking's record is free of this refund.
	 */
	public static function drop_refund(int $booking_id, int $refund_id, int $attempt = 0): bool
	{
		$minor    = 0;
		$payment  = '';
		$reopened = false;
		$closed   = false;
		$answer   = self::under_lock(
			$booking_id,
			static function () use ($booking_id, $refund_id, &$minor, &$payment, &$reopened, &$closed): array {
				if ($refund_id <= 0 || ! in_array($refund_id, array_column(self::refund_rows($booking_id), 0), true)) {
					return self::answer(self::ALREADY);
				}
				// Whoever says that it was deleted, the order is asked.
				$gone = array_intersect_key(self::deleted_order_refunds($booking_id), array( $refund_id => true ));
				if (array() === $gone) {
					return self::answer(self::KEPT);
				}

				$minor    = $gone[ $refund_id ];
				$refunded = self::refunded_after($booking_id, $gone, 0);
				$payment  = 0 === $refunded ? 'paid' : ( $refunded < self::collected($booking_id) ? 'partially_refunded' : 'refunded' );
				$status   = BookingMetaReader::one($booking_id, '_mhmrentiva_status', true);
				$reopened = self::reopens($booking_id, $payment);
				$closed   = 'refunded' !== $payment && Status::CANCELLED === $status
					&& 'refunded' === BookingMetaReader::one($booking_id, '_mhmrentiva_payment_status', true);
				RequestGate::store(
					$booking_id,
					array(
						'_mhmrentiva_refunded_amount' => 0 === $refunded ? null : $refunded,
						'_mhmrentiva_payment_status'  => $payment,
					)
					+ ( 0 === $refunded ? array( '_mhmrentiva_refund_reason' => null ) : array() )
					+ ( $reopened ? array( '_mhmrentiva_status' => Status::COMPLETED ) : array() )
				);
				self::delete_rows($booking_id, $gone);
				if (in_array($refund_id, array_column(self::refund_rows($booking_id), 0), true)
					|| in_array( (string) $refund_id, BookingMetaReader::rows($booking_id, self::TXN_META, true), true)) {
					throw new \RuntimeException('mhmrentiva_booking_write_failed');
				}

				return self::answer(self::RECORDED);
			}
		);
		if (self::FAILED === $answer['outcome']) {
			// Said at first, and once more when nothing will try again.
			if (0 === $attempt || $attempt >= self::RETRY_CAP) {
				self::tell_refund_stands($booking_id, $refund_id);
			}
			self::retry_later($refund_id, $attempt + 1);
		}
		if (self::RECORDED !== $answer['outcome']) {
			return self::ALREADY === $answer['outcome'];
		}

		Hooks::invalidate_customer_figures();
		$order = self::order_of($booking_id);
		$note  = sprintf(
			/* translators: 1: amount with currency, 2: the booking number, 3: its payment status, e.g. Paid. */
			__('The refund of %1$s was deleted from the order, so booking #%2$d no longer counts it. Payment of the booking now: %3$s.', 'mhm-rentiva'),
			self::money($minor, $order),
			$booking_id,
			PaymentView::label($payment)
		);
		if ($closed) {
			$note .= ' ' . ( 'paid' === $payment
				? sprintf(
					/* translators: %s: a booking status, e.g. Confirmed. */
					__('The booking stays cancelled. To open it again, set its status to "%s".', 'mhm-rentiva'),
					Status::get_label(Status::CONFIRMED)
				)
				: __('The booking stays cancelled, and another refund is left on it. Create a new booking if the customer still rents the vehicle.', 'mhm-rentiva') );
		}
		self::note_both($booking_id, $order, $note);

		if ($reopened) {
			self::announce_reopened($booking_id);
		}

		return true;
	}

	/** The booking still counts a refund that is gone; a retry or the next refund (add_refund()) corrects it. */
	private static function tell_refund_stands(int $booking_id, int $refund_id): void
	{
		$order = self::order_of($booking_id);
		$note  = sprintf(
			/* translators: %d: the booking number. */
			__('A refund was deleted from the order, but booking #%d could not be updated and still counts it. Check the refunded amount and the status of the booking.', 'mhm-rentiva'),
			$booking_id
		);
		AdvancedLogger::error_linked(
			$note,
			$booking_id,
			array(
				'order_id'  => null === $order ? 0 : $order->get_id(),
				'refund_id' => $refund_id,
			),
			AdvancedLogger::CATEGORY_PAYMENT
		);
		self::note_both($booking_id, $order, $note);
	}

	/**
	 * Everything collected is back, so the rental follows its money, as
	 * WooCommerceBridge::settle_fully_refunded_rental() says for every booking.
	 * The refund may have been deleted since it was recorded: that is asked
	 * again under the lock.
	 */
	public static function close_refunded_rental(int $booking_id): void
	{
		$from  = '';
		$to    = '';
		$write = static function () use ($booking_id, &$from, &$to): bool {
			BookingMetaReader::lockBookingRow($booking_id);
			if ('refunded' !== BookingMetaReader::one($booking_id, '_mhmrentiva_payment_status', true)) {
				return true;
			}
			$from = BookingMetaReader::one($booking_id, '_mhmrentiva_status', true);
			if (Status::COMPLETED === $from) {
				$to = Status::REFUNDED;
			} elseif (in_array($from, array( Status::PENDING, Status::CONFIRMED ), true)) {
				$to = Status::CANCELLED;
			}
			if ('' !== $to) {
				RequestGate::store($booking_id, array( '_mhmrentiva_status' => $to ));
			}

			return true;
		};
		try {
			$done = BookingMutex::run($booking_id, static fn (): bool => self::write_whole($booking_id, $write), BookingMutex::waitSeconds($booking_id));
		} catch (\Throwable $e) {
			$done = false;
		} finally {
			wp_cache_delete($booking_id, 'post_meta');
		}
		if (! $done) {
			$note = sprintf(
				/* translators: 1: the booking number, 2: its status. */
				__('Booking #%1$d was refunded in full, but its status could not be changed and is still "%2$s". Change it by hand.', 'mhm-rentiva'),
				$booking_id,
				Status::get_label(Status::get($booking_id))
			);
			AdvancedLogger::error_linked($note, $booking_id, array(), AdvancedLogger::CATEGORY_PAYMENT);
			self::note_both($booking_id, self::order_of($booking_id), $note);

			return;
		}
		if ('' === $to) {
			return;
		}

		$changed = static function () use ($booking_id, $from, $to): void {
			do_action('mhmrentiva_booking_status_changed', $booking_id, $from, $to);
		};
		if (Status::CANCELLED === $to) {
			// The refund mail is the customer's notice.
			BookingNotifications::with_customer_cancel_notice_owned($booking_id, $changed);
		} else {
			$changed();
		}
	}

	/**
	 * A refund was entered on the booking's order.
	 *
	 * @param int $minor What it gave back for this booking.
	 * @return bool|null Whether everything collected is back; null when nothing was recorded now.
	 */
	public static function refund_from_order(int $booking_id, \WC_Order $order, int $refund_id, int $minor): ?bool
	{
		wp_cache_delete($booking_id, 'post_meta');
		if (! PayAtPickup::is_collected($booking_id)) {
			self::note_both(
				$booking_id,
				$order,
				sprintf(
					/* translators: 1: amount with currency, 2: the booking number. */
					__('A refund of %1$s was entered on the order, but booking #%2$d is not marked as paid, so nothing was changed on the booking.', 'mhm-rentiva'),
					self::money($minor, $order),
					$booking_id
				)
			);

			return null;
		}
		if ($minor <= 0 || in_array( (string) $refund_id, array_map('strval', (array) get_post_meta($booking_id, self::TXN_META, false)), true)) {
			return null;
		}

		if (! self::add_refund($booking_id, $minor, array( (string) $refund_id ), $refund_id)) {
			AdvancedLogger::error_linked(
				'Money of a booking paid at pickup was given back on its order, but could not be recorded on the booking.',
				$booking_id,
				array(
					'order_id'  => $order->get_id(),
					'refund_id' => $refund_id,
					'amount'    => $minor,
				),
				AdvancedLogger::CATEGORY_PAYMENT
			);
			self::note_both(
				$booking_id,
				$order,
				sprintf(
					/* translators: 1: amount with currency, 2: the booking number. */
					__('A refund of %1$s was entered on the order, but it could not be recorded on booking #%2$d. Delete the refund on the order and enter it again with the manual refund button.', 'mhm-rentiva'),
					self::money($minor, $order),
					$booking_id
				)
			);

			return null;
		}

		return 'refunded' === (string) get_post_meta($booking_id, '_mhmrentiva_payment_status', true);
	}

	/**
	 * @param callable(): array{outcome: string, message: string} $decide
	 * @return array{outcome: string, message: string}
	 */
	private static function under_lock(int $booking_id, callable $decide): array
	{
		if (Locker::isTransactionOpen()) {
			return self::answer(self::FAILED, RequestGate::busy_message());
		}

		$failed = self::answer(self::FAILED, __('The payment could not be saved. Please try again in a moment.', 'mhm-rentiva'));
		$scope  = PaymentView::begin($booking_id);
		try {
			$answer = BookingMutex::run(
				$booking_id,
				static function () use ($booking_id, $decide) {
					// Whoever held the lock may have changed what was read before it.
					wp_cache_delete($booking_id, 'post_meta');

					return Locker::withBookingLock($booking_id, $decide);
				},
				BookingMutex::waitSeconds($booking_id)
			);

			return is_array($answer) ? $answer : $failed;
		} catch (BookingMutexBusy $e) {
			return self::answer(self::FAILED, RequestGate::busy_message());
		} catch (\RuntimeException $e) {
			return $failed;
		} finally {
			wp_cache_delete($booking_id, 'post_meta');
			PaymentView::end($scope);
		}
	}

	/** @return array{outcome: string, message: string} */
	private static function answer(string $outcome, string $message = ''): array
	{
		return array(
			'outcome' => $outcome,
			'message' => $message,
		);
	}

	private static function announce(int $booking_id, bool $collected, string $via): void
	{
		/**
		 * Fires after a booking that is paid at pickup was marked as paid, or its
		 * mark was taken back. The booking's status did not change.
		 *
		 * @param int    $booking_id Booking ID.
		 * @param bool   $collected  True: marked as paid. False: the mark was taken back.
		 * @param string $via        Who had said so: 'hand' or 'order'.
		 */
		do_action('mhmrentiva_pickup_payment_changed', $booking_id, $collected, $via);
	}

	private static function note_both(int $booking_id, ?\WC_Order $order, string $note): void
	{
		if (null !== $order) {
			$order->add_order_note($note);
		}
		BookingMeta::add_history_note($booking_id, $note, 'payment_update');
	}

	/** @return array{total: int, line: int}|null */
	private static function priced(int $booking_id): ?array
	{
		$total = (string) get_post_meta($booking_id, self::PRICED_META, true);
		$line  = (string) get_post_meta($booking_id, self::PRICED_LINE_META, true);

		return '' === $total || '' === $line ? null : array(
			'total' => (int) $total,
			'line'  => (int) $line,
		);
	}

	private static function total(int $booking_id): int
	{
		return Money::toMinor( (float) get_post_meta($booking_id, '_mhmrentiva_total_price', true));
	}

	private static function order_of(int $booking_id): ?\WC_Order
	{
		$order_id = BookingQueryHelper::resolve_wc_order_id($booking_id);

		return $order_id > 0 && function_exists('wc_get_order') ? SharedUnpaidOrder::stored($order_id, array(), $booking_id) : null;
	}

	private static function money(int $minor, ?\WC_Order $order): string
	{
		$currency = null !== $order ? $order->get_currency() : ( function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : '' );

		return trim(number_format_i18n( (float) Money::toMajor($minor), Money::decimals()) . ' ' . strtoupper($currency));
	}
}
