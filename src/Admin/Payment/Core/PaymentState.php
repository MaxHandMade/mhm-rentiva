<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\Core;

use MHMRentiva\Admin\Core\Utilities\BookingQueryHelper;
use MHMRentiva\Admin\Payment\Remaining\RemainingPolicy;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * The single read surface for "where is this booking's money".
 *
 * Written for 6.1.0 to replace _mhmrentiva_payment_amount, a meta key with
 * zero writers in production code and sixteen read points across Lite and
 * Pro -- every one of them reading 0, which is why refunds were refused with
 * "Paid amount not found" and why Pro's reports showed a zero paid column.
 *
 * Three rules hold this class together:
 *
 * 1. The WooCommerce refund base is read, not derived. refundableAuto() reads
 *    WooCommerce's own get_remaining_refund_amount() instead of computing
 *    wc_paid - wc_refunded here. As of WooCommerce 11.0.1 that method IS
 *    literally get_total() - get_total_refunded() (includes/class-wc-order.php
 *    :2493-2495) -- so reading it produces the same number a local
 *    subtraction would, and does not shield a coupon or a hand-edited order
 *    total from skewing it. What reading buys instead: this class stays
 *    bound to WooCommerce's own definition of "still refundable", and
 *    follows it if that definition ever changes. The protection that does
 *    hold, and is real: no amount here is ever produced by differencing the
 *    WooCommerce and offline channels against each other -- that is what
 *    would let a booking report money nobody paid.
 * 2. Amounts are derived, statuses are stored. Booking lists filter on
 *    payment_status with meta_query and a derived value cannot be queried in
 *    SQL; no query anywhere filters on an amount.
 * 3. The offline channel's base IS derived -- from booking meta, total minus
 *    remaining -- but only once payment_status proves the money actually
 *    arrived. It is live only when the booking has no paid WooCommerce order
 *    that closes it -- any paid order for a booking whose remainder is
 *    collected online, a pointed-at one for a booking collected at pickup
 *    (a remaining-payment order that is no longer the link counts as money
 *    but does not settle money taken by hand) -- and both directions, paid and refunded, share that same liveness gate
 *    (see resolveOfflineChannel()): a payment_status outside the proof set
 *    now zeroes both legs together, instead of only one going dark while the
 *    other stays lit. This does NOT make refunded() <= paid() a general
 *    invariant -- once the gate is open, "total - remaining" and the stored
 *    _mhmrentiva_refunded_amount are still two independently maintained
 *    values with no arithmetic tie between them. refundableManual() is
 *    refunded by hand: there is no gateway behind it to send the refund
 *    through.
 *
 * @since 6.1.0
 */
final class PaymentState {

	/**
	 * @param int[] $order_ids Paid WooCommerce orders, in payment order.
	 */
	private function __construct(
		private readonly array  $order_ids,
		private readonly int    $wc_paid,
		private readonly int    $wc_refunded,
		private readonly int    $wc_refundable,
		private readonly string $currency,
		private readonly int    $offline_paid,
		private readonly int    $offline_refunded,
		private readonly bool   $mixed_currency = false,
		private readonly int    $wc_paid_tax = 0,
		private readonly bool   $unattributable = false,
		private readonly int    $wc_retained = 0,
		private readonly bool   $offline_open = false,
	) {
	}

	/**
	 * Snapshots handed out by forBookingCached() in this request.
	 *
	 * @var array<int, self>
	 */
	private static array $cache = array();

	/** Whether the hooks that empty $cache are in place. */
	private static bool $cache_hooks = false;

