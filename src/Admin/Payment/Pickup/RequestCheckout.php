<?php
/**
 * Pay at pickup: a request is sent with its own payment method and nothing
 * else is, on every way to place or pay an order.
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\Pickup;

if (! defined('ABSPATH')) {
	exit;
}

use MHMRentiva\Admin\Payment\WooCommerce\CheckoutJourney;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;

/**
 * The gateway list only shapes what is shown. The last word is guard_order(),
 * asked for every order on the two order-placed hooks before anything is booked
 * or charged: an express button, a direct API call and a page opened before the
 * setting changed all pass there.
 */
final class RequestCheckout {

	/** Added to the cart's hash while the cart is a request. */
	private const HASH_SUFFIX = '-pickup';

	/**
	 * The order refuse_on_pay() refused on this request, the method posted, and
	 * the method and title the order had.
	 *
	 * @var array{order: int, posted: string, method: string, title: string}|null
	 */
	private static ?array $refused_pay = null;

	public static function register(): void
	{
		add_filter('woocommerce_payment_gateways', array( self::class, 'add_gateway' ), 10, 1);
		// Before without_cash_on_delivery(): a request's list never held it.
		add_filter('woocommerce_available_payment_gateways', array( self::class, 'offered_methods' ), 9, 1);
		// After the cash on delivery refusal: a request reads one reason, this one.
		add_action('woocommerce_after_checkout_validation', array( self::class, 'refuse_at_checkout' ), 21, 2);
		add_action('woocommerce_before_pay_action', array( self::class, 'refuse_on_pay' ), 5, 1);
		add_action('woocommerce_after_pay_action', array( self::class, 'restore_refused_method' ), 10, 1);
		add_action('woocommerce_store_api_checkout_update_order_from_request', array( self::class, 'refuse_on_store_pay' ), 10, 2);
		add_filter('woocommerce_cart_hash', array( self::class, 'cart_hash' ), 10, 1);
		add_filter('woocommerce_cart_needs_payment', array( self::class, 'cart_needs_payment' ), 10, 2);
		add_filter('woocommerce_order_needs_payment', array( self::class, 'order_needs_payment' ), 10, 3);
	}

	/**
	 * @param mixed $gateways Gateway classes or objects.
	 * @return mixed
	 */
	public static function add_gateway($gateways)
	{
		if (is_array($gateways) && PayAtPickup::any_active()) {
			$gateways[] = PayAtPickupGateway::class;
		}

		return $gateways;
	}

	/**
	 * A cart of requests is offered this method alone, and nothing when it is
	 * missing. No other cart is offered it, nor is an order that already exists;
	 * an order that is, or holds, a request is offered none.
	 *
	 * In REST only the second half applies: the Store API builds this list from
	 * the session's cart even when it pays another order. guard_order() decides
	 * there, for the order itself.
	 *
	 * @param mixed $gateways The available gateways, by id.
	 * @return mixed
	 */
	public static function offered_methods($gateways)
	{
		if (! is_array($gateways)) {
			return $gateways;
		}
		$ours = array_intersect_key($gateways, array( PayAtPickup::GATEWAY_ID => true ));
		$rest = array_diff_key($gateways, $ours);

		if (function_exists('wp_is_rest_endpoint') && wp_is_rest_endpoint()) {
			return PayAtPickup::covers_cart() ? $gateways : $rest;
		}
		if (function_exists('is_checkout_pay_page') && is_checkout_pay_page()) {
			$order = CheckoutJourney::pay_page_order();

			return null !== $order && self::is_paid_at_pickup($order) ? array() : $rest;
		}
		// Saving a card in My Account pays for no cart.
		if (function_exists('is_add_payment_method_page') && is_add_payment_method_page()) {
			return $rest;
		}

		return PayAtPickup::covers_cart() ? $ours : $rest;
	}

	/**
	 * Classic checkout: the page was opened before the setting changed, or the
	 * method was forced. A request that fits is asked about the brake here,
	 * before WooCommerce writes an order.
	 *
	 * @param mixed $data   The posted checkout data.
	 * @param mixed $errors The validation errors.
	 */
	public static function refuse_at_checkout($data, $errors): void
	{
		if (! $errors instanceof \WP_Error || ! is_array($data)) {
			return;
		}
		$is_ours = PayAtPickup::GATEWAY_ID === (string) ( $data['payment_method'] ?? '' );
		$covers  = PayAtPickup::covers_cart();
		if ($is_ours && $covers) {
			$lines = array_column(WC()->cart->get_cart_contents(), 'mhmrentiva_booking_data');
			$wait  = self::brake($lines, (string) ( $data['billing_email'] ?? '' ), get_current_user_id(), array());
			if ('' !== $wait) {
				$errors->add('mhmrentiva_request_limit', $wait);
			}
			return;
		}
		if ($is_ours === $covers) {
			return;
		}
		// WooCommerce's "Invalid payment method." would stand next to the reason.
		$errors->remove('payment');
		$errors->add('payment', $covers ? self::request_only_notice() : self::not_for_this_order_notice());
	}

