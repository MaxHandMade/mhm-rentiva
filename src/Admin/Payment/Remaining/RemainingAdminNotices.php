<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\Remaining;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\WooCommerce\RemainingPaymentHandler;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * What the administrator has to decide about online remainders.
 *
 * An online booking is settled by its orders and its deadline; whatever those
 * cannot settle lands with a person, and until now most of it was visible only
 * in the booking's history:
 *
 * - an unpaid debt: the vehicle was handed over or returned, or the deadline
 *   passed without the expiry acting -- or with nothing for it to act on, the
 *   deposit having been refunded in full -- and money is still owed;
 * - a hold whose 24 hours for the customer ran out unpaid;
 * - a payment that arrived after its booking was cancelled;
 * - a bank transfer for the remainder still waiting when the deadline passed
 *   (the site does not cancel it on its own);
 * - a booking entered by hand on an online vehicle that nobody has paid;
 * - open bookings made before the remainder became payable online, which keep
 *   the old flow and still carry a remainder;
 * - bookings whose payments cannot be told apart (an order shared with other
 *   items, two currencies, records that disagree): never cancelled and never
 *   refunded automatically;
 * - bookings waiting for a refund review, whatever put them there (the
 *   automatic cancel, a late payment, a cancelled WooCommerce order): the
 *   review stays visible even when its e-mail never arrived.
 *
 * Each finding is one notice with its count and a link to the booking list
 * filtered to it; "Completed, not paid" is also a chip of that list. Nothing
 * here writes: every figure is read from what the bookings and their orders
 * already hold. The scans are bounded and run only for booking managers on the
 * booking list and the plugin's dashboard.
 */
final class RemainingAdminNotices {

	public const FILTER_VAR = 'mhmrentiva_remaining';

	public const UNPAID_DEBT      = 'unpaid_debt';
	public const COMPLETED_UNPAID = 'completed_unpaid';
	public const OVERDUE_HOLD     = 'overdue_hold';
	public const PARKED           = 'parked';
	public const TRANSFER_PENDING = 'transfer_pending';
	public const MANUAL_UNPAID    = 'manual_unpaid';
	public const BEFORE_ONLINE    = 'before_online';
	public const RECORDS          = 'records';
	public const REFUND_REVIEW    = 'refund_review';

	/** Short-lived copy of the refund review count; cleared on every refund status write. */
	public const REVIEW_COUNT_TRANSIENT = 'mhmrentiva_refund_review_count';

	/** The most bookings one scan reads, newest first. */
	public const SCAN_LIMIT = 200;

	/**
	 * How long after the deadline an unpaid booking is left to the expiry
	 * before it is reported as one the expiry missed.
	 */
	public const EXPIRY_GRACE = HOUR_IN_SECONDS;

	/** Screens the notices print on. */
	private const SCREENS = array( 'edit-mhmrentiva_booking', 'toplevel_page_mhm-rentiva', 'mhm-rentiva_page_mhm-rentiva-dashboard' );

	private const HANDED_OVER = array( Status::IN_PROGRESS, Status::COMPLETED );

	/** @var array<string, list<int>>|null */
	private static ?array $findings = null;

	private static ?int $review_count = null;

	/** @var array<string, true> Keys whose scan reached the limit. */
	private static array $capped = array();

	private static int $limit = self::SCAN_LIMIT;

	public static function register(): void
	{
		add_action('admin_notices', array( self::class, 'render' ));
		add_action('pre_get_posts', array( self::class, 'apply_filter' ), 20);
		add_action('mhmrentiva_refund_status_changed', array( self::class, 'forget_review_count' ));
		add_action('trashed_post', array( self::class, 'forget_review_count' ));
		add_action('untrashed_post', array( self::class, 'forget_review_count' ));
	}

	/** Every refund status write and every trash move can change the count. */
	public static function forget_review_count(): void
	{
		delete_transient(self::REVIEW_COUNT_TRANSIENT);
		self::$review_count = null;
		self::$findings     = null;
	}

	/** Every key a list may be filtered by, in the order the notices print. */
	public static function keys(): array
	{
		return array(
			self::UNPAID_DEBT,
			self::COMPLETED_UNPAID,
			self::OVERDUE_HOLD,
			self::PARKED,
			self::REFUND_REVIEW,
			self::TRANSFER_PENDING,
			self::MANUAL_UNPAID,
			self::BEFORE_ONLINE,
			self::RECORDS,
		);
	}