	/**
	 * Resolve one consistent snapshot of a booking's payment state.
	 *
	 * Named forBooking() rather than for(): `for` is a reserved
	 * word and, while PHP 7+ accepts it as a method name, it reads badly at
	 * every call site.
	 *
	 * @param bool $fresh Read the booking's orders from the database even when
	 *                    this request has loaded them already: WooCommerce keeps
	 *                    a loaded order for the rest of the request, so an order
	 *                    another request has paid since still reads unpaid. For
	 *                    a decision taken under a lock.
	 */
	public static function forBooking(int $booking_id, bool $fresh = false): self
	{
		if ($fresh) {
			// The pointers below are read through the meta API.
			wp_cache_delete($booking_id, 'post_meta');
		}

		$online     = RemainingPolicy::ONLINE === RemainingPolicy::of_booking($booking_id);
		$candidates = self::candidateOrders($booking_id, $online);
		if ($fresh && function_exists('wc_get_order')) {
			self::forgetLoadedOrders($candidates);
		}

		$order_ids = self::resolvePaidOrders($booking_id, $online, $candidates);

		// What closes the offline channel: for a booking collected at pickup, a
		// paid order it points at -- not a remaining-payment order that is no
		// longer its link, which counts as money but cannot say that money
		// taken by hand, or a refund owed by hand, is settled.
		$closing_orders = $online
			? $order_ids
			: array_values(array_intersect($order_ids, array_map('intval', self::pointerOrders($booking_id))));

		$unattributable = false;

		$paid       = 0;
		$paid_tax   = 0;
		$refunded   = 0;
		$retained   = 0;
		$refundable = 0;
		$currency   = '';
		$mixed      = false;

		foreach ($order_ids as $order_id) {
			$order = wc_get_order($order_id);

			if (! $order instanceof \WC_Order) {
				continue;
			}

			if ($online && ! $unattributable && self::orderCarriesOtherItems($order, $booking_id)) {
				$unattributable = true;
			}

			$order_total    = Money::toMinor($order->get_total());
			$order_refunded = Money::toMinor($order->get_total_refunded());

			$paid     += $order_total;
			$refunded += $order_refunded;
			// get_remaining_refund_amount() returns a MAJOR-unit string.
			$refundable += Money::toMinor($order->get_remaining_refund_amount());

			// Each order on the basis it was priced in, not today's setting: the
			// store can switch between prices with and without tax after payment.
			$order_tax        = 0;
			$order_refund_tax = 0;
			if (! $order->get_prices_include_tax()) {
				$order_tax        = Money::toMinor($order->get_total_tax());
				$paid_tax        += $order_tax;
				$order_refund_tax = self::taxInRefunds($order, $order_total, $order_tax, $order_refunded);
			}
			// What this order still holds, on the price basis. Never below 0: a
			// refund larger than what it counts for cannot eat into another order.
			$retained += max(0, $order_total - $order_tax - ( $order_refunded - $order_refund_tax ));

			if ($currency === '') {
				$currency = (string) $order->get_currency();
			} elseif ($currency !== (string) $order->get_currency()) {
				// Summing across currencies produces a number with no meaning
				// and labels it with whichever currency happened to be first.
				// This ecosystem ships a per-order currency switcher, so this
				// is not hypothetical.
				$mixed = true;
			}
		}

		if ($currency === '') {
			$currency = function_exists('get_woocommerce_currency') ? (string) get_woocommerce_currency() : '';
		}

		list( $offline_paid, $offline_refunded, $offline_open ) = self::resolveOfflineChannel($booking_id, $closing_orders);

		return new self(
			$order_ids,
			$paid,
			$refunded,
			$refundable,
			$currency,
			$offline_paid,
			$offline_refunded,
			$mixed,
			$paid_tax,
			$unattributable,
			$retained,
			$offline_open
		);
	}

