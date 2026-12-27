<?php
/**
 * Pay at pickup: a rental request shares its cart with requests only.
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\Pickup;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * A request is sent without payment, so its order can carry nothing that has to
 * be paid for: one order has one payment method. Several requests go together.
 *
 * Asked before RemainingCartRule on every path, which keeps quiet when this
 * rule speaks: a customer reads one reason. The cart is never emptied, as its
 * other lines may belong to another plugin.
 */
final class RequestCartRule {

	public const ERROR_CODE = 'mhmrentiva_request_not_alone';

	public static function register(): void
	{
		add_filter('woocommerce_add_to_cart_validation', array( self::class, 'validate_add_to_cart' ), 9, 1);
		add_action('woocommerce_check_cart_items', array( self::class, 'check_cart_items' ), 9, 0);
		add_action('woocommerce_store_api_cart_errors', array( self::class, 'store_api_cart_errors' ), 9, 2);
	}

	/**
	 * Whether a rental may enter the cart; says why when it may not.
	 *
	 * @param array<string, mixed> $booking_data
	 * @param string[]             $replaced_keys Cart keys the new line replaces.
	 */
	public static function admits_booking(array $booking_data, array $replaced_keys = array()): bool
	{
		list( $requests, $others ) = self::count_lines(null, $replaced_keys);

		if (PayAtPickup::is_request($booking_data)) {
			if (0 === $others) {
				return true;
			}
			self::error(self::arrival_notice());

			return false;
		}
		if (0 === $requests) {
			return true;
		}
		self::error(self::refusal_notice());

		return false;
	}

	/**
	 * Whether the cart holds a request beside anything else.
	 *
	 * @param mixed $cart WC_Cart or null for the current cart.
	 */
	public static function is_mixed($cart = null): bool
	{
		list( $requests, $others ) = self::count_lines($cart);

		return $requests > 0 && $others > 0;
	}

	/**
	 * Nothing else enters a cart that holds a request. The booking form does not
	 * come this way: admits_booking() answers it.
	 *
	 * @param mixed $passed Validation result so far.
	 * @return mixed
	 */
	public static function validate_add_to_cart($passed)
	{
		if (! $passed || 0 === self::count_lines(null)[0]) {
			return $passed;
		}
		self::error(self::refusal_notice());

		return false;
	}

	/** Classic cart and checkout. */
	public static function check_cart_items(): void
	{
		if (self::is_mixed()) {
			self::error(self::refusal_notice());
		}
	}

	/**
	 * Store API cart and checkout.
	 *
	 * @param mixed $errors WP_Error the Store API collects.
	 * @param mixed $cart   WC_Cart being validated.
	 */
	public static function store_api_cart_errors($errors, $cart): void
	{
		if ($errors instanceof \WP_Error && self::is_mixed($cart)) {
			$errors->add(self::ERROR_CODE, self::refusal_notice());
		}
	}

	/** The cart holds a request, and something else is there or on its way. */
	public static function refusal_notice(): string
	{
		return __('Rental requests are sent on their own. Send the request in your cart or remove it, then continue.', 'mhm-rentiva');
	}

	/** The cart holds something else, and a request is on its way. */
	private static function arrival_notice(): string
	{
		return __('A rental request is sent on its own. Complete or remove the other items in your cart first, then send your request.', 'mhm-rentiva');
	}

	/**
	 * @param mixed    $cart        WC_Cart or null for the current cart.
	 * @param string[] $except_keys Cart keys left out.
	 * @return array{0: int, 1: int} Requests, everything else.
	 */
	private static function count_lines($cart, array $except_keys = array()): array
	{
		$count = array( 0, 0 );
		if (! PayAtPickup::active()) {
			return $count;
		}
		if (null === $cart && function_exists('WC')) {
			$cart = \WC()->cart;
		}
		if (! $cart instanceof \WC_Cart) {
			return $count;
		}
		foreach ($cart->get_cart() as $key => $line) {
			if (in_array( (string) $key, array_map('strval', $except_keys), true)) {
				continue;
			}
			++$count[ is_array($line) && PayAtPickup::is_request_line($line) ? 0 : 1 ];
		}

		return $count;
	}

	/** An error notice, said once per request. */
	private static function error(string $message): void
	{
		if (function_exists('wc_add_notice') && ! \wc_has_notice($message, 'error')) {
			\wc_add_notice($message, 'error');
		}
	}
}
