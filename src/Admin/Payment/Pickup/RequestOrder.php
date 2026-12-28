<?php
/**
 * Pay at pickup: what the status of an order means for its rental requests.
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
use MHMRentiva\Admin\Booking\Helpers\BookingMutexBusy;
use MHMRentiva\Admin\Booking\Helpers\Locker;
use MHMRentiva\Admin\Booking\Meta\BookingMeta;
use MHMRentiva\Admin\Core\Utilities\BookingQueryHelper;
use MHMRentiva\Admin\Payment\WooCommerce\SharedUnpaidOrder;
use MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger;

/**
 * The money of a request is taken at pickup, so its order says little about the
 * rental: only staff moves it. A paid status is staff saying "the money is
 * here", which also approves a request that waits. Every other status leaves
 * the booking as it is; it only takes back a payment this order had recorded.
 *
 * Recording the payment and approving are two steps. A request that broke off
 * between them, or before the next vehicle, is finished by the scheduled task
 * from the trace every living booking carries while its order is being handled.
 */
final class RequestOrder {

	/** On a booking until the paid status of its order was dealt with: "order|tries". */
	public const CATCH_UP_META = '_mhmrentiva_order_catch_up';

	/** Attempts of the scheduled task before staff is asked to look. */
	private const TRIES = 5;

	private const PAID = array( 'processing', 'completed' );
	private const OPEN = array( 'on-hold', 'failed', 'pending' );

	/** @var array<int, true> Orders the plugin itself is moving right now. */
	private static array $own_moves = array();

	/** @var array<int, true> Orders whose bookings are being gone through right now. */
	private static array $following = array();

	/** @var array<int, array<string, true>> Order id => what is to be asked once nothing is locked. */
	private static array $deferred = array();

	public static function register(): void
	{
		add_filter('woocommerce_valid_order_statuses_for_cancel', array( self::class, 'refuse_customer_cancel' ), 1000, 2);
		add_filter('woocommerce_cancel_unpaid_order', array( self::class, 'refuse_stock_cancel' ), 1000, 2);
		// After the order was settled for a closed booking (sync_completed_to_wc()).
		add_action('mhmrentiva_booking_status_changed', array( self::class, 'on_status_changed' ), 20, 3);
		add_action('mhmrentiva_pickup_payment_changed', array( self::class, 'on_payment_changed' ), 10, 2);
		add_action('shutdown', array( self::class, 'run_deferred' ), 6);
	}

	/**
	 * WooCommerce's own "Cancel" button would close an approved rental without
	 * asking the plugin's cancellation rules.
	 *
	 * @param mixed $statuses
	 * @param mixed $order
	 * @return mixed
	 */
	public static function refuse_customer_cancel($statuses, $order)
	{
		return $order instanceof \WC_Order && self::may_hold_a_request($order) ? array() : $statuses;
	}

	/**
	 * An order that waits for payment is not abandoned when it is paid at pickup.
	 *
	 * @param mixed $cancel
	 * @param mixed $order
	 * @return mixed
	 */
	public static function refuse_stock_cancel($cancel, $order)
	{
		return $order instanceof \WC_Order && self::may_hold_a_request($order) ? false : $cancel;
	}

	/** Does a line of this order name a request, whatever became of it? Such an order is not paid online. */
	public static function names_a_request(\WC_Order $order): bool
	{
		foreach (self::bookings_of_lines($order) as $booking_id) {
			if (PayAtPickup::is_marked($booking_id)) {
				return true;
			}
		}

		return false;
	}

	/** Does this order say that its money is here? */
	public static function is_paid_status(\WC_Order $order): bool
	{
		return $order->has_status(self::PAID);
	}

	/**
	 * Does the order of this booking still read as paid, although a request on
	 * it owes its money? match_paid_date() could not set it right then.
	 */
	public static function still_says_paid(int $booking_id): bool
	{
		wp_cache_delete($booking_id, 'post_meta');
		$order_id = BookingQueryHelper::resolve_wc_order_id($booking_id);
		if ($order_id <= 0) {
			return false;
		}
		try {
			$order = SharedUnpaidOrder::stored($order_id, array(), $booking_id);

			return null !== $order && ( null !== $order->get_date_paid() || self::is_paid_status($order) ) && self::someone_owes($order);
		} catch (\RuntimeException $e) {
			// Not known; match_paid_date() met the same and logged it.
			return false;
		}
	}

	/** Is the plugin itself changing this order's status right now? */
	public static function is_own_move(int $order_id): bool
	{
		return isset(self::$own_moves[ $order_id ]);
	}

