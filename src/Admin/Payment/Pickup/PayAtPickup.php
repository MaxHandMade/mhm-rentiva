<?php
/**
 * Pay at pickup: the mode and the mark.
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\Pickup;

if (! defined('ABSPATH')) {
	exit;
}

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Resource\BookingResources;
use MHMRentiva\Admin\Booking\Resource\UnavailableResource;
use MHMRentiva\Admin\Payment\Remaining\RemainingCartRule;
use MHMRentiva\Admin\Payment\Remaining\RemainingPolicy;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Admin\Settings\Core\SettingsCore;

/**
 * A site that takes requests without payment: the customer pays the whole
 * amount when the vehicle is handed over, or in the vehicle for a transfer.
 *
 * Two questions, answered only here. "Does a new booking of this vehicle go that
 * way" reads the setting: rentals have their own here, transfers are answered
 * for by the add-on that sells them. "Was this booking made that way" reads the booking's
 * own mark and never the setting, so turning the mode on or off reinterprets no
 * booking that exists.
 */
final class PayAtPickup {

	/** Booking meta: how the booking's money is collected. */
	public const META = '_mhmrentiva_collection';

	/** Booking meta: keyed hash of the address a request was sent from. */
	public const IP_META = '_mhmrentiva_request_ip_hash';

	/** The meta's value, and the value of the rental deposit setting. */
	public const VALUE = 'pay_at_pickup';

	public const GATEWAY_ID = 'mhmrentiva_pay_at_pickup';

	public const TYPE_OPTION_KEY = 'mhmrentiva_rental_deposit_type';

	/** The deposit type vendor vehicles keep, and the one the site returns to. */
	public const BASE_OPTION_KEY = 'mhmrentiva_rental_deposit_type_base';

	/** The same two for transfers; the add-on that sells them shows the setting. */
	public const TRANSFER_TYPE_OPTION_KEY = 'mhmrentiva_transfer_deposit_type';
	public const TRANSFER_BASE_OPTION_KEY = 'mhmrentiva_transfer_deposit_type_base';

	/** Hours the business has to answer a request. */
	public const HOURS_OPTION_KEY = 'mhmrentiva_booking_approval_hours';

	/** A request whose rental stands is revenue in all of these, on every screen. */
	private const REVENUE_STATUSES = array( Status::CONFIRMED, Status::IN_PROGRESS, Status::COMPLETED );

	/** What a refund took back is not deducted, as for every other booking. */
	private const REVENUE_PAYMENTS = array( 'paid', 'partially_refunded' );

	/**
	 * Whether an order says it is a request. By the name alone, whatever
	 * the setting is now: it may have changed since the order was placed.
	 */
	public static function is_request_method(string $method): bool
	{
		return self::GATEWAY_ID === $method;
	}

	/** Whether the site takes new rentals of its own vehicles as requests. */
	public static function active(): bool
	{
		return self::VALUE === (string) SettingsCore::get(self::TYPE_OPTION_KEY, 'percentage');
	}

	/** Whether a new rental of this vehicle is a request: the site's own vehicles only. */
	public static function applies_to_vehicle(int $vehicle_id): bool
	{
		return $vehicle_id > 0 && self::active() && RemainingPolicy::SIDE_SITE === RemainingPolicy::owner_side($vehicle_id);
	}

	/** Whether the site takes new transfers of its own vehicles as requests. */
	public static function transfers_active(): bool
	{
		/**
		 * Filters whether transfers are sent as requests and paid in the vehicle.
		 *
		 * @param bool $active False: a transfer is paid for when it is booked.
		 */
		return true === apply_filters('mhmrentiva_transfer_pay_at_pickup', false);
	}

	/** Whether a new transfer with this vehicle is a request: the site's own vehicles only. */
	public static function applies_to_transfer(int $vehicle_id): bool
	{
		return $vehicle_id > 0 && self::transfers_active() && RemainingPolicy::SIDE_SITE === RemainingPolicy::owner_side($vehicle_id);
	}

