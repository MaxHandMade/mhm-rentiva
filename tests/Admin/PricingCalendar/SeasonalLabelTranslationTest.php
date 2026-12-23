<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\PricingCalendar;

use MHMRentiva\Admin\Booking\Pricing\PricingCalendarMigration;
use MHMRentiva\Admin\PricingCalendar\PricingCalendarValidator;
use MHMRentiva\Tests\Support\PricingCalendarFixture;
use WP_UnitTestCase;

/**
 * Up to 6.6 the season names were stored in the language that was active at
 * the save, so a site saved in English kept showing "Spring" after it changed
 * to Turkish. The migration carries that stored name over; the calendar must
 * still show a built-in season in the current language, and only a season of
 * the site's own under its stored name.
 *
 * @covers \MHMRentiva\Admin\PricingCalendar\PricingCalendarValidator::period_label
 */
final class SeasonalLabelTranslationTest extends WP_UnitTestCase
{
	public function test_built_in_seasons_show_the_current_language_not_the_stored_name(): void
	{
		PricingCalendarFixture::legacy(array(
			'vehicle_pricing' => array(
				'seasonal_multipliers' => array(
					'spring'  => array(
						'name'       => 'FROZEN_SENTINEL_NAME',
						'months'     => array( 3, 4, 5 ),
						'multiplier' => 1.4,
					),
					'monsoon' => array(
						'name'       => 'Monsoon',
						'months'     => array( 6, 7 ),
						'multiplier' => 1.2,
					),
				),
			),
		));
		add_filter('gettext_mhm-rentiva', static fn(string $translated, string $text): string => 'Spring' === $text ? 'İlkbahar' : $translated, 10, 2);

		$periods = PricingCalendarMigration::build_from_legacy()['periods'];

		$this->assertSame(array( 'FROZEN_SENTINEL_NAME', 'Monsoon' ), array_column($periods, 'name'), 'Control: the stored names were carried over.');
		$this->assertSame(array( 'İlkbahar', 'Monsoon' ), array_map(array( PricingCalendarValidator::class, 'period_label' ), $periods));
		$this->assertSame(array( 1.4, 1.2 ), array_column($periods, 'multiplier'));
	}
}
