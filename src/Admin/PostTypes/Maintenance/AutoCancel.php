<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\PostTypes\Maintenance;

if (! defined('ABSPATH')) {
	exit;
}



use MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger;
use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Payment\Core\RefundReview;
use MHMRentiva\Admin\Payment\Core\RefundStatus;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\RequestExpiry;
use MHMRentiva\Admin\Payment\Pickup\RequestOrder;
use MHMRentiva\Admin\Payment\WooCommerce\SharedUnpaidOrder;
use WP_Query;
use Exception;



final class AutoCancel {



	public const EVENT    = 'mhmrentiva_auto_cancel_event';
	public const SCHEDULE = 'mhmrentiva_5min'; // Changed to 5min to match DatabaseInitialization

	/**
	 * Payment statuses that disqualify a booking from the past-pickup sweep.
	 *
	 * This one stays a DENYLIST, deliberately, and the asymmetry with the
	 * booking-status allowlist next to it is the point. The difference is not
	 * that one key is more exposed than the other -- both are plain post meta
	 * and nothing in this plugin filters either. The difference is that one
	 * key has an enumerated set to derive from and this one does not.
	 * `_mhmrentiva_status` has `Status::allowed()` and a transition matrix, so
	 * an allowlist can be computed and will follow the matrix on its own (see
	 * selectable_status_values() below). `_mhmrentiva_payment_status` has no
	 * enumeration at all: no constant lists its values, no filter publishes
	 * them, and the writers scattered through src/ spell five between them
	 * (`paid`, `pending`, `refunded`, `partially_refunded`, `cancelled`) while
	 * the queries already read two the writers never produce -- `completed` in
	 * the list below, and `pending_payment` in sweep #1. Any allowlist here
	 * could only be hand-maintained, and a hand-maintained allowlist on a
	 * destructive sweep fails the wrong way: a value nobody remembered to add
	 * disqualifies the booking forever and the sweep quietly shrinks. A
	 * hand-maintained denylist fails the other way -- an unnamed value is
	 * swept, which for the question this clause asks ("was this booking never
	 * paid?") is the sweep doing its job. The key is narrowed by
	 * naming an addition (`partially_refunded`), not by inverting the compare.
	 *
	 * `partially_refunded` is that addition: the operator refunded part of the
	 * money and deliberately kept the rest as a cancellation fee, which is a
	 * settled outcome, not "unpaid". Reading it as unpaid sent this sweep
	 * after a booking somebody had already dealt with by hand.
	 */
	private const SETTLED_PAYMENT_STATUSES = array( 'paid', 'completed', 'refunded', 'cancelled', 'partially_refunded' );

	public static function register(): void
	{
		// Add custom schedules - register immediately so it's available when wp_schedule_event is called
		// The filter is lazy-loaded, so it will be applied when wp_get_schedules() is called
		// Use priority 1 to ensure it's registered before other plugins
		add_filter('cron_schedules', array( self::class, 'schedules' ), 1);

		// Also ensure it's registered on plugins_loaded if not already
		if (! did_action('plugins_loaded')) {
			add_action(
				'plugins_loaded',
				function () {
					add_filter('cron_schedules', array( self::class, 'schedules' ), 1);
				},
				1
			);
		}

		// Schedule event if not scheduled
		add_action('init', array( self::class, 'maybe_schedule' ), 100);

		// Hook runner
		add_action(self::EVENT, array( self::class, 'run' ));
	}

	public static function schedules(array $schedules): array
	{
		if (! isset($schedules['mhmrentiva_5min'])) {
			$schedules['mhmrentiva_5min'] = array(
				'interval' => 300, // 5 min
				'display'  => __('Every 5 Minutes (MHM Rentiva)', 'mhm-rentiva'),
			);
		}

		if (! isset($schedules['mhmrentiva_15min'])) {
			$schedules['mhmrentiva_15min'] = array(
				'interval' => 900, // 15 min
				'display'  => __('Every 15 Minutes (MHM Rentiva)', 'mhm-rentiva'),
			);
		}

		return $schedules;
	}

	public static function maybe_schedule(): void
	{
		// Ensure schedule filter is applied before checking schedules
		add_filter('cron_schedules', array( self::class, 'schedules' ), 1);

		// Get schedules (this will trigger the filter)
		$schedules = wp_get_schedules();

		if (! isset($schedules[ self::SCHEDULE ])) {
			// Promoted from warning() to error() -- this
			// runs on every 'init' (priority 100), so if it ever fires for
			// real, the auto-cancel deadline sweep and the auto-complete
			// sweep never get scheduled at all, on every page load, with no
			// operator-visible sign why. warning() is dropped under the
			// default mhmrentiva_log_level of 'error'; the failure this
			// guards is worth more than that default.
			AdvancedLogger::error_linked(
				sprintf(
					/* translators: 1: the custom cron schedule slug that is missing, 2: the schedule slugs that ARE registered. */
					__( 'Custom schedule not found (schedule: %1$s, available: %2$s)', 'mhm-rentiva' ),
					self::SCHEDULE,
					implode( ', ', array_keys( $schedules ) )
				),
				0,
				array(
					'schedule'  => self::SCHEDULE,
					'available' => array_keys($schedules),
				)
			);
			return;
		}

		// If already scheduled, check if it's using the correct schedule
		$next_scheduled = wp_next_scheduled(self::EVENT);
		if ($next_scheduled) {
			// FIX: Check for timezone issue (UTC vs Local)
			// If the event is scheduled far in the future (> 10 mins), it's likely using Local Time (UTC+3)
			// WP-Cron runs on UTC, so this would delay execution by 3 hours.
			if ($next_scheduled > ( time() + 600 )) {
				// Left at warning() deliberately -- this is
				// a detected-and-corrected drift, not a failure (the very
				// next lines unschedule and let the code below reschedule
				// correctly), so dropping it under the default log level is
				// the right amount of silence for a self-healing branch.
				AdvancedLogger::warning('Timezone mismatch detected (Event > 10min in future). Unscheduling to fix.');
				wp_unschedule_event($next_scheduled, self::EVENT);
				$next_scheduled = false;
			} else {
				$current_schedule = wp_get_schedule(self::EVENT);
				// If schedule is wrong, unschedule and reschedule
				if ($current_schedule !== self::SCHEDULE) {
					wp_unschedule_event($next_scheduled, self::EVENT);
					$next_scheduled = false; // Force reschedule
				} else {
					// Verify the schedule is still valid
					$verify_schedule = wp_get_schedule(self::EVENT);
					if ($verify_schedule === self::SCHEDULE) {
						return; // Already scheduled correctly
					}
					// Schedule is invalid, unschedule it
					wp_unschedule_event($next_scheduled, self::EVENT);
					$next_scheduled = false;
				}
			}
		}

		// Double-check schedule exists before scheduling
		// Force filter application by calling wp_get_schedules() multiple times
		$schedules = wp_get_schedules();
		if (! isset($schedules[ self::SCHEDULE ])) {
			AdvancedLogger::error('Schedule not available when attempting to schedule event', array(
				'schedule'  => self::SCHEDULE,
				'available' => array_keys($schedules),
			));
			return;
		}

		// Verify schedule details
		$schedule_info = $schedules[ self::SCHEDULE ];
		if (! isset($schedule_info['interval']) || $schedule_info['interval'] !== 300) {
			AdvancedLogger::error('Schedule has incorrect interval', array(
				'schedule' => self::SCHEDULE,
				'interval' => $schedule_info['interval'] ?? 'missing',
			));
			return;
		}

		self::schedule_event();
	}

