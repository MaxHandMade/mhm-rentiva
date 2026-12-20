<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Pricing;

use MHMRentiva\Admin\Booking\Helpers\SiteTime;
use MHMRentiva\Admin\Booking\Helpers\Util;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendar;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendarMigration;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendarStore;
use MHMRentiva\Admin\Booking\Pricing\RentalPricing;
use MHMRentiva\Admin\Booking\Pricing\RentalQuote;
use MHMRentiva\Admin\Frontend\Shortcodes\Card\RvsCardView;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Admin\Settings\Core\SettingsSanitizer;
use MHMRentiva\Tests\Support\LegacyQuoteOracle;
use MHMRentiva\Tests\Support\PricingCalendarFixture;
use MHMRentiva\Tests\Support\SiteClock;
use ReflectionMethod;
use WP_UnitTestCase;

/**
 * PR 0 -- the one rental pricing computation.
 *
 * 2026-07-13 is a Monday; 2026-07-18 a Saturday. Both fall in the default
 * summer season (June-August). Every test states the calendar it prices
 * against (PricingCalendarFixture); settings() writes the 6.6.2 settings,
 * which price nothing once the site is migrated.
 *
 * @covers \MHMRentiva\Admin\Booking\Pricing\RentalPricing
 */
final class RentalPricingTest extends WP_UnitTestCase
{
	use SiteClock;

	private const MONDAY   = '2026-07-13 07:00:00';
	private const THURSDAY = '2026-07-16 07:00:00';

	private int $vehicle_id;