	/**
	 * The tax inside what was refunded from an order priced without tax, in
	 * minor units.
	 *
	 * The order's get_total_refunded() carries tax: a full refund of 90 + 18 tax is 108.
	 * Each refund is read on its own. One made line by line records the tax it
	 * gave back, and that figure is read. One of an amount only -- the kind
	 * this plugin's refund flow makes -- records no tax, so its tax is the
	 * order's own share of tax in that amount. An order refunded in full gives
	 * back exactly its tax, and never more.
	 */
	private static function taxInRefunds(\WC_Order $order, int $order_total, int $order_tax, int $order_refunded): int
	{
		if ($order_refunded <= 0 || $order_tax <= 0 || $order_total <= 0) {
			return 0;
		}
		if ($order_refunded >= $order_total) {
			return $order_tax;
		}

		$tax = 0;
		foreach ($order->get_refunds() as $refund) {
			// Its tax lines, as WooCommerce's get_total_tax_refunded() sums them.
			$recorded = 0;
			foreach ($refund->get_items('tax') as $line) {
				if ($line instanceof \WC_Order_Item_Tax) {
					$recorded += abs(Money::toMinor($line->get_tax_total())) + abs(Money::toMinor($line->get_shipping_tax_total()));
				}
			}
			// A refund made line by line says what tax it gave back, 0
			// included; only a refund of an amount alone gets a share.
			$by_line = array() !== $refund->get_items(array( 'line_item', 'fee', 'shipping' ));
			if ($recorded > 0 || $by_line) {
				$tax += $recorded;
				continue;
			}
			$tax += (int) round(abs(Money::toMinor($refund->get_amount())) * $order_tax / $order_total);
		}

		return min($order_tax, $tax);
	}

	/**
	 * The forBooking() snapshot, kept for the rest of the request: for display
	 * surfaces that ask about the same booking many times in one page. A decision -- a
	 * refund, an order, a cancellation -- always calls forBooking().
	 *
	 * Emptied when an order changes status or is refunded, and when a booking's
	 * payment meta or one of its order pointers is written, so a page that
	 * changes the money and then shows it reads the new figures.
	 */
	public static function forBookingCached(int $booking_id): self
	{
		if (! self::$cache_hooks) {
			self::$cache_hooks = true;

			$flush = array( self::class, 'flushCache' );
			add_action('woocommerce_order_status_changed', $flush, 10, 0);
			add_action('woocommerce_order_refunded', $flush, 10, 0);

			$on_meta = array( self::class, 'flushCacheOnMeta' );
			add_action('added_post_meta', $on_meta, 10, 3);
			add_action('updated_post_meta', $on_meta, 10, 3);
			add_action('deleted_post_meta', $on_meta, 10, 3);
		}

		if (! isset(self::$cache[ $booking_id ])) {
			self::$cache[ $booking_id ] = self::forBooking($booking_id);
		}

		return self::$cache[ $booking_id ];
	}

	/** Forget every snapshot forBookingCached() handed out. */
	public static function flushCache(): void
	{
		self::$cache = array();
	}

	/**
	 * Hooked to the post meta write actions: forget a booking's snapshot when
	 * its payment meta, a refund record, an order pointer or its remainder
	 * policy is written.
	 *
	 * @param mixed $meta_ids  Unused.
	 * @param mixed $object_id The post the meta belongs to.
	 * @param mixed $meta_key  The meta key written.
	 */
	public static function flushCacheOnMeta($meta_ids, $object_id, $meta_key): void
	{
		$key = (string) $meta_key;

		if (0 !== strpos($key, '_mhmrentiva_')) {
			return;
		}

		if (false === strpos($key, 'payment')
			&& false === strpos($key, 'order_id')
			&& false === strpos($key, 'refund')
			&& RemainingPolicy::BOOKING_META !== $key
		) {
			return;
		}

		unset(self::$cache[ (int) $object_id ]);
	}

	// The booking id is deliberately NOT kept as a property. PHPStan level 5
	// catches write-only state, and nothing here ever reads it back --
	// resolveOfflineChannel() takes it as a parameter from this scope instead.
	// If a later change needs the object to carry its own identity, it gets
	// added together with the caller that needs it.

