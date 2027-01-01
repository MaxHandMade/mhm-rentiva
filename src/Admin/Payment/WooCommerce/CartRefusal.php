<?php
/**
 * A line kept out because of what the cart already holds.
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\WooCommerce;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * The notice of the cart rules (RequestCartRule, RemainingCartRule), marked as
 * theirs: the customer's way on is the cart itself, and who passes the sentence
 * on without the page's own cart link (the booking form) can offer one.
 */
final class CartRefusal {

	private const MARK = 'mhmrentiva-cart-refusal';

	/** An error notice, said once per request. */
	public static function say(string $message): void
	{
		if (function_exists('wc_add_notice') && ! \wc_has_notice($message, 'error')) {
			\wc_add_notice($message, 'error', array( self::MARK => '1' ));
		}
	}

	/**
	 * @param mixed $notice A notice as WooCommerce keeps it.
	 */
	public static function is_one($notice): bool
	{
		return is_array($notice) && isset($notice['data'][ self::MARK ]);
	}
}