	/**
	 * Is the payment-deadline sweep switched on?
	 */
	private static function enabled(): bool
	{
		return (string) \MHMRentiva\Admin\Settings\Core\SettingsCore::get('mhmrentiva_booking_auto_cancel_enabled', '0') === '1';
	}

	/**
	 * The Booking Management payment deadline, in minutes (at least 5).
	 */
	private static function deadline_minutes(): int
	{
		return \MHMRentiva\Admin\Payment\Core\PaymentDeadline::general_minutes();
	}

	/**
	 * When run() cancels this booking if it is still unpaid: the moment it
	 * was made plus the payment deadline -- the same rule the sweep's query
	 * applies. Null when the sweep is off or the booking is not one it
	 * selects (anything but pending / pending, parked for a refund review or
	 * past it, or entered by hand as offline).
	 *
	 * A rental request (pay at pickup) lapses whether or not the sweep is on,
	 * at its stored deadline and only while it waits for an answer.
	 *
	 * @return int|null Unix timestamp.
	 */
	public static function payment_deadline(int $booking_id): ?int
	{
		if (PayAtPickup::is_marked($booking_id)) {
			$stored = (string) get_post_meta($booking_id, '_mhmrentiva_payment_deadline', true);
			$at     = '' === $stored ? false : strtotime($stored . ' UTC');
			$waits  = Status::PENDING === (string) get_post_meta($booking_id, '_mhmrentiva_status', true) && ! PayAtPickup::is_collected($booking_id);

			return $waits && false !== $at && $at > 0 ? $at : null;
		}
		if (! self::enabled()) {
			return null;
		}
		$post = get_post($booking_id);
		if (! $post instanceof \WP_Post || 'mhmrentiva_booking' !== $post->post_type) {
			return null;
		}
		$unpaid = array( 'pending', 'pending_payment' );
		if (! in_array( (string) get_post_meta($booking_id, '_mhmrentiva_status', true), $unpaid, true)
			|| ! in_array( (string) get_post_meta($booking_id, '_mhmrentiva_payment_status', true), $unpaid, true)) {
			return null;
		}
		// not_parked_for_review(): a booking a human owns is never swept.
		$refund = (string) get_post_meta($booking_id, RefundStatus::META_KEY, true);
		if ('' !== $refund && in_array($refund, self::parked_refund_statuses(), true)) {
			return null;
		}
		if ('admin_manual' === (string) get_post_meta($booking_id, '_mhmrentiva_created_via', true)
			&& 'offline' === (string) get_post_meta($booking_id, '_mhmrentiva_payment_method', true)) {
			return null;
		}
		// The stored deadline first -- the one availability, the e-mails and
		// the payment confirmation read; the creation rule only without one.
		$stored = (string) get_post_meta($booking_id, '_mhmrentiva_payment_deadline', true);
		if ('' !== $stored) {
			$at = strtotime($stored . ' UTC');
			if (false !== $at && $at > 0) {
				return $at;
			}
		}

		$made = strtotime($post->post_date_gmt . ' UTC');
		if (false === $made || $made <= 0) {
			return null;
		}

		return $made + self::deadline_minutes() * MINUTE_IN_SECONDS;
	}

	public static function run(): void
	{
		// Not a matter of the setting below: the customer was promised an answer
		// by then, and the vehicle is free from that moment on. Orders that were
		// paid come first, so that no request is closed over its payment.
		RequestOrder::catch_up();
		RequestExpiry::sweep();

		if (! self::enabled()) {
			return;
		}

		$minutes = self::deadline_minutes();
		$limit   = 50;

		// The booking's stored deadline decides, the same moment availability
		// lets go of the vehicle (BookingConflicts' PAYMENT_SQL). Two queries,
		// not one: a NOT EXISTS clause turns every join of its query into a
		// LEFT JOIN (see not_parked_for_review()), and the deadline clauses
		// must keep rows without a deadline out of the first one.
		$by_deadline = self::select(
			array(
				'post_type'      => 'mhmrentiva_booking',
				'post_status'    => 'any',
				'fields'         => 'ids',
				'posts_per_page' => $limit,
				'no_found_rows'  => true,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded batch, every five minutes.
					'relation' => 'AND',
					self::unpaid_pair(),
					array(
						'key'     => '_mhmrentiva_payment_deadline',
						'value'   => '',
						'compare' => '!=',
					),
					// GMT text compared as text: a deadline at or before now.
					// An empty value is excluded above -- as text it sorts
					// before every date.
					array(
						'key'     => '_mhmrentiva_payment_deadline',
						'value'   => gmdate('Y-m-d H:i:s'),
						'compare' => '<=',
						'type'    => 'CHAR',
					),
					self::not_parked_for_review(),
					self::not_a_hand_entered_offline_booking(),
				),
			)
		);