	/**
	 * The orders whose money actually arrived, original first.
	 *
	 * `resolve_wc_order_id()` knows four legacy keys but not the
	 * remaining-payment order, which is why the refund subsystem never saw the
	 * second half of a deposit booking's money.
	 *
	 * A booking collected at pickup reads its two pointers, and then the
	 * remaining-payment orders built for it that are no longer its link:
	 * re-pricing builds a new link and leaves the old order as it is, and a
	 * payment already started on it can still complete. Money that arrived
	 * through such an order is this booking's, counted and refunded with the
	 * rest; the order-status handler still reports it for a human, and the
	 * checkout still refuses a new payment on it
	 * (WooCommerceBridge::stale_remaining_order_notice()). Any other paid order
	 * that is not the booking's link -- one without the remaining-payment mark
	 * -- stays out, as before. A booking whose remainder is collected online is
	 * paid only through orders built for it, so every order carrying its id --
	 * on a line item or on the order -- is its money and counts (still
	 * reported when it was not the link). The pointers come first, so an order
	 * whose own booking id was overwritten is still found, and each order
	 * counts once.
	 *
	 * @param int[]|null $candidates The orders to read; candidateOrders() when null.
	 * @return int[]
	 */
	private static function resolvePaidOrders(int $booking_id, bool $online = false, ?array $candidates = null): array
	{
		if (! function_exists('wc_get_order')) {
			return array();
		}

		$paid = array();

		foreach ($candidates ?? self::candidateOrders($booking_id, $online) as $order_id) {
			$order_id = (int) $order_id;
			if ($order_id <= 0 || in_array($order_id, $paid, true)) {
				continue;
			}

			$order = wc_get_order($order_id);

			// get_date_paid() rather than is_paid(): is_paid() is status-based
			// and a fully refunded order sits in `refunded`, which would drop
			// it from the set and take its refund history with it.
			if ($order instanceof \WC_Order && $order->get_date_paid() !== null) {
				$paid[] = $order_id;
			}
		}

		return $paid;
	}

	/**
	 * The orders that may hold this booking's money, paid or not: its two
	 * pointers first, then the orders found for it -- see foundOrders().
	 *
	 * @return int[]
	 */
	private static function candidateOrders(int $booking_id, bool $online): array
	{
		return array_merge(self::pointerOrders($booking_id), self::foundOrders($booking_id, $online));
	}

	/**
	 * The booking's two pointers: its own order and its remaining-payment link.
	 *
	 * @return int[]
	 */
	private static function pointerOrders(int $booking_id): array
	{
		return array(
			BookingQueryHelper::resolve_wc_order_id($booking_id),
			(int) get_post_meta($booking_id, '_mhmrentiva_remaining_order_id', true),
		);
	}

	/**
	 * The orders found for a booking besides its pointers, in id order. For a
	 * booking whose remainder is collected online, every order carrying its id;
	 * for one collected at pickup, its remaining-payment orders only -- both
	 * marks on the order, its id and `_mhmrentiva_is_remaining_payment` -- so a
	 * link that re-pricing replaced is still seen.
	 *
	 * @return int[]
	 */
	private static function foundOrders(int $booking_id, bool $online): array
	{
		$found = $online
			? array_merge(self::ordersWithBookingLine($booking_id), self::ordersWithBookingMeta($booking_id))
			: self::remainingOrdersOfBooking($booking_id);

		$found = array_values(array_unique(array_map('intval', $found)));
		sort($found);

		return $found;
	}

