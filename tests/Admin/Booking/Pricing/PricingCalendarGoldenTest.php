<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Pricing;

use DateTimeImmutable;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendar;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendarMigration;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendarStore;
use MHMRentiva\Admin\Booking\Pricing\RentalPricing;
use MHMRentiva\Tests\Support\LegacyPricingScenarios;
use MHMRentiva\Tests\Support\LegacyQuoteOracle;
use MHMRentiva\Tests\Support\PricingCalendarFixture;
use WP_UnitTestCase;

/**
 * Golden matrix of the K3 pricing calendar (spec §6, plan D8).
 *
 * Every case puts the site into a 6.6.2 settings state and compares the
 * engine's `RentalPricing::quote_for_days()` with the frozen 6.6.2 oracle,
 * cent for cent, on `rental_amount`, `weekend_surcharge` and `weekend_days`
 * (UTC, the WordPress default -- spec §6.8).
 *
 * Each case runs twice over the same states:
 * - pass 1 `migrated`: PricingCalendarMigration::run() writes the calendar
 *   and its flag, then the engine prices from the stored calendar;
 * - pass 2 `adapter`: no migration, no flag -- the engine prices from the
 *   calendar PricingCalendar builds in memory from the legacy settings.
 *
 * The matrix is the full Cartesian product, never narrowed:
 * 11 legacy-settings scenarios × switch {on, off} (data provider, 22 cases)
 * × base {1, 0, −1, 1.15} × daily {100, 0, 1234.57}
 * × every start day of 2027 and 2028 (731) × duration {1, 3, 7, 30}
 * = 771,936 comparisons per pass. Each case asserts its own comparison
 * count, per pass.
 *
 * @group golden
 * @covers \MHMRentiva\Admin\Booking\Pricing\RentalPricing
 */
final class PricingCalendarGoldenTest extends WP_UnitTestCase
{
	private const BASES     = array( '1', '0', '-1', '1.15' );
	private const DAILIES   = array( '100', '0', '1234.57' );
	private const YEARS     = array( 2027, 2028 );
	private const DURATIONS = array( 1, 3, 7, 30 );
	private const START_DAYS = 731; // 365 + 366.

	/**
	 * @var mixed The settings option as it was before the test.
	 */
	private $saved_settings;

	/**
	 * @var array<string, int> Daily price => vehicle id.
	 */
	private array $vehicles = array();

	public function setUp(): void
	{
		parent::setUp();
		$this->saved_settings = get_option('mhmrentiva_settings', null);

		foreach (self::DAILIES as $daily) {
			$id = self::factory()->post->create(array(
				'post_type'   => 'mhmrentiva_vehicle',
				'post_status' => 'publish',
			));
			update_post_meta($id, '_mhmrentiva_price_per_day', $daily);
			$this->vehicles[ $daily ] = $id;
		}
	}

	public function tearDown(): void
	{
		if (null === $this->saved_settings) {
			delete_option('mhmrentiva_settings');
		} else {
			update_option('mhmrentiva_settings', $this->saved_settings);
		}
		delete_option(PricingCalendarStore::OPTION);
		delete_option(PricingCalendarStore::FLAG);
		delete_option(PricingCalendarMigration::WELCOME_OPTION);
		delete_option(PricingCalendarMigration::TZ_NOTICE);
		self::forget_request_state();
		parent::tearDown();
	}

	/**
	 * @return array<string, array{0: array<string, mixed>, 1: string}>
	 */
	public function golden_cases(): array
	{
		$cases = array();
		foreach (LegacyPricingScenarios::all() as $name => $settings) {
			foreach (array( 'on' => '1', 'off' => '0' ) as $label => $switch) {
				$cases[ $name . ' / switch ' . $label ] = array( $settings, $switch );
			}
		}
		return $cases;
	}

	/**
	 * Local 10:00 of every day of 2027 and 2028, in the site timezone.
	 *
	 * @return list<int>
	 */
	private static function start_timestamps(): array
	{
		$out = array();
		foreach (self::YEARS as $year) {
			$day = new DateTimeImmutable(sprintf('%d-01-01 10:00:00', $year), wp_timezone());
			while ((int) $day->format('Y') === $year) {
				$out[] = $day->getTimestamp();
				$day   = $day->modify('+1 day');
			}
		}
		return $out;
	}