		// Bookings without a stored deadline keep the creation rule.
		$by_creation = self::select(
			array(
				'post_type'      => 'mhmrentiva_booking',
				'post_status'    => 'any',
				'fields'         => 'ids',
				'posts_per_page' => $limit,
				'no_found_rows'  => true,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'date_query'     => array(
					array(
						'column'    => 'post_date',
						// Older than this site-local time.
						'before'    => wp_date('Y-m-d H:i:s', time() - ( $minutes * 60 )),
						'inclusive' => true,
					),
				),
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded batch, every five minutes.
					'relation' => 'AND',
					self::unpaid_pair(),
					array(
						'relation' => 'OR',
						array(
							'key'     => '_mhmrentiva_payment_deadline',
							'compare' => 'NOT EXISTS',
						),
						array(
							'key'     => '_mhmrentiva_payment_deadline',
							'value'   => '',
							'compare' => '=',
						),
					),
					self::not_parked_for_review(),
					self::not_a_hand_entered_offline_booking(),
				),
			)
		);

		$due = array_slice(
			array_values(array_unique(array_map('intval', array_merge( (array) $by_deadline->posts, (array) $by_creation->posts)))),
			0,
			$limit
		);
		foreach ($due as $bid) {
			$window = (int) get_post_meta($bid, \MHMRentiva\Admin\Payment\Core\PaymentDeadline::WINDOW_META, true);
			self::cancel_booking_with_orders(
				$bid,
				'Payment deadline expired (' . ( $window > 0 ? $window : $minutes ) . ' minutes)'
			);
		}
		wp_reset_postdata();

		// No early return here. The past-pickup sweep below exists for the
		// bookings THIS query misses, so gating it on this query having found
		// something made the fallback reachable only when there was nothing to
		// fall back from -- and cron takes exactly this path (self::EVENT is
		// wired to run(), :81). Measured 2026-08-23: a booking past its pickup
		// date was swept only when some unrelated booking happened to be past
		// its payment deadline in the same tick.

		// Second sweep: bookings whose pickup_date is already in the past but
		// were never paid. These escape the deadline-based sweep when the
		// payment_deadline_minutes setting was changed, when meta keys were
		// missing on legacy bookings, or when cron was offline at the time.
		self::sweep_past_pickup_unpaid();
	}

	/**
	 * Sweep bookings whose pickup_date is in the past but payment_status is
	 * still pending. Idempotent — re-running is safe.
	 *
	 * @param int $limit Maximum bookings to process per run.
	 * @return int Number of bookings cancelled in this sweep.
	 */
	private static function sweep_past_pickup_unpaid( int $limit = 50 ): int {
		$today = wp_date( 'Y-m-d' );
		$q     = self::select(array(
			'post_type'      => 'mhmrentiva_booking',
			'post_status'    => 'any',
			'fields'         => 'ids',
			'posts_per_page' => $limit,
			'no_found_rows'  => true,
			'meta_query'     => array(
				'relation' => 'AND',
				array(
					'key'     => '_mhmrentiva_pickup_date',
					'value'   => $today,
					'compare' => '<',
					'type'    => 'DATE',
				),
				array(
					'key'     => '_mhmrentiva_payment_status',
					// Denylist on purpose; see SETTLED_PAYMENT_STATUSES for why
					// this key and the one below take opposite compares.
					'value'   => self::SETTLED_PAYMENT_STATUSES,
					'compare' => 'NOT IN',
				),
				array(
					'key'     => '_mhmrentiva_status',
					// Allowlist, derived rather than written out;
					// selectable_status_values() carries the reasoning and is
					// the only place the set is decided.
					'value'   => self::selectable_status_values(),
					'compare' => 'IN',
				),
				self::not_parked_for_review(),
				self::not_a_hand_entered_offline_booking(),
			),
		));

		$count = 0;
		foreach ( $q->posts as $bid ) {
			self::cancel_booking_with_orders( (int) $bid, 'Pickup date passed without payment' );
			++$count;
		}
		wp_reset_postdata();
		return $count;
	}

	/**
	 * The booking statuses the past-pickup sweep is allowed to select.
	 *
	 * Derived from the transition matrix, never written out. This sweep's
	 * only outcome is `Status::update_status( $bid, CANCELLED )`, so the set
	 * of statuses worth selecting is exactly the set with a CANCELLED edge,
	 * and `Status::can_transition()` already decides that.
	 *
	 * The reason to derive it is that the hand-written form drifted once and
	 * nothing stopped it drifting again. Two generations of that form, both
	 * measured. The first was `NOT IN ('cancelled','refunded')`, and it was
	 * the drifted one: it did not name `completed`, so a completed booking was
	 * selected and refused on every tick, and the refusal logs at warning
	 * level, which the default `mhmrentiva_log_level` of 'error' drops -- a
	 * silent loop. The second added `completed` and was correct, and it is the
	 * one this method replaces; the drift is not what it is being replaced
	 * for. What it is being replaced for is what getting there cost: somebody
	 * had to notice, by hand, and the corrected set then had to be spelled out
	 * a second time in a comment beside the query. Deriving it means an edge
	 * cannot be added to or taken out of the matrix without this query
	 * following.
	 *
	 * An ALLOWLIST: the booking status selection is limited to those with a
	 * CANCELLED edge. The consequence is deliberate: a booking
	 * whose `_mhmrentiva_status` holds a value this plugin does not recognise
	 * is no longer swept. A denylist read every unknown value as "safe to
	 * cancel", and the damage was not hypothetical -- `Status::get()` coerces
	 * an unrecognised value to PENDING, PENDING has a CANCELLED edge, so the
	 * sweep cancelled the booking and overwrote the one record of the state
	 * nobody could read. A destructive unattended job does not get to act on
	 * a booking it cannot describe. The write end of that hole was closed in
	 * 6.1.2 -- `ajax_create_booking` now refuses a status its own screen does
	 * not offer, instead of storing whatever arrived -- but this clause stays:
	 * it is the read end, it defends against writers that predate the guard
	 * and against rows already carrying an unreadable value, and a destructive
	 * unattended job should not depend on every writer being correct.
	 *
	 * "Cannot describe" is the whole of it, and it is narrower than "is not in
	 * this list": an EMPTY value is one the plugin describes perfectly well.
	 * selectable_status_values() is where that distinction is applied -- this
	 * method stays the matrix question and nothing else.
	 *
	 * @return array<int, string>
	 */
	private static function cancellable_statuses(): array {
		return array_values(
			array_filter(
				Status::allowed(),
				static fn ( string $status ): bool => Status::can_transition( $status, Status::CANCELLED )
			)
		);
	}

	/**
	 * The `_mhmrentiva_status` meta VALUES the past-pickup sweep may select on.
	 *
	 * Its sibling cancellable_statuses() answers a question about the matrix:
	 * which statuses have a CANCELLED edge. This one answers a question about
	 * storage: which stored values resolve to one of those statuses. They are
	 * not the same set, because `''` is a value this key really holds and it
	 * is not a status at all; it is the absence of one.
	 *
	 * Every canonical reader in this plugin resolves that absence to PENDING.
	 * `Status::get()` returns PENDING for anything outside `Status::allowed()`
	 * (Status.php:39), `DashboardService::get_status_breakdown()` buckets it
	 * with `COALESCE(NULLIF(pm.meta_value, ''), 'pending')` and its comment
	 * warns about exactly this trap, and `BookingColumns` filters on the same
	 * priority. Dropping `''` here would make this the one place in the plugin
	 * that reads the key differently from the rest of it, and it would leave
	 * such a booking with no sweep at all: sweep #1's own `_mhmrentiva_status`
	 * clause is `IN ('pending','pending_payment')`, which does not match an
	 * empty value either.
	 *
	 * So the empty value is included exactly when the status it resolves to is
	 * included: take PENDING's CANCELLED edge out of the matrix and this drops
	 * out with it, no edit needed. The one thing not derived is WHICH status
	 * the fallback lands on -- `Status::get()` names PENDING in a literal and
	 * offers no accessor for it, so this restates the constant rather than
	 * inventing an accessor for one caller. `DashboardService` restates the
	 * same fallback in its COALESCE for the same reason; a third shape would
	 * be the worse answer.
	 *
	 * A flat IN list rather than an OR of two clauses, and that was measured
	 * on WP 7.1: both shapes produce the same five LEFT JOINs (core reuses the
	 * alias for same-key siblings under OR), but the OR shape restates
	 * `mt2.meta_key = '_mhmrentiva_status'` inside the OR group for no gain.
	 * One predicate is the smaller thing to read and the smaller thing to get
	 * wrong.
	 *
	 * @return array<int, string>
	 */
	private static function selectable_status_values(): array {
		$values = self::cancellable_statuses();

		// Status::get()'s fallback for an unrecognised or empty stored value.
		if ( in_array( Status::PENDING, $values, true ) ) {
			$values[] = '';
		}

		return $values;
	}

	/**
	 * The meta_query clause both sweeps use to skip bookings a human already
	 * owns.
	 *
	 * A park writes only `_mhmrentiva_refund_status`; the booking status and
	 * payment status stay exactly as they were, which is precisely what keeps
	 * both sweep queries selecting the booking on every following tick while
	 * somebody works on it. The transition matrix already
	 * makes the second visit harmless -- `needs_review -> needs_review`
	 * returns false, so no notification and no event -- but harmless is not
	 * the same as absent: a re-selection that cannot take the booking's refund
	 * lock logs an error every five minutes about a booking that is in exactly
	 * the state it should be in.
	 *
	 * NOT EXISTS is the first half of the OR, and the `!=` on its own would
	 * not do. Core builds a `!=` clause with an INNER JOIN whose ON condition
	 * is the post id and nothing else (class-wp-meta-query.php:609-611); the
	 * meta_key restriction is emitted into WHERE instead (:669-671), which
	 * lands it inside this group's OR. A booking that has never been through
	 * a refund flow therefore has no `_mhmrentiva_refund_status` row for that
	 * WHERE half to match, and the clause drops it -- which is nearly every
	 * booking, measured.
	 *
	 * The NOT EXISTS half also does something less obvious, worth naming
	 * before somebody "simplifies" it away: a single NOT EXISTS clause
	 * anywhere in a meta_query makes core rewrite EVERY INNER JOIN in that
	 * query to a LEFT JOIN (:374-378, core's own comment: "Otherwise posts
	 * with no metadata will be excluded"). Both sweeps still pin meta_key AND
	 * meta_value in WHERE for their other clauses, so a missing row still
	 * fails them and the selection is unchanged -- but the query being run is
	 * not the one the array on the page looks like.
	 *
	 * Core line anchors are against the RUNNING install, WordPress 7.1 in the
	 * dev container. The wp/ tree at the root of the dev stack is an older
	 * copy and these lines sit elsewhere in it.
	 *
	 * The key type is int|string because a meta_query clause group is exactly
	 * that shape: a string-keyed `relation` alongside numerically indexed
	 * sub-clauses.
	 *
	 * The second half was widened the second half from `!=
	 * needs_review` to `NOT IN (parked_refund_statuses())`. Measured: a
	 * booking this sweep excludes because it is `needs_review` can be closed
	 * by an operator to `not_required` (review_dismiss()) and
	 * fall right back into an ordinary unpaid, past-deadline selection on the
	 * very next tick -- `not_required` is a plain string to this clause, not
	 * a status the matrix still has an edge for. What happened next, also
	 * measured: cancel_booking_with_orders() finds the paid order again and
	 * tries `RefundStatus::transition( ..., NEEDS_REVIEW )`, but the matrix
	 * has no key for a terminal `$from` (matrix() above), so transition()
	 * returns false and the whole `if ( $moved )` block -- notification, log,
	 * event -- is skipped in total silence. The operator's decision and the
	 * sweep disagree forever, and nothing records either half.
	 *
	 * The fix is the same shape as cancellable_statuses(): stop excluding one
	 * literal and start excluding every status a human or a flow could only
	 * have reached by already closing the money question --
	 * RefundStatus::terminalStates(), which is derived from matrix() rather
	 * than written out here, so an edge added to or removed from the matrix
	 * cannot silently stop matching this clause. `needs_review` itself is
	 * added back in explicitly: it is NOT terminal (it has an edge, to
	 * PENDING and to NOT_REQUIRED), so terminalStates() alone would not cover
	 * the original case this clause exists for.
	 *
	 * The declared cost, stated once and not hidden: a booking whose
	 * refund_status is terminal, unpaid, and past its pickup date or payment
	 * deadline is no longer auto-cancelled by either sweep. A terminal
	 * refund_status only exists once a human or a flow has already closed
	 * that booking's money question -- and the operator is handed the
	 * cancel button for exactly this shape (review_cancel_and_refund()), so
	 * the booking is not stranded, only no longer unattended. See
	 * AutoCancelSweepSelectionTest for the negative control that pins this
	 * set and proves it is not larger than the four terminal states plus
	 * needs_review.
	 *
	 * @return array<int|string, string|array<string, string|array<int, string>>>
	 */
	private static function not_parked_for_review(): array {
		return array(
			'relation' => 'OR',
			array(
				'key'     => RefundStatus::META_KEY,
				'compare' => 'NOT EXISTS',
			),
			array(
				'key'     => RefundStatus::META_KEY,
				'value'   => self::parked_refund_statuses(),
				'compare' => 'NOT IN',
			),
		);
	}

	/**
	 * The booking and its payment both still waiting.
	 *
	 * @return array<int|string, string|array<string, string|array<int, string>>>
	 */
	private static function unpaid_pair(): array {
		return array(
			'relation' => 'AND',
			array(
				'key'     => '_mhmrentiva_payment_status',
				'value'   => array( 'pending', 'pending_payment' ),
				'compare' => 'IN',
			),
			array(
				'key'     => '_mhmrentiva_status',
				'value'   => array( 'pending', 'pending_payment' ),
				'compare' => 'IN',
			),
		);
	}

	/**
	 * The bookings a sweep selects, without the rental requests (pay at pickup):
	 * they are not late with a payment. The one that was not answered in time is
	 * RequestExpiry's; an approved one is paid when the vehicle is handed over,
	 * or later. An empty mark is no mark.
	 *
	 * Not a meta query clause: "not equal" would join every meta row of every
	 * booking once more, on each of these runs.
	 *
	 * @param array<string, mixed> $args
	 */
	private static function select(array $args): WP_Query {
		global $wpdb;

		$query   = new WP_Query();
		$exclude = static fn($where, $asked = null) => $asked === $query
			? $where . ' AND NOT ' . PayAtPickup::marked_sql($wpdb->posts . '.ID')
			: $where;
		add_filter('posts_where', $exclude, 10, 2);
		try {
			$query->query($args);
		} finally {
			remove_filter('posts_where', $exclude, 10);
		}

		return $query;
	}

	private static function not_a_hand_entered_offline_booking(): array {
		// A booking the operator entered by hand, to be paid outside the
		// site (cash or card at pickup, a transfer they check themselves),
		// has no payment the site waits for: no unattended sweep may cancel
		// it. Until 6.4.0 both did, and the customer was told the payment
		// window had expired (admin lens tour 2026-11-11, #8). A hand-entered
		// booking paid online keeps its deadline.
		return array(
			'relation' => 'OR',
			array(
				'key'     => '_mhmrentiva_created_via',
				'compare' => 'NOT EXISTS',
			),
			array(
				'key'     => '_mhmrentiva_created_via',
				'value'   => 'admin_manual',
				'compare' => '!=',
			),
			array(
				'key'     => '_mhmrentiva_payment_method',
				'value'   => 'offline',
				'compare' => '!=',
			),
		);
	}

	/**
	 * `_mhmrentiva_refund_status` values a human already owns: the one
	 * awaiting review, and every state that has no exit left at all.
	 *
	 * NEEDS_REVIEW is not itself terminal (matrix() gives it an edge to
	 * PENDING and to NOT_REQUIRED), so it is named here explicitly rather
	 * than folded into RefundStatus::terminalStates(); the terminal set is
	 * added, not enumerated, for the reasons on not_parked_for_review()
	 * above.
	 *
	 * @return array<int, string>
	 */
	private static function parked_refund_statuses(): array {
		return array_merge( array( RefundStatus::NEEDS_REVIEW ), RefundStatus::terminalStates() );
	}

	/**
	 * Centralised cancellation for a single booking: updates booking meta,
	 * sends notification email, cancels both linked WC orders (deposit +
	 * remaining), clears availability cache and fires the
	 * `mhmrentiva_booking_auto_cancelled` action.
	 *
	 * Used by both cron sweeps and backfill helpers so the cancellation
	 * side-effects stay identical.
	 *
	 * @param int    $bid    Booking post ID.
	 * @param string $reason Human-readable reason persisted on the booking.
	 */
	private static function cancel_booking_with_orders( int $bid, string $reason ): void {
		// Never a rental request, whatever another plugin made of the query (select()).
		if (PayAtPickup::is_marked($bid)) {
			return;
		}
		// Selected before another booking of the same run took their order down.
		if (Status::CANCELLED === Status::get($bid)) {
			return;
		}

		// Payment-history scope (PaymentView): a cron run has no user, so the
		// row reads "System".
		$scope = \MHMRentiva\Admin\Booking\Core\PaymentView::begin( $bid );
		try {
			// Lookup chain mirrors ReportRepository / RemainingPaymentHandler —
			// historical key drift left several aliases in production data.
			$wc_orders_to_cancel = array_filter(array(
				\MHMRentiva\Admin\Core\Utilities\BookingQueryHelper::resolve_wc_order_id($bid),
				(int) get_post_meta($bid, '_mhmrentiva_remaining_order_id', true),
			));

			// No unattended path moves money. A paid order inside the cancel
			// set is either a data inconsistency or a real refund obligation, and
			// neither may be settled by a sweep whose trigger can itself be a bug
			// (the on-hold chain was exactly that). Park it for a human instead.
			if (self::has_paid_order($wc_orders_to_cancel)) {
				// Silent on a refused transition: a booking already parked (or
				// decided) stays in the candidate set only if its meta pair says
				// pending/pending, and this sweep runs every five minutes -- a
				// logged refusal would be written again on every run. A refused
				// lock and a mail that could not be sent are still logged.
				RefundReview::park($bid, 'auto_cancel', false);

				return;
			}

			// One cancellation, one customer e-mail. With the "Auto Cancel
			// Email" switched on, that e-mail (sent below) is the customer's
			// notice, so the status change must not also send the generic
			// `booking_cancelled` one; with it off, the status change's
			// `booking_cancelled` notice is the only one.
			$transition = static fn(): bool => Status::update_status($bid, Status::CANCELLED, 0);

			// The order it shares goes as a whole only when every other booking
			// on it is due too; decided before the status change, which would
			// take the line off (SharedUnpaidOrder). The lines then stay, so a
			// late payment can still bring all of them back.
			$main_order = \MHMRentiva\Admin\Core\Utilities\BookingQueryHelper::resolve_wc_order_id($bid);
			$whole      = $main_order > 0 && self::others_are_due($bid, $main_order);
			$with_it    = array();
			if ($whole) {
				$with_it    = self::unpaid_beside($bid, $main_order);
				$close      = $transition;
				$transition = static fn(): bool => (bool) SharedUnpaidOrder::cancelling_whole($main_order, $close);
			}

			$cancelled = \MHMRentiva\Helpers\NotificationHelper::is_auto_cancel_email_enabled()
				? \MHMRentiva\Admin\Emails\Notifications\BookingNotifications::with_customer_cancel_notice_owned($bid, $transition)
				: $transition();

			if (! $cancelled) {
				// The transition matrix refused (e.g. a COMPLETED booking has no
				// CANCELLED edge). Writing the meta directly would have made the
				// booking "cancelled" without the transition check and without
				// mhmrentiva_booking_status_changed, so the rest of the plugin
				// would never learn about it.
				//
				// Promoted from warning() to error(). Both
				// sweeps' own queries are built to exclude anything without a
				// CANCELLED edge (selectable_status_values()), so this branch
				// firing at all means a booking was selected AND refused --
				// exactly the "silent infinite loop" AutoCancelSweepSelectionTest
				// documents: at the previous warning() level, that loop left
				// no trace on a stock install, tick after tick.
				AdvancedLogger::error_linked(
					sprintf(
						/* translators: %s: the booking's current status, which has no outgoing edge to CANCELLED. */
						__( 'Auto-cancel refused for booking: no transition from %s', 'mhm-rentiva' ),
						Status::get($bid)
					),
					$bid,
					array(),
					'system'
				);

				return;
			}

			self::record_auto_cancel($bid, $reason);

			if (class_exists('\MHMRentiva\Helpers\NotificationHelper')) {
				\MHMRentiva\Helpers\NotificationHelper::send_auto_cancel_email($bid);
			}

			if ($wc_orders_to_cancel && function_exists('wc_get_order')) {
				foreach (array_unique($wc_orders_to_cancel) as $oid) {
					$order = call_user_func('\wc_get_order', $oid);
					if (! $order || ! $order->has_status(array( 'pending', 'on-hold', 'failed', 'processing' ))) {
						continue;
					}
					if ( (int) $oid === $main_order && ! $whole) {
						self::cancel_if_empty($order, $bid, __('Reservation time expired.', 'mhm-rentiva'));
					} else {
						$order->update_status('cancelled', __('Reservation time expired.', 'mhm-rentiva'));
					}
				}
			}

			self::announce_cancelled($bid, $reason);

			// The others fell with the order, whose cancellation knows nothing
			// of a payment that ran out: they read as this one does.
			foreach ($with_it as $other) {
				wp_cache_delete($other, 'post_meta');
				if (Status::CANCELLED === Status::get($other) && ! self::is_payment_settled($other)) {
					// Its own payment history: the scope above is this booking's.
					$beside = \MHMRentiva\Admin\Booking\Core\PaymentView::begin($other);
					self::record_auto_cancel($other, $reason);
					\MHMRentiva\Admin\Booking\Core\PaymentView::end($beside);
					self::announce_cancelled($other, $reason);
				}
			}
		} catch (\Throwable $e) {
			// Routed to the plugin's own logger instead of the site's PHP error
			// log, so the record is visible in the admin Logs screen and a
			// distributed plugin does not write to a file the owner never opted into.
			//
			// Promoted from warning() to error(). A
			// per-booking exception here means the sweep silently never
			// cancelled a booking it selected -- the same shape as
			// AutoComplete.php's sibling catch (a separate file, same
			// pattern) -- and warning() is exactly the level a stock
			// install drops.
			if (class_exists(\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::class)) {
				\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::error_linked(
					sprintf(
						/* translators: %s: the throwable message that interrupted this booking's auto-cancel. */
						__( 'Auto-cancel skipped a booking: %s', 'mhm-rentiva' ),
						$e->getMessage()
					),
					$bid,
					array( 'error' => $e->getMessage() ),
					\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::CATEGORY_SYSTEM
				);
			}
		} finally {
			\MHMRentiva\Admin\Booking\Core\PaymentView::end( $scope );
		}
	}

	private static function is_payment_settled( int $bid ): bool {
		return in_array( (string) get_post_meta($bid, '_mhmrentiva_payment_status', true), self::SETTLED_PAYMENT_STATUSES, true);
	}

	/** What a booking keeps of its payment time having run out. */
	private static function record_auto_cancel( int $bid, string $reason ): void {
		update_post_meta($bid, '_mhmrentiva_payment_status', 'cancelled');
		update_post_meta($bid, '_mhmrentiva_auto_cancelled', current_time('timestamp'));
		update_post_meta($bid, '_mhmrentiva_auto_cancelled_reason', $reason);
	}

	/**
	 * The living bookings beside this one that wait for their payment and are
	 * no rental request (RequestExpiry closes those).
	 *
	 * @return list<int>
	 * @throws \RuntimeException When the bookings could not be read.
	 */
	private static function unpaid_beside( int $bid, int $order_id ): array {
		$order = wc_get_order($order_id);

		return ! $order instanceof \WC_Order ? array() : array_values(
			array_filter(
				SharedUnpaidOrder::living_beside($order, $bid),
				static fn (int $id): bool => ! PayAtPickup::is_marked($id)
					&& ! self::is_payment_settled($id)
			)
		);
	}

	/**
	 * A booking was cancelled automatically: its vehicle is free, and the log
	 * and other plugins hear of it.
	 *
	 * @internal
	 */
	public static function announce_cancelled( int $bid, string $reason ): void {
		$vehicle_id = (int) get_post_meta($bid, '_mhmrentiva_vehicle_id', true);
		if ($vehicle_id && class_exists('MHMRentiva\Admin\Booking\Helpers\Cache')) {
			\MHMRentiva\Admin\Booking\Helpers\Cache::invalidateVehicle($vehicle_id);
		}

		if (class_exists(AdvancedLogger::class)) {
			AdvancedLogger::info(
				"Booking #$bid auto-cancelled.",
				array(
					'booking_id' => $bid,
					'reason'     => $reason,
				),
				'system'
			);
		}

		do_action('mhmrentiva_booking_auto_cancelled', $bid, Status::CANCELLED);
	}

	/**
	 * Has money already changed hands on this one order?
	 *
	 * Checked via get_date_paid() rather than has_status(): a status check
	 * would miss an order sitting in `on-hold` or `refunded` after having
	 * been paid once — both are still "money changed hands", which is the
	 * fact this predicate exists to protect. It would also read `processing`
	 * as safe to cancel, which is the status of a typical PAID order.
	 *
	 * One predicate, one home: sync_orphan_wc_orders() asks the same question
	 * about an order object it is already holding, and has_paid_order() asks
	 * it about a set of ids. Two copies of the get_date_paid() rule is the
	 * defect class this helper exists to remove, so both callers come here.
	 *
	 * Strictly `WC_Order`, and both callers step past anything else with a
	 * `continue` before they reach here. That is not defensive style, it is
	 * the only shape this question can be asked in. `wc_get_order()` has two
	 * other return shapes -- `false` for an id that no longer resolves, and
	 * `WC_Order_Refund` for a refund id -- and `WC_Order_Refund extends
	 * WC_Abstract_Order`, NOT `WC_Order` (WooCommerce 11.0.1,
	 * includes/class-wc-order-refund.php:17), so handing either one to this
	 * parameter is a TypeError.
	 *
	 * Widening the parameter to swallow them would be worse than the crash.
	 * This is a money gate, and its PERMISSIVE answer is `false`: "there is
	 * no order here" would come back as "nobody has paid", which is precisely
	 * the green light to cancel. A caller holding something that is not a
	 * WC_Order has not asked this question and must not be handed an answer
	 * to it.
	 */
	private static function is_paid( \WC_Order $order ): bool {
		return (bool) $order->get_date_paid();
	}

	/**
	 * Cancel an order nobody is left on; see SharedUnpaidOrder::cancel_empty().
	 *
	 * @return bool Whether the order is cancelled now.
	 */
	private static function cancel_if_empty( \WC_Order $order, int $bid, string $note ): bool {
		try {
			SharedUnpaidOrder::cancel_empty($order, $bid, $note);
		} catch (\RuntimeException $e) {
			AdvancedLogger::error_linked($e->getMessage(), $bid, array( 'order_id' => $order->get_id() ), 'system');

			return false;
		}

		return $order->has_status('cancelled');
	}

	/**
	 * Would these sweeps cancel every other booking still on this order too?
	 * True when there is no other. A no-show among them leaves the order to
	 * the staff, and a booking that cannot be read is not due.
	 */
	private static function others_are_due( int $bid, int $order_id ): bool {
		$order = function_exists('wc_get_order') ? wc_get_order($order_id) : false;
		if (! $order instanceof \WC_Order) {
			return false;
		}

		try {
			if (SharedUnpaidOrder::holds_a_no_show($order)) {
				return false;
			}
			foreach (SharedUnpaidOrder::living_beside($order, $bid) as $other) {
				if (! self::is_due($other)) {
					return false;
				}
			}
		} catch (\RuntimeException $e) {
			return false;
		}

		return true;
	}

	/**
	 * Would one of the two sweeps of run() select this booking now, and cancel
	 * it? The one that has a paid order is parked instead.
	 */
	private static function is_due( int $bid ): bool {
		if (PayAtPickup::is_marked($bid)) {
			return RequestExpiry::is_due($bid);
		}

		$orders = array_filter(
			array(
				\MHMRentiva\Admin\Core\Utilities\BookingQueryHelper::resolve_wc_order_id($bid),
				(int) get_post_meta($bid, '_mhmrentiva_remaining_order_id', true),
			)
		);
		if (self::has_paid_order($orders)) {
			return false;
		}

		$deadline = self::payment_deadline($bid);
		if (null !== $deadline && $deadline <= time()) {
			return true;
		}

		// sweep_past_pickup_unpaid()'s own conditions.
		$pickup = (string) get_post_meta($bid, '_mhmrentiva_pickup_date', true);

		return '' !== $pickup && $pickup < wp_date('Y-m-d')
			&& metadata_exists('post', $bid, '_mhmrentiva_payment_status')
			&& ! self::is_payment_settled($bid)
			&& in_array( (string) get_post_meta($bid, '_mhmrentiva_status', true), self::selectable_status_values(), true)
			&& ! in_array( (string) get_post_meta($bid, RefundStatus::META_KEY, true), self::parked_refund_statuses(), true)
			&& ! ( 'admin_manual' === (string) get_post_meta($bid, '_mhmrentiva_created_via', true)
				&& 'offline' === (string) get_post_meta($bid, '_mhmrentiva_payment_method', true) );
	}

	/**
	 * Does any candidate order already carry a payment?
	 *
	 * @param array<int, int> $order_ids
	 */
	private static function has_paid_order( array $order_ids ): bool {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return false;
		}

		foreach ( array_unique( $order_ids ) as $oid ) {
			$order = wc_get_order( $oid );

			if ( ! $order instanceof \WC_Order ) {
				continue;
			}

			if ( self::is_paid( $order ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * One-time backfill: cancel WC orders left in pending/on-hold for bookings
	 * that were already auto-cancelled (or whose status is `cancelled`) but
	 * whose WC order was never synced. Handles the historical key-drift bug
	 * where AutoCancel only checked the wrong meta key.
	 *
	 * Idempotent — re-running is safe; only touches orders still in pending
	 * statuses.
	 *
	 * A booking whose refund_status is
	 * already needs_review or terminal is still SELECTED and still walked --
	 * its `checked` and `cancelled` counts are unaffected -- because an
	 * unpaid candidate order (e.g. a remaining-payment order that was never
	 * paid, left behind after the booking's OWN refund_status already closed
	 * through a different order entirely) still needs the same
	 * pending/on-hold/failed cleanup this method exists for. Only the
	 * RE-PARK decision below is skipped for such a booking: before this fix,
	 * every re-run of this backfill against an already-parked/terminal
	 * booking called RefundReview::park() again, which found the
	 * matrix has no NEEDS_REVIEW -> NEEDS_REVIEW self-edge and logged an
	 * ERROR every single time -- a stable steady state that read as a fresh
	 * failure forever. That booking is now counted as `$skipped` (nothing
	 * new to do about paid money a human already owns) instead of
	 * re-attempting the park and erroring. An earlier version of this fix
	 * excluded such bookings from the query entirely, which also hid their
	 * unpaid candidate orders from the cancel loop -- corrected; see
	 * AutoCancelSweepSelectionTest's sync_orphan_wc_orders tests for both
	 * halves pinned separately.
	 *
	 * Usage:
	 *   wp eval 'echo MHMRentiva\Admin\PostTypes\Maintenance\AutoCancel::sync_orphan_wc_orders();'
	 *
	 * A booking with AT LEAST ONE paid candidate order --
	 * not only when every candidate is paid, which includes exactly
	 * the mixed deposit-plus-remaining pair, one paid and one not -- is no
	 * longer just $skipped -- it is parked in needs_review and a human is
	 * notified, the same guard cancel_booking_with_orders() uses, via
	 * RefundReview::park(). `$skipped` now covers three shapes:
	 * the genuinely nothing-to-do cases (no candidate order ids at all, or
	 * every candidate already in a settled status this backfill has no
	 * reason to touch); a paid-order booking whose park attempt was refused
	 * (RefundLock held, or the status matrix refused NEEDS_REVIEW for a
	 * reason other than already owning it); and a
	 * paid-order booking whose refund_status already reads needs_review or
	 * terminal, where re-parking is deliberately not attempted. All three
	 * are indistinguishable in this one counter.
	 *
	 * @return array{checked: int, cancelled: int, skipped: int, parked: int}
	 */
	public static function sync_orphan_wc_orders(): array
	{
		$checked   = 0;
		$cancelled = 0;
		$skipped   = 0;
		$parked    = 0;

		if (! function_exists('wc_get_order')) {
			return compact('checked', 'cancelled', 'skipped', 'parked');
		}

		// This query deliberately does NOT exclude a booking
		// whose refund_status is already needs_review or terminal (an earlier
		// version of this fix ANDed in not_parked_for_review() here, which
		// also hid the booking from the order-cancelling loop below -- a
		// candidate order still sitting in pending/on-hold/failed, e.g. a
		// never-paid remaining-payment order left behind after the deposit's
		// OWN refund already closed the booking's refund_status, must still
		// be reachable and cancelled by this backfill. Only the re-park
		// decision further down is guarded against an already-owned
		// refund_status; selection is not).
		$q = new \WP_Query(array(
			'post_type'      => 'mhmrentiva_booking',
			'posts_per_page' => -1,
			'post_status'    => 'any',
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_query'     => array(
				'relation' => 'OR',
				array(
					'key'     => '_mhmrentiva_status',
					'value'   => 'cancelled',
					'compare' => '=',
				),
				array(
					'key'     => '_mhmrentiva_auto_cancelled',
					'compare' => 'EXISTS',
				),
			),
		));

		foreach ($q->posts as $bid) {
			++$checked;
			$bid = (int) $bid;

			$candidate_ids = array_filter(array(
				\MHMRentiva\Admin\Core\Utilities\BookingQueryHelper::resolve_wc_order_id($bid),
				(int) get_post_meta($bid, '_mhmrentiva_remaining_order_id', true),
			));

			if (! $candidate_ids) {
				++$skipped;
				continue;
			}

			// Each booking can have BOTH a deposit order and a remaining order;
			// check & cancel them independently so a deposit already cancelled
			// in a previous pass doesn't cause the remaining order to be missed.
			$booking_touched = false;
			// Tracked separately from $booking_touched so a
			// paid candidate can be told apart from "nothing here needed
			// touching at all" (an already-cancelled/refunded/completed
			// order, or an id that no longer resolves) -- only the paid case
			// is the money question this park exists for.
			$has_paid_order = false;
			foreach (array_unique($candidate_ids) as $oid) {
				$order = call_user_func('\wc_get_order', $oid);
				// One statement where there used to be a falsy check here and
				// a second, inline instanceof narrowing further down, at the
				// is_paid() call.
				// wc_get_order() answers `false` for an unresolvable id and a
				// WC_Order_Refund for a refund id, and this loop may act on
				// neither -- WC_Order_Refund does not even define
				// update_status() (measured, WooCommerce 11.0.1), so reaching
				// the cancel call with one would be fatal. Behaviour is
				// unchanged: a refund object already fell through to the
				// has_status() gate below and was skipped there, its status
				// being `completed`. It is now skipped before any money
				// question is asked about it, which is the difference between
				// a gate and a coincidence.
				if (! $order instanceof \WC_Order) {
					continue;
				}
				// The paid-order guard, restated here because this body never passes through
				// cancel_booking_with_orders() and so never meets its guard.
				// The has_status() gate below is not one: `processing` is the
				// status of a typical PAID order, so without this line an
				// operator running the backfill by hand could cancel an order
				// somebody had paid for. Measured, not hypothetical.
				if (self::is_paid($order)) {
					$has_paid_order = true;
					continue;
				}
				if (! $order->has_status(array( 'pending', 'on-hold', 'failed', 'processing' ))) {
					continue;
				}
				$note = __('Booking auto-cancelled — orphan WC order backfill.', 'mhm-rentiva');
				if ( (int) get_post_meta($bid, '_mhmrentiva_remaining_order_id', true) === (int) $oid) {
					$order->update_status('cancelled', $note);
				} elseif (! self::cancel_if_empty($order, 0, $note)) {
					// Somebody still needs it: 0, so that a booking opened again
					// after an automatic cancellation counts as well.
					continue;
				}
				++$cancelled;
				$booking_touched = true;
			}

			// Checked independently of $booking_touched.
			// Before this fix, a booking with ONE paid and ONE unpaid
			// candidate order (a deposit-plus-remaining pair, the exact
			// shape the comment above this loop names) was never parked
			// and left no trace at all: the unpaid sibling's cancellation
			// set $booking_touched = true, so the `if (! $booking_touched)`
			// guard skipped both branches below entirely, and the booking
			// was counted only as an order-level $cancelled success --
			// reading as a clean outcome while a paid order sat untouched
			// with nobody told. Measured: this booking's OWN
			// `_mhmrentiva_status` is already 'cancelled' or carries
			// `_mhmrentiva_auto_cancelled` (the query's own selection
			// criterion, above), so parking it in NEEDS_REVIEW here
			// describes the still-open refund question about the paid
			// sibling -- it does not conflict with, or reopen, the
			// cancellation the unpaid sibling's own order status already
			// reflects.
			if ($has_paid_order) {
				// A booking whose
				// refund_status is already needs_review or terminal is a
				// human's or a closed flow's own decision -- re-attempting
				// RefundReview::park() here would only re-trip
				// RefundStatus::transition()'s missing NEEDS_REVIEW ->
				// NEEDS_REVIEW self-edge and log an ERROR on every single
				// re-run of this backfill against the same booking, forever.
				// Guards ONLY the park attempt, not selection above: the
				// order-cancelling arm two blocks up already ran for this
				// booking's OTHER candidate orders regardless of this check.
				if (in_array(RefundStatus::get($bid), self::parked_refund_statuses(), true)) {
					++$skipped;
				} elseif (RefundReview::park($bid, 'auto_cancel')) {
					// This used to fall straight into
					// $skipped with nothing an operator could see -- the paid-order
					// rule was upheld (no money moved) but the asymmetry with
					// cancel_booking_with_orders()'s own paid-order guard,
					// which parks and notifies, was the gap. Applying the sibling's pattern here too.
					//
					// Only counted as $parked when the
					// booking was ACTUALLY parked. RefundReview::park()
					// used to be void and this incremented unconditionally,
					// so a lock refusal or a matrix refusal both still
					// counted as "parked" -- a summary stating something the
					// method could not know, the exact defect class this
					// task exists to remove, reintroduced inside its own fix.
					++$parked;
				} else {
					++$skipped;
				}
			} elseif (! $booking_touched) {
				++$skipped;
			}
		}

		if (class_exists(AdvancedLogger::class)) {
			AdvancedLogger::info(
				'Orphan WC order backfill completed.',
				compact('checked', 'cancelled', 'skipped', 'parked'),
				'system'
			);
		}

		return compact('checked', 'cancelled', 'skipped', 'parked');
	}

	/**
	 * One-time backfill: cancel bookings whose pickup date is in the past but
	 * payment was never received. Catches bookings created before the
	 * deadline-based sweep existed, or while it was disabled / mis-configured.
	 *
	 * Idempotent — bookings already in cancelled/completed/refunded/active
	 * statuses are skipped.
	 *
	 * Usage:
	 *   wp eval 'echo wp_json_encode(MHMRentiva\Admin\PostTypes\Maintenance\AutoCancel::sync_stale_past_bookings());'
	 *
	 * @return array{cancelled: int}
	 */
	public static function sync_stale_past_bookings(): array {
		$cancelled = self::sweep_past_pickup_unpaid( 200 );
		return array( 'cancelled' => $cancelled );
	}

	/**
	 * Schedule the recurring sweep through WordPress.
	 *
	 * This used to build the cron array by hand and save it with
	 * _set_cron_array(), on the stated grounds that it "bypasses
	 * wp_schedule_event's schedule validation ... to avoid the invalid_schedule
	 * error". That reason does not survive reading the caller: maybe_schedule()
	 * registers the cron_schedules filter and then asserts self::SCHEDULE is
	 * present in wp_get_schedules() -- twice -- before reaching here.
	 * wp_schedule_event() validates against that same wp_get_schedules(), so
	 * the check being avoided would have passed.
	 *
	 * What the bypass actually cost: wp_schedule_event() fires
	 * 'pre_schedule_event' and 'schedule_event' (wp-includes/cron.php:287,305)
	 * and a direct _set_cron_array() fires neither. Installs that replace cron
	 * storage or dispatch by short-circuiting 'pre_schedule_event' -- Cavalcade
	 * and the external-runner family -- were therefore never told this event
	 * exists. It went into a `cron` option they do not read, and the deadline
	 * sweep simply never ran there.
	 *
	 * wp_schedule_event() also clears nothing, so the unschedule below keeps
	 * the old hand-rolled behaviour of replacing any existing registration
	 * rather than stacking a second one.
	 */
	private static function schedule_event(): void
	{
		// Ensure schedule filter is applied
		add_filter('cron_schedules', array( self::class, 'schedules' ), 1);
		$schedules = wp_get_schedules();

		if (! isset($schedules[ self::SCHEDULE ])) {
			AdvancedLogger::error('Cannot schedule - schedule not available', array( 'schedule' => self::SCHEDULE ));
			return;
		}

		// Same replace-don't-stack semantics the hand-rolled version had, now
		// through the API so an intercepting host sees the removal too.
		wp_clear_scheduled_hook(self::EVENT);

		// $wp_error: the old path could only report failure by re-reading the
		// cron array afterwards, which tells you THAT it failed and never why.
		$scheduled = wp_schedule_event(time() + 300, self::SCHEDULE, self::EVENT, array(), true);

		if (is_wp_error($scheduled)) {
			AdvancedLogger::error('Scheduling the recurring event failed', array(
				'schedule' => self::SCHEDULE,
				'code'     => $scheduled->get_error_code(),
				'message'  => $scheduled->get_error_message(),
			));
			return;
		}

		$next = wp_next_scheduled(self::EVENT);

		AdvancedLogger::info('Successfully scheduled recurring event', array(
			'schedule' => self::SCHEDULE,
			// A host that owns scheduling answers wp_next_scheduled() however it
			// likes, including "nothing here" -- that is not a failure, so this
			// reports what it saw instead of judging it.
			'next_run' => $next ? wp_date('Y-m-d H:i:s', $next) : 'owned by an external scheduler',
		));
	}
}
