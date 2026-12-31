<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\Remaining;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Helpers\BookingMetaReader;
use MHMRentiva\Admin\Booking\Helpers\BookingMutexBusy;
use MHMRentiva\Admin\Booking\Helpers\CancellationHandler;
use MHMRentiva\Admin\Booking\Helpers\CancellationWindow;
use MHMRentiva\Admin\Core\Utilities\BookingQueryHelper;
use MHMRentiva\Admin\Emails\Core\Mailer;
use MHMRentiva\Admin\Emails\Notifications\BookingNotifications;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\WooCommerce\RemainingPaymentHandler;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * What happens around the deadline of an online remainder.
 *
 * A booking whose remainder is collected online is due by the end of its free
 * cancellation period. A day before, the customer is reminded with the amount
 * and the payment link; a deposit that arrives later than that (a bank
 * transfer approved on the last day) brings the reminder with it. At the deadline a booking that has paid its first
 * payment and still owes the rest is cancelled by the system, and what was paid
 * is kept. Both are single events per booking; a daily sweep puts back events
 * that went missing, acts on deadlines that passed unnoticed and settles
 * payments that arrived while their booking was busy.
 *
 * The expiry has nothing to do with the automatic cancellation of unpaid
 * bookings and its setting: that one governs the first payment only.
 *
 * It never cancels a booking that is held (RemainingHold), whose payments
 * cannot be told apart, whose bank transfer for the remainder is waiting for
 * the site, that has been paid, or that has already started.
 */
final class RemainingSchedule {

	public const REMINDER_HOOK = 'mhmrentiva_remaining_reminder';
	public const EXPIRE_HOOK   = 'mhmrentiva_remaining_expire';
	public const SWEEP_HOOK    = 'mhmrentiva_remaining_sweep';

	/** Where a cancellation at the deadline says it came from. */
	public const SURFACE = 'remaining_deadline';

	/** How long before the deadline the reminder goes out. */
	public const REMINDER_LEAD = DAY_IN_SECONDS;

	/** Booking meta: the deadline the customer was reminded of. */
	public const REMINDED_META = '_mhmrentiva_remaining_reminded';

	/** Seconds until an expiry that found its booking busy runs again. */
	public const BUSY_RETRY = 5 * MINUTE_IN_SECONDS;

	/** A verdict() answer: cancel the booking now. */
	public const CANCEL = 'cancel';

	/** A verdict() answer: nothing to do -- not an online booking, not open, paid, or not at the remainder yet. */
	public const SKIP = 'skip';

	/** A verdict() answer: the deadline has not come. */
	public const EARLY = 'early';

	/** A verdict() answer: the booking is held; the site decides. */
	public const HELD = 'held';

	/** A verdict() answer: a bank transfer for the remainder is waiting; the site decides. */
	public const DEFER = 'defer';

	/** A verdict() answer: the remainder's order is paid; settle it rather than cancel. */
	public const RECONCILE = 'reconcile';

	/** A verdict() answer: the booking's payments cannot be told apart; hold it. */
	public const RECORDS = 'records';

	/** Statuses before the hand-over: the only ones a deadline acts on. */
	private const OPEN_STATUSES = array( Status::PENDING, Status::CONFIRMED );

	public static function register(): void
	{
		add_action(self::REMINDER_HOOK, array( self::class, 'send_reminder' ));
		add_action(self::EXPIRE_HOOK, array( self::class, 'expire' ));
		add_action(self::SWEEP_HOOK, array( self::class, 'sweep' ));
		add_action('init', array( self::class, 'maybe_schedule_sweep' ), 100);
		// After the order's status is written on its bookings (priority 10).
		add_action('woocommerce_order_status_changed', array( self::class, 'on_order_paid' ), 20, 4);
	}