	/**
	 * May the current user see these notices and lists?
	 */
	public static function user_may_see(): bool
	{
		$type = get_post_type_object('mhmrentiva_booking');
		$cap  = $type instanceof \WP_Post_Type && isset($type->cap->edit_posts) ? (string) $type->cap->edit_posts : 'manage_options';

		return current_user_can($cap);
	}

	/**
	 * The bookings behind each notice, newest first.
	 *
	 * @return array<string, list<int>>
	 */
	public static function findings(): array
	{
		if (null !== self::$findings) {
			return self::$findings;
		}

		$found        = array_fill_keys(self::keys(), array());
		self::$capped = array();
		$now          = time();

		$candidates = self::online_candidates($now);
		if (count($candidates) >= self::$limit) {
			foreach (array( self::UNPAID_DEBT, self::COMPLETED_UNPAID, self::OVERDUE_HOLD, self::TRANSFER_PENDING, self::MANUAL_UNPAID, self::RECORDS ) as $key) {
				self::$capped[ $key ] = true;
			}
		}
		// One query for the meta every candidate is first looked at by.
		update_meta_cache('post', $candidates);

		foreach ($candidates as $booking_id) {
			$key = self::classify($booking_id, $now);
			if (null === $key) {
				continue;
			}
			$found[ $key ][] = $booking_id;
			if (self::UNPAID_DEBT === $key && Status::COMPLETED === Status::get($booking_id)) {
				$found[ self::COMPLETED_UNPAID ][] = $booking_id;
			}
		}

		$found[ self::PARKED ]        = self::parked();
		$found[ self::REFUND_REVIEW ] = self::in_refund_review();
		$found[ self::BEFORE_ONLINE ] = self::before_online();

		self::$findings = $found;

		return $found;
	}

	public static function count(string $key): int
	{
		if (self::PARKED === $key) {
			// The live figure, not capped by the scan.
			return LatePayment::pending_count();
		}
		if (self::REFUND_REVIEW === $key) {
			return self::review_count();
		}

		return count(self::findings()[ $key ] ?? array());
	}

	/**
	 * The count as shown: "200+" when the scan behind it stopped at its limit
	 * and more bookings may be waiting.
	 */
	public static function count_label(string $key): string
	{
		$count = self::count($key);
		self::findings();
		$more = self::PARKED !== $key && self::REFUND_REVIEW !== $key && isset(self::$capped[ $key ]);

		return number_format_i18n($count) . ( $more ? '+' : '' );
	}

	/**
	 * Which notice one online booking belongs to; null for none. The cheap
	 * meta checks come first; the orders are read only for a booking those
	 * checks have not ruled out.
	 */
	private static function classify(int $booking_id, int $now): ?string
	{
		$status = Status::get($booking_id);

		if (in_array($status, self::HANDED_OVER, true)) {
			if (RemainingPaymentHandler::online_due_minor($booking_id) <= 0) {
				return null;
			}

			return self::unreadable($booking_id) ? self::RECORDS : self::UNPAID_DEBT;
		}

		if (RemainingHold::is_held($booking_id)) {
			if (RemainingHold::CAUSE_RECORDS === RemainingHold::cause($booking_id)) {
				return self::RECORDS;
			}
			$until = RemainingHold::free_cancel_until($booking_id);
			if (null === $until || $until >= $now || RemainingPaymentHandler::online_due_minor($booking_id) <= 0) {
				return null;
			}

			return self::unreadable($booking_id) ? self::RECORDS : self::OVERDUE_HOLD;
		}

		if ('manual' === (string) get_post_meta($booking_id, '_mhmrentiva_booking_type', true)
			&& 'paid' !== (string) get_post_meta($booking_id, '_mhmrentiva_payment_status', true)) {
			if (self::unreadable($booking_id)) {
				return self::RECORDS;
			}
			if (0 === PaymentState::forBookingCached($booking_id)->paidThroughOrders()) {
				return self::MANUAL_UNPAID;
			}
		}

		$deadline = RemainingSchedule::deadline_ts($booking_id);
		if (null === $deadline || $deadline > $now) {
			return null;
		}

		try {
			$verdict = RemainingSchedule::verdict($booking_id);
		} catch (\Throwable $e) {
			return null;
		}

		switch ($verdict) {
			case RemainingSchedule::DEFER:
				return self::TRANSFER_PENDING;
			case RemainingSchedule::CANCEL:
				// The expiry runs at the deadline; only one it has missed for
				// a while is a debt for a person.
				return $deadline + self::EXPIRY_GRACE <= $now ? self::UNPAID_DEBT : null;
			case RemainingSchedule::RECORDS:
				return self::RECORDS;
			case RemainingSchedule::SKIP:
				// Its deposit came back in full while the booking stayed open:
				// it owes its whole total again, the expiry has nothing paid to
				// keep, and no first-payment deadline acts on it any more.
				return self::deposit_refunded_in_full($booking_id) ? self::UNPAID_DEBT : null;
			default:
				return null;
		}
	}