	public function setUp(): void
	{
		parent::setUp();
		$this->vehicle_id = self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_vehicle',
			'post_status' => 'publish',
		));
		update_post_meta($this->vehicle_id, '_mhmrentiva_price_per_day', '1000');
		// A migrated site: the 6.6.2 default seasons with the switch off and
		// the default weekend surcharge 1.2 (the old settings() fixture).
		PricingCalendarFixture::set(PricingCalendarFixture::default_seasons(false));
	}

	public function tearDown(): void
	{
		date_default_timezone_set('UTC');
		remove_all_filters(PricingCalendar::RULE_HOOK);
		delete_option('mhmrentiva_settings');
		delete_option(PricingCalendarStore::OPTION);
		delete_option(PricingCalendarStore::FLAG);
		delete_option(PricingCalendarMigration::WELCOME_OPTION);
		delete_option(PricingCalendarMigration::TZ_NOTICE);
		PricingCalendarStore::forget();
		PricingCalendar::reset_request_state();
		PricingCalendarMigration::reset_request_state();
		$this->release_site_clock();
		parent::tearDown();
	}

	/**
	 * A migrated site whose calendar is neutral apart from $changes.
	 *
	 * @param array<string, mixed> $changes
	 */
	private static function calendar(array $changes): void
	{
		$calendar = array_replace(PricingCalendarFixture::neutral(), $changes);
		if (isset($changes['weekdays'])) {
			$calendar['weekdays'] = array_replace(PricingCalendarFixture::neutral()['weekdays'], $changes['weekdays']);
		}
		PricingCalendarFixture::set($calendar);
	}

	/**
	 * The setUp() calendar with the season switch on.
	 */
	private static function seasons_on(): void
	{
		PricingCalendarFixture::set(PricingCalendarFixture::default_seasons(true));
	}

	/**
	 * The setUp() calendar with another base multiplier.
	 */
	private static function base(float $multiplier): void
	{
		$calendar                    = PricingCalendarFixture::default_seasons(false);
		$calendar['base_multiplier'] = $multiplier;
		PricingCalendarFixture::set($calendar);
	}

	/**
	 * The 6.6.2 pricing settings (legacy; read only by the migration).
	 *
	 * @param array<string, mixed> $overrides
	 */
	private function settings(array $overrides = array()): void
	{
		$input = array_merge(
			array(
				'current_active_tab'                    => 'vehicle',
				'mhmrentiva_vehicle_base_price'         => '1.0',
				'mhmrentiva_vehicle_weekend_multiplier' => '1.2',
				'vehicle_pricing'                       => array(
					'seasonal_multipliers' => array(
						'summer' => array( 'multiplier' => '1.3' ),
					),
				),
			),
			$overrides
		);
		update_option('mhmrentiva_settings', SettingsSanitizer::sanitize($input));
	}

	private static function ts(string $utc): int
	{
		return (int) strtotime($utc . ' UTC');
	}

	private function addon(string $price, string $type): int
	{
		$id = self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_addon',
			'post_status' => 'publish',
		));
		update_post_meta($id, 'mhmrentiva_addon_price', $price);
		update_post_meta($id, '_mhmrentiva_addon_pricing_type', $type);
		return $id;
	}

	public function test_weekday_rental_is_daily_times_days(): void
	{
		$quote = RentalPricing::quote($this->vehicle_id, self::ts(self::MONDAY), self::ts(self::THURSDAY));

		$this->assertSame(3, $quote->days);
		$this->assertEqualsWithDelta(3000.0, $quote->rental_amount, 0.001);
		$this->assertSame(0, $quote->weekend_days);
	}

	public function test_weekend_day_uses_multiplier_after_season(): void
	{
		self::seasons_on();

		// Friday -> Sunday: Friday 1300, Saturday 1300 x 1.2 = 1560.
		$quote = RentalPricing::quote_for_days($this->vehicle_id, 2, self::ts('2026-07-17 07:00:00'));

		$this->assertEqualsWithDelta(2860.0, $quote->rental_amount, 0.001);
		$this->assertSame(1, $quote->weekend_days);
		$this->assertEqualsWithDelta(260.0, $quote->weekend_surcharge, 0.001);
		$this->assertSame('2026-07-18', $quote->day_lines[1]['date']);
	}

	public function test_base_multiplier_applies_when_positive(): void
	{
		self::base(1.5);

		$quote = RentalPricing::quote($this->vehicle_id, self::ts(self::MONDAY), self::ts(self::THURSDAY));

		$this->assertEqualsWithDelta(4500.0, $quote->rental_amount, 0.001);
		$this->assertEqualsWithDelta(1500.0, $quote->daily_price, 0.001);
	}

	public function test_non_positive_stored_base_multiplier_is_ignored(): void
	{
		// The sanitizer clamps to >= 0.1; a raw 0 can only come from an older
		// stored option, which the migration carries raw
		// (PricingCalendarMigrationTest::test_raw_values_kept_6_0_and_0_05).
		// It must not zero every price.
		self::base(0.0);

		$quote = RentalPricing::quote($this->vehicle_id, self::ts(self::MONDAY), self::ts(self::THURSDAY));

		$this->assertEqualsWithDelta(3000.0, $quote->rental_amount, 0.001);
	}

	public function test_season_off_ignores_season_multiplier(): void
	{
		$quote = RentalPricing::quote($this->vehicle_id, self::ts(self::MONDAY), self::ts(self::THURSDAY));

		$this->assertEqualsWithDelta(3000.0, $quote->rental_amount, 0.001);
	}

	public function test_season_on_applies_season_multiplier(): void
	{
		self::seasons_on();

		$quote = RentalPricing::quote($this->vehicle_id, self::ts(self::MONDAY), self::ts(self::THURSDAY));

		$this->assertEqualsWithDelta(3900.0, $quote->rental_amount, 0.001);
	}

	public function test_no_start_date_charges_every_day_at_base_rate(): void
	{
		self::seasons_on();

		$quote = RentalPricing::quote_for_days($this->vehicle_id, 3, 0);

		$this->assertEqualsWithDelta(3000.0, $quote->rental_amount, 0.001);
		$this->assertSame(0, $quote->weekend_days);
	}

	public function test_addons_and_full_amount(): void
	{
		$per_day     = $this->addon('50', 'per_day');
		$per_booking = $this->addon('120', 'per_booking');

		$quote = RentalPricing::quote($this->vehicle_id, self::ts(self::MONDAY), self::ts(self::THURSDAY), array( $per_day, (string) $per_booking ));

		$this->assertEqualsWithDelta(270.0, $quote->addon_total, 0.001);
		$this->assertEqualsWithDelta(3270.0, $quote->full_amount, 0.001);
	}

	public function test_non_positive_price_yields_zero_rental(): void
	{
		update_post_meta($this->vehicle_id, '_mhmrentiva_price_per_day', '-50');

		$quote = RentalPricing::quote($this->vehicle_id, self::ts(self::MONDAY), self::ts(self::THURSDAY));

		$this->assertSame(0.0, $quote->rental_amount);
	}

	public function test_quote_carries_no_tax_field(): void
	{
		$this->assertFalse(property_exists(RentalQuote::class, 'tax'));
		$this->assertFalse(property_exists(RentalQuote::class, 'tax_amount'));
	}

	/**
	 * Istanbul Monday 01:00 is Sunday 22:00 in UTC: the day is a weekday in
	 * the site's calendar and must be priced as one.
	 */
	public function test_early_morning_monday_pickup_is_a_weekday(): void
	{
		$this->pin_site_timezone('Europe/Istanbul');

		$quote = RentalPricing::quote_for_days($this->vehicle_id, 1, (int) SiteTime::instant('2026-11-02', '01:00'));

		$this->assertSame(0, $quote->weekend_days);
		$this->assertSame('2026-11-02', $quote->day_lines[0]['date']);
		$this->assertEqualsWithDelta(1000.0, $quote->rental_amount, 0.001);
	}

	/**
	 * New York Saturday 22:00 is Sunday 03:00 in UTC. Two days from there are
	 * Saturday and Sunday locally -- in UTC they were Sunday and Monday.
	 */
	public function test_saturday_late_evening_west_of_utc_is_weekend(): void
	{
		$this->pin_site_timezone('America/New_York');

		$quote = RentalPricing::quote_for_days($this->vehicle_id, 2, (int) SiteTime::instant('2026-11-07', '22:00'));

		$this->assertSame(2, $quote->weekend_days);
		$this->assertSame(array( '2026-11-07', '2026-11-08' ), array_column($quote->day_lines, 'date'));
		$this->assertEqualsWithDelta(2400.0, $quote->rental_amount, 0.001);
	}

	/**
	 * The card, the form and the cart read one local date+time as one instant.
	 * (The bridge does not price; it stores the total the form quoted.)
	 */
	public function test_every_surface_uses_one_instant(): void
	{
		$this->pin_site_timezone('Europe/Istanbul');
		$expected_start = gmmktime(22, 0, 0, 11, 1, 2026);
		$expected_end   = gmmktime(22, 0, 0, 11, 3, 2026);

		$card = RvsCardView::window(array(
			'pickup_date' => '2026-11-02',
			'return_date' => '2026-11-04',
			'pickup_time' => '01:00',
		));
		$form = Util::parse_datetimes('2026-11-02', '01:00', '2026-11-04', '01:00');

		$bridge = new ReflectionMethod(WooCommerceBridge::class, 'parse_datetime_to_timestamp');
		$bridge->setAccessible(true);

		$this->assertSame(array( $expected_start, $expected_end ), $card);
		$this->assertIsArray($form);
		$this->assertSame($expected_start, $form['start_ts']);
		$this->assertSame($expected_end, $form['end_ts']);
		$this->assertSame($expected_start, $bridge->invoke(null, '2026-11-02', '01:00'));
		$this->assertSame($expected_end, $bridge->invoke(null, '2026-11-04', '01:00'));
		$this->assertSame(SiteTime::instant('2026-11-02'), $bridge->invoke(null, '2026-11-02', ''), 'An empty time is local midnight.');
	}
	/**
	 * No start date: no day is known, so neither the resolver nor its hook
	 * runs; every day is daily × base (spec §3).
	 */
	public function test_dateless_quote_skips_resolver_and_hook(): void
	{
		self::calendar(array(
			'enabled'         => true,
			'base_multiplier' => 1.5,
			'weekdays'        => array( '1' => 0.5, '6' => 2.0, '7' => 2.0 ),
			'periods'         => array(
				array( 'id' => 'p_00000001', 'kind' => 'range', 'name' => 'All', 'start' => '01-01', 'end' => '12-31', 'multiplier' => 3.0 ),
			),
		));
		$calls = 0;
		add_filter(PricingCalendar::RULE_HOOK, static function ($rule) use (&$calls) {
			++$calls;
			return $rule;
		});

		$quote = RentalPricing::quote_for_days($this->vehicle_id, 3, 0);

		$this->assertSame(0, $calls);
		$this->assertEqualsWithDelta(4500.0, $quote->rental_amount, 0.001);
		$this->assertSame(0.0, $quote->weekend_surcharge);
		$this->assertSame(0, $quote->weekend_days);
	}

	/**
	 * A weekday multiplier below 1 is a negative day difference, shown on
	 * its line; the total is still the sum of the lines.
	 */
	public function test_weekday_below_one_gives_negative_day_difference(): void
	{
		update_post_meta($this->vehicle_id, '_mhmrentiva_price_per_day', '100');
		self::calendar(array( 'weekdays' => array( '1' => 0.8, '6' => 1.2 ) ));

		// Monday 2026-07-13 and Tuesday.
		$quote = RentalPricing::quote_for_days($this->vehicle_id, 2, self::ts(self::MONDAY));

		$this->assertEqualsWithDelta(-20.0, $quote->day_lines[0]['weekend_extra'], 0.001);
		$this->assertSame(0.8, $quote->day_lines[0]['weekday_multiplier']);
		$this->assertSame(0.0, $quote->day_lines[1]['weekend_extra']);
		$this->assertSame(1.0, $quote->day_lines[1]['weekday_multiplier']);
		$this->assertSame('none', $quote->day_lines[0]['rule_source']);
		$this->assertNull($quote->day_lines[0]['period_id']);
		$this->assertEqualsWithDelta(-20.0, $quote->weekend_surcharge, 0.001);
		$this->assertSame(0, $quote->weekend_days, 'Only a multiplier above 1 counts as a surcharged day.');
		$this->assertSame(1.2, $quote->weekend_multiplier, 'The single multiplier is Saturday\'s.');

		$sum = 0.0;
		foreach ($quote->day_lines as $line) {
			$sum += $line['standard'] + $line['weekend_extra'];
		}
		$this->assertEqualsWithDelta(180.0, $quote->rental_amount, 0.001);
		$this->assertEqualsWithDelta($quote->rental_amount, $sum, 0.001);
	}

	/**
	 * A fixed day price from the hook replaces daily × multiplier and is
	 * not touched by the weekday multiplier.
	 */
	public function test_fixed_rule_ignores_weekday(): void
	{
		self::calendar(array( 'weekdays' => array( '6' => 1.2, '7' => 1.2 ) ));
		add_filter(PricingCalendar::RULE_HOOK, static function (array $rule): array {
			return array(
				'kind'      => 'fixed',
				'value'     => 500.0,
				'period_id' => $rule['period_id'],
				'source'    => 'test_fixed',
				'weekday'   => false,
			);
		});

		// Saturday 2026-07-18.
		$quote = RentalPricing::quote_for_days($this->vehicle_id, 1, self::ts('2026-07-18 07:00:00'));

		$this->assertEqualsWithDelta(500.0, $quote->rental_amount, 0.001);
		$this->assertSame(0.0, $quote->weekend_surcharge);
		$this->assertSame(0, $quote->weekend_days);
		$this->assertSame('test_fixed', $quote->day_lines[0]['rule_source']);
		$this->assertSame(1.0, $quote->day_lines[0]['weekday_multiplier']);
	}

	/**
	 * Season periods from the calendar; the day line names its source.
	 */
	public function test_period_rule_prices_the_day_and_names_its_source(): void
	{
		self::calendar(array(
			'enabled' => true,
			'periods' => array(
				array( 'id' => 'p_0000000a', 'kind' => 'special', 'name' => 'Fair', 'start' => '2026-07-14', 'end' => '2026-07-14', 'multiplier' => 2.0 ),
				array( 'id' => 'p_0000000b', 'kind' => 'range', 'name' => 'Summer', 'start' => '06-01', 'end' => '08-31', 'multiplier' => 1.3 ),
			),
		));

		$quote = RentalPricing::quote_for_days($this->vehicle_id, 2, self::ts(self::MONDAY));

		$this->assertSame(array( 'range', 'special' ), array_column($quote->day_lines, 'rule_source'));
		$this->assertSame(array( 'p_0000000b', 'p_0000000a' ), array_column($quote->day_lines, 'period_id'));
		$this->assertEqualsWithDelta(3300.0, $quote->rental_amount, 0.001);
	}

	/**
	 * The context reaches the hook: defaults filled, the caller's keys win.
	 */
	public function test_context_defaults_and_caller_keys_reach_the_hook(): void
	{
		self::calendar(array());
		$seen = array();
		add_filter(PricingCalendar::RULE_HOOK, static function ($rule, $vehicle_id, $date, $context) use (&$seen) {
			$seen[] = $context;
			return $rule;
		}, 10, 4);

		$start = self::ts(self::MONDAY);
		$end   = self::ts(self::THURSDAY);
		$now   = time();
		RentalPricing::quote($this->vehicle_id, $start, $end);

		$this->assertCount(3, $seen);
		$this->assertSame($start, $seen[0]['start_ts']);
		$this->assertSame(3, $seen[0]['days']);
		$this->assertSame($this->vehicle_id, $seen[0]['vehicle_id']);
		$this->assertNull($seen[0]['booking_id']);
		$this->assertGreaterThanOrEqual($now, $seen[0]['booked_ts']);
		$this->assertSame('quote', $seen[0]['purpose']);

		$seen = array();
		RentalPricing::quote($this->vehicle_id, $start, $end, array(), array(), array(
			'booking_id' => 42,
			'booked_ts'  => 1700000000,
			'purpose'    => 'recalc',
		));
		$this->assertSame(42, $seen[0]['booking_id']);
		$this->assertSame(1700000000, $seen[0]['booked_ts']);
		$this->assertSame('recalc', $seen[0]['purpose']);
		$this->assertSame($start, $seen[0]['start_ts']);
	}

	/**
	 * The engine reads the calendar, not the legacy settings, once migrated.
	 */
	public function test_migrated_site_prices_from_the_calendar_not_settings(): void
	{
		$this->settings(array( 'mhmrentiva_vehicle_base_price' => '2.0' ));
		self::calendar(array( 'base_multiplier' => 1.1 ));

		$quote = RentalPricing::quote($this->vehicle_id, self::ts(self::MONDAY), self::ts(self::THURSDAY));

		$this->assertEqualsWithDelta(3300.0, $quote->rental_amount, 0.001);
		$this->assertEqualsWithDelta(1.1, $quote->base_multiplier, 0.0001);
	}

	/**
	 * Spec §6.8: the 6.6.2 engine read the month through the PHP default
	 * timezone; the calendar reads it from the date string. With a non-UTC
	 * PHP default the first of a month moves to the new month's season --
	 * a deliberate fix, pinned here (UTC equality is the golden test's).
	 */
	public function test_non_utc_month_boundary_is_documented_fix(): void
	{
		update_post_meta($this->vehicle_id, '_mhmrentiva_price_per_day', '100');
		PricingCalendarFixture::legacy(array(
			'mhmrentiva_vehicle_seasonal_pricing'   => '1',
			'mhmrentiva_vehicle_weekend_multiplier' => '1.0',
			'vehicle_pricing'                       => array(
				'seasonal_multipliers' => array(
					'summer' => array( 'months' => array( '6', '7', '8' ), 'multiplier' => '1.3' ),
				),
			),
		));
		$this->assertTrue(PricingCalendarMigration::run());

		date_default_timezone_set('Europe/Madrid');
		// Thursday 2028-06-01, site timezone UTC.
		$start = (int) strtotime('2028-06-01 10:00:00 UTC');

		$old = LegacyQuoteOracle::quote_for_days($this->vehicle_id, 1, $start);
		$new = RentalPricing::quote_for_days($this->vehicle_id, 1, $start);

		$this->assertSame(10000, (int) round($old['rental'] * 100), '6.6.2 read 2028-06-01 as May (no season): 100.00.');
		$this->assertSame(13000, (int) round($new->rental_amount * 100), 'The calendar reads June: 100.00 × 1.3.');
	}
	/**
	 * Re-pricing a stored booking (BookingMeta::recalculate_booking_costs()
	 * and the edit-screen price floor, both through quote_total()) tells the
	 * day rules which booking it is and when it was made.
	 */
	public function test_booking_recalc_passes_booking_id_and_booked_ts(): void
	{
		self::calendar(array());
		$booking = self::factory()->post->create(array(
			'post_type'     => 'mhmrentiva_booking',
			'post_status'   => 'publish',
			'post_date'     => '2026-05-01 09:30:00',
			'post_date_gmt' => '2026-05-01 09:30:00',
		));
		$seen    = array();
		add_filter(PricingCalendar::RULE_HOOK, static function ($rule, $vehicle_id, $date, $context) use (&$seen) {
			$seen[] = $context;
			return $rule;
		}, 10, 4);

		$quote = \MHMRentiva\Admin\Booking\Meta\BookingMeta::quote_total(
			$booking,
			$this->vehicle_id,
			'2026-07-13',
			'10:00',
			'2026-07-15',
			'10:00',
			\MHMRentiva\Admin\Addons\AddonSelection::for_booking($booking),
			'full'
		);

		$this->assertNotNull($quote);
		$this->assertNotEmpty($seen);
		$this->assertSame($booking, $seen[0]['booking_id']);
		$this->assertSame(strtotime('2026-05-01 09:30:00 UTC'), $seen[0]['booked_ts']);
		$this->assertSame('recalc', $seen[0]['purpose']);
	}
}