	/**
	 * One marked booking of an order whose status changed.
	 *
	 * @return bool Whether that was all; false: the mapping of every other booking applies.
	 */
	public static function follow(int $booking_id, \WC_Order $order, string $old, string $new): bool
	{
		$order_id = $order->get_id();
		if (self::is_own_move($order_id)) {
			return true;
		}

		try {
			if (self::left($booking_id, $order_id)) {
				self::forget($booking_id, $order_id);

				return true;
			}
			if (in_array($new, self::PAID, true)) {
				if (self::settle_paid($booking_id, $order, true, ! in_array($old, self::PAID, true))) {
					self::forget($booking_id, $order_id);
				}

				return true;
			}
		} catch (\RuntimeException $e) {
			self::log($booking_id, $order_id, 'The status of an order could not be applied to its rental request: the booking could not be read.');

			return true;
		}

		self::forget($booking_id, $order_id);
		if (in_array($new, self::OPEN, true)) {
			self::take_back($booking_id, $order, in_array($old, array_merge(self::PAID, array( 'cancelled' )), true));

			return true;
		}
		if ('refunded' === $new) {
			return ! PayAtPickup::is_collected($booking_id);
		}
		if ('cancelled' === $new && Status::COMPLETED === Status::get($booking_id)) {
			$order->add_order_note(
				sprintf(
					/* translators: %d: the booking number. */
					__('The order was cancelled, but booking #%d stays completed: the rental took place.', 'mhm-rentiva'),
					$booking_id
				)
			);
		}

		return false;
	}

	/** @throws \RuntimeException When the booking could not be read. */
	private static function left(int $booking_id, int $order_id): bool
	{
		return SharedUnpaidOrder::has_moved($booking_id, $order_id) || SharedUnpaidOrder::has_left($booking_id, $order_id);
	}

	/**
	 * Go through the bookings of an order whose status changed. What they ask
	 * of the order itself waits until all of them were asked.
	 *
	 * @param callable $run Applies the status to each booking.
	 */
	public static function following(\WC_Order $order, string $new, callable $run): void
	{
		$order_id = $order->get_id();
		if (self::is_own_move($order_id) || isset(self::$following[ $order_id ]) || ! self::names_a_request($order)) {
			$run();

			return;
		}
		if (in_array($new, self::PAID, true)) {
			self::expect($order);
		}
		self::$following[ $order_id ] = true;
		try {
			$run();
		} finally {
			unset(self::$following[ $order_id ]);
		}
		if (in_array($new, self::OPEN, true)) {
			// Staff's own move: completing the order now would undo it.
			unset(self::$deferred[ $order_id ]);
			self::match_paid_date($order_id);
		} elseif (isset(self::$deferred[ $order_id ]['complete'])) {
			unset(self::$deferred[ $order_id ]);
			self::complete_if_done($order_id);
		}
	}

	/**
	 * Before the bookings of a paid order are gone through: leave a trace on
	 * each living request, so that one that is not reached is not lost.
	 */
	public static function expect(\WC_Order $order): void
	{
		$order_id = $order->get_id();
		if (self::is_own_move($order_id)) {
			return;
		}
		try {
			$living = SharedUnpaidOrder::living_beside($order, 0);
		} catch (\RuntimeException $e) {
			self::log(0, $order_id, 'The rental requests of an order that was marked as paid could not be read.');

			return;
		}
		foreach (array_intersect(self::bookings_of_lines($order), $living) as $booking_id) {
			if (PayAtPickup::is_marked($booking_id)) {
				self::trace($booking_id, $order_id, 0);
			}
		}
	}

	/**
	 * For the scheduled task: finish the paid orders that broke off, by the
	 * status each order has today.
	 */
	public static function catch_up(int $limit = 50): void
	{
		global $wpdb;

		if (Locker::isTransactionOpen() || ! function_exists('wc_get_order')) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A to-do list that has to be read as it is now.
		$rows = $wpdb->get_results($wpdb->prepare("SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s ORDER BY post_id LIMIT %d", self::CATCH_UP_META, max(1, $limit)));
		foreach ( (array) $rows as $row) {
			try {
				self::catch_up_one( (int) $row->post_id, (string) $row->meta_value);
			} catch (\Throwable $e) {
				// One that breaks holds up neither the others nor the sweeps after this one.
				self::log( (int) $row->post_id, (int) $row->meta_value, 'An order that was paid could not be recorded on its booking.', $e->getMessage());
			}
		}
	}