	public static function maybe_schedule_sweep(): void
	{
		if (false === wp_next_scheduled(self::SWEEP_HOOK)) {
			wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::SWEEP_HOOK);
		}
	}

	/**
	 * The booking's payment deadline as a Unix timestamp; null when it has none.
	 */
	public static function deadline_ts(int $booking_id): ?int
	{
		return self::to_ts( (string) get_post_meta($booking_id, RemainingFreeze::DEADLINE_META, true));
	}

	public static function to_ts(string $gmt): ?int
	{
		if ('' === $gmt) {
			return null;
		}
		$ts = strtotime($gmt . ' UTC');

		return false === $ts ? null : $ts;
	}

	/**
	 * Set the booking's two events from its deadline as stored: whatever was
	 * scheduled is removed, the reminder is set for a day before the deadline
	 * and the expiry for the deadline itself, each only while still ahead. A
	 * booking made after its deadline (a last-minute booking, paid in full)
	 * gets neither.
	 */
	public static function reschedule(int $booking_id): void
	{
		$args = array( $booking_id );
		wp_clear_scheduled_hook(self::REMINDER_HOOK, $args);
		wp_clear_scheduled_hook(self::EXPIRE_HOOK, $args);

		// The status is asked when an event fires, not here: a booking is
		// frozen while it is still being paid for.
		if (RemainingPolicy::ONLINE !== RemainingPolicy::of_booking($booking_id)) {
			return;
		}

		$deadline = self::deadline_ts($booking_id);
		$now      = time();
		if (null === $deadline || $deadline <= $now) {
			return;
		}

		if ($deadline - self::REMINDER_LEAD > $now) {
			wp_schedule_single_event($deadline - self::REMINDER_LEAD, self::REMINDER_HOOK, $args);
		}
		wp_schedule_single_event($deadline, self::EXPIRE_HOOK, $args);
	}

	/**
	 * Bookings whose events are set once their creation is committed.
	 *
	 * @var array<int, true>
	 */
	private static array $after_commit = array();

	private static bool $shutdown_hooked = false;

	/**
	 * Set a new booking's events after the transaction that creates it.
	 *
	 * The code that creates the booking calls flush_after_commit() when its
	 * transaction has ended. A request that never gets there (it was halted
	 * on the way) is covered when it shuts down.
	 */
	public static function reschedule_after_commit(int $booking_id): void
	{
		self::$after_commit[ $booking_id ] = true;

		if (! self::$shutdown_hooked) {
			add_action('shutdown', array( self::class, 'flush_after_commit' ), 0);
			self::$shutdown_hooked = true;
		}
	}

	/**
	 * Set the events of the bookings recorded by reschedule_after_commit().
	 * Called with no transaction open. A booking whose creation was rolled
	 * back is not in the database, and gets nothing.
	 */
	public static function flush_after_commit(): void
	{
		global $wpdb;

		$booking_ids        = array_keys(self::$after_commit);
		self::$after_commit = array();

		foreach ($booking_ids as $booking_id) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The post cache still holds a booking that was rolled back.
			$exists = $wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE ID = %d AND post_type = %s", $booking_id, 'mhmrentiva_booking'));
			if (null === $exists) {
				continue;
			}

			wp_cache_delete($booking_id, 'post_meta');
			self::reschedule($booking_id);
		}
	}

	/**
	 * An order was paid. When it brings the first payment of a booking on its
	 * last day, the reminder's own moment has passed with nothing to remind of:
	 * it goes out now, or a guest would never see the payment link.
	 *
	 * @param int|string $order_id
	 * @param string     $from
	 * @param string     $to
	 * @param mixed      $order
	 */
	public static function on_order_paid($order_id, $from, $to, $order): void
	{
		$paid = array( 'processing', 'completed' );
		if (! $order instanceof \WC_Order || ! in_array($to, $paid, true) || in_array($from, $paid, true)) {
			return;
		}

		$now  = time();
		$seen = array();
		foreach ($order->get_items() as $item) {
			$booking_id = (int) $item->get_meta('_mhmrentiva_booking_id');
			if ($booking_id <= 0 || isset($seen[ $booking_id ])) {
				continue;
			}
			$seen[ $booking_id ] = true;

			$deadline = self::deadline_ts($booking_id);
			if (RemainingPolicy::ONLINE !== RemainingPolicy::of_booking($booking_id)
				|| null === $deadline
				|| $deadline <= $now
				|| $deadline - self::REMINDER_LEAD > $now
			) {
				continue;
			}

			// Whether anything is still owed is asked when it is sent.
			wp_schedule_single_event($now, self::REMINDER_HOOK, array( $booking_id ));
		}
	}

	/**
	 * The reminder: the amount, the deadline and the payment link, to a
	 * customer who still owes the remainder. Once for a deadline. A held
	 * booking has its own e-mail and dates.
	 *
	 * @param int|string $booking_id
	 */
	public static function send_reminder($booking_id): void
	{
		$booking_id = (int) $booking_id;
		wp_cache_delete($booking_id, 'post_meta');

		$deadline = self::deadline_ts($booking_id);
		if (RemainingPolicy::ONLINE !== RemainingPolicy::of_booking($booking_id)
			|| ! in_array(Status::get($booking_id), self::OPEN_STATUSES, true)
			|| RemainingHold::is_held($booking_id)
			|| null === $deadline
			|| $deadline <= time()
			|| (string) $deadline === (string) get_post_meta($booking_id, self::REMINDED_META, true)
			|| ! self::owes_the_remainder($booking_id)
		) {
			return;
		}

		$url = RemainingHold::payment_url($booking_id);
		if ('' === $url) {
			// No order can be made (its records disagree, another order is
			// waiting): a reminder without a way to pay helps nobody.
			return;
		}

		update_post_meta($booking_id, self::REMINDED_META, (string) $deadline);
		Mailer::sendBookingEmail(
			'remaining_reminder_customer',
			$booking_id,
			'customer',
			array(
				'payment'   => array( 'url' => $url ),
				'remaining' => RemainingHold::mail_context($booking_id, $deadline),
			)
		);
	}

	/**
	 * Has the first payment arrived through an order, with part of the total
	 * still open? Amounts on the price basis, in the debt's own minor units.
	 */
	private static function owes_the_remainder(int $booking_id): bool
	{
		$state = PaymentState::forBooking($booking_id, true);
		if ($state->isUnattributable() || $state->isMixedCurrency()) {
			return false;
		}

		$total = RemainingPaymentHandler::debt_minor( (float) get_post_meta($booking_id, '_mhmrentiva_total_price', true));
		$due   = RemainingPaymentHandler::online_due_minor($booking_id);

		return $due > 0 && $due < $total;
	}

	/**
	 * What the deadline means for this booking right now.
	 *
	 * Read from the database, past the object cache and the orders this
	 * request has loaded. The cancellation asks again inside its own
	 * transaction, with the booking's lock and row held ($lock): a payment
	 * that lands between the expiry's look and the cancellation's is seen
	 * there, and the booking stays.
	 *
	 * @param bool $lock Inside the cancellation's transaction: locking reads.
	 * @return string One of CANCEL, SKIP, EARLY, HELD, DEFER, RECONCILE, RECORDS.
	 * @throws BookingMutexBusy  When a row is locked elsewhere and was not released in time.
	 * @throws \RuntimeException When a read failed.
	 */
	public static function verdict(int $booking_id, bool $lock = false): string
	{
		// The figures below that go through the meta API (the booking's total
		// and order pointers) are read from the database too.
		wp_cache_delete($booking_id, 'post_meta');

		if (RemainingPolicy::ONLINE !== BookingMetaReader::one($booking_id, RemainingPolicy::BOOKING_META, $lock)) {
			return self::SKIP;
		}
		if (! in_array(BookingMetaReader::one($booking_id, '_mhmrentiva_status', $lock), self::OPEN_STATUSES, true)) {
			return self::SKIP;
		}
		if ('' !== BookingMetaReader::one($booking_id, RemainingHold::HOLD_META, $lock)) {
			return self::HELD;
		}

		$deadline = self::to_ts(BookingMetaReader::one($booking_id, RemainingFreeze::DEADLINE_META, $lock));
		if (null === $deadline || $deadline > time()) {
			return self::EARLY;
		}

		// Every order of the booking read again: one another request has paid
		// since this one loaded it must not read unpaid.
		$state = PaymentState::forBooking($booking_id, true);
		if ($state->isUnattributable() || $state->isMixedCurrency()) {
			return self::RECORDS;
		}

		$link_id = (int) BookingMetaReader::one($booking_id, '_mhmrentiva_remaining_order_id', $lock);
		$waiting = false;
		foreach (self::order_ids($booking_id, $link_id) as $order_id) {
			$order = function_exists('wc_get_order') ? wc_get_order($order_id) : null;
			if (! $order instanceof \WC_Order) {
				continue;
			}
			if ($order_id === $link_id && $order->has_status(array( 'processing', 'completed' ))) {
				return self::RECONCILE;
			}
			$waiting = $waiting || $order->has_status('on-hold');
		}

		$total = RemainingPaymentHandler::debt_minor( (float) BookingMetaReader::one($booking_id, '_mhmrentiva_total_price', $lock));
		$due   = RemainingPaymentHandler::online_due_minor($booking_id);
		if ($due <= 0 || $due >= $total) {
			// Paid, or still at the first payment, which has its own deadline.
			return self::SKIP;
		}

		if ($waiting) {
			return self::DEFER;
		}

		// A customer who could not be given a payment link -- the stored
		// amount and the orders disagree -- is not cancelled for not paying.
		$refusal = RemainingPaymentHandler::online_link_refusal($booking_id);
		if (null !== $refusal && in_array($refusal->get_error_code(), array( 'mhmrentiva_remaining_unattributable', 'mhmrentiva_remaining_records_mismatch' ), true)) {
			return self::RECORDS;
		}

		return self::CANCEL;
	}

	/**
	 * The booking's remaining-payment order and the orders its pointers name.
	 *
	 * @return list<int>
	 */
	private static function order_ids(int $booking_id, int $link_id): array
	{
		$ids = array( $link_id );
		foreach (BookingQueryHelper::wc_order_id_keys() as $key) {
			$ids[] = (int) get_post_meta($booking_id, $key, true);
		}

		return array_values(array_unique(array_filter($ids)));
	}

	/**
	 * The deadline event, and the sweep's call for a deadline that passed.
	 *
	 * The cancellation takes the booking's lock itself and decides again under
	 * it. A booking that is busy is tried again in five minutes; one that
	 * changed between the two looks is looked at once more.
	 *
	 * @param int|string $booking_id
	 */
	public static function expire($booking_id): void
	{
		$booking_id = (int) $booking_id;
		if ($booking_id <= 0) {
			return;
		}

		for ($look = 0; $look < 2; $look++) {
			try {
				$verdict = self::verdict($booking_id);
			} catch (\RuntimeException $e) {
				// Busy (BookingMutexBusy) or unreadable: nothing is decided on
				// what could not be read.
				self::expire_later($booking_id);

				return;
			}

			if (self::RECORDS === $verdict) {
				RemainingHold::place($booking_id, RemainingHold::CAUSE_RECORDS);

				return;
			}
			if (self::RECONCILE === $verdict) {
				WooCommerceBridge::retry_remaining_settlement($booking_id, (int) get_post_meta($booking_id, '_mhmrentiva_remaining_order_id', true));

				return;
			}
			if (self::EARLY === $verdict) {
				// An event left over from an earlier deadline.
				self::reschedule($booking_id);

				return;
			}
			if (self::CANCEL !== $verdict) {
				return;
			}

			$result = BookingNotifications::with_customer_cancel_notice_owned(
				$booking_id,
				static function () use ($booking_id) {
					return CancellationHandler::cancel_booking(
						$booking_id,
						0,
						__('The remaining payment was not received by the deadline.', 'mhm-rentiva'),
						true,
						true,
						self::SURFACE
					);
				}
			);

			if (! is_wp_error($result)) {
				self::mail_expired($booking_id);

				return;
			}

			if ('mhmrentiva_booking_changed' === $result->get_error_code()) {
				// A payment or another change landed in between: look again.
				continue;
			}
			if ('mhmrentiva_booking_busy' === $result->get_error_code()) {
				self::expire_later($booking_id);

				return;
			}
			if (in_array($result->get_error_code(), array( 'already_cancelled', 'booking_completed', 'booking_refunded' ), true)) {
				// Another run of this expiry, or the site, got there first.
				return;
			}

			AdvancedLogger::error_linked(
				sprintf(
					/* translators: %s: the reason the cancellation was refused. */
					__('A booking whose remaining payment was not received by its deadline could not be cancelled: %s', 'mhm-rentiva'),
					$result->get_error_message()
				),
				$booking_id,
				array(
					'surface' => self::SURFACE,
					'reason'  => $result->get_error_code(),
				),
				AdvancedLogger::CATEGORY_PAYMENT
			);

			return;
		}

		// Changed twice in a row: somebody is working on it right now.
		self::expire_later($booking_id);
	}

	private static function expire_later(int $booking_id): void
	{
		$args = array( $booking_id );
		wp_clear_scheduled_hook(self::EXPIRE_HOOK, $args);
		wp_schedule_single_event(time() + self::BUSY_RETRY, self::EXPIRE_HOOK, $args);
	}

	public static function mail_expired(int $booking_id): void
	{
		wp_cache_delete($booking_id, 'post_meta');

		Mailer::sendBookingEmail(
			'remaining_expired_customer',
			$booking_id,
			'customer',
			array(
				'remaining' => RemainingHold::mail_context($booking_id, self::deadline_ts($booking_id) ?? time()),
			)
		);
	}

	/**
	 * The daily sweep. One booking at a time: each booking's lock is taken and
	 * released by the step that needs it, before the next booking is looked at.
	 */
	public static function sweep(): void
	{
		foreach (self::bookings_with_meta('_mhmrentiva_remaining_retry') as $booking_id) {
			wp_cache_delete($booking_id, 'post_meta');
			$order_id = (int) get_post_meta($booking_id, '_mhmrentiva_remaining_retry', true);
			if ($order_id > 0) {
				WooCommerceBridge::retry_remaining_settlement($booking_id, $order_id);
			}
		}

		$now = time();
		foreach (self::bookings_with_meta(RemainingPolicy::BOOKING_META, RemainingPolicy::ONLINE, true) as $booking_id) {
			wp_cache_delete($booking_id, 'post_meta');
			if (! in_array(Status::get($booking_id), self::OPEN_STATUSES, true)) {
				continue;
			}

			$deadline = self::deadline_ts($booking_id);
			if (null === $deadline) {
				continue;
			}

			if ($deadline <= $now) {
				self::expire($booking_id);
				continue;
			}

			$args = array( $booking_id );
			if (false === wp_next_scheduled(self::EXPIRE_HOOK, $args)) {
				wp_schedule_single_event($deadline, self::EXPIRE_HOOK, $args);
			}
			if ($deadline - self::REMINDER_LEAD > $now && false === wp_next_scheduled(self::REMINDER_HOOK, $args)) {
				wp_schedule_single_event($deadline - self::REMINDER_LEAD, self::REMINDER_HOOK, $args);
			}
		}
	}

	/**
	 * Bookings carrying a meta key (with this value, when one is given), oldest
	 * first.
	 *
	 * @param bool $open Only bookings before the hand-over (pending, confirmed).
	 * @return list<int>
	 */
	private static function bookings_with_meta(string $key, ?string $value = null, bool $open = false): array
	{
		$meta = array( 'key' => $key );
		if (null !== $value) {
			$meta['value'] = $value;
		} else {
			$meta['compare'] = 'EXISTS';
		}
		$query = array( $meta );
		if ($open) {
			$query[] = array(
				'key'     => '_mhmrentiva_status',
				'value'   => self::OPEN_STATUSES,
				'compare' => 'IN',
			);
		}

		$ids = get_posts(
			array(
				'post_type'      => 'mhmrentiva_booking',
				'post_status'    => 'any',
				'fields'         => 'ids',
				'posts_per_page' => -1,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				// get_posts() already suppresses query filters by default.
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Once a day, from cron.
				'meta_query'     => $query,
			)
		);

		return array_values(array_map('intval', $ids));
	}

	/**
	 * What an admin edit can move, as the booking stands before the edit.
	 *
	 * @return array{online: bool, status: string, deadline: ?int}
	 */
	public static function snapshot(int $booking_id): array
	{
		return array(
			'online'   => RemainingPolicy::ONLINE === RemainingPolicy::of_booking($booking_id),
			'status'   => Status::get($booking_id),
			'deadline' => self::deadline_ts($booking_id),
		);
	}

	/**
	 * After an admin edit of an online booking: the deadline follows the
	 * pickup as it is now, at the hours the booking was made with, and the
	 * events follow the deadline.
	 *
	 * The customer did not ask for the change. When they still owe the
	 * remainder and the edit moved the deadline to less than a day away, or
	 * reopened a cancelled booking that close to it, the booking is held
	 * (RemainingHold). A deadline brought forward with more than a day left
	 * is announced to them without a hold.
	 *
	 * @param array{online: bool, status: string, deadline: ?int} $before snapshot() before the edit.
	 */
	public static function after_admin_edit(int $booking_id, array $before): void
	{
		wp_cache_delete($booking_id, 'post_meta');
		if (RemainingPolicy::ONLINE !== RemainingPolicy::of_booking($booking_id)) {
			return;
		}

		$moment = CancellationWindow::for_booking($booking_id);
		if (! is_wp_error($moment)) {
			update_post_meta($booking_id, RemainingFreeze::DEADLINE_META, gmdate('Y-m-d H:i:s', (int) $moment['deadline']));
		}
		self::reschedule($booking_id);

		$deadline = self::deadline_ts($booking_id);
		$status   = Status::get($booking_id);
		if (null === $deadline || ! in_array($status, self::OPEN_STATUSES, true)) {
			return;
		}

		$reopened = Status::CANCELLED === ( $before['status'] ?? '' );
		$moved    = null !== ( $before['deadline'] ?? null ) && $deadline !== $before['deadline'];
		if (( ! $reopened && ! $moved ) || ! self::owes_the_remainder($booking_id)) {
			return;
		}

		// A hold placed by this same edit (a new price) has told the customer already.
		if (RemainingHold::placed_now($booking_id)) {
			return;
		}

		if ($deadline < time() + RemainingHold::CUSTOMER_SPAN) {
			RemainingHold::place($booking_id, $reopened ? RemainingHold::CAUSE_REOPEN : RemainingHold::CAUSE_ADMIN_DATE);

			return;
		}

		if ($moved && $deadline < $before['deadline'] && ! RemainingHold::is_held($booking_id)) {
			RemainingHold::announce_deadline_change($booking_id);
		}
	}
}