	/**
	 * The classic order-pay form: this method pays no order that exists, and no
	 * other method pays a request.
	 *
	 * @param mixed $order The order being paid.
	 */
	public static function refuse_on_pay($order): void
	{
		self::$refused_pay = null;
		$posted            = WooCommerceBridge::posted_pay_method();
		if (null === $posted || ! $order instanceof \WC_Order) {
			return;
		}
		$refusal = self::refusal($order, $posted, false);
		if ('' === $refusal) {
			return;
		}
		wc_add_notice($refusal, 'error');
		self::$refused_pay = array(
			'order'  => (int) $order->get_id(),
			'posted' => $posted,
			'method' => (string) $order->get_payment_method(),
			'title'  => (string) $order->get_payment_method_title(),
		);
	}

	/**
	 * WooCommerce saves the posted method on the order before it counts the
	 * notices. A refused one gives way to the method the order had.
	 *
	 * @param mixed $order The order the form was for.
	 */
	public static function restore_refused_method($order): void
	{
		$refused           = self::$refused_pay;
		self::$refused_pay = null;
		if (null === $refused || ! $order instanceof \WC_Order || $refused['order'] !== (int) $order->get_id()
			|| $refused['posted'] !== $order->get_payment_method() || $refused['posted'] === $refused['method']) {
			return;
		}
		$order->set_payment_method($refused['method']);
		$order->set_payment_method_title($refused['title']);
		$order->save();
	}

	/**
	 * The same for POST /checkout/{id}: WooCommerce has put the method on the
	 * order and not saved it yet, so a refused order stays as it was.
	 * guard_order() asks again before the payment.
	 *
	 * @param mixed $order   The order being paid.
	 * @param mixed $request The Store API request.
	 * @throws \Exception When the method is refused.
	 */
	public static function refuse_on_store_pay($order, $request = null): void
	{
		if (! $order instanceof \WC_Order || ! $request instanceof \WP_REST_Request
			|| 'POST' !== $request->get_method() || WooCommerceBridge::is_placing_store_order()) {
			return;
		}
		$refusal = self::refusal_for_order($order, false);
		if ('' !== $refusal) {
			WooCommerceBridge::halt_checkout($refusal);
		}
	}

	/**
	 * WooCommerce resumes an unpaid order only while the cart's hash is the
	 * same, on the classic checkout and through the Store API. A request has a
	 * hash of its own, so an order started for a card is never resumed as one,
	 * nor the other way round: a new order is made, and the first attempt's
	 * unpaid booking gives way to the new one
	 * (WooCommerceBridge::replaceable_booking()).
	 *
	 * @param mixed $hash The cart's hash; '' for an empty cart.
	 * @return mixed
	 */
	public static function cart_hash($hash)
	{
		return is_string($hash) && '' !== $hash && PayAtPickup::covers_cart() ? $hash . self::HASH_SUFFIX : $hash;
	}

	/**
	 * A free request (a 100% coupon) goes through the method too: an order
	 * without payment would be completed, and its booking confirmed, unread.
	 *
	 * @param mixed $needs_payment
	 * @param mixed $cart
	 * @return mixed
	 */
	public static function cart_needs_payment($needs_payment, $cart = null)
	{
		return $cart instanceof \WC_Cart && PayAtPickup::covers_cart($cart) ? true : $needs_payment;
	}

	/**
	 * The same for the Store API, which asks the order. Only while that request
	 * places it: anywhere else a free order has nothing to pay.
	 *
	 * @param mixed $needs_payment
	 * @param mixed $order
	 * @param mixed $valid_statuses
	 * @return mixed
	 */
	public static function order_needs_payment($needs_payment, $order = null, $valid_statuses = array())
	{
		return $order instanceof \WC_Order && WooCommerceBridge::is_placing_store_order()
			&& PayAtPickup::any_active() && PayAtPickup::GATEWAY_ID === $order->get_payment_method() && $order->has_status($valid_statuses)
			? true
			: $needs_payment;
	}

	/**
	 * Stop an order whose method and lines disagree, or a request that has to
	 * wait for the answer to earlier ones, before anything is booked or charged.
	 * The Store API knows the customer's e-mail address here and not sooner.
	 *
	 * @param bool $placing Whether this request places the order, not pays for one that exists.
	 * @throws \Exception When the order is refused.
	 */
	public static function guard_order(\WC_Order $order, bool $placing): void
	{
		$refusal = self::refusal_for_order($order, $placing);
		if ('' === $refusal && PayAtPickup::GATEWAY_ID === $order->get_payment_method()) {
			$refusal = self::brake(
				array_map(static fn (\WC_Order_Item $item) => $item->get_meta('_mhmrentiva_booking_data', true), $order->get_items()),
				(string) $order->get_billing_email(),
				(int) $order->get_customer_id(),
				WooCommerceBridge::bookings_of_order($order)
			);
		}
		if ('' === $refusal) {
			self::name_method($order);

			return;
		}
		$order->set_payment_method('');
		$order->set_payment_method_title('');
		$order->save();
		WooCommerceBridge::halt_checkout($refusal, (int) $order->get_id());
	}