	/** Whether the site takes requests at all, for rentals or for transfers. */
	public static function any_active(): bool
	{
		return self::active() || self::transfers_active();
	}

	/**
	 * Whether the page a request is sent from can be opened by a customer.
	 * WooCommerce answers its address with the front page when it is missing.
	 */
	public static function checkout_page_ready(): bool
	{
		$page_id = function_exists('wc_get_page_id') ? (int) wc_get_page_id('checkout') : 0;

		return $page_id > 0 && 'publish' === get_post_status($page_id);
	}

	/**
	 * Whether the booking's price is revenue. A request is once its money was
	 * received; any other booking is by its status alone, as it always was.
	 *
	 * @param string       $status   The booking's status, as the caller read it.
	 * @param list<string> $statuses The statuses that make any other booking revenue on that screen.
	 */
	public static function counts_as_revenue(int $booking_id, string $status, array $statuses): bool
	{
		if (! self::is_marked($booking_id)) {
			return in_array($status, $statuses, true);
		}

		return in_array($status, self::REVENUE_STATUSES, true)
			&& in_array( (string) get_post_meta($booking_id, '_mhmrentiva_payment_status', true), self::REVENUE_PAYMENTS, true);
	}

	/** Whether a booking was made as a request. The booking's mark, never the setting. */
	public static function is_marked(int $booking_id): bool
	{
		return $booking_id > 0 && self::VALUE === (string) get_post_meta($booking_id, self::META, true);
	}

	/** Whether the money of the booking was received, and possibly given back since. */
	public static function is_collected(int $booking_id): bool
	{
		return in_array( (string) get_post_meta($booking_id, '_mhmrentiva_payment_status', true), array( 'paid', 'partially_refunded', 'refunded' ), true);
	}