	/** @param string $stored The mark: the order's number and the tries so far. */
	private static function catch_up_one(int $booking_id, string $stored): void
	{
		$mark  = array_map('intval', explode('|', $stored . '|0'));
		$tries = $mark[1] + 1;
		$order = null;

		// Counted before the attempt: one that ends the request counts too.
		self::trace($booking_id, $mark[0], $tries);
		try {
			$order = SharedUnpaidOrder::stored($mark[0], array(), $booking_id);
			$done  = null === $order || ! $order->has_status(self::PAID)
				|| self::left($booking_id, $mark[0]) || self::settle_paid($booking_id, $order, false, false);
		} catch (\Throwable $e) {
			$done = false;
			self::log($booking_id, $mark[0], 'An order that was paid could not be recorded on its booking.', $e->getMessage());
		}
		if ($done || $tries >= self::TRIES) {
			self::forget($booking_id, $mark[0]);
		}
		if (! $done && $tries >= self::TRIES) {
			self::tell(
				$booking_id,
				$order ?? $mark[0],
				sprintf(
					/* translators: %d: the booking number. */
					__('The order was marked as paid, but after several tries this could not be recorded on booking #%d. Open the booking, approve it if needed and mark it as paid there.', 'mhm-rentiva'),
					$booking_id
				)
			);
		}
	}

	/**
	 * An order has a payment date only while every living request on it is
	 * paid. Otherwise the date goes, and a paid status goes back to on hold.
	 */
	public static function match_paid_date(int $order_id): void
	{
		try {
			$order = SharedUnpaidOrder::stored($order_id, array(), 0);
			if (null === $order || self::put_off($order, 'date')) {
				return;
			}
			BookingMutex::run_named(
				'order',
				$order_id,
				static function () use ($order_id): void {
					$order = SharedUnpaidOrder::stored($order_id, array(), 0);
					$paid  = null !== $order && $order->has_status(self::PAID);
					if (null === $order || ( null === $order->get_date_paid() && ! $paid ) || ! self::someone_owes($order)) {
						return;
					}

					// One save, so that no half of it can stay.
					$order->set_date_paid(null);
					$order->set_date_completed(null);
					if ($paid) {
						$order->set_status('on-hold', __('A booking on this order is waiting for its payment again.', 'mhm-rentiva'));
					}
					self::own_move($order_id, static fn() => $order->save());

					$after = SharedUnpaidOrder::stored($order_id, array(), 0);
					if (null === $after || null !== $after->get_date_paid() || $after->has_status(self::PAID)) {
						throw new \RuntimeException('mhmrentiva_order_write_failed');
					}
				},
				BookingMutex::waitSeconds(0)
			);
		} catch (\Throwable $e) {
			self::log(0, $order_id, 'An order still says that it was paid, although a booking on it is waiting for payment. Check the status of the order.', $e->getMessage());
		}
	}

	/** A booking's status changed: a rental that is over, one way or the other, may be the last on its order. */
	public static function on_status_changed(int $booking_id, string $old, string $new): void
	{
		if (! PayAtPickup::is_marked($booking_id) || ( Status::COMPLETED !== $new && ! in_array($new, SharedUnpaidOrder::CLOSED, true) )) {
			return;
		}
		$order_id = BookingQueryHelper::resolve_wc_order_id($booking_id);
		// Requests that lapse together: their order is settled after all of them.
		if (! RequestExpiry::is_closing($order_id)) {
			self::complete_if_done($order_id);
		}
	}

	/** A booking was marked as paid, or its mark was taken back. */
	public static function on_payment_changed(int $booking_id, bool $collected): void
	{
		$order_id = BookingQueryHelper::resolve_wc_order_id($booking_id);
		if ($collected) {
			self::complete_if_done($order_id);
		} elseif ($order_id > 0) {
			self::match_paid_date($order_id);
		}
	}

	/**
	 * Every rental still on this order took place and was paid: so is the
	 * order. Asked after everything that can make it true, except staff moving
	 * the order back, which would be undone at once. Repeating it is harmless.
	 *
	 * @return bool Whether the order is completed now.
	 */
	public static function complete_if_done(int $order_id): bool
	{
		if ($order_id <= 0 || ! function_exists('wc_get_order')) {
			return false;
		}

		try {
			$order = SharedUnpaidOrder::stored($order_id, array(), 0);
			if (null === $order || ! self::names_a_request($order) || self::put_off($order, 'complete')) {
				return false;
			}

			return BookingMutex::run_named(
				'order',
				$order_id,
				static function () use ($order_id): bool {
					$order = SharedUnpaidOrder::stored($order_id, array(), 0);
					if (null === $order || $order->has_status('completed') || $order->has_status(array( 'cancelled', 'refunded', 'trash' )) || ! self::all_done($order)) {
						return null !== $order && $order->has_status('completed');
					}

					self::own_move($order_id, static fn() => $order->update_status('completed', __('Every rental on this order was completed and paid.', 'mhm-rentiva')));
					$after = SharedUnpaidOrder::stored($order_id, array(), 0);
					if (null === $after || ! $after->has_status('completed')) {
						throw new \RuntimeException('mhmrentiva_order_write_failed');
					}

					return true;
				},
				BookingMutex::waitSeconds(0)
			);
		} catch (BookingMutexBusy $e) {
			self::log(0, $order_id, 'It could not be checked whether every rental on an order was completed and paid: the order was busy. If they were, complete it by hand.');

			return false;
		} catch (\Throwable $e) {
			self::log(0, $order_id, 'Every rental on an order was completed and paid, but the order could not be completed. Complete it by hand.', $e->getMessage());

			return false;
		}
	}