	/**
	 * The method's name on the order, by the order's own lines: the Store API
	 * names it before it has the cart. A name the site gave it stays.
	 */
	private static function name_method(\WC_Order $order): void
	{
		if (PayAtPickup::GATEWAY_ID !== $order->get_payment_method()) {
			return;
		}
		$name  = PickupWords::method(PickupWords::of_order($order));
		$title = (string) $order->get_payment_method_title();
		$ours  = array_map(PickupWords::method(...), array( PickupWords::RENTAL, PickupWords::TRANSFER, PickupWords::MIXED ));
		if ($name !== $title && in_array($title, $ours, true)) {
			$order->set_payment_method_title($name);
			$order->save();
		}
	}

	/** Why the order may not go on with the method it has; '' when it may. */
	public static function refusal_for_order(\WC_Order $order, bool $placing): string
	{
		return self::refusal($order, (string) $order->get_payment_method(), $placing);
	}

	/**
	 * Whether an order nobody can stop any more mixes requests with rentals
	 * that are paid for. What the method means is judged by the lines, not by
	 * the setting: it may have been turned off since the order was placed.
	 */
	public static function is_mixed_up(\WC_Order $order): bool
	{
		if (PayAtPickup::GATEWAY_ID !== $order->get_payment_method()) {
			return self::is_paid_at_pickup($order);
		}
		if (self::has_deposit_line($order)) {
			return true;
		}
		$bookings = WooCommerceBridge::bookings_of_order($order);
		foreach ($order->get_items() as $item_id => $item) {
			$booking_id   = $bookings[ (int) $item_id ] ?? 0;
			$booking_data = $item->get_meta('_mhmrentiva_booking_data', true);
			if ($booking_id > 0 ? ! PayAtPickup::is_marked($booking_id) : ! is_array($booking_data) || ! PayAtPickup::can_be_request($booking_data)) {
				return true;
			}
		}

		return false;
	}

	private static function refusal(\WC_Order $order, string $method, bool $placing): string
	{
		if (PayAtPickup::GATEWAY_ID !== $method) {
			return self::is_paid_at_pickup($order) ? self::request_only_notice() : '';
		}

		// Every line is new, or belongs to a booking made as a request; none
		// belongs to a booking a card was meant to pay, and none was priced as
		// a deposit.
		$fits = $placing && PayAtPickup::covers_order($order) && ! self::has_deposit_line($order);
		foreach ($fits ? WooCommerceBridge::bookings_of_order($order) : array() as $booking_id) {
			$fits = $fits && ( 0 === $booking_id || PayAtPickup::is_marked($booking_id) );
		}

		return $fits ? '' : self::not_for_this_order_notice();
	}

	/**
	 * Ask the brake for the vehicles of one request. The booking keeps the
	 * contact its snapshot names, which can differ from the checkout form's
	 * (WooCommerceBridge::with_order_contact()): both are asked about.
	 *
	 * @param array<int|string, mixed> $snapshots The rentals' snapshots.
	 * @param array<int, int>          $own       Bookings this request already has.
	 */
	private static function brake(array $snapshots, string $email, int $user_id, array $own): string
	{
		$snapshots = array_filter($snapshots, 'is_array');
		$emails    = array_map('strval', array_column($snapshots, 'customer_email'));
		$accounts  = array_filter(array_map('intval', array_column($snapshots, 'customer_user_id')));

		return RequestLimit::refusal(
			array( $email, ...array_values($emails) ),
			$user_id > 0 ? $user_id : (int) reset($accounts),
			RequestLimit::visitor_hash(),
			count($snapshots),
			array( ...array_values($own), ...WooCommerceBridge::bookings_of_this_checkout() )
		);
	}

	/**
	 * Whether money for the order is taken at pickup: it holds a request still
	 * to be booked, or a booking made as one. The booking's mark counts after
	 * the setting was turned off too.
	 */
	private static function is_paid_at_pickup(\WC_Order $order): bool
	{
		foreach (WooCommerceBridge::bookings_of_order($order) as $booking_id) {
			if (PayAtPickup::is_marked($booking_id)) {
				return true;
			}
		}

		return PayAtPickup::holds_request($order);
	}

	private static function has_deposit_line(\WC_Order $order): bool
	{
		foreach ($order->get_items() as $item) {
			$booking_data = $item->get_meta('_mhmrentiva_booking_data', true);
			if (is_array($booking_data) && 'deposit' === WooCommerceBridge::snapshot_payment_type($booking_data)) {
				return true;
			}
		}

		return false;
	}

	private static function request_only_notice(): string
	{
		return PickupWords::only_as_request(PickupWords::of_site());
	}

	private static function not_for_this_order_notice(): string
	{
		return PickupWords::not_for_this_order(PickupWords::of_site());
	}
}
