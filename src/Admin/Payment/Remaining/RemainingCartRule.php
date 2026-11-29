<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\Remaining;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * A booking whose remainder is paid online by a deadline is paid on its own.
 *
 * Its order carries no other line, so the remainder payment, the deadline
 * cancellation and every refund of that order concern that one booking. The
 * rule is decided per cart line from the line's vehicle, as no booking exists
 * yet while it sits in the cart.
 *
 * - Adding such a booking to a cart that holds anything else empties the cart
 *   first (WooCommerceBridge::add_booking_data_to_cart()).
 * - While the cart holds one, nothing else is added.
 * - A cart that still holds one beside another line (restored from a session,
 *   written through the REST cart) is refused at checkout.
 */
final class RemainingCartRule {

	public const ERROR_CODE = 'mhmrentiva_online_booking_not_alone';

	public static function register(): void
	{
		add_filter('woocommerce_add_to_cart_validation', array( self::class, 'validate_add_to_cart' ), 10, 3);
		add_action('woocommerce_check_cart_items', array( self::class, 'check_cart_items' ), 10, 0);
		add_action('woocommerce_store_api_cart_errors', array( self::class, 'store_api_cart_errors' ), 10, 2);
	}

	/**
	 * Whether a cart line is a booking whose remainder is paid online.
	 *
	 * @param array<string, mixed> $cart_item
	 */
	public static function is_online_line(array $cart_item): bool
	{
		if (isset($cart_item['mhmrentiva_booking_data']) && is_array($cart_item['mhmrentiva_booking_data'])) {
			return self::is_online_booking($cart_item['mhmrentiva_booking_data']);
		}

		// A line for a booking that already exists follows the policy it was made under.
		if (! empty($cart_item['mhmrentiva_booking_id'])) {
			return RemainingPolicy::ONLINE === RemainingPolicy::of_booking( (int) $cart_item['mhmrentiva_booking_id']);
		}

		return false;
	}

	/**
	 * Whether a booking about to enter the cart has its remainder paid online.
	 *
	 * @param array<string, mixed> $booking_data
	 */
	public static function is_online_booking(array $booking_data): bool
	{
		$vehicle_id = (int) ( $booking_data['vehicle_id'] ?? 0 );

		return $vehicle_id > 0 && RemainingPolicy::ONLINE === RemainingPolicy::for_vehicle($vehicle_id);
	}

	/**
	 * Whether the cart holds a booking paid online.
	 *
	 * @param mixed $cart WC_Cart or null for the current cart.
	 */
	public static function cart_holds_online_booking($cart = null): bool
	{
		foreach (self::lines($cart) as $cart_item) {
			if (is_array($cart_item) && self::is_online_line($cart_item)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the cart holds a booking paid online beside any other line.
	 *
	 * @param mixed $cart WC_Cart or null for the current cart.
	 */
	public static function is_mixed($cart = null): bool
	{
		$lines = self::lines($cart);

		return count($lines) > 1 && self::cart_holds_online_booking($cart);
	}

	/**
	 * A booking may enter the cart unless the cart holds a booking paid online
	 * and the new one is not paid online itself (that one replaces the cart,
	 * see keep_alone()). Says why when it refuses.
	 *
	 * @param array<string, mixed> $booking_data
	 */
	public static function admits_booking(array $booking_data): bool
	{
		if (self::is_online_booking($booking_data) || ! self::cart_holds_online_booking()) {
			return true;
		}

		self::notice(self::refusal_notice(), 'error');

		return false;
	}

	/**
	 * The booking line just added is paid online: every other line goes, and
	 * the customer is told once.
	 *
	 * @param array<string, mixed> $booking_data
	 */
	public static function keep_alone(string $new_key, array $booking_data): void
	{
		if (! self::is_online_booking($booking_data) || ! function_exists('WC') || ! isset(\WC()->cart)) {
			return;
		}

		$removed = false;
		foreach (array_keys(\WC()->cart->get_cart()) as $key) {
			if ( (string) $key === $new_key) {
				continue;
			}
			\WC()->cart->remove_cart_item($key);
			$removed = true;
		}

		if (! $removed) {
			return;
		}

		\WC()->cart->calculate_totals();
		self::notice(__('This booking is paid on its own, so the other items were removed from your cart.', 'mhm-rentiva'), 'notice');
	}

	/**
	 * Nothing else enters a cart that holds a booking paid online.
	 *
	 * @param mixed $passed     Validation result so far.
	 * @param mixed $product_id Product being added.
	 * @param mixed $quantity   Quantity being added.
	 * @return mixed
	 */
	public static function validate_add_to_cart($passed, $product_id = 0, $quantity = 1)
	{
		unset($product_id, $quantity);

		if (! $passed || ! self::cart_holds_online_booking()) {
			return $passed;
		}

		self::notice(self::refusal_notice(), 'error');

		return false;
	}

	/** Classic cart and checkout. */
	public static function check_cart_items(): void
	{
		if (self::is_mixed()) {
			self::notice(self::mixed_cart_notice(), 'error');
		}
	}

	/**
	 * Store API checkout.
	 *
	 * @param mixed $errors WP_Error the Store API collects.
	 * @param mixed $cart   WC_Cart being validated.
	 */
	public static function store_api_cart_errors($errors, $cart): void
	{
		if ($errors instanceof \WP_Error && self::is_mixed($cart)) {
			$errors->add(self::ERROR_CODE, self::mixed_cart_notice());
		}
	}

	public static function refusal_notice(): string
	{
		return __('A booking that is paid online by a deadline is paid on its own. Complete it first, then continue shopping.', 'mhm-rentiva');
	}

	public static function mixed_cart_notice(): string
	{
		return __('A booking that is paid online by a deadline is paid on its own. Remove the other items from your cart to continue.', 'mhm-rentiva');
	}

	/**
	 * @param mixed $cart
	 * @return array<mixed>
	 */
	private static function lines($cart): array
	{
		if (null === $cart && function_exists('WC') && isset(\WC()->cart)) {
			$cart = \WC()->cart;
		}

		if (! is_object($cart) || ! method_exists($cart, 'get_cart')) {
			return array();
		}

		$lines = $cart->get_cart();

		return is_array($lines) ? $lines : array();
	}

	private static function notice(string $message, string $type): void
	{
		if (function_exists('wc_add_notice')) {
			\wc_add_notice($message, $type);
		}
	}
}