	/** What was asked while a booking on the order was locked, or somebody's transaction was open. */
	public static function run_deferred(): void
	{
		$waiting        = self::$deferred;
		self::$deferred = array();
		foreach ($waiting as $order_id => $what) {
			if (isset($what['date'])) {
				self::match_paid_date($order_id);
			}
			if (isset($what['complete'])) {
				self::complete_if_done($order_id);
			}
		}
	}

	/**
	 * An order's hooks run other people's code, so nothing of ours is held then.
	 *
	 * @param string $what 'complete' or 'date'.
	 * @return bool Whether it has to wait for run_deferred().
	 * @throws \RuntimeException When the order's bookings could not be read.
	 */
	private static function put_off(\WC_Order $order, string $what): bool
	{
		$busy = Locker::isTransactionOpen() || isset(self::$following[ $order->get_id() ]);
		foreach ($busy ? array() : SharedUnpaidOrder::bookings_on($order) as $booking_id) {
			$busy = $busy || BookingMutex::isHeld($booking_id);
		}
		if ($busy) {
			self::$deferred[ $order->get_id() ][ $what ] = true;
		}

		return $busy;
	}

	/** @throws \RuntimeException When the order's bookings could not be read. */
	private static function all_done(\WC_Order $order): bool
	{
		$living = SharedUnpaidOrder::living_beside($order, 0);
		$marked = false;
		foreach ($living as $booking_id) {
			if (Status::COMPLETED !== BookingMetaReader::one($booking_id, '_mhmrentiva_status')
				|| ! in_array(BookingMetaReader::one($booking_id, '_mhmrentiva_payment_status'), array( 'paid', 'partially_refunded' ), true)) {
				return false;
			}
			$marked = $marked || PayAtPickup::is_marked($booking_id);
		}

		return $marked;
	}

	/** Change the order without its bookings following it: they are the reason for the change. */
	private static function own_move(int $order_id, callable $run): void
	{
		$nested                       = self::is_own_move($order_id);
		self::$own_moves[ $order_id ] = true;
		try {
			$run();
		} finally {
			if (! $nested) {
				unset(self::$own_moves[ $order_id ]);
			}
		}
	}

	/**
	 * Staff says the money is here: record it, then approve a request that waits.
	 *
	 * @param bool $first Said by the order itself, not by a later attempt.
	 * @param bool $fresh The order was not paid before.
	 * @return bool Whether this is settled, a refusal included.
	 */
	private static function settle_paid(int $booking_id, \WC_Order $order, bool $first, bool $fresh): bool
	{
		if (PickupPayment::FAILED === PickupPayment::record_from_order($booking_id)) {
			if ($first) {
				$note = sprintf(
					/* translators: %d: the booking number. */
					__('The payment could not be recorded on booking #%d, so the booking was not changed. It will be tried again automatically.', 'mhm-rentiva'),
					$booking_id
				);
				$order->add_order_note($note);
				self::log($booking_id, $order->get_id(), $note);
			}

			return false;
		}

		$status = BookingMetaReader::one($booking_id, '_mhmrentiva_status');
		if (in_array($status, SharedUnpaidOrder::CLOSED, true)) {
			if ($fresh) {
				$order->add_order_note(
					sprintf(
						/* translators: %d: the booking number. */
						__('The order was marked as paid, but booking #%d is closed, so nothing was recorded on it.', 'mhm-rentiva'),
						$booking_id
					)
				);
			}

			return true;
		}
		wp_cache_delete($booking_id, 'post_meta');
		if (Status::PENDING !== $status || 'trash' === get_post_status($booking_id) || ! PayAtPickup::is_collected($booking_id)) {
			return true;
		}

		// Somebody may have held the vehicle for a moment: asked twice.
		foreach (array( 1, 2 ) as $attempt) {
			if (Status::update_status($booking_id, Status::CONFIRMED)) {
				return true;
			}
			if (! RequestGate::refused_for_now($booking_id)) {
				break;
			}
		}
		if (Status::PENDING !== BookingMetaReader::one($booking_id, '_mhmrentiva_status')) {
			return true;
		}
		if (RequestGate::refused_for_now($booking_id)) {
			return false;
		}

		$note = sprintf(
			/* translators: 1: the booking number, 2: why it was refused. */
			__('The payment was recorded, but booking #%1$d is not approved yet: %2$s A paid booking can move only at the same price. If that is not possible, cancel it and give the money back yourself.', 'mhm-rentiva'),
			$booking_id,
			RequestGate::refusal($booking_id)
		);
		self::tell($booking_id, $order, $note);

		return true;
	}

