<?php

declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\WooCommerce;

use MHMRentiva\Admin\Core\Utilities\BookingQueryHelper;
use MHMRentiva\Admin\Payment\Core\Money;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\Core\RefundLock;
use MHMRentiva\Admin\Payment\Core\RefundReview;
use MHMRentiva\Admin\Payment\Core\RefundStatus;
use MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * Paid money on a booking whose own WooCommerce order was cancelled.
 *
 * The booking is cancelled with its order (the order status change does
 * that, unchanged); what this class adds is that the money it still holds
 * is never left without a trace: it is put up for refund review, or -- when
 * a refund decision was already made for the booking -- the order gets a
 * note and the log a line.
 *
 * In a shared order the money is the booking's own share, so a booking whose
 * share is back already is not put up because of the others'.
 *
 * Correctness rests on the state, not on an event: "own order cancelled,
 * no paid sibling, money still refundable, refund status empty" is read
 * again wherever it is checked, under the booking's refund lock. A
 * cancelled order whose bookings are all settled is marked so it is not
 * read again; the mark is removed whenever the order enters or leaves the
 * cancelled status.
 *
 * A review someone closed ("no refund is due") is never reopened here.
 * No path of this class changes a booking's status.
 */
final class CancelledOrderRefundReview {

	public const SURFACE = 'wc_order_cancelled';

	/** Order meta: every booking of this cancelled order is settled. */
	public const MARK_META = '_mhmrentiva_refund_reconciled';

	/** Order meta: booking ids whose retained money was already noted. */
	public const NOTED_META = '_mhmrentiva_refund_retained_noted';

	/** Refund states that mean the booking is in review or in a refund flow. */
	private const FLOW_STATES = array(
		RefundStatus::NEEDS_REVIEW,
		RefundStatus::PENDING,
		RefundStatus::FAILED,
		RefundStatus::PARTIAL_FAILURE,
		RefundStatus::MANUAL_PENDING,
	);

	/** Refund states that record a refund decision with its amount. */
	private const DECIDED_STATES = array(
		RefundStatus::COMPLETED,
		RefundStatus::COMPLETED_MANUALLY,
		RefundStatus::COMPLETED_EXTERNALLY,
	);

	/** Hourly check: finds what the order status change could not finish. */
	public const HOOK = 'mhmrentiva_refund_reconcile';

	/** Last order id the check read in its walk over older candidates. */
	public const CURSOR_OPTION = 'mhmrentiva_refund_reconcile_cursor';

	public const BATCH = 50;

	/** Pages of recently changed candidates read first on every run. */
	public const RECENT_PAGES = 4;

	public const RECENT_WINDOW = 2 * DAY_IN_SECONDS;