	/**
	 * Does one of this booking's orders hold money, or is money on its way
	 * through one? Any of the same orders forBooking() reads, from the
	 * database, in one pass:
	 *
	 * - money arrived through it (a payment date), refunded since or not;
	 * - its status says paid (WooCommerce's paid statuses, is_paid()) though
	 *   no payment date is written yet: the order tables store writes the
	 *   status before the payment date, a cancelled order can still be paid,
	 *   and an order set to processing by hand on a store whose orders skip
	 *   processing never gets a date -- money on its way or declared received;
	 * - it still waits for its payment: pending, on hold (a bank transfer not
	 *   yet received) or failed (a payment that can be tried again).
	 *
	 * A cancelled or refunded order nothing was paid through holds nothing.
	 * Wider than forBooking()'s paid orders, which count only dated payments;
	 * it does not change them.
	 *
	 * For a booking collected at pickup, a remaining-payment order that is no
	 * longer its link counts only once paid: re-pricing leaves the old order
	 * unpaid and unpayable (the checkout refuses it), and waiting on it would
	 * hold the booking's vehicle and side for ever.
	 */
	public static function hasOrderMoneyCommitted(int $booking_id): bool
	{
		if (! function_exists('wc_get_order')) {
			return false;
		}

		wp_cache_delete($booking_id, 'post_meta');
		$online   = RemainingPolicy::ONLINE === RemainingPolicy::of_booking($booking_id);
		$positive = static fn(array $ids): array => array_values(array_unique(array_filter(
			array_map('intval', $ids),
			static fn(int $order_id): bool => $order_id > 0
		)));
		$pointers = $positive(self::pointerOrders($booking_id));
		$found    = $positive(self::foundOrders($booking_id, $online));
		self::forgetLoadedOrders(array_merge($pointers, $found));

		foreach ($positive(array_merge($pointers, $found)) as $order_id) {
			$order = wc_get_order($order_id);
			if (! $order instanceof \WC_Order) {
				continue;
			}
			if (null !== $order->get_date_paid() || $order->is_paid()) {
				return true;
			}
			$waits = $online || in_array($order_id, $pointers, true);
			if ($waits && $order->has_status(array( 'pending', 'on-hold', 'failed' ))) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Drop these orders from WooCommerce's in-request order cache, so the next
	 * wc_get_order() reads them from the database.
	 *
	 * With WooCommerce's "HPOS Data Caching" feature on, the order tables' data
	 * store also keeps each order's row and meta in a cache of its own; that is
	 * emptied too, or the order would be built again from the old row.
	 *
	 * @param int[] $order_ids
	 */
	public static function forgetLoadedOrders(array $order_ids): void
	{
		if (! function_exists('wc_get_container') || ! class_exists(\Automattic\WooCommerce\Caches\OrderCache::class)) {
			return;
		}

		$ids = array_values(array_filter(array_map('intval', $order_ids), static fn(int $order_id): bool => $order_id > 0));
		if (array() === $ids) {
			return;
		}

		$order_cache = wc_get_container()->get(\Automattic\WooCommerce\Caches\OrderCache::class);
		foreach ($ids as $order_id) {
			$order_cache->remove($order_id);
		}

		// The setting's reader is in WooCommerce 9.6 and later.
		$order_util = 'Automattic\WooCommerce\Utilities\OrderUtil';
		if (! is_callable(array( $order_util, 'custom_orders_table_datastore_cache_enabled' ))
			|| ! call_user_func(array( $order_util, 'custom_orders_table_datastore_cache_enabled' ))) {
			return;
		}

		// The data store's own eviction, which WooCommerce calls when it writes
		// order rows around its CRUD layer. Named as a string: the class is
		// WooCommerce's, and only the order tables store has it.
		$tables_store = 'Automattic\\WooCommerce\\Internal\\DataStores\\Orders\\OrdersTableDataStore';
		if (class_exists($tables_store)) {
			$store = wc_get_container()->get($tables_store);
			if (is_object($store) && method_exists($store, 'clear_cached_data')) {
				$store->clear_cached_data($ids);
			}
		}
	}

	/**
	 * Orders with a line item carrying this booking's id. Order items live in
	 * WooCommerce's own item tables under both order storages.
	 *
	 * @return int[]
	 */
	private static function ordersWithBookingLine(int $booking_id): array
	{
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- money state, read from the database; one booking's lines.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT oi.order_id FROM {$wpdb->prefix}woocommerce_order_items oi
				INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta im ON im.order_item_id = oi.order_item_id
				WHERE oi.order_item_type = 'line_item' AND im.meta_key = '_mhmrentiva_booking_id' AND im.meta_value = %s",
				(string) $booking_id
			)
		);

		return array_map('intval', is_array($ids) ? $ids : array());
	}

	/**
	 * Orders whose own `_mhmrentiva_booking_id` is this booking, in either
	 * order storage.
	 *
	 * @return int[]
	 */
	private static function ordersWithBookingMeta(int $booking_id): array
	{
		$hpos = class_exists(\Automattic\WooCommerce\Utilities\OrderUtil::class)
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

		if ($hpos && function_exists('wc_get_orders')) {
			/** @var array<int|string>|\stdClass $ids 'return' => 'ids': order IDs. */
			$ids = wc_get_orders(
				array(
					'limit'      => -1,
					'return'     => 'ids',
					// 'all', not 'any': 'any' leaves trashed orders out.
					'status'     => 'all',
					'type'       => 'shop_order',
					'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one booking's orders.
						array(
							'key'   => '_mhmrentiva_booking_id',
							'value' => (string) $booking_id,
						),
					),
				)
			);

			return array_map('intval', is_array($ids) ? $ids : array());
		}

