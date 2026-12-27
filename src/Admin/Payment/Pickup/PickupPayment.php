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

	public const VIA_HAND  = 'hand';
	public const VIA_ORDER = 'order';

	private const TXN_META = '_mhmrentiva_refund_txn_id';

	/** One row for each refund, as it was given back: "refund id on the order, 0 by hand|minor units". */
	public const ORDER_REFUND_META = '_mhmrentiva_order_refund_share';

	private const SAVEPOINT = 'mhmrentiva_pickup_refund';

	private const AWAITING_PAYMENT = array( 'pending', 'unpaid', 'pending_verification', '' );

	/** Approved, and not closed without a rental. */
	public const PAYABLE = array( Status::CONFIRMED, Status::IN_PROGRESS, Status::COMPLETED );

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
	 * order since no longer counts. The amount, the status and the ids are
	 * stored together or not at all.
	 *
	 * @param string[] $txn_ids   Ids of this refund; one that is recorded already adds nothing.
	 * @param int      $refund_id The refund on the order; 0 for one given back by hand.
	 * @return bool Whether the booking's record holds this refund.
	 */
	public static function add_refund(int $booking_id, int $minor, array $txn_ids, int $refund_id = 0): bool
	{
		global $wpdb;

		$write = static function () use ($booking_id, $minor, $txn_ids, $refund_id): bool {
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

			$collected = max(0, (int) BookingMetaReader::one($booking_id, self::COLLECTED_META, true));
			$minor     = max(0, $minor);
			$deleted   = self::deleted_order_refunds($booking_id);
			$rows      = array_sum(array_column(self::refund_rows($booking_id), 1));
			$recorded  = max(0, (int) BookingMetaReader::one($booking_id, '_mhmrentiva_refunded_amount', true));
			// The rows are what was given back, the recorded sum stops at what
			// was collected: they are added up anew, with what has no row.
			$refunded = min($collected, $rows - array_sum($deleted) + max(0, $recorded - $rows) + $minor);
			RequestGate::store(
				$booking_id,
				array(
					'_mhmrentiva_refunded_amount' => $refunded,
					'_mhmrentiva_payment_status'  => $refunded >= $collected ? 'refunded' : 'partially_refunded',
				)
			);
			foreach ($deleted as $id => $amount) {
				delete_post_meta($booking_id, self::TXN_META, (string) $id);
				delete_post_meta($booking_id, self::ORDER_REFUND_META, $id . '|' . $amount);
			}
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
				$write();
			} catch (\Throwable $e) {
				$wpdb->query('ROLLBACK TO SAVEPOINT ' . self::SAVEPOINT);
				throw $e;
			}

			return false !== $wpdb->query('RELEASE SAVEPOINT ' . self::SAVEPOINT);
			// phpcs:enable
		} catch (\Throwable $e) {
			return false;
		} finally {
			wp_cache_delete($booking_id, 'post_meta');
			PaymentView::end($scope);
			// What the customer spent changes, and the booking's status may not.
			Hooks::invalidate_customer_figures();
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
	 * Refunds entered on the order and deleted from it since.
	 *
	 * @return array<int, int> Refund id => what it had given back for this booking.
	 */
	private static function deleted_order_refunds(int $booking_id): array
	{
		$deleted = array();
		foreach (self::refund_rows($booking_id) as list( $id, $amount )) {
			if ($id > 0 && function_exists('wc_get_order') && ! wc_get_order($id) instanceof \WC_Order_Refund) {
				$deleted[ $id ] = $amount;
			}
		}

		return $deleted;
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

	private static function note_both(int $booking_id, \WC_Order $order, string $note): void
	{
		$order->add_order_note($note);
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