	/** The order waits again: only a payment this order had recorded goes with it. */
	private static function take_back(int $booking_id, \WC_Order $order, bool $worth_a_note): void
	{
		$withdrawn = PickupPayment::withdraw($booking_id, PickupPayment::VIA_ORDER)['ok'];
		if (! $withdrawn && ! $worth_a_note) {
			return;
		}

		$order->add_order_note(
			sprintf(
				$withdrawn
					/* translators: 1: the booking number, 2: its status. */
					? __('The payment this order had recorded on booking #%1$d was taken back. The booking keeps its status (%2$s).', 'mhm-rentiva')
					/* translators: 1: the booking number, 2: its status. */
					: __('The status and the payment of booking #%1$d were not changed (%2$s).', 'mhm-rentiva'),
				$booking_id,
				Status::get_label(Status::get($booking_id))
			)
		);
		if (! $withdrawn && 'paid' === BookingMetaReader::one($booking_id, '_mhmrentiva_payment_status')
			&& PickupPayment::VIA_ORDER === BookingMetaReader::one($booking_id, PickupPayment::VIA_META)) {
			self::log($booking_id, $order->get_id(), 'An order was moved back, but the payment it had recorded on its booking is still there. Take the payment mark back on the booking.');
		}
	}

	/** Not known is not permission to close it. */
	private static function may_hold_a_request(\WC_Order $order): bool
	{
		if (! self::names_a_request($order)) {
			return false;
		}
		try {
			foreach (SharedUnpaidOrder::living_beside($order, 0) as $booking_id) {
				if (PayAtPickup::is_marked($booking_id)) {
					return true;
				}
			}
		} catch (\RuntimeException $e) {
			return true;
		}

		return false;
	}

	/** @throws \RuntimeException When the order's bookings could not be read. */
	private static function someone_owes(\WC_Order $order): bool
	{
		foreach (SharedUnpaidOrder::living_beside($order, 0) as $booking_id) {
			wp_cache_delete($booking_id, 'post_meta');
			if (PayAtPickup::is_marked($booking_id) && ! PayAtPickup::is_collected($booking_id)) {
				return true;
			}
		}

		return false;
	}

	/** @return list<int> */
	private static function bookings_of_lines(\WC_Order $order): array
	{
		$ids = array();
		foreach ($order->get_items() as $item) {
			$ids[] = (int) $item->get_meta('_mhmrentiva_booking_id', true);
		}

		return array_values(array_unique(array_filter($ids)));
	}

	private static function trace(int $booking_id, int $order_id, int $tries): void
	{
		update_post_meta($booking_id, self::CATCH_UP_META, $order_id . '|' . $tries);
	}

	/** Only this order's trace: the booking may wait for another one. */
	private static function forget(int $booking_id, int $order_id): void
	{
		wp_cache_delete($booking_id, 'post_meta');
		if ( (int) get_post_meta($booking_id, self::CATCH_UP_META, true) === $order_id) {
			delete_post_meta($booking_id, self::CATCH_UP_META);
		}
	}

	/** @param \WC_Order|int $order Its number when it cannot be read. */
	private static function tell(int $booking_id, \WC_Order|int $order, string $note): void
	{
		if ($order instanceof \WC_Order) {
			$order->add_order_note($note);
		}
		BookingMeta::add_history_note($booking_id, $note, 'payment_update');
		self::log($booking_id, $order instanceof \WC_Order ? $order->get_id() : $order, $note);
	}

	private static function log(int $booking_id, int $order_id, string $message, string $error = ''): void
	{
		AdvancedLogger::error_linked(
			$message,
			$booking_id,
			array( 'order_id' => $order_id ) + ( '' === $error ? array() : array( 'error' => $error ) ),
			AdvancedLogger::CATEGORY_PAYMENT
		);
	}
}