		// The posts store drops a caller's meta_query (see
		// BookingEditPriceFloor::has_remaining_order()); the orders are posts.
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- money state, read from the database; one booking's orders.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} b ON b.post_id = p.ID AND b.meta_key = '_mhmrentiva_booking_id' AND b.meta_value = %s
				WHERE p.post_type = 'shop_order'",
				(string) $booking_id
			)
		);

		return array_map('intval', is_array($ids) ? $ids : array());
	}

	/**
	 * This booking's remaining-payment orders -- its id and the
	 * remaining-payment mark both on the order -- in either order storage, in
	 * any status.
	 *
	 * @return int[]
	 */
	private static function remainingOrdersOfBooking(int $booking_id): array
	{
		$hpos = class_exists(\Automattic\WooCommerce\Utilities\OrderUtil::class)
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

		if (! $hpos) {
			return self::remainingOrdersInPosts($booking_id);
		}

		if (! function_exists('wc_get_orders')) {
			return array();
		}

		/** @var array<int|string>|\stdClass $ids 'return' => 'ids': order IDs. */
		$ids = wc_get_orders(
			array(
				'limit'      => -1,
				'return'     => 'ids',
				// 'all', not 'any': 'any' leaves trashed orders out.
				'status'     => 'all',
				'type'       => 'shop_order',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one booking's orders.
					array(
						'key'   => '_mhmrentiva_booking_id',
						'value' => (string) $booking_id,
					),
					array(
						'key'   => '_mhmrentiva_is_remaining_payment',
						'value' => '1',
					),
				),
			)
		);

		return array_map('intval', is_array($ids) ? $ids : array());
	}

	/**
	 * The posts-store half of remainingOrdersOfBooking(): the posts store drops
	 * a caller's meta_query (see BookingEditPriceFloor::has_remaining_order()),
	 * so the order posts are asked directly.
	 *
	 * @internal Public for its test only.
	 * @return int[]
	 */
	public static function remainingOrdersInPosts(int $booking_id): array
	{
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- money state, read from the database; one booking's orders.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} b ON b.post_id = p.ID AND b.meta_key = '_mhmrentiva_booking_id' AND b.meta_value = %s
				INNER JOIN {$wpdb->postmeta} r ON r.post_id = p.ID AND r.meta_key = '_mhmrentiva_is_remaining_payment' AND r.meta_value = '1'
				WHERE p.post_type = 'shop_order'
				ORDER BY p.ID",
				(string) $booking_id
			)
		);

		return array_map('intval', is_array($ids) ? $ids : array());
	}

	/**
	 * Does this order carry anything besides this booking -- another booking's
	 * line or another product's? Its total is then not this booking's money
	 * alone, and no per-line share is recorded.
	 *
	 * A line without a booking id is this booking's only in an order of one
	 * line whose own booking id is this booking (orders from before line ids).
	 */
	public static function orderCarriesOtherItems(\WC_Order $order, int $booking_id): bool
	{
		$lines  = 0;
		$linked = 0;

		foreach ($order->get_items() as $item) {
			++$lines;
			$id = (int) $item->get_meta('_mhmrentiva_booking_id', true);

			if ($id > 0) {
				++$linked;
				if ($id !== $booking_id) {
					return true;
				}
			}
		}

		if (0 === $linked) {
			return $lines > 1 || (int) $order->get_meta('_mhmrentiva_booking_id', true) !== $booking_id;
		}

		return $linked < $lines;
	}

	/**
	 * Money taken outside WooCommerce, both directions, behind one gate.
	 *
	 * Both legs share a single predicate on purpose. They used to differ:
	 * offline_paid demanded a payment_status that proves money arrived, while
	 * offline_refunded only demanded the absence of a WooCommerce order. A
	 * booking cancelled by AutoCancel while carrying a refund record therefore
	 * reported refunded() > paid() -- money returned that was never received.
	 *
	 * The gate itself: _mhmrentiva_remaining_amount is written for deposit
	 * bookings only, so "total - remaining" on a full-payment offline booking
	 * would read the entire price as paid before anyone had paid a lira.
	 * 'cancelled' is not proof of payment, and it is not proof of a refund.
	 *
	 * Sharing the gate does not make refunded() <= paid() a general
	 * invariant. Once the gate is open (a proof status is present),
	 * "total - remaining" and _mhmrentiva_refunded_amount are still two
	 * independently maintained values with no arithmetic tie between them --
	 * a 'paid' deposit booking whose full amount is still sitting in
	 * remaining, alongside an unrelated refund record, reports paid() === 0
	 * and refunded() > 0 by the same arithmetic. What this method fixes is
	 * liveness parity: a status outside the proof set now zeroes both legs
	 * together, rather than only one of them.
	 *
	 * @param int[] $closing_orders The paid orders that close the channel: all
	 *                              of them for a booking whose remainder is
	 *                              collected online, the pointed-at ones for
	 *                              one collected at pickup.
	 * @return array{0: int, 1: int, 2: bool} paid, refunded -- both in minor
	 *                                        units -- and whether the channel is open.
	 */
	private static function resolveOfflineChannel(int $booking_id, array $closing_orders): array
	{
		// With a paid WooCommerce order present, WooCommerce is the authority
		// and the offline channel is not live at all.
		if (! empty($closing_orders)) {
			return array( 0, 0, false );
		}

		$status = (string) get_post_meta($booking_id, '_mhmrentiva_payment_status', true);

		if (! in_array($status, array( 'paid', 'partially_refunded', 'refunded' ), true)) {
			return array( 0, 0, false );
		}

		$total     = Money::toMinor( (float) get_post_meta($booking_id, '_mhmrentiva_total_price', true));
		$remaining = Money::toMinor( (float) get_post_meta($booking_id, '_mhmrentiva_remaining_amount', true));
		$refunded  = max(0, (int) get_post_meta($booking_id, '_mhmrentiva_refunded_amount', true));

		return array( max(0, $total - $remaining), $refunded, true );
	}

	/**
	 * Is the offline channel live -- money proven taken outside WooCommerce,
	 * with no paid order the booking points at?
	 *
	 * While it is, _mhmrentiva_refunded_amount is that channel's own record of
	 * what was given back by hand: refunded() reads it back as such. Beside a
	 * paid remaining-payment order that is no longer the link, an order
	 * refund must therefore not write its booking-wide figure there, or the
	 * record would read itself back and grow on every refund event.
	 */
	public function isOfflineChannelOpen(): bool
	{
		return $this->offline_open;
	}

	/**
	 * Money taken outside WooCommerce, in minor units, whatever the orders
	 * hold. Not zeroed for a mixed currency: it is the question "was money
	 * taken by hand", asked before building an order (the hybrid guard).
	 */
	public function paidOffline(): int
	{
		return $this->offline_paid;
	}

	/**
	 * @return int[]
	 */
	public function orders(): array
	{
		return $this->order_ids;
	}

	/**
	 * Money that arrived, across both channels. A reporting figure -- never a
	 * refund amount.
	 *
	 * Refunds never read paid() itself: they read refundableAuto() for the
	 * WooCommerce channel and refundableManual() for the offline one, each
	 * bound to that channel's own record of what is still owed back.
	 *
	 * Zeroed when isMixedCurrency(): the sum would be a number with
	 * no meaning wearing whichever currency happened to arrive first. Zero is
	 * the less wrong of two wrong answers -- see the class docblock and
	 * MixedCurrencyTest for the consumers this deliberately makes read 0.
	 */
	public function paid(): int
	{
		if ($this->mixed_currency) {
			return 0;
		}

		return $this->wc_paid + $this->offline_paid;
	}

	/**
	 * Money that arrived, on the basis the booking's own amounts are on -- the
	 * figure to set against its total, deposit or remaining amount.
	 *
	 * The booking's amounts are on the basis prices are entered in. With
	 * prices entered without tax, a paid order's total carries the tax on top
	 * (10 entered, 12 charged), so paid() set against a booking total leaves
	 * the remaining amount short by that tax. Here an order priced without
	 * tax counts without its tax -- read from the order itself, so a later
	 * change of the store setting does not move what an earlier order counts
	 * as. The offline channel is total less remaining already, on the
	 * booking's basis.
	 *
	 * Zeroed when isMixedCurrency(), for the same reason as paid().
	 */
	public function paidOnPriceBasis(): int
	{
		if ($this->mixed_currency) {
			return 0;
		}

		return $this->wc_paid - $this->wc_paid_tax + $this->offline_paid;
	}

	/**
	 * Money that arrived through WooCommerce orders and stayed there, on the
	 * booking's price basis: paid, less the tax of orders priced without tax,
	 * less what was refunded -- itself without the tax it gave back on those
	 * orders, so a fully refunded order counts 0, not minus its tax. Each order
	 * counts at least 0. The offline channel is not in it.
	 *
	 * The figure to set against the booking total when every payment goes
	 * through an order -- a booking whose remainder is collected online: what
	 * is still owed is the total less this.
	 *
	 * Zeroed when isMixedCurrency(), for the same reason as paid().
	 */
	public function paidThroughOrders(): int
	{
		if ($this->mixed_currency) {
			return 0;
		}

		return $this->wc_retained;
	}

	/**
	 * True when a booking whose remainder is collected online sits in a paid
	 * order with other items -- another booking's line or another product's.
	 * Its share of that order cannot be told apart from the order total, so no
	 * automatic money path (refund, remaining-payment order, expiry) may act
	 * on it; a human settles it.
	 *
	 * Always false for a booking collected at pickup, whose shared orders keep
	 * their long-standing handling.
	 */
	public function isUnattributable(): bool
	{
		return $this->unattributable;
	}

	/**
	 * Zeroed when isMixedCurrency(), for the same reason as paid().
	 */
	public function refunded(): int
	{
		if ($this->mixed_currency) {
			return 0;
		}

		return $this->wc_refunded + $this->offline_refunded;
	}

	/**
	 * What WooCommerce itself says is still refundable.
	 *
	 * Zeroed when isMixedCurrency(): this is what makes refundable() (and
	 * every refund entry point that reads it) treat a mixed-currency booking
	 * as having nothing safe to move automatically.
	 */
	public function refundableAuto(): int
	{
		return $this->mixed_currency ? 0 : $this->wc_refundable;
	}

	/**
	 * Offline money still owed back. It cannot go through a gateway, so the
	 * refund flow classifies it as a manual refund.
	 *
	 * Zeroed when isMixedCurrency(), for the same reason as refundableAuto().
	 */
	public function refundableManual(): int
	{
		if ($this->mixed_currency) {
			return 0;
		}

		return max(0, $this->offline_paid - $this->offline_refunded);
	}

	public function refundable(): int
	{
		return $this->refundableAuto() + $this->refundableManual();
	}

	public function currency(): string
	{
		return $this->currency;
	}

	/**
	 * True when this booking's paid orders do not all share one currency.
	 *
	 * This ecosystem ships a per-order currency switcher, so two of a
	 * booking's orders (deposit, remaining) can legitimately be paid in
	 * different currencies. Summing them (paid(), refunded(), the
	 * refundable*() family) would produce a number with no meaning, labelled
	 * with whichever currency happened to be seen first -- and the refund
	 * flow reading a resulting refundable() of 0 as "nothing to refund" would
	 * close a real obligation silently. currency() itself is NOT affected: it
	 * still reports the first order's currency, exactly the value this method
	 * exists to warn a caller not to trust for the total.
	 */
	public function isMixedCurrency(): bool
	{
		return $this->mixed_currency;
	}

	public function isFullyRefunded(): bool
	{
		return $this->paid() > 0 && $this->refunded() >= $this->paid();
	}
}