	private static int $batch = self::BATCH;

	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'run_hourly' ) );
		add_action( 'init', array( self::class, 'maybe_schedule' ), 100 );
	}

	/** The cron callback: one run, nothing returned to the event. */
	public static function run_hourly(): void {
		self::reconcile();
	}

	/**
	 * Scheduled on every load when missing -- an upgraded site gets it
	 * without being activated again. Independent of the automatic cancel
	 * setting: this check moves no money and cancels nothing.
	 */
	public static function maybe_schedule(): void {
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::HOOK );
		}
	}

	/**
	 * One run: recently changed candidates first, then a slice of the walk
	 * over all of them, so that every candidate is read within one full
	 * walk however many recent ones there are.
	 *
	 * @return array{recent: int, old: int, parked: int, noted: int, marked: int}
	 */
	public static function reconcile(): array {
		$totals = array(
			'recent' => 0,
			'old'    => 0,
			'parked' => 0,
			'noted'  => 0,
			'marked' => 0,
		);
		if ( ! function_exists( 'wc_get_order' ) ) {
			return $totals;
		}

		$cutoff = time() - self::RECENT_WINDOW;
		$seen   = array();

		$after_id = 0;
		for ( $page = 0; $page < self::RECENT_PAGES; $page++ ) {
			// Ids first, then work: marks written below must not shift the page.
			$ids = self::candidate_ids( $cutoff, null, $after_id, self::$batch );
			if ( array() === $ids ) {
				break;
			}
			foreach ( $ids as $order_id ) {
				$seen[ $order_id ] = true;
				++$totals['recent'];
				self::add_outcome( $totals, self::process_order_id( $order_id ) );
			}
			$after_id = (int) end( $ids );
			if ( count( $ids ) < self::$batch ) {
				break;
			}
		}

		$cursor = (int) get_option( self::CURSOR_OPTION, 0 );
		$ids    = self::candidate_ids( null, null, $cursor, self::$batch );
		if ( array() === $ids && $cursor > 0 ) {
			$ids = self::candidate_ids( null, null, 0, self::$batch );
		}
		foreach ( $ids as $order_id ) {
			if ( isset( $seen[ $order_id ] ) ) {
				continue; // Read by the first step in this run.
			}
			++$totals['old'];
			self::add_outcome( $totals, self::process_order_id( $order_id ) );
		}
		// The raw page's last id, read or skipped: a page made only of ids
		// the first step already read still moves the walk on.
		update_option( self::CURSOR_OPTION, array() === $ids ? 0 : (int) end( $ids ), false );

		return $totals;
	}

	/**
	 * @param array{recent: int, old: int, parked: int, noted: int, marked: int} $totals
	 * @param array{parked: int, noted: int, marked: bool}                       $outcome
	 */
	private static function add_outcome( array &$totals, array $outcome ): void {
		$totals['parked'] += $outcome['parked'];
		$totals['noted']  += $outcome['noted'];
		$totals['marked'] += $outcome['marked'] ? 1 : 0;
	}

	/**
	 * @return array{parked: int, noted: int, marked: bool}
	 */
	private static function process_order_id( int $order_id ): array {
		$order = wc_get_order( $order_id );

		return $order instanceof \WC_Order
			? self::process_order( $order )
			: array(
				'parked' => 0,
				'noted'  => 0,
				'marked' => false,
			);
	}

	/**
	 * One cancelled, paid, unmarked order: the same preconditions as the
	 * order status change, the same settling under the lock, then the mark.
	 * No booking status is changed here.
	 *
	 * @return array{parked: int, noted: int, marked: bool}
	 */
	public static function process_order( \WC_Order $order ): array {
		$parked = 0;
		$noted  = 0;

		foreach ( self::booking_ids( $order ) as $booking_id ) {
			if ( ! self::is_live_booking( $booking_id ) ) {
				continue;
			}

			$scope = \MHMRentiva\Admin\Booking\Core\PaymentView::begin( $booking_id );
			try {
				if ( ! self::preconditions_hold( $booking_id, $order ) ) {
					// A paid remaining-payment order whose request did not get
					// as far as its own error line; once per booking.
					if ( '1' === (string) $order->get_meta( '_mhmrentiva_is_remaining_payment', true )
						&& null !== $order->get_date_paid()
						&& ! self::is_noted( $order, $booking_id )
						&& PaymentState::forBooking( $booking_id, true )->ownRefundable() > 0
					) {
						WooCommerceBridge::log_paid_remaining_order_cancelled( (int) $order->get_id(), $booking_id );
						self::add_noted( $order, $booking_id );
					}
					continue;
				}

				if ( ! RefundLock::acquire( $booking_id ) ) {
					continue; // Read again on a later run; not marked meanwhile.
				}
				try {
					$outcome = self::settle_locked( $booking_id, $order );
				} finally {
					RefundLock::release( $booking_id );
				}
				if ( 'parked' === $outcome ) {
					++$parked;
				} elseif ( 'noted' === $outcome ) {
					++$noted;
				}
			} finally {
				\MHMRentiva\Admin\Booking\Core\PaymentView::end( $scope );
			}
		}

		$fresh = wc_get_order( $order->get_id() );

		return array(
			'parked' => $parked,
			'noted'  => $noted,
			'marked' => $fresh instanceof \WC_Order && self::mark_if_settled( $fresh ),
		);
	}

	/**
	 * Cancelled orders that were paid and are not marked, by id ascending.
	 * A change time after $after and at or before $before, when given.
	 *
	 * @return list<int>
	 */
	public static function candidate_ids( ?int $after, ?int $before, int $after_id, int $limit ): array {
		$custom_tables = class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

		return $custom_tables
			? self::candidate_ids_hpos( $after, $before, $after_id, $limit )
			: self::candidate_ids_posts( $after, $before, $after_id, $limit );
	}

	/**
	 * @internal Public so the order tables query can be exercised on its own.
	 * @return list<int>
	 */
	public static function candidate_ids_hpos( ?int $after, ?int $before, int $after_id, int $limit ): array {
		$args = array(
			'status'      => 'wc-cancelled',
			'type'        => 'shop_order',
			'return'      => 'ids',
			'limit'       => $limit,
			'orderby'     => 'ID',
			'order'       => 'ASC',
			'date_paid'   => '>0',
			'field_query' => array(
				array(
					'field'   => 'id',
					'value'   => $after_id,
					'compare' => '>',
				),
			),
			'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one key, cancelled orders only, bounded page.
				array(
					'key'     => self::MARK_META,
					'compare' => 'NOT EXISTS',
				),
			),
		);
		if ( null !== $after && null !== $before ) {
			$args['date_modified'] = ( $after + 1 ) . '...' . $before;
		} elseif ( null !== $after ) {
			$args['date_modified'] = '>' . $after;
		} elseif ( null !== $before ) {
			$args['date_modified'] = '<=' . $before;
		}

		$ids = wc_get_orders( $args );

		if ( ! is_array( $ids ) ) {
			return array();
		}

		return array_values( array_map( static fn( $id ): int => $id instanceof \WC_Order ? (int) $id->get_id() : (int) $id, $ids ) );
	}

	/**
	 * The posts store drops a caller's meta_query, so there the orders are
	 * asked for directly.
	 *
	 * @internal Public so the posts query can be exercised on its own.
	 * @return list<int>
	 */
	public static function candidate_ids_posts( ?int $after, ?int $before, int $after_id, int $limit ): array {
		global $wpdb;

		$after_gmt  = null !== $after ? gmdate( 'Y-m-d H:i:s', $after ) : '0000-00-00 00:00:00';
		$before_gmt = null !== $before ? gmdate( 'Y-m-d H:i:s', $before ) : '9999-12-31 23:59:59';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the posts store ignores meta_query in wc_get_orders(); money state, read from the database; bounded page.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} paid ON paid.post_id = p.ID AND paid.meta_key = '_date_paid' AND paid.meta_value <> '' AND paid.meta_value <> '0'
				LEFT JOIN {$wpdb->postmeta} mark ON mark.post_id = p.ID AND mark.meta_key = %s
				WHERE p.post_type = 'shop_order' AND p.post_status = 'wc-cancelled'
				AND mark.meta_id IS NULL
				AND p.ID > %d
				AND p.post_modified_gmt > %s AND p.post_modified_gmt <= %s
				ORDER BY p.ID ASC
				LIMIT %d",
				self::MARK_META,
				$after_id,
				$after_gmt,
				$before_gmt,
				$limit
			)
		);

		return array_values( array_map( 'intval', (array) $ids ) );
	}

	/** @internal Tests only. */
	public static function set_batch_for_tests( int $batch ): void {
		self::$batch = max( 1, $batch );
	}

	/** @internal Tests only. */
	public static function reset_for_tests(): void {
		self::$batch = self::BATCH;
	}

	/**
	 * Booking ids on the order's line items, each once.
	 *
	 * @return list<int>
	 */
	public static function booking_ids(\WC_Order $order): array
	{
		$ids = array();
		foreach ($order->get_items() as $item) {
			$id = (int) $item->get_meta('_mhmrentiva_booking_id');
			if ($id > 0) {
				$ids[ $id ] = $id;
			}
		}

		return array_values($ids);
	}

	/**
	 * A booking record that exists and is not in the trash. A trashed
	 * booking can be restored, so it is neither parked nor a reason to
	 * stop looking at its order.
	 */
	public static function is_live_booking(int $booking_id): bool
	{
		$post = get_post($booking_id);

		return $post instanceof \WP_Post
			&& 'mhmrentiva_booking' === $post->post_type
			&& 'trash' !== $post->post_status;
	}

	/**
	 * The order is the booking's own: not a remaining-payment order, and no
	 * other order of the booking was ever paid. Both are permanent once true
	 * -- a payment date stays even when the money is later refunded.
	 */
	public static function preconditions_hold(int $booking_id, \WC_Order $order): bool
	{
		$order_id = (int) $order->get_id();

		return BookingQueryHelper::resolve_wc_order_id($booking_id) === $order_id
			&& '1' !== (string) $order->get_meta('_mhmrentiva_is_remaining_payment', true)
			&& ! WooCommerceBridge::has_paid_sibling_order($booking_id, $order_id);
	}

	/**
	 * The immediate attempt, right after the order status change cancelled
	 * the booking. Whatever it cannot do now -- a lock held elsewhere, a
	 * request that dies -- the hourly check finds from the state.
	 */
	public static function on_booking_order_cancelled(int $booking_id, \WC_Order $order): void
	{
		if (! self::is_live_booking($booking_id) || ! self::preconditions_hold($booking_id, $order)) {
			return;
		}

		$money = PaymentState::forBooking($booking_id, true)->ownRefundable();
		if ($money <= 0) {
			return;
		}

		$status = RefundStatus::get($booking_id);
		$closed = RefundStatus::NOT_REQUIRED === $status || in_array($status, self::DECIDED_STATES, true);
		if ('' !== $status && ! $closed) {
			return;
		}

		if (! RefundLock::acquire($booking_id)) {
			if ('' === $status) {
				AdvancedLogger::error_linked(
					sprintf(
						/* translators: 1: order id, 2: amount still refundable, 3: booking id. */
						__('Cancelled order #%1$d holds paid money (%2$s); booking #%3$d could not be put up for refund review now. The hourly check will pick it up.', 'mhm-rentiva'),
						(int) $order->get_id(),
						self::amount($money, $order),
						$booking_id
					),
					$booking_id,
					array(
						'order_id' => (int) $order->get_id(),
						'surface'  => self::SURFACE,
						'reason'   => 'lock_refused',
					),
					AdvancedLogger::CATEGORY_SYSTEM
				);
			}

			return;
		}

		try {
			self::settle_locked($booking_id, $order);
		} finally {
			RefundLock::release($booking_id);
		}
	}

	/**
	 * Under the booking's refund lock: read everything again and park, note,
	 * or do nothing. Returns 'parked', 'noted' or 'none'.
	 */
	public static function settle_locked(int $booking_id, \WC_Order $order): string
	{
		if (! RefundLock::isHeld($booking_id)) {
			return 'none';
		}

		wp_cache_delete($booking_id, 'post_meta');
		$fresh = wc_get_order($order->get_id());
		if (! $fresh instanceof \WC_Order || 'cancelled' !== $fresh->get_status()) {
			return 'none';
		}

		if (! self::is_live_booking($booking_id) || ! self::preconditions_hold($booking_id, $fresh)) {
			return 'none';
		}

		$money = PaymentState::forBooking($booking_id, true)->ownRefundable();
		if ($money <= 0) {
			return 'none';
		}

		$status = RefundStatus::get($booking_id);

		if ('' === $status) {
			return self::park_and_note($booking_id, $fresh) ? 'parked' : 'none';
		}

		if (RefundStatus::NOT_REQUIRED === $status || in_array($status, self::DECIDED_STATES, true)) {
			self::note_retained_money($booking_id, $fresh, $status, $money);

			return 'noted';
		}

		return 'none';
	}

	private static function park_and_note(int $booking_id, \WC_Order $order): bool
	{
		if (! RefundReview::park_locked($booking_id, self::SURFACE, true)) {
			return false;
		}

		$note = __('The booking was cancelled; the amount paid was put up for refund review.', 'mhm-rentiva');
		$order->add_order_note($note);
		if (class_exists('MHMRentiva\Admin\Booking\Meta\BookingMeta')) {
			\MHMRentiva\Admin\Booking\Meta\BookingMeta::add_history_note($booking_id, $note, 'system');
		}

		return true;
	}

	/**
	 * The booking was cancelled and its unpaid order goes on for the others.
	 * The booking can hold money all the same: cash on delivery and a payment
	 * staff approved by hand are written on the booking, not on the order.
	 * Asked before the booking is taken off the order, and again when one that
	 * was taken off as a no-show is cancelled.
	 *
	 * @return bool False when the review has to be opened and could not be asked for now.
	 */
	public static function on_order_going_on_without(int $booking_id, \WC_Order $order): bool
	{
		if (! self::has_undecided_money($booking_id, $order)) {
			return true;
		}
		if (! RefundLock::acquire($booking_id)) {
			return false;
		}

		try {
			wp_cache_delete($booking_id, 'post_meta');

			return ! self::has_undecided_money($booking_id, $order) || self::park_and_note($booking_id, $order);
		} finally {
			RefundLock::release($booking_id);
		}
	}

	/** @phpstan-impure Another request may change it between the two reads. */
	private static function has_undecided_money(int $booking_id, \WC_Order $order): bool
	{
		return self::is_live_booking($booking_id)
			&& BookingQueryHelper::reference_order_id($booking_id) === (int) $order->get_id()
			&& '1' !== (string) $order->get_meta('_mhmrentiva_is_remaining_payment', true)
			&& ! WooCommerceBridge::has_paid_sibling_order($booking_id, (int) $order->get_id())
			&& '' === RefundStatus::get($booking_id)
			&& PaymentState::forBooking($booking_id, true)->ownRefundable() > 0;
	}

	/**
	 * The booking already has a refund decision and its cancelled order
	 * still holds money: make that visible once per booking and order. If
	 * the request dies between the note and the list update, the note can
	 * be written once more -- harmless.
	 */
	public static function note_retained_money(int $booking_id, \WC_Order $order, string $status, int $money): void
	{
		if (self::is_noted($order, $booking_id)) {
			return;
		}

		$order_id = (int) $order->get_id();
		$amount   = self::amount($money, $order);

		if (RefundStatus::NOT_REQUIRED === $status) {
			$message = sprintf(
				/* translators: 1: order id, 2: amount still refundable, 3: booking id. */
				__('Cancelled order #%1$d holds paid money (%2$s); booking #%3$d already has a "no refund is due" decision, so no review was opened. Review it by hand if a refund is due.', 'mhm-rentiva'),
				$order_id,
				$amount,
				$booking_id
			);
			$order->add_order_note($message);
			AdvancedLogger::error_linked(
				$message,
				$booking_id,
				array(
					'order_id' => $order_id,
					'amount'   => Money::toMajor($money),
					'surface'  => self::SURFACE,
					'reason'   => 'retained_after_no_refund_decision',
				),
				AdvancedLogger::CATEGORY_SYSTEM
			);
		} else {
			AdvancedLogger::info(
				sprintf(
					/* translators: 1: booking id, 2: amount kept. */
					__('Booking #%1$d was cancelled; the remaining %2$s is kept under the earlier refund decision.', 'mhm-rentiva'),
					$booking_id,
					$amount
				),
				array(
					'booking_id' => $booking_id,
					'order_id'   => $order_id,
					'surface'    => self::SURFACE,
					'reason'     => 'retained_under_refund_decision',
				),
				AdvancedLogger::CATEGORY_SYSTEM
			);
		}

		self::add_noted($order, $booking_id);
	}

	/**
	 * Mark the cancelled order as settled when every booking on it is: an
	 * existing booking with nothing refundable never settles it (a deleted
	 * WooCommerce refund brings the money back), and a trashed one never
	 * does either (it can be restored).
	 */
	public static function mark_if_settled(\WC_Order $order): bool
	{
		$ids = self::booking_ids($order);
		if (array() === $ids) {
			return false;
		}

		foreach ($ids as $booking_id) {
			wp_cache_delete($booking_id, 'post_meta');
			$post = get_post($booking_id);
			if (! $post instanceof \WP_Post) {
				continue; // No record at all: nothing can ever be parked for it.
			}
			if (! self::is_live_booking($booking_id)) {
				return false;
			}
			if (PaymentState::forBooking($booking_id, true)->ownRefundable() <= 0) {
				return false;
			}
			if (! self::preconditions_hold($booking_id, $order)) {
				continue;
			}

			$status  = RefundStatus::get($booking_id);
			$settled = in_array($status, self::FLOW_STATES, true)
				|| ( '' !== $status && self::is_noted($order, $booking_id) );
			if (! $settled) {
				return false;
			}
		}

		$order->update_meta_data(self::MARK_META, '1');
		$order->save_meta_data();

		return true;
	}

	/** The order entered or left the cancelled status: read it afresh. */
	public static function forget_marks(\WC_Order $order): void
	{
		$order->delete_meta_data(self::MARK_META);
		$order->delete_meta_data(self::NOTED_META);
		$order->save_meta_data();
	}

	/**
	 * A cancelled order was reopened and its booking lives again while its
	 * review is still open: say so, and leave the review alone -- which
	 * flow opened it cannot be told, so closing it would be a guess.
	 */
	public static function note_reopened(int $booking_id, \WC_Order $order): void
	{
		$note = __('The order was reopened; the refund review is still open. If no refund is due, close it with "No refund is due".', 'mhm-rentiva');
		$order->add_order_note($note);
		if (class_exists('MHMRentiva\Admin\Booking\Meta\BookingMeta')) {
			\MHMRentiva\Admin\Booking\Meta\BookingMeta::add_history_note($booking_id, $note, 'system');
		}
	}

	public static function is_noted(\WC_Order $order, int $booking_id): bool
	{
		return in_array($booking_id, self::noted_ids($order), true);
	}

	/**
	 * One meta row per booking: save_meta_data() inserts only the new row,
	 * so two requests noting different bookings of one order from objects
	 * loaded before either wrote cannot drop each other's note.
	 */
	public static function add_noted(\WC_Order $order, int $booking_id): void
	{
		if (self::is_noted($order, $booking_id)) {
			return;
		}
		$order->add_meta_data(self::NOTED_META, (string) $booking_id, false);
		$order->save_meta_data();
	}

	/**
	 * @return list<int>
	 */
	private static function noted_ids(\WC_Order $order): array
	{
		$ids = array();
		foreach ($order->get_meta(self::NOTED_META, false) as $meta) {
			$ids[] = (int) $meta->value;
		}

		return $ids;
	}

	private static function amount(int $minor, \WC_Order $order): string
	{
		return wp_strip_all_tags(wc_price( (float) Money::toMajor($minor), array( 'currency' => $order->get_currency() )));
	}
}
