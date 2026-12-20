<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Pricing;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * The pricing calendar cannot be read: a database error ('read') or a stored
 * value that does not decode to the calendar shape ('corrupt').
 *
 * Pricing never falls back to defaults on this: a quote stops, the entry
 * point shows customer_message() and creates no cart line, booking or order
 * (spec §2).
 */
final class PricingUnavailable extends \RuntimeException {

	/**
	 * What a customer is told when a price cannot be calculated.
	 */
	public static function customer_message(): string
	{
		return __('Prices cannot be calculated right now. Please try again.', 'mhm-rentiva');
	}
}
