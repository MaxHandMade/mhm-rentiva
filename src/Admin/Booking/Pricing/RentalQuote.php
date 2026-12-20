<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Pricing;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * The price of one rental, as RentalPricing::quote() computed it.
 *
 * Amounts are in the store's price-entry convention: tax-inclusive when
 * WooCommerce is set to "prices entered with tax", tax-exclusive otherwise.
 * There is deliberately no tax field -- WooCommerce computes tax at checkout
 * and displays it through wc_get_price_to_display().
 */
final class RentalQuote {

	/**
	 * One line per rental day: `standard` is the day's rule price (daily x
	 * period multiplier, or a fixed day price), `weekend_extra` the signed
	 * day difference the weekday multiplier adds (negative below 1; the key
	 * keeps its 6.6 name), `weekday_multiplier` the multiplier applied (1.0
	 * when the rule ignores weekdays or the quote has no start date),
	 * `rule_source` and `period_id` where the rule came from.
	 *
	 * `weekend_multiplier` is Saturday's weekday multiplier; `weekend_days`
	 * counts days whose weekday multiplier is above 1; `weekend_surcharge` is
	 * the signed sum of the day differences.
	 *
	 * @param array<int, array{date: string, standard: float, weekend_extra: float, weekday_multiplier: float, rule_source: string, period_id: ?string}> $day_lines
	 */
	public function __construct(
		public readonly int $days,
		public readonly array $day_lines,
		public readonly float $daily_price,
		public readonly float $base_multiplier,
		public readonly float $weekend_multiplier,
		public readonly int $weekend_days,
		public readonly float $weekend_surcharge,
		public readonly float $rental_amount,
		public readonly float $addon_total,
		public readonly float $full_amount
	) {
	}
}
