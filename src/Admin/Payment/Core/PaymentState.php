<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\Core;

use MHMRentiva\Admin\Core\Utilities\BookingQueryHelper;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\PickupPayment;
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
 *    arrived. It is live only when the booking has no paid WooCommerce order,
 *    and both directions, paid and refunded, share that same liveness gate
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
	 * @param array<int, array{paid: int, refunded: int, left: int, shared: bool, known: bool}> $own
	 *        This booking's part of each paid order, by order id.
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
		private readonly bool   $shared = false,
		private readonly array  $own = array(),
		private readonly int    $booking_id = 0,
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

		$unattributable = false;
		$shared         = false;
		$own            = array();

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

			$own[ $order_id ] = self::shareOf($order, $booking_id);
			$shared           = $shared || $own[ $order_id ]['shared'];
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

		if ($currency === '' && function_exists('wc_get_order') && PayAtPickup::is_marked($booking_id)) {
			// Paid at pickup: what was collected is in the currency its order was priced in.
			$order    = wc_get_order(BookingQueryHelper::resolve_wc_order_id($booking_id));
			$currency = $order instanceof \WC_Order ? (string) $order->get_currency() : '';
		}
		if ($currency === '') {
			$currency = function_exists('get_woocommerce_currency') ? (string) get_woocommerce_currency() : '';
		}

		list( $offline_paid, $offline_refunded ) = self::resolveOfflineChannel($booking_id, $order_ids);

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
			$shared,
			$own,
			$booking_id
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
			&& false === strpos($key, 'collected')
			&& RemainingPolicy::BOOKING_META !== $key
		) {
			return;
		}

		unset(self::$cache[ (int) $object_id ]);
	}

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
	 * rest. Like any paid order it closes the offline channel: a booking is
	 * never read as order money and money taken by hand at once, the shape the
	 * refund flow, the re-pricing and the refund writer all rule out. The
	 * order-status handler flags such a payment for a human
	 * (`_mhmrentiva_payment_mismatch`, reason `not_link`), and the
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
	 * None for a booking paid at pickup: the business takes the money itself,
	 * and the booking holds the one record of it (PickupPayment). Its order may
	 * be moved to a paid status as well; that is the same money.
	 *
	 * @return int[]
	 */
	private static function candidateOrders(int $booking_id, bool $online): array
	{
		if (PayAtPickup::is_marked($booking_id)) {
			return array();
		}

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
	 * marks on the order, its id and `_mhmrentiva_is_remaining_payment`, and
	 * its id on a line item -- so a link that re-pricing replaced is still
	 * seen. The line is required because the order-status handler reaches a
	 * booking through its order lines only: an order it cannot reach would be
	 * counted, and close the offline channel, without the payment being
	 * flagged for a human.
	 *
	 * A payment date written with no status change runs no status handler, for
	 * a pointed-at order as for these. WooCommerce's default payment
	 * transitions (to processing or completed) change the status with it; a
	 * filter that keeps an order's status on payment does not.
	 *
	 * @return int[]
	 */
	private static function foundOrders(int $booking_id, bool $online): array
	{
		$found = $online
			? array_merge(self::ordersWithBookingLine($booking_id), self::ordersWithBookingMeta($booking_id))
			: array_intersect(self::remainingOrdersOfBooking($booking_id), self::ordersWithBookingLine($booking_id));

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
	 * longer its link counts once paid, or while on hold: a bank transfer the
	 * customer was told to make can still arrive, and an operator who knows it
	 * will not cancels the order. Pending or failed, it waits for nothing --
	 * the checkout refuses a new payment on it -- and holding the booking's
	 * vehicle and side for it would hold them for ever.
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
			$waiting = $online || in_array($order_id, $pointers, true)
				? array( 'pending', 'on-hold', 'failed' )
				: array( 'on-hold' );
			if ($order->has_status($waiting)) {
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
			// The refunds of an order and their sums are kept apart from it
			// (WC_Order::get_refunds(), get_total_refunded() and the like).
			foreach (array( 'refund_ids', 'total_refunded', 'total_tax_refunded', 'total_shipping_refunded', 'total_shipping_tax_refunded' ) as $key) {
				wp_cache_delete(\WC_Cache_Helper::get_cache_prefix('orders') . $key . $order_id, 'orders');
			}
			wp_cache_delete('order-items-' . $order_id, 'orders');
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
	 * Is this order's money shared between this booking and something else?
	 *
	 * The question orderCarriesOtherItems() asks, except for an old order with
	 * no booking id anywhere on it: a booking collected at pickup reaches an
	 * order only through its own pointers and its remaining-payment orders, so
	 * a single line there is this booking's.
	 */
	private static function orderIsShared(\WC_Order $order, int $booking_id, bool $online): bool
	{
		if (! self::orderCarriesOtherItems($order, $booking_id)) {
			return false;
		}

		return $online
			|| count($order->get_items()) > 1
			|| (int) $order->get_meta('_mhmrentiva_booking_id', true) > 0
			|| array() !== self::bookingLineIds($order, $booking_id, false);
	}

	/**
	 * The ids of the order lines that carry a booking id: this booking's, or
	 * any other booking's.
	 *
	 * @return int[]
	 */
	private static function bookingLineIds(\WC_Order $order, int $booking_id, bool $own = true): array
	{
		$ids = array();
		foreach ($order->get_items() as $item) {
			$id = (int) $item->get_meta('_mhmrentiva_booking_id', true);
			if ($id > 0 && $own === ( $id === $booking_id )) {
				$ids[] = (int) $item->get_id();
			}
		}

		return $ids;
	}

	/**
	 * This booking's part of one of its orders, in minor units with tax: what
	 * it was charged, what was given back, and what is left to give back.
	 *
	 * An order of its own is its part in full. In a shared order it is the
	 * booking's own lines, less their part of a discount the lines do not
	 * carry (chargedOnLines()). A refund of an amount alone names no line, so it is
	 * nobody's share -- until the order is refunded in full, when every share
	 * is back. A shared order in which this booking has no line of its own has
	 * no share to read: `known` is false and the figures are the order's.
	 *
	 * @return array{paid: int, refunded: int, left: int, shared: bool, known: bool}
	 */
	public static function shareOf(\WC_Order $order, int $booking_id): array
	{
		$online   = RemainingPolicy::ONLINE === RemainingPolicy::of_booking($booking_id);
		$shared   = self::orderIsShared($order, $booking_id, $online);
		$line_ids = $shared ? self::bookingLineIds($order, $booking_id) : array();
		$left     = max(0, Money::toMinor($order->get_remaining_refund_amount()));

		if (array() === $line_ids) {
			return array(
				'paid'     => Money::toMinor($order->get_total()),
				'refunded' => Money::toMinor($order->get_total_refunded()),
				'left'     => $left,
				'shared'   => $shared,
				'known'    => ! $shared,
			);
		}

		$charged  = self::chargedOnLines($order);
		$paid     = 0;
		$refunded = 0;
		foreach ($order->get_items() as $item) {
			if (! $item instanceof \WC_Order_Item_Product || ! in_array( (int) $item->get_id(), $line_ids, true)) {
				continue;
			}
			$taxes = self::lineTaxes($item);
			$line  = $charged[ (int) $item->get_id() ] ?? 0;
			$back  = $left <= 0 ? $line : self::refundedOnLine($order, (int) $item->get_id());

			// WooCommerce's order screen gives back the net amount and each tax
			// rounded on its own. What that rounding can leave behind, half a
			// minor unit a part, is not money still held.
			if ($back > 0 && $line - $back <= intdiv(1 + count($taxes), 2)) {
				$back = $line;
			}

			$paid     += $line;
			$refunded += min($line, $back);
		}

		return array(
			'paid'     => $paid,
			'refunded' => $refunded,
			'left'     => min($left, $paid - $refunded),
			'shared'   => true,
			'known'    => true,
		);
	}

	/**
	 * What the booking's own lines on this order were charged, in minor units
	 * with tax, before a discount written beside them; null when no line names
	 * the booking.
	 */
	public static function lineOf(\WC_Order $order, int $booking_id): ?int
	{
		$charged = null;
		foreach ($order->get_items() as $item) {
			if ($item instanceof \WC_Order_Item_Product && $booking_id === (int) $item->get_meta('_mhmrentiva_booking_id', true)) {
				$charged = (int) $charged + self::chargedOnLine($item);
			}
		}

		return $charged;
	}

	/**
	 * The taxes charged on an order line, zero ones left out.
	 *
	 * @return float[]
	 */
	private static function lineTaxes(\WC_Order_Item_Product|\WC_Order_Item_Fee|\WC_Order_Item_Shipping $item): array
	{
		return array_filter(array_map('floatval', (array) ( $item->get_taxes()['total'] ?? array() )));
	}

	/**
	 * What an order line was charged, with tax, in minor units. The taxes as
	 * stored: get_total_tax() may be a sum of taxes rounded one by one, a cent
	 * off what was charged.
	 */
	public static function chargedOnLine(\WC_Order_Item_Product|\WC_Order_Item_Fee|\WC_Order_Item_Shipping $item): int
	{
		$taxes = self::lineTaxes($item);

		return Money::toMinor( (float) $item->get_total() + ( array() === $taxes ? (float) $item->get_total_tax() : (float) array_sum($taxes) ));
	}

	/**
	 * What each product line of an order was really charged, in minor units
	 * with tax: line id => amount. A coupon is in the line totals already; a
	 * discount written as a negative fee, or taken off the order total alone,
	 * is not, and the lines then add up to more than was paid. It comes off
	 * every line in proportion, to the last minor unit.
	 *
	 * @return array<int, int>
	 */
	private static function chargedOnLines(\WC_Order $order): array
	{
		$lines    = array();
		$discount = 0;
		foreach ($order->get_items(array( 'line_item', 'fee' )) as $item) {
			if ($item instanceof \WC_Order_Item_Product) {
				$lines[ (int) $item->get_id() ] = max(0, self::chargedOnLine($item));
			} elseif ($item instanceof \WC_Order_Item_Fee) {
				$discount += max(0, -self::chargedOnLine($item));
			}
		}

		$sum = array_sum($lines);
		// Lines rounded one by one can miss the total by a minor unit each.
		$over     = $sum - Money::toMinor($order->get_total());
		$discount = min($sum, max($discount, $over > count($lines) ? $over : 0));
		if ($discount <= 0) {
			return $lines;
		}

		foreach (self::spread($lines, $discount) as $id => $part) {
			$lines[ $id ] -= $part;
		}

		return $lines;
	}

	/**
	 * Share a discount out over lines in proportion, to the last minor unit:
	 * the parts always add up to the discount.
	 *
	 * @template K of array-key
	 *
	 * @param array<K, int> $lines    Line id => amount, in minor units.
	 * @param int           $discount No more than the lines add up to.
	 * @return array<K, int> Line id => its part.
	 */
	public static function spread(array $lines, int $discount): array
	{
		$sum     = array_sum($lines);
		$running = 0;
		$taken   = 0;
		$parts   = array();
		foreach ($lines as $id => $amount) {
			$running     += $amount;
			$parts[ $id ] = $sum > 0 ? (int) round($discount * $running / $sum) - $taken : 0;
			$taken       += $parts[ $id ];
		}

		return $parts;
	}

	/**
	 * Do the lines of a refund add up to no more than the money it gave back?
	 * WooCommerce checks a refund's amount against the order only, so 10 can
	 * be given back under a line of 40: such lines prove nothing, and the
	 * money is nobody's until someone looks.
	 */
	private static function refundLinesHold(\WC_Order_Refund $refund): bool
	{
		$named = 0;
		$lines = 0;
		foreach ($refund->get_items(array( 'line_item', 'fee', 'shipping' )) as $line) {
			if ($line instanceof \WC_Order_Item_Product || $line instanceof \WC_Order_Item_Fee || $line instanceof \WC_Order_Item_Shipping) {
				$named += self::refundLineAmount($line);
				++$lines;
			}
		}

		return $named - Money::toMinor($refund->get_amount()) <= $lines;
	}

	/** What the refunds of an order gave back on one of its lines, with tax. */
	private static function refundedOnLine(\WC_Order $order, int $item_id): int
	{
		$refunded = 0;
		foreach ($order->get_refunds() as $refund) {
			if (! self::refundLinesHold($refund)) {
				continue;
			}
			foreach ($refund->get_items() as $line) {
				if ($line instanceof \WC_Order_Item_Product && (int) $line->get_meta('_refunded_item_id', true) === $item_id) {
					$refunded += self::refundLineAmount($line);
				}
			}
		}

		return $refunded;
	}

	/** WooCommerce stores the lines of a refund with the sign turned round. */
	private static function refundLineAmount(\WC_Order_Item_Product|\WC_Order_Item_Fee|\WC_Order_Item_Shipping $line): int
	{
		return - Money::toMinor( (float) $line->get_total() + (float) $line->get_total_tax());
	}

	/**
	 * What an order gave back that none of its lines explains, in minor units:
	 * a refund of an amount alone, one larger than the lines it names, or one
	 * smaller than them (refundLinesHold()). In a shared order nobody can tell
	 * whose money that was.
	 *
	 * @param int $without A refund to leave out: what was unexplained before it.
	 */
	public static function unassignedRefund(\WC_Order $order, int $without = 0): int
	{
		$types   = array( 'line_item', 'fee', 'shipping' );
		$charged = array();
		foreach ($order->get_items($types) as $item) {
			if ($item instanceof \WC_Order_Item_Product || $item instanceof \WC_Order_Item_Fee || $item instanceof \WC_Order_Item_Shipping) {
				$charged[ (int) $item->get_id() ] = self::chargedOnLine($item);
			}
		}

		$total = 0;
		$back  = array();
		foreach ($order->get_refunds() as $refund) {
			if ( (int) $refund->get_id() === $without) {
				continue;
			}
			$total += Money::toMinor($refund->get_amount());
			if (! self::refundLinesHold($refund)) {
				continue;
			}
			foreach ($refund->get_items($types) as $line) {
				if ($line instanceof \WC_Order_Item_Product || $line instanceof \WC_Order_Item_Fee || $line instanceof \WC_Order_Item_Shipping) {
					$id          = (int) $line->get_meta('_refunded_item_id', true);
					$back[ $id ] = ( $back[ $id ] ?? 0 ) + self::refundLineAmount($line);
				}
			}
		}

		$explained = 0;
		foreach ($back as $id => $amount) {
			$line = $charged[ $id ] ?? 0;
			// Below 0: a discount written as a fee, which a refund takes back.
			$explained += $line < 0 ? max($line, min(0, $amount)) : min($line, $amount);
		}

		// Lines rounded one by one can miss the total by a minor unit each.
		return $total - $explained > count($charged) ? $total - $explained : 0;
	}

	/**
	 * What is still to give back on each part of the booking's lines, in minor
	 * units: the net amount under '<line id>|', each tax under
	 * '<line id>|<tax rate id>'. WooCommerce writes a refund in these parts.
	 *
	 * @return array<string, int>
	 */
	private static function partsLeft(\WC_Order $order, int $booking_id): array
	{
		$parts = array();
		foreach ($order->get_items() as $item) {
			if (! $item instanceof \WC_Order_Item_Product || $booking_id !== (int) $item->get_meta('_mhmrentiva_booking_id', true)) {
				continue;
			}
			$id                 = (int) $item->get_id();
			$parts[ $id . '|' ] = max(0, Money::toMinor($item->get_total()) - Money::toMinor( (float) $order->get_total_refunded_for_item($id)));
			foreach (self::lineTaxes($item) as $rate => $tax) {
				$parts[ $id . '|' . $rate ] = max(0, Money::toMinor($tax) - Money::toMinor( (float) $order->get_tax_refunded_for_item($id, (int) $rate)));
			}
		}

		return $parts;
	}

	/**
	 * Order meta: the payment method sent a refund of this order back, but
	 * WooCommerce could not keep the record. What is left of the order is less
	 * than it says, so no share of it goes back without a human, until the
	 * refund is written on the booking's line by hand.
	 *
	 * '<booking id>:<what has gone back once it is written>', in minor units:
	 * on the booking's lines, or, with ':order' behind it, on an order of its
	 * own, where a refund need not name a line. Which of the two it was is
	 * kept, as the lines of an order can be changed.
	 */
	public const META_SENT_UNRECORDED = '_mhmrentiva_refund_sent_unrecorded';

	/** Does a refund this order's payment method sent still miss its record? */
	public static function missesARefund(\WC_Order $order): bool
	{
		$mark = (string) $order->get_meta(self::META_SENT_UNRECORDED, true);
		if ('' === $mark) {
			return false;
		}
		$mark       = explode(':', $mark);
		$booking_id = (int) $mark[0];
		$due        = (int) ( $mark[1] ?? 0 );
		if ($booking_id <= 0 || $due <= 0) {
			return true;
		}
		if ('order' !== ( $mark[2] ?? '' )) {
			return self::refundedOnLinesOf($order, $booking_id) < $due;
		}

		// Another booking's line came to the order since: its refunds tell nothing.
		return self::shareOf($order, $booking_id)['shared'] || Money::toMinor($order->get_total_refunded()) < $due;
	}

	/**
	 * What META_SENT_UNRECORDED says of a refund about to be made.
	 *
	 * @param int $amount In minor units.
	 */
	public static function sentMark(\WC_Order $order, int $booking_id, int $amount): string
	{
		return self::shareOf($order, $booking_id)['shared']
			? $booking_id . ':' . ( self::refundedOnLinesOf($order, $booking_id) + $amount )
			: $booking_id . ':' . ( Money::toMinor($order->get_total_refunded()) + $amount ) . ':order';
	}

	/**
	 * On a refund this plugin recorded and no payment method sent: the booking
	 * whose customer gets the money by hand.
	 */
	public const META_BY_HAND = '_mhmrentiva_refund_by_hand';

	/**
	 * What this booking's refunds left to be handed over, in minor units. Once
	 * staff confirmed the transfer the refund record takes no further refund,
	 * so while it is open nothing of this was given yet.
	 *
	 * @param int $order_id Of this order alone; 0 for all the booking paid with.
	 */
	public static function byHand(int $booking_id, int $order_id = 0): int
	{
		$total = 0;
		foreach ($order_id > 0 ? array( $order_id ) : self::forBooking($booking_id, true)->orders() as $id) {
			$order = function_exists('wc_get_order') ? wc_get_order($id) : false;
			foreach ($order instanceof \WC_Order ? $order->get_refunds() : array() as $refund) {
				if ( (int) $refund->get_meta( self::META_BY_HAND, true ) === $booking_id ) {
					$total += Money::toMinor( (float) $refund->get_amount() );
				}
			}
		}

		return $total;
	}

	/** What the refunds of an order gave back on a booking's lines, with tax, in minor units. */
	public static function refundedOnLinesOf(\WC_Order $order, int $booking_id): int
	{
		$back = 0;
		foreach ($order->get_items() as $item) {
			if ($item instanceof \WC_Order_Item_Product && $booking_id === (int) $item->get_meta('_mhmrentiva_booking_id', true)) {
				$back += self::refundedOnLine($order, (int) $item->get_id());
			}
		}

		return $back;
	}

	/** Did this refund name no line it gives money back on? */
	private static function namesNoLine(\WC_Order_Refund $refund): bool
	{
		foreach ($refund->get_items(array( 'line_item', 'fee', 'shipping' )) as $line) {
			if ($line instanceof \WC_Order_Item_Product || $line instanceof \WC_Order_Item_Fee || $line instanceof \WC_Order_Item_Shipping) {
				if (0 !== self::refundLineAmount($line)) {
					return false;
				}
			}
		}

		return Money::toMinor($refund->get_amount()) > 0;
	}

	/**
	 * What the fees and shipping of an order still hold, in minor units. They
	 * are no booking's share.
	 */
	public static function extrasLeft(\WC_Order $order): int
	{
		$charged = 0;
		foreach ($order->get_items(array( 'fee', 'shipping' )) as $item) {
			if ($item instanceof \WC_Order_Item_Fee || $item instanceof \WC_Order_Item_Shipping) {
				$charged += max(0, self::chargedOnLine($item));
			}
		}
		foreach ($order->get_refunds() as $refund) {
			foreach ($refund->get_items(array( 'fee', 'shipping' )) as $line) {
				if ($line instanceof \WC_Order_Item_Fee || $line instanceof \WC_Order_Item_Shipping) {
					$charged -= self::refundLineAmount($line);
				}
			}
		}

		return max(0, $charged);
	}

	/**
	 * Why this booking's share of a shared order cannot be given back without
	 * a human: a short code for the log, or '' when it can. An order of its own
	 * and one with nothing left are never refused.
	 *
	 * The rule is that money only moves when it is certain whose it is. It is
	 * not when no line names the booking; when a refund names no line; when the
	 * items do not add up to what was paid (a discount written beside them); or
	 * when the refund would empty the order while another booking still has
	 * money in it.
	 */
	private static function shareRefusalOf(\WC_Order $order, int $booking_id): string
	{
		$share = self::shareOf($order, $booking_id);
		$left  = Money::toMinor($order->get_remaining_refund_amount());
		if (! $share['shared'] || $left <= 0) {
			return '';
		}
		if (! $share['known']) {
			return 'no_line';
		}
		if (self::missesARefund($order)) {
			return 'refund_not_recorded';
		}
		if (self::unassignedRefund($order) > 0) {
			return 'refund_without_line';
		}
		// However small: the sum above forgives a rounding of the lines.
		foreach ($order->get_refunds() as $refund) {
			if (self::namesNoLine($refund)) {
				return 'refund_without_line';
			}
		}

		$items = 0;
		$sum   = 0;
		foreach ($order->get_items(array( 'line_item', 'fee', 'shipping' )) as $item) {
			if ($item instanceof \WC_Order_Item_Product || $item instanceof \WC_Order_Item_Fee || $item instanceof \WC_Order_Item_Shipping) {
				$charged = self::chargedOnLine($item);
				if ($charged < 0) {
					return 'discount_beside_lines';
				}
				$sum += $charged;
				++$items;
			}
		}
		// Lines rounded one by one can miss the total by a minor unit each.
		if (abs($sum - Money::toMinor($order->get_total())) > $items) {
			return 'items_miss_total';
		}

		$parts = self::partsLeft($order, $booking_id);
		if (abs(array_sum($parts) - $share['left']) > count($parts)) {
			return 'parts_miss_share';
		}

		if ($left <= $share['left']) {
			foreach ($order->get_items() as $item) {
				$other = (int) $item->get_meta('_mhmrentiva_booking_id', true);
				if ($other > 0 && $other !== $booking_id && self::shareOf($order, $other)['left'] > 0) {
					return 'order_too_short';
				}
			}
		}

		/**
		 * Filters whether a booking's share of a shared order may be refunded
		 * without a human.
		 *
		 * @since 6.10.0
		 *
		 * @param string    $refusal    A short code that says why not; '' allows it.
		 * @param int       $booking_id The booking.
		 * @param \WC_Order $order      The paid order it shares.
		 */
		$refusal = apply_filters('mhmrentiva_own_share_refund_refusal', '', $booking_id, $order);

		return is_string($refusal) ? $refusal : 'extension';
	}

	/**
	 * A refund of this booking's share of a shared order, as wc_create_refund()
	 * takes its lines. The parts always add up to the amount, to the last minor
	 * unit: WooCommerce does not check the lines of a refund against its amount.
	 * Items go back with the whole share only.
	 *
	 * @param int $amount In minor units.
	 * @return array<int, array{qty: int, refund_total: string, refund_tax: array<int, string>}>|null
	 *         Null when the share may not be refunded, or is less than this.
	 */
	public static function refundLinesOf(\WC_Order $order, int $booking_id, int $amount): ?array
	{
		$left = self::shareOf($order, $booking_id)['left'];
		if ($amount <= 0 || $amount > $left || '' !== self::shareRefusalOf($order, $booking_id)) {
			return null;
		}

		$lines = array();
		foreach (self::spread(self::partsLeft($order, $booking_id), $amount) as $part => $minor) {
			list( $id, $rate ) = explode('|', (string) $part);

			$id = (int) $id;
			if ('' !== $rate) {
				$lines[ $id ]['refund_tax'][ (int) $rate ] = Money::toMajor($minor);
				continue;
			}
			$item         = $order->get_item($id);
			$lines[ $id ] = array(
				'qty'          => $amount === $left && $item instanceof \WC_Order_Item_Product ? max(0, $item->get_quantity() + (int) $order->get_qty_refunded_for_item($id)) : 0,
				'refund_total' => Money::toMajor($minor),
				'refund_tax'   => array(),
			);
		}

		return $lines;
	}

	/**
	 * What this booking was charged in one of its orders, in minor units: the
	 * order's total, or its own lines when the order is shared.
	 */
	public static function ownTotalOf(\WC_Order $order, int $booking_id): int
	{
		return self::shareOf($order, $booking_id)['paid'];
	}

	/**
	 * What one refund gave back on each booking's lines, in minor units with
	 * tax: booking id => amount. Lines of other products are under 0. Empty for
	 * a refund of an amount alone, which names no line, and for one whose
	 * lines are worth more than it gave back (refundLinesHold()).
	 *
	 * @return array<int, int>
	 */
	public static function refundByBooking(\WC_Order $order, \WC_Order_Refund $refund): array
	{
		$items  = $order->get_items();
		$shares = array();

		if (! self::refundLinesHold($refund)) {
			return $shares;
		}

		foreach ($refund->get_items() as $line) {
			if (! $line instanceof \WC_Order_Item_Product) {
				continue;
			}
			// WooCommerce writes the refunded line's own id on the refund line.
			$item = $items[ (int) $line->get_meta('_refunded_item_id', true) ] ?? null;
			$id   = null !== $item ? (int) $item->get_meta('_mhmrentiva_booking_id', true) : 0;

			$shares[ $id ] = ( $shares[ $id ] ?? 0 ) + self::refundLineAmount($line);
		}

		return $shares;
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
	 * @param int[] $order_ids
	 * @return array{0: int, 1: int} paid, refunded -- both in minor units.
	 */
	private static function resolveOfflineChannel(int $booking_id, array $order_ids): array
	{
		// With a paid WooCommerce order present, WooCommerce is the authority
		// and the offline channel is not live at all.
		if (! empty($order_ids)) {
			return array( 0, 0 );
		}

		$status = (string) get_post_meta($booking_id, '_mhmrentiva_payment_status', true);

		if (! in_array($status, array( 'paid', 'partially_refunded', 'refunded' ), true)) {
			return array( 0, 0 );
		}

		$refunded = max(0, (int) get_post_meta($booking_id, '_mhmrentiva_refunded_amount', true));
		if (PayAtPickup::is_marked($booking_id)) {
			// The amount written down when it was paid: the booking's total does
			// not know the discounts and taxes of its order.
			return array( max(0, (int) get_post_meta($booking_id, PickupPayment::COLLECTED_META, true)), $refunded );
		}

		$total     = Money::toMinor( (float) get_post_meta($booking_id, '_mhmrentiva_total_price', true));
		$remaining = Money::toMinor( (float) get_post_meta($booking_id, '_mhmrentiva_remaining_amount', true));

		return array( max(0, $total - $remaining), $refunded );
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
	 * Always false for a booking collected at pickup: its remaining-payment
	 * link is built from the booking's own amounts and stays available in a
	 * shared order. What a refund has to ask is sharesAnOrder().
	 */
	public function isUnattributable(): bool
	{
		return $this->unattributable;
	}

	/**
	 * True when one of this booking's paid orders also holds the money of
	 * another booking or another product, whichever way its remainder is
	 * collected. refundable() is then the whole order's: a refund reads
	 * ownRefundable() and asks ownShareRefusal() first.
	 */
	public function sharesAnOrder(): bool
	{
		return $this->shared;
	}

	/**
	 * Why this booking cannot be refunded without a human, as a short code for
	 * the log; '' when it can. One order that is not certain holds back the
	 * others: a booking refunded by half is the hardest one to read.
	 *
	 * A booking whose remainder is collected online is not refunded out of a
	 * shared order at all: what it owes is read from its orders as a whole
	 * (isUnattributable()).
	 */
	public function ownShareRefusal(): string
	{
		if ($this->mixed_currency) {
			return 'mixed_currency';
		}
		if ($this->unattributable) {
			return 'collected_online';
		}
		if ($this->refundSentUnrecorded()) {
			return 'refund_not_recorded';
		}
		if (! $this->shared) {
			return '';
		}

		foreach (array_keys($this->own) as $order_id) {
			$order   = wc_get_order($order_id);
			$refusal = $order instanceof \WC_Order ? self::shareRefusalOf($order, $this->booking_id) : 'order_missing';
			if ('' !== $refusal) {
				return $refusal;
			}
		}

		return '';
	}

	/**
	 * Did the payment method send this booking's refund while its order still
	 * has no record of it (META_SENT_UNRECORDED)?
	 */
	public function refundSentUnrecorded(): bool
	{
		foreach (array_keys($this->own) as $order_id) {
			$order = wc_get_order($order_id);
			if ($order instanceof \WC_Order
				&& (int) $order->get_meta(self::META_SENT_UNRECORDED, true) === $this->booking_id
				&& self::missesARefund($order)
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * What was paid for this booking: paid(), except that a shared order
	 * counts with this booking's own lines only. The figure to show someone --
	 * paid() would show the other booking's money as this one's.
	 *
	 * Zeroed when isMixedCurrency(), for the same reason as paid().
	 */
	public function ownPaid(): int
	{
		return $this->mixed_currency ? 0 : array_sum(array_column($this->own, 'paid')) + $this->offline_paid;
	}

	/**
	 * What was given back for this booking, read as ownPaid() is.
	 */
	public function ownRefunded(): int
	{
		return $this->mixed_currency ? 0 : array_sum(array_column($this->own, 'refunded')) + $this->offline_refunded;
	}

	/**
	 * What is still owed back for this booking if it is cancelled: its own
	 * share, where refundable() is what its orders can still give back. This is
	 * the amount of a full refund and the most a partial one can ask for.
	 */
	public function ownRefundable(): int
	{
		return $this->mixed_currency ? 0 : array_sum(array_column($this->own, 'left')) + $this->refundableManual();
	}

	/**
	 * Did everything paid for this booking come back? isFullyRefunded() asks
	 * it of the whole of its orders, the other bookings' money included.
	 */
	public function isOwnFullyRefunded(): bool
	{
		return $this->ownPaid() > 0 && $this->ownRefunded() >= $this->ownPaid();
	}

	/**
	 * This booking's part of each of its paid orders, by order id (shareOf()).
	 *
	 * @return array<int, array{paid: int, refunded: int, left: int, shared: bool, known: bool}>
	 */
	public function ownByOrder(): array
	{
		return $this->mixed_currency ? array() : $this->own;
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