	/** Paid through an order once, all of it refunded, the total owed again. */
	private static function deposit_refunded_in_full(int $booking_id): bool
	{
		$state = PaymentState::forBookingCached($booking_id);

		return array() !== $state->orders()
			&& $state->refunded() > 0
			&& $state->paidThroughOrders() <= 0
			&& RemainingPaymentHandler::online_due_minor($booking_id) > 0;
	}

	/** Paid in a shared order or in more than one currency. */
	private static function unreadable(int $booking_id): bool
	{
		$state = PaymentState::forBookingCached($booking_id);

		return $state->isUnattributable() || $state->isMixedCurrency();
	}

	/**
	 * Online bookings that can be due now: handed over with a remainder on
	 * record, or before the hand-over and past their deadline, held, or
	 * entered by hand and not marked paid. A booking whose deadline is still
	 * ahead is not read at all. Newest first, at most the scan limit.
	 *
	 * @return list<int>
	 */
	private static function online_candidates(int $now): array
	{
		global $wpdb;

		// The deadline is stored as GMT 'Y-m-d H:i:s' and compared as a
		// string, which reads the same on MySQL and MariaDB.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live figures for a decision; bounded.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} pol ON pol.post_id = p.ID AND pol.meta_key = %s AND pol.meta_value = %s
				INNER JOIN {$wpdb->postmeta} st ON st.post_id = p.ID AND st.meta_key = %s
				LEFT JOIN {$wpdb->postmeta} ra ON ra.post_id = p.ID AND ra.meta_key = %s
				LEFT JOIN {$wpdb->postmeta} dl ON dl.post_id = p.ID AND dl.meta_key = %s
				LEFT JOIN {$wpdb->postmeta} hd ON hd.post_id = p.ID AND hd.meta_key = %s
				LEFT JOIN {$wpdb->postmeta} bt ON bt.post_id = p.ID AND bt.meta_key = %s
				LEFT JOIN {$wpdb->postmeta} ps ON ps.post_id = p.ID AND ps.meta_key = %s
				WHERE p.post_type = %s AND p.post_status NOT IN ('trash', 'auto-draft')
				AND (
					( st.meta_value IN (%s, %s) AND ( ra.meta_id IS NULL OR CAST(ra.meta_value AS DECIMAL(20,4)) > 0 ) )
					OR ( st.meta_value IN (%s, %s) AND (
						( dl.meta_value IS NOT NULL AND dl.meta_value <> '' AND dl.meta_value <= %s )
						OR ( hd.meta_value IS NOT NULL AND hd.meta_value <> '' )
						OR ( bt.meta_value = %s AND ( ps.meta_value IS NULL OR ps.meta_value <> %s ) )
					) )
				)
				ORDER BY p.ID DESC
				LIMIT %d",
				RemainingPolicy::BOOKING_META,
				RemainingPolicy::ONLINE,
				'_mhmrentiva_status',
				'_mhmrentiva_remaining_amount',
				RemainingFreeze::DEADLINE_META,
				RemainingHold::HOLD_META,
				'_mhmrentiva_booking_type',
				'_mhmrentiva_payment_status',
				'mhmrentiva_booking',
				Status::IN_PROGRESS,
				Status::COMPLETED,
				Status::PENDING,
				Status::CONFIRMED,
				gmdate('Y-m-d H:i:s', $now),
				'manual',
				'paid',
				self::$limit
			)
		);

		return array_values(array_map('intval', (array) $ids));
	}

	/**
	 * Bookings with a late payment waiting for the site.
	 *
	 * @return list<int>
	 */
	private static function parked(): array
	{
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Same rows LatePayment::pending_count() counts; bounded.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT pm.post_id FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type = %s
				WHERE pm.meta_key = %s AND pm.meta_value <> '' AND pm.meta_value <> '0'
				ORDER BY pm.post_id DESC
				LIMIT %d",
				'mhmrentiva_booking',
				LatePayment::META,
				self::$limit
			)
		);

		$ids = array_values(array_map('intval', (array) $ids));
		if (count($ids) >= self::$limit) {
			self::$capped[ self::PARKED ] = true;
		}

		return $ids;
	}

	/**
	 * Bookings waiting for a refund review, newest first; trashed ones are
	 * not shown.
	 *
	 * @return list<int>
	 */
	private static function in_refund_review(): array
	{
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Same rows review_count() counts; bounded.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT pm.post_id FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type = %s AND p.post_status <> 'trash'
				WHERE pm.meta_key = %s AND pm.meta_value = %s
				ORDER BY pm.post_id DESC
				LIMIT %d",
				'mhmrentiva_booking',
				\MHMRentiva\Admin\Payment\Core\RefundStatus::META_KEY,
				\MHMRentiva\Admin\Payment\Core\RefundStatus::NEEDS_REVIEW,
				self::$limit
			)
		);

		return array_values(array_map('intval', (array) $ids));
	}

	/**
	 * How many bookings wait for a refund review: one COUNT, kept for a
	 * minute and dropped on every refund status write.
	 */
	private static function review_count(): int
	{
		if (null !== self::$review_count) {
			return self::$review_count;
		}

		$cached = get_transient(self::REVIEW_COUNT_TRANSIENT);
		if (false !== $cached) {
			self::$review_count = (int) $cached;

			return self::$review_count;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A short-lived transient above; the count must follow every review.
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT pm.post_id) FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type = %s AND p.post_status <> 'trash'
				WHERE pm.meta_key = %s AND pm.meta_value = %s",
				'mhmrentiva_booking',
				\MHMRentiva\Admin\Payment\Core\RefundStatus::META_KEY,
				\MHMRentiva\Admin\Payment\Core\RefundStatus::NEEDS_REVIEW
			)
		);

		set_transient(self::REVIEW_COUNT_TRANSIENT, $count, MINUTE_IN_SECONDS);
		self::$review_count = $count;

		return $count;
	}

	/**
	 * Open bookings made before their vehicle's remainder became payable
	 * online, with a remainder still to collect. They keep the old flow.
	 *
	 * @return list<int>
	 */
	private static function before_online(): array
	{
		global $wpdb;

		// The vehicles first, so the bookings read are only those whose
		// vehicle now collects the remainder online.
		$from = "FROM {$wpdb->posts} p
			INNER JOIN {$wpdb->postmeta} st ON st.post_id = p.ID AND st.meta_key = %s AND st.meta_value IN (%s, %s)
			INNER JOIN {$wpdb->postmeta} ra ON ra.post_id = p.ID AND ra.meta_key = %s
			INNER JOIN {$wpdb->postmeta} veh ON veh.post_id = p.ID AND veh.meta_key = %s
			LEFT JOIN {$wpdb->postmeta} pol ON pol.post_id = p.ID AND pol.meta_key = %s
			WHERE p.post_type = %s AND p.post_status NOT IN ('trash', 'auto-draft')
			AND pol.meta_id IS NULL
			AND CAST(ra.meta_value AS DECIMAL(20,4)) > 0";
		$args = array( '_mhmrentiva_status', Status::PENDING, Status::CONFIRMED, '_mhmrentiva_remaining_amount', '_mhmrentiva_vehicle_id', RemainingPolicy::BOOKING_META, 'mhmrentiva_booking' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Live figures for a decision; bounded; $from holds only table names and placeholders.
		$vehicles = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT veh.meta_value {$from} LIMIT %d", array_merge($args, array( 5 * self::$limit ))));

		$online = array();
		foreach ( (array) $vehicles as $vehicle_id) {
			$vehicle_id = (int) $vehicle_id;
			if ($vehicle_id > 0 && RemainingPolicy::ONLINE === RemainingPolicy::for_vehicle($vehicle_id)) {
				$online[] = (string) $vehicle_id;
			}
		}
		if (array() === $online) {
			return array();
		}

		$in = implode(', ', array_fill(0, count($online), '%s'));
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Live figures for a decision; bounded; $from and $in hold only table names and placeholders.
		$ids = $wpdb->get_col($wpdb->prepare("SELECT p.ID {$from} AND veh.meta_value IN ({$in}) ORDER BY p.ID DESC LIMIT %d", array_merge($args, $online, array( self::$limit ))));
		$ids = array_values(array_map('intval', (array) $ids));
		if (count($ids) >= self::$limit) {
			self::$capped[ self::BEFORE_ONLINE ] = true;
		}

		return $ids;
	}

	/**
	 * The notice text for a key and a count; '' for a key with no notice.
	 */
	public static function message(string $key, int $count, ?string $shown = null): string
	{
		$n = $shown ?? number_format_i18n($count);

		switch ($key) {
			case self::UNPAID_DEBT:
				/* translators: %s: number of bookings. */
				return sprintf(_n('%s booking with an online remainder still owes money although its vehicle was handed over or its payment deadline passed. Send the customer a payment link from the booking.', '%s bookings with an online remainder still owe money although their vehicle was handed over or their payment deadline passed. Send each customer a payment link from the booking.', $count, 'mhm-rentiva'), $n);
			case self::OVERDUE_HOLD:
				/* translators: %s: number of bookings. */
				return sprintf(_n('%s booking on hold is still unpaid after the 24 hours its customer was given. The site does not cancel it on its own: use "Cancel without refund" on the booking or send a payment link.', '%s bookings on hold are still unpaid after the 24 hours their customers were given. The site does not cancel them on its own: use "Cancel without refund" on each booking or send a payment link.', $count, 'mhm-rentiva'), $n);
			case self::PARKED:
				/* translators: %s: number of bookings. */
				return sprintf(_n('%s payment arrived after its booking was cancelled and is waiting for you: refund it or reopen the booking.', '%s payments arrived after their bookings were cancelled and are waiting for you: refund each one or reopen its booking.', $count, 'mhm-rentiva'), $n);
			case self::REFUND_REVIEW:
				/* translators: %s: number of bookings. */
				return sprintf(_n('%s booking is waiting for a refund review: it holds paid money that needs your decision. Refund it, or close the review with "No refund is due".', '%s bookings are waiting for a refund review: they hold paid money that needs your decision. Refund each one, or close its review with "No refund is due".', $count, 'mhm-rentiva'), $n);
			case self::TRANSFER_PENDING:
				/* translators: %s: number of bookings. */
				return sprintf(_n('%s booking has a bank transfer for its remainder waiting although the payment deadline has passed. It is not cancelled automatically: confirm the transfer in WooCommerce or use "Cancel without refund" on the booking.', '%s bookings have a bank transfer for their remainder waiting although the payment deadline has passed. They are not cancelled automatically: confirm each transfer in WooCommerce or use "Cancel without refund" on the booking.', $count, 'mhm-rentiva'), $n);
			case self::MANUAL_UNPAID:
				/* translators: %s: number of bookings. */
				return sprintf(_n('%s booking entered by hand on a vehicle whose remainder is paid online has not been paid. Send the customer the payment link, or cancel the booking.', '%s bookings entered by hand on vehicles whose remainder is paid online have not been paid. Send each customer the payment link, or cancel the booking.', $count, 'mhm-rentiva'), $n);
			case self::BEFORE_ONLINE:
				/* translators: %s: number of bookings. */
				return sprintf(_n('%s open booking made before the remainder became payable online still has a remainder to collect. It keeps the old flow, paid at pickup; the remainder is recorded in full only when it is paid through a payment link.', '%s open bookings made before the remainder became payable online still have a remainder to collect. They keep the old flow, paid at pickup; a remainder is recorded in full only when it is paid through a payment link.', $count, 'mhm-rentiva'), $n);
			case self::RECORDS:
				/* translators: %s: number of bookings. */
				return sprintf(_n('%s booking with an online remainder cannot be settled automatically: it was paid in an order with other items or in more than one currency. It is never cancelled automatically and its refund is not made automatically; settle it in WooCommerce.', '%s bookings with an online remainder cannot be settled automatically: they were paid in orders with other items or in more than one currency. They are never cancelled automatically and their refunds are not made automatically; settle them in WooCommerce.', $count, 'mhm-rentiva'), $n);
			default:
				return '';
		}
	}

	public static function chip_label(): string
	{
		return __('Completed, not paid', 'mhm-rentiva');
	}

	public static function list_url(string $key): string
	{
		return add_query_arg(self::FILTER_VAR, $key, admin_url('edit.php?post_type=mhmrentiva_booking'));
	}

	private static function on_notice_screen(): bool
	{
		if (! function_exists('get_current_screen')) {
			return false;
		}
		$screen = get_current_screen();

		return $screen instanceof \WP_Screen && in_array($screen->id, self::SCREENS, true);
	}

	/**
	 * `admin_notices`: one notice per finding, with its count and a link.
	 */
	public static function render(): void
	{
		if (! self::on_notice_screen() || ! self::user_may_see()) {
			return;
		}

		foreach (self::keys() as $key) {
			if (self::COMPLETED_UNPAID === $key) {
				// Part of the unpaid debt; it has its chip on the list.
				continue;
			}
			$count = self::count($key);
			if ($count <= 0) {
				continue;
			}

			printf(
				'<div class="notice notice-%1$s mhm-remaining-notice"><p>%2$s <a href="%3$s">%4$s</a></p></div>',
				self::RECORDS === $key ? 'error' : 'warning',
				esc_html(self::message($key, $count, self::count_label($key))),
				esc_url(self::list_url($key)),
				esc_html__('Show these bookings', 'mhm-rentiva')
			);
		}
	}

	/**
	 * The "Completed, not paid" chip with its counter, inside the booking
	 * list's chip strip. Shown when a booking is in it or the filter is on.
	 */
	public static function render_chip(string $base): void
	{
		if (! self::user_may_see()) {
			return;
		}

		$active = self::COMPLETED_UNPAID === self::active_filter();
		$count  = self::count(self::COMPLETED_UNPAID);
		if (0 === $count && ! $active) {
			return;
		}

		printf(
			'<a class="rv-bkl-chip%s" href="%s">%s <span class="rv-bkl-chip__count">%s</span></a>',
			$active ? ' is-active' : '',
			esc_url(add_query_arg(self::FILTER_VAR, self::COMPLETED_UNPAID, $base)),
			esc_html(self::chip_label()),
			esc_html(self::count_label(self::COMPLETED_UNPAID))
		);
	}

	/** The filter the list is showing; '' for none. */
	public static function active_filter(): string
	{
		return self::filter_key(get_query_var(self::FILTER_VAR, ''));
	}

	/** @param mixed $value */
	private static function filter_key($value): string
	{
		if (! is_string($value)) {
			return '';
		}
		$value = sanitize_key($value);

		return in_array($value, self::keys(), true) ? $value : '';
	}

	/**
	 * `pre_get_posts`: the booking list narrowed to one finding. Runs after
	 * the status and payment filters and narrows their set.
	 */
	public static function apply_filter(\WP_Query $q): void
	{
		if (! is_admin() || ! $q->is_main_query() || 'mhmrentiva_booking' !== ( $q->get('post_type') ?? '' )) {
			return;
		}
		$key = self::filter_key($q->get(self::FILTER_VAR));
		if ('' === $key || ! self::user_may_see()) {
			return;
		}

		// Their counters count every waiting booking, so the list matches on
		// the meta itself rather than on the scan's newest few IDs.
		$clause = self::meta_clause($key);
		if (null !== $clause) {
			$existing = $q->get('meta_query');
			$combined = array( $clause );
			if (is_array($existing) && array() !== $existing) {
				$combined = array(
					'relation' => 'AND',
					$existing,
					$clause,
				);
			}
			$q->set('meta_query', $combined);

			return;
		}

		$ids     = self::findings()[ $key ];
		$current = array_map('intval', (array) $q->get('post__in'));
		$current = array_values(array_filter($current));
		if (array() !== $current) {
			$ids = array_values(array_intersect($ids, $current));
		}

		// An empty post__in means "no restriction"; array( 0 ) lists nothing.
		$q->set('post__in', array() !== $ids ? $ids : array( 0 ));
	}

	/**
	 * The meta condition behind a live-counted finding: the same rows
	 * review_count() and LatePayment::pending_count() count. Null for the
	 * scanned findings.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function meta_clause(string $key): ?array
	{
		if (self::REFUND_REVIEW === $key) {
			return array(
				'key'   => \MHMRentiva\Admin\Payment\Core\RefundStatus::META_KEY,
				'value' => \MHMRentiva\Admin\Payment\Core\RefundStatus::NEEDS_REVIEW,
			);
		}
		if (self::PARKED === $key) {
			return array(
				'key'     => LatePayment::META,
				'value'   => array( '', '0' ),
				'compare' => 'NOT IN',
			);
		}

		return null;
	}

	/**
	 * @internal Tests only: a smaller scan limit.
	 */
	public static function set_scan_limit(int $limit): void
	{
		self::$limit    = max(1, $limit);
		self::$findings = null;
	}

	/**
	 * @internal Tests only.
	 */
	public static function reset(): void
	{
		self::$findings     = null;
		self::$capped       = array();
		self::$limit        = self::SCAN_LIMIT;
		self::$review_count = null;
		delete_transient(self::REVIEW_COUNT_TRANSIENT);
		PaymentState::flushCache();
	}
}