	/**
	 * @dataProvider golden_cases
	 *
	 * @param array<string, mixed> $scenario
	 */
	public function test_engine_matches_frozen_6_6_2_oracle(array $scenario, string $switch): void
	{
		$starts = self::start_timestamps();
		$this->assertCount(self::START_DAYS, $starts);

		$diffs = array();
		$count = array();
		foreach (array( 'migrated', 'adapter' ) as $pass) {
			$count[ $pass ] = $this->run_pass($pass, $scenario, $switch, $starts, $diffs);
		}

		$expected_count = count(self::BASES) * count(self::DAILIES) * self::START_DAYS * count(self::DURATIONS);
		$weekend        = (float) ( $scenario['mhmrentiva_vehicle_weekend_multiplier'] ?? 1.2 ); // 6.6.2 default when unsaved.
		foreach ($count as $pass => $seen) {
			$this->assertSame($expected_count, $seen['compared'], "Pass {$pass}: the golden matrix must not be narrowed.");
			// Non-vacuity: a matrix of zero totals would agree with any engine.
			$this->assertGreaterThan(0, $seen['priced'], "Pass {$pass}: at least one compared rental must be priced above zero.");
			if ($weekend > 1.0) {
				$this->assertGreaterThan(0, $seen['weekend_priced'], "Pass {$pass}: a weekend multiplier above 1 must surcharge at least one compared weekend day.");
			}
		}

		$mismatches = $count['migrated']['mismatches'] + $count['adapter']['mismatches'];
		$this->assertSame(
			0,
			$mismatches,
			"Engine differs from the 6.6.2 oracle in {$mismatches} cases (migrated {$count['migrated']['mismatches']}, adapter {$count['adapter']['mismatches']}); first " . count($diffs) . ":\n" . implode("\n", $diffs)
		);
	}

	/**
	 * One pass over the matrix.
	 *
	 * @param array<string, mixed> $scenario
	 * @param list<int>            $starts
	 * @param list<string>         $diffs    The first 20 differences, across passes.
	 * @return array{compared: int, mismatches: int, priced: int, weekend_priced: int}
	 */
	private function run_pass(string $pass, array $scenario, string $switch, array $starts, array &$diffs): array
	{
		$seen = array(
			'compared'       => 0,
			'mismatches'     => 0,
			'priced'         => 0,
			'weekend_priced' => 0,
		);

		foreach (self::BASES as $base) {
			PricingCalendarFixture::legacy(
				$scenario + array(
					'mhmrentiva_vehicle_seasonal_pricing' => $switch,
					'mhmrentiva_vehicle_base_price'       => $base,
				)
			);
			self::forget_request_state();

			if ('migrated' === $pass) {
				$this->assertTrue(PricingCalendarMigration::run(), "Base {$base}: the migration must finish.");
				$this->assertSame('1', get_option(PricingCalendarStore::FLAG));
				self::forget_request_state();
			} else {
				$this->assertFalse(get_option(PricingCalendarStore::FLAG), 'The adapter pass runs without the migration flag.');
			}

			foreach ($this->vehicles as $daily => $vehicle_id) {
				foreach ($starts as $start_ts) {
					foreach (self::DURATIONS as $days) {
						$expected = LegacyQuoteOracle::quote_for_days($vehicle_id, $days, $start_ts);
						$quote    = RentalPricing::quote_for_days($vehicle_id, $days, $start_ts);
						++$seen['compared'];

						$actual = array(
							'rental'            => self::cents($quote->rental_amount),
							'weekend_surcharge' => self::cents($quote->weekend_surcharge),
							'weekend_days'      => $quote->weekend_days,
						);
						$want   = array(
							'rental'            => self::cents($expected['rental']),
							'weekend_surcharge' => self::cents($expected['weekend_surcharge']),
							'weekend_days'      => $expected['weekend_days'],
						);

						if ($want['rental'] > 0) {
							++$seen['priced'];
						}
						if ($want['weekend_days'] > 0) {
							++$seen['weekend_priced'];
						}

						if ($actual !== $want) {
							++$seen['mismatches'];
							if (count($diffs) < 20) {
								$diffs[] = wp_json_encode(array(
									'scenario' => $this->getName(false) . ' ' . $this->dataDescription(),
									'pass'     => $pass,
									'switch'   => $switch,
									'base'     => $base,
									'daily'    => $daily,
									'start'    => wp_date('Y-m-d', $start_ts),
									'duration' => $days,
									'old'      => $want,
									'new'      => $actual,
								));
							}
						}
					}
				}
			}
		}

		return $seen;
	}

	private static function forget_request_state(): void
	{
		PricingCalendarStore::forget();
		PricingCalendar::reset_request_state();
		PricingCalendarMigration::reset_request_state();
	}

	private static function cents(float $amount): int
	{
		return (int) round($amount * 100);
	}
}
