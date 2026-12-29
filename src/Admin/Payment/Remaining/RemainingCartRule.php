<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\Remaining;

use MHMRentiva\Admin\Payment\Pickup\RequestCartRule;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;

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
 * - Such a booking is not added to a cart that holds anything else; the cart
 *   is left as it is, as its other lines may belong to another plugin
 *   (WooCommerceBridge::add_booking_data_to_cart()).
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
		add_filter('woocommerce_coupon_is_valid', array( self::class, 'coupon_is_valid' ), 10, 3);
	}

	/**
	 * No coupon on a cart that holds a booking paid online.
	 *
	 * What such a booking still owes is its total less what its orders took;
	 * a coupon's discount is neither, so the stored remainder and the amount
	 * the orders leave would no longer agree and the remainder could not be
	 * paid by link. WooCommerce shows the message thrown here, on the classic
	 * cart and through the Store API alike, and drops an already applied
	 * coupon when the cart is checked.
	 *
	 * @param mixed $valid     Validity so far.
	 * @param mixed $coupon    WC_Coupon being checked.
	 * @param mixed $discounts WC_Discounts, holding the cart or order.
	 * @return mixed
	 * @throws \Exception When the cart holds a booking paid online.
	 */
	public static function coupon_is_valid($valid, $coupon = null, $discounts = null)
	{
		unset($coupon);

		if (! $valid || ! is_object($discounts) || ! method_exists($discounts, 'get_object')) {
			return $valid;
		}

		$object = $discounts->get_object();
		if ($object instanceof \WC_Cart && self::cart_holds_online_booking($object)) {
			throw new \Exception(esc_html(self::coupon_notice()));
		}

		return $valid;
	}

	public static function coupon_notice(): string
	{
		return __('Coupons cannot be used with a booking whose remainder is paid online by a deadline.', 'mhm-rentiva');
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
		if (self::is_existing_booking_line($cart_item)) {
			return RemainingPolicy::ONLINE === RemainingPolicy::of_booking( (int) $cart_item['mhmrentiva_booking_id']);
		}

		return false;
	}

	/**
	 * Whether a cart line pays for a booking that already exists
	 * (WooCommerceBridge::add_booking_to_cart()), not a rental still to be
	 * booked. Such a line keeps the terms its booking was made under.
	 *
	 * @param array<string, mixed> $cart_item
	 */
	public static function is_existing_booking_line(array $cart_item): bool
	{
		return ! empty($cart_item['mhmrentiva_booking_id']);
	}

	/**
	 * Whether a booking about to enter the cart has its remainder paid online.
	 *
	 * @param array<string, mixed> $booking_data
	 */
	public static function is_online_booking(array $booking_data): bool
	{
		$vehicle_id = (int) ( $booking_data['vehicle_id'] ?? 0 );

		return $vehicle_id > 0 && RemainingPolicy::ONLINE === RemainingPolicy::for_vehicle($vehicle_id, WooCommerceBridge::is_transfer_booking($booking_data));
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
	 * Whether a booking may enter the cart; says why when it may not.
	 *
	 * A booking paid online enters only a cart that holds nothing but the lines
	 * it replaces (the same rental chosen again, or any rental in one-page
	 * booking). Any other booking stays out of a cart that keeps a booking paid
	 * online.
	 *
	 * @param array<string, mixed> $booking_data
	 * @param string[]             $replaced_keys Cart keys the new line replaces.
	 */
	public static function admits_booking(array $booking_data, array $replaced_keys = array()): bool
	{
		return self::admits(self::is_online_booking($booking_data), $replaced_keys);
	}

	/**
	 * Whether a line for a booking that already exists may enter the cart: the
	 * same rule as admits_booking(), the booking's own policy deciding.
	 *
	 * @param array<string, mixed> $cart_item The line about to be added.
	 */
	public static function admits_line(array $cart_item): bool
	{
		return self::admits(self::is_online_line($cart_item));
	}

	/**
	 * @param string[] $replaced_keys Cart keys the new line replaces.
	 */
	private static function admits(bool $online, array $replaced_keys = array()): bool
	{
		if ($online) {
			$others = array_diff(array_map('strval', array_keys(self::lines(null))), array_map('strval', $replaced_keys));
			if (array() === $others) {
				return true;
			}

			self::error(__('This booking is paid on its own. Complete or remove the other items in your cart first, then add this booking again.', 'mhm-rentiva'));

			return false;
		}

		$staying = array_diff_key(self::lines(null), array_flip(array_map('strval', $replaced_keys)));
		if (array() === array_filter($staying, static fn($line): bool => is_array($line) && self::is_online_line($line))) {
			return true;
		}

		self::error(self::refusal_notice());

		return false;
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

		self::error(self::refusal_notice());

		return false;
	}

	/** Classic cart and checkout. */
	public static function check_cart_items(): void
	{
		// One reason per cart: a request beside anything else is refused first.
		if (self::is_mixed() && ! RequestCartRule::is_mixed()) {
			self::error(self::mixed_cart_notice());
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
		if ($errors instanceof \WP_Error && self::is_mixed($cart) && ! RequestCartRule::is_mixed($cart)) {
			$errors->add(self::ERROR_CODE, self::mixed_cart_notice());
		}
	}

	public static function refusal_notice(): string
	{
		return __('A booking that is paid online by a deadline is paid on its own. Complete it first, then continue shopping.', 'mhm-rentiva');
	}

	public static function mixed_cart_notice(): string
	{
		return __('A booking that is paid online by a deadline is paid on its own. Remove the other items from your cart, or this booking, to continue.', 'mhm-rentiva');
	}

	/**
	 * @param mixed $cart
	 * @return array<mixed>
	 */
	private static function lines($cart): array
	{
		if (null === $cart && function_exists('WC') && \WC()->cart instanceof \WC_Cart) {
			$cart = \WC()->cart;
		}

		if (! is_object($cart) || ! method_exists($cart, 'get_cart')) {
			return array();
		}

		$lines = $cart->get_cart();

		return is_array($lines) ? $lines : array();
	}

	/** An error notice, said once per request. */
	private static function error(string $message): void
	{
		if (function_exists('wc_add_notice') && ! \wc_has_notice($message, 'error')) {
			\wc_add_notice($message, 'error');
		}
	}
}