	/**
	 * The same question as is_marked(), as a SQL condition.
	 *
	 * @param string $post_id_expression A column of the caller's query, e.g. `p.ID`.
	 * @throws \InvalidArgumentException When it is anything but a column name.
	 */
	public static function marked_sql(string $post_id_expression): string
	{
		global $wpdb;

		self::check_column($post_id_expression);

		return (string) $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The column name was checked above: letters, digits, "_" and ".".
			"EXISTS ( SELECT 1 FROM {$wpdb->postmeta} pickup_mark WHERE pickup_mark.post_id = {$post_id_expression} AND pickup_mark.meta_key = %s AND pickup_mark.meta_value = %s )",
			self::META,
			self::VALUE
		);
	}

	/**
	 * The same question as counts_as_revenue(), as a SQL condition. The status is
	 * the column the caller's query joined, for both kinds of booking: a query
	 * that joins two status rows of one booking must not count it twice.
	 *
	 * @param string       $post_id_expression A column of the caller's query, e.g. `p.ID`.
	 * @param string       $status_expression  Its status column, e.g. `pm_status.meta_value`.
	 * @param list<string> $statuses           See counts_as_revenue().
	 * @throws \InvalidArgumentException When a column is anything but a column name.
	 */
	public static function revenue_sql(string $post_id_expression, string $status_expression, array $statuses): string
	{
		global $wpdb;

		self::check_column($status_expression);
		$marked = self::marked_sql($post_id_expression);
		$in     = static fn (array $values): string => array() === $values
			? 'NULL'
			: implode(', ', array_map(static fn (string $value): string => (string) $wpdb->prepare('%s', $value), array_values($values)));

		return (string) $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Both column names were checked, $marked is prepared and $in() prepares every value.
			"( ( {$status_expression} IN ( {$in($statuses)} ) AND NOT {$marked} ) OR ( {$status_expression} IN ( {$in(self::REVENUE_STATUSES)} ) AND {$marked} AND EXISTS ( SELECT 1 FROM {$wpdb->postmeta} pickup_paid WHERE pickup_paid.post_id = {$post_id_expression} AND pickup_paid.meta_key = %s AND pickup_paid.meta_value IN ( {$in(self::REVENUE_PAYMENTS)} ) ) ) )",
			'_mhmrentiva_payment_status'
		);
	}

	private static function check_column(string $expression): void
	{
		if (1 !== preg_match('/^[A-Za-z0-9_.]+$/D', $expression)) {
			throw new \InvalidArgumentException('A column name is expected.');
		}
	}

	/**
	 * Whether a cart line is a request: a new booking of the site's own vehicle.
	 *
	 * @param array<string, mixed> $cart_item
	 */
	public static function is_request_line(array $cart_item): bool
	{
		return ! empty($cart_item['mhmrentiva_booking_pending'])
			&& isset($cart_item['mhmrentiva_booking_data']) && is_array($cart_item['mhmrentiva_booking_data'])
			&& ! RemainingCartRule::is_existing_booking_line($cart_item)
			&& self::is_request($cart_item['mhmrentiva_booking_data']);
	}

	/**
	 * Whether a rental or a transfer about to be booked is a request.
	 *
	 * @param array<string, mixed> $booking_data The booking's snapshot.
	 */
	public static function is_request(array $booking_data): bool
	{
		$active = WooCommerceBridge::is_transfer_booking($booking_data) ? self::transfers_active() : self::active();

		return $active && self::can_be_request($booking_data);
	}

	/**
	 * Whether a booking is of the kind the mode is about, whatever the setting
	 * says now: one of the site's own vehicle. What an add-on sells without a
	 * vehicle is always the site's own.
	 *
	 * @param array<string, mixed> $booking_data The booking's snapshot.
	 */
	public static function can_be_request(array $booking_data): bool
	{
		if (BookingResources::is_named($booking_data)) {
			return ! BookingResources::for_data($booking_data) instanceof UnavailableResource;
		}

		$vehicle_id = (int) ( $booking_data['vehicle_id'] ?? 0 );

		return $vehicle_id > 0 && RemainingPolicy::SIDE_SITE === RemainingPolicy::owner_side($vehicle_id);
	}

	/**
	 * Whether the whole cart is a request: it holds something, and nothing but
	 * requests. The lines are read as they stand (get_cart_contents()): the cart
	 * hash asks this too, and must not load the cart from the session.
	 */
	public static function covers_cart(?\WC_Cart $cart = null): bool
	{
		if (! self::any_active()) {
			return false;
		}
		$cart ??= function_exists('WC') && WC()->cart instanceof \WC_Cart ? WC()->cart : null;
		$lines = null !== $cart ? $cart->get_cart_contents() : array();
		foreach ($lines as $line) {
			if (! is_array($line) || ! self::is_request_line($line)) {
				return false;
			}
		}

		return array() !== $lines;
	}

	/**
	 * Whether an order asks for a new request, alone or beside something else.
	 * A line whose booking the order already made asks for nothing new.
	 */
	public static function holds_request(\WC_Order $order): bool
	{
		if (! self::any_active()) {
			return false;
		}
		$bookings = WooCommerceBridge::bookings_of_order($order);
		foreach ($order->get_items() as $item_id => $item) {
			if (self::is_request_item($item, $bookings[ (int) $item_id ] ?? 0)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the whole order is a request: every line is a new one, or belongs
	 * to a booking made as one.
	 */
	public static function covers_order(\WC_Order $order): bool
	{
		if (! self::any_active()) {
			return false;
		}
		$bookings = WooCommerceBridge::bookings_of_order($order);
		$items    = $order->get_items();
		foreach ($items as $item_id => $item) {
			$booking_id = $bookings[ (int) $item_id ] ?? 0;
			if (! self::is_marked($booking_id) && ! self::is_request_item($item, $booking_id)) {
				return false;
			}
		}

		return array() !== $items;
	}

	private static function is_request_item(\WC_Order_Item $item, int $booking_id): bool
	{
		$booking_data = $item->get_meta('_mhmrentiva_booking_data', true);

		return 0 === $booking_id
			&& is_array($booking_data)
			&& (bool) $item->get_meta('_mhmrentiva_booking_pending', true)
			&& self::is_request($booking_data);
	}
}
