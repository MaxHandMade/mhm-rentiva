<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Pricing;

use MHMRentiva\Admin\Booking\Helpers\SiteTime;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendar;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendarMigration;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendarStore;
use MHMRentiva\Admin\Booking\Pricing\PricingUnavailable;
use MHMRentiva\Admin\Core\MetaKeys;
use MHMRentiva\Tests\Support\PricingCalendarFixture;
use MHMRentiva\Tests\Support\SiteClock;
use WP_UnitTestCase;

/**
 * The one day-rule resolver: calendar state, special > range > neutral, and
 * the validated `mhmrentiva_pricing_rule_for_date` hook (spec §3, §11.5;
 * plan Task 2.3).
 *
 * @covers \MHMRentiva\Admin\Booking\Pricing\PricingCalendar
 * @covers \MHMRentiva\Admin\Booking\Pricing\PricingCalendarStore::generation
 */
final class PricingCalendarRuleTest extends WP_UnitTestCase
{
	use SiteClock;

	private const HOOK   = 'mhmrentiva_pricing_rule_for_date';
	private const NOTICE = 'mhmrentiva_pricing_calendar_missing_notice';

	private string $log_file   = '';
	private string $log_before = '';

	public function setUp(): void
	{
		parent::setUp();
		PricingCalendar::reset_request_state();
		delete_option(self::NOTICE);
		// The test bootstrap's DatabaseMigrator run migrated the test site.
		delete_option(PricingCalendarStore::OPTION);
		delete_option(PricingCalendarStore::FLAG);
		PricingCalendarStore::forget();

		$this->log_file   = (string) wp_tempnam('rv-pricing-rule-log');
		$this->log_before = (string) ini_get('error_log');
		ini_set('error_log', $this->log_file); // phpcs:ignore WordPress.PHP.IniSet.Risky -- test captures the broken-hook log line.
	}

	public function tearDown(): void
	{
		ini_set('error_log', $this->log_before); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restore.
		if ('' !== $this->log_file && file_exists($this->log_file)) {
			unlink($this->log_file); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test temp file.
		}
		remove_all_filters(self::HOOK);
		delete_option(PricingCalendarStore::OPTION);
		delete_option(PricingCalendarStore::FLAG);
		delete_option(self::NOTICE);
		PricingCalendarStore::forget();
		PricingCalendar::reset_request_state();
		$this->release_site_clock();
		parent::tearDown();
	}

	/**
	 * @param list<array<string, mixed>> $periods
	 * @return array<string, mixed>
	 */
	private static function calendar(array $periods, bool $enabled = true): array
	{
		$calendar            = PricingCalendarFixture::neutral();
		$calendar['enabled'] = $enabled;
		$calendar['periods'] = $periods;
		return $calendar;
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function period(string $id, string $kind, string $start, string $end, $multiplier): array
	{
		return array(
			'id'         => $id,
			'kind'       => $kind,
			'name'       => $id,
			'start'      => $start,
			'end'        => $end,
			'multiplier' => $multiplier,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function context(): array
	{
		return array(
			'start_ts'   => 1,
			'days'       => 1,
			'vehicle_id' => 0,
			'booking_id' => null,
			'booked_ts'  => time(),
			'purpose'    => 'quote',
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function rule(string $date, int $vehicle_id = 0): array
	{
		return PricingCalendar::rule_for_date($vehicle_id, $date, self::context());
	}

	private function vehicle(float $price_per_day): int
	{
		$id = self::factory()->post->create(
			array(
				'post_type'   => 'mhmrentiva_vehicle',
				'post_status' => 'publish',
			)
		);
		update_post_meta($id, MetaKeys::VEHICLE_PRICE_PER_DAY, (string) $price_per_day);
		return $id;
	}

	private function log_lines(): int
	{
		clearstatcache();
		$log = (string) file_get_contents($this->log_file); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test temp file.
		return substr_count($log, self::HOOK);
	}

	/**
	 * A filter that replaces the rule on every day with $result (callable or value).
	 *
	 * @param mixed $result
	 */
	private static function hook_returns($result): void
	{
		add_filter(
			self::HOOK,
			static function ($rule) use ($result) {
				return is_callable($result) ? $result($rule) : $result;
			},
			20
		);
	}

	// --- order -----------------------------------------------------------------

	public function test_special_beats_range(): void
	{
		PricingCalendarFixture::set(
			self::calendar(
				array(
					self::period('p_aaaaaaaa', 'range', '07-01', '08-31', 1.5),
					self::period('p_bbbbbbbb', 'special', '2027-07-10', '2027-07-12', 2.0),
				)
			)
		);

		$this->assertSame(
			array(
				'kind'      => 'multiplier',
				'value'     => 2.0,
				'period_id' => 'p_bbbbbbbb',
				'source'    => 'special',
				'weekday'   => true,
			),
			self::rule('2027-07-11')
		);
		$this->assertSame('p_aaaaaaaa', self::rule('2027-07-09')['period_id']);
		$this->assertSame('range', self::rule('2027-07-13')['source']);
		$this->assertSame(1.5, self::rule('2027-07-13')['value']);
		$this->assertSame(
			array(
				'kind'      => 'multiplier',
				'value'     => 1.0,
				'period_id' => null,
				'source'    => 'none',
				'weekday'   => true,
			),
			self::rule('2027-09-01')
		);
	}

	public function test_disabled_switch_ignores_periods_but_hook_runs_with_null_period(): void
	{
		PricingCalendarFixture::set(
			self::calendar(
				array(
					self::period('p_aaaaaaaa', 'range', '01-01', '12-31', 3.0),
					self::period('p_bbbbbbbb', 'special', '2027-07-10', '2027-07-12', 2.0),
				),
				false
			)
		);

		$seen = array();
		add_filter(
			self::HOOK,
			static function ($rule, $vehicle_id, $date, $context) use (&$seen) {
				$seen[] = array( $rule, $vehicle_id, $date, $context['purpose'] );
				return $rule;
			},
			10,
			4
		);

		$rule = PricingCalendar::rule_for_date(42, '2027-07-11', self::context());

		$this->assertSame(
			array(
				'kind'      => 'multiplier',
				'value'     => 1.0,
				'period_id' => null,
				'source'    => 'none',
				'weekday'   => true,
			),
			$rule
		);
		$this->assertCount(1, $seen);
		$this->assertNull($seen[0][0]['period_id']);
		$this->assertSame(42, $seen[0][1]);
		$this->assertSame('2027-07-11', $seen[0][2]);
		$this->assertSame('quote', $seen[0][3]);
	}

	// --- range wrap, Feb 29, inclusive ends ----------------------------------

	public function test_range_wraps_year_12_20_to_01_05(): void
	{
		PricingCalendarFixture::set(self::calendar(array( self::period('p_aaaaaaaa', 'range', '12-20', '01-05', 1.3) )));

		foreach (array( '2027-12-19' => null, '2027-12-20' => 'p_aaaaaaaa', '2027-12-31' => 'p_aaaaaaaa', '2028-01-01' => 'p_aaaaaaaa', '2028-01-05' => 'p_aaaaaaaa', '2028-01-06' => null, '2027-07-01' => null ) as $date => $expected) {
			$this->assertSame($expected, self::rule($date)['period_id'], $date);
		}
	}

	public function test_feb29_end_means_end_of_february_in_non_leap_year(): void
	{
		PricingCalendarFixture::set(self::calendar(array( self::period('p_aaaaaaaa', 'range', '02-01', '02-29', 0.8) )));

		$this->assertSame('p_aaaaaaaa', self::rule('2027-02-28')['period_id']);
		$this->assertNull(self::rule('2027-03-01')['period_id']);
		$this->assertSame('p_aaaaaaaa', self::rule('2028-02-29')['period_id']);
		$this->assertNull(self::rule('2028-03-01')['period_id']);
		$this->assertNull(self::rule('2027-01-31')['period_id']);
	}

	/**
	 * Review Focus 4: the last paid day of a rental is its end date; the rule
	 * applies there and not on the next day, across a year end and across the
	 * European DST change (2027-03-28, last Sunday of March).
	 */
	public function test_inclusive_end_day_across_year_and_dst(): void
	{
		$this->pin_site_timezone('Europe/Berlin');
		PricingCalendarFixture::set(
			self::calendar(
				array(
					self::period('p_aaaaaaaa', 'range', '03-28', '03-28', 1.4),
					self::period('p_bbbbbbbb', 'special', '2027-12-31', '2028-01-01', 2.5),
				)
			)
		);

		$year_end = SiteTime::days_from((int) SiteTime::instant('2027-12-30', '10:00'), 4);
		$this->assertSame(array( '2027-12-30', '2027-12-31', '2028-01-01', '2028-01-02' ), $year_end);
		$this->assertSame(
			array( null, 'p_bbbbbbbb', 'p_bbbbbbbb', null ),
			array_map(static fn(string $d) => self::rule($d)['period_id'], $year_end)
		);

		$dst = SiteTime::days_from((int) SiteTime::instant('2027-03-27', '10:00'), 3);
		$this->assertSame(array( '2027-03-27', '2027-03-28', '2027-03-29' ), $dst);
		$this->assertSame(
			array( null, 'p_aaaaaaaa', null ),
			array_map(static fn(string $d) => self::rule($d)['period_id'], $dst)
		);
		$this->assertSame(1.4, self::rule('2027-03-28')['value']);
	}

	// --- hook validation (spec §11.5) ----------------------------------------

	public function test_hook_broken_array_falls_back_to_lite_rule_and_logs_once(): void
	{
		PricingCalendarFixture::set(self::calendar(array( self::period('p_aaaaaaaa', 'range', '01-01', '12-31', 1.5) )));
		self::hook_returns(array( 'kind' => 'multiplier' ));

		$this->assertSame('p_aaaaaaaa', self::rule('2027-05-01')['period_id']);
		$this->assertSame(1.5, self::rule('2027-05-02')['value']);
		$this->assertSame('range', self::rule('2027-05-03')['source']);
		$this->assertSame(1, $this->log_lines(), 'one error_log per request');

		remove_all_filters(self::HOOK);
		self::hook_returns('not an array');
		$this->assertSame(1.5, self::rule('2027-05-04')['value']);
		$this->assertSame(1, $this->log_lines(), 'still one per request');

		PricingCalendar::reset_request_state();
		$this->assertSame(1.5, self::rule('2027-05-05')['value']);
		$this->assertSame(2, $this->log_lines(), 'a new request logs again');
	}

	public function test_hook_changing_period_id_falls_back_to_lite_rule(): void
	{
		PricingCalendarFixture::set(self::calendar(array( self::period('p_aaaaaaaa', 'range', '01-01', '12-31', 1.5) )));
		self::hook_returns(
			static function (array $rule): array {
				$rule['period_id'] = 'p_ffffffff';
				$rule['value']     = 9.0;
				return $rule;
			}
		);

		$rule = self::rule('2027-05-01');
		$this->assertSame('p_aaaaaaaa', $rule['period_id']);
		$this->assertSame(1.5, $rule['value']);
		$this->assertSame(1, $this->log_lines());
	}

	public function test_hook_negative_multiplier_falls_back_to_lite_rule(): void
	{
		PricingCalendarFixture::set(self::calendar(array( self::period('p_aaaaaaaa', 'range', '01-01', '12-31', 1.5) )));
		self::hook_returns(
			static function (array $rule): array {
				$rule['value']  = -1;
				$rule['source'] = 'pro_override';
				return $rule;
			}
		);

		$this->assertSame(1.5, self::rule('2027-05-01')['value']);
		$this->assertSame('range', self::rule('2027-05-01')['source']);
	}

	public function test_hook_multiplier_bounds(): void
	{
		PricingCalendarFixture::set(self::calendar(array()));
		$cases = array(
			array( 0.0, 1.0 ),
			array( 0.009, 1.0 ),
			array( 0.01, 0.01 ),
			array( 100.0, 100.0 ),
			array( 100.5, 1.0 ),
			array( INF, 1.0 ),
			array( NAN, 1.0 ),
			array( '2.0', 1.0 ),
		);
		foreach ($cases as $i => list( $value, $expected )) {
			remove_all_filters(self::HOOK);
			self::hook_returns(
				static function (array $rule) use ($value): array {
					$rule['value']  = $value;
					$rule['source'] = 'pro_override';
					return $rule;
				}
			);
			$this->assertSame($expected, self::rule('2027-05-01')['value'], 'case ' . $i);
		}
	}

	public function test_hook_fixed_with_string_weekday_falls_back_to_lite_rule(): void
	{
		$vehicle = $this->vehicle(100.0);
		PricingCalendarFixture::set(self::calendar(array( self::period('p_aaaaaaaa', 'range', '01-01', '12-31', 1.5) )));
		self::hook_returns(
			static function (array $rule): array {
				$rule['kind']    = 'fixed';
				$rule['value']   = 80.0;
				$rule['weekday'] = 'false';
				$rule['source']  = 'pro_override';
				return $rule;
			}
		);

		$rule = self::rule('2027-05-01', $vehicle);
		$this->assertSame('multiplier', $rule['kind']);
		$this->assertSame(1.5, $rule['value']);
		$this->assertTrue($rule['weekday']);
	}

	public function test_hook_fixed_with_weekday_true_falls_back_to_lite_rule(): void
	{
		$vehicle = $this->vehicle(100.0);
		PricingCalendarFixture::set(self::calendar(array()));
		self::hook_returns(
			static function (array $rule): array {
				$rule['kind']   = 'fixed';
				$rule['value']  = 80.0;
				$rule['source'] = 'pro_override';
				return $rule;
			}
		);

		$this->assertSame('multiplier', self::rule('2027-05-01', $vehicle)['kind']);
	}

	public function test_hook_valid_fixed_rule_is_accepted(): void
	{
		$vehicle = $this->vehicle(100.0);
		PricingCalendarFixture::set(self::calendar(array( self::period('p_aaaaaaaa', 'range', '01-01', '12-31', 1.5) )));
		self::hook_returns(
			static function (array $rule): array {
				$rule['kind']    = 'fixed';
				$rule['value']   = 250.0;
				$rule['weekday'] = false;
				$rule['source']  = 'pro_override';
				return $rule;
			}
		);

		$this->assertSame(
			array(
				'kind'      => 'fixed',
				'value'     => 250.0,
				'period_id' => 'p_aaaaaaaa',
				'source'    => 'pro_override',
				'weekday'   => false,
			),
			self::rule('2027-05-01', $vehicle)
		);
		$this->assertSame(0, $this->log_lines());
	}

	public function test_hook_fixed_with_zero_daily_price_falls_back_to_lite_rule(): void
	{
		$vehicle = $this->vehicle(0.0);
		PricingCalendarFixture::set(self::calendar(array( self::period('p_aaaaaaaa', 'range', '01-01', '12-31', 1.5) )));
		self::hook_returns(
			static function (array $rule): array {
				$rule['kind']    = 'fixed';
				$rule['value']   = 250.0;
				$rule['weekday'] = false;
				$rule['source']  = 'pro_override';
				return $rule;
			}
		);

		$rule = self::rule('2027-05-01', $vehicle);
		$this->assertSame('multiplier', $rule['kind']);
		$this->assertSame(1.5, $rule['value']);
	}

	public function test_hook_empty_source_and_unknown_kind_fall_back(): void
	{
		PricingCalendarFixture::set(self::calendar(array()));
		self::hook_returns(
			static function (array $rule): array {
				$rule['source'] = '';
				$rule['value']  = 2.0;
				return $rule;
			}
		);
		$this->assertSame(1.0, self::rule('2027-05-01')['value']);

		remove_all_filters(self::HOOK);
		self::hook_returns(
			static function (array $rule): array {
				$rule['kind']   = 'discount';
				$rule['source'] = 'x';
				return $rule;
			}
		);
		$this->assertSame('multiplier', self::rule('2027-05-01')['kind']);
	}

	public function test_hook_unchanged_rule_is_not_validated(): void
	{
		// The Lite rule itself carries a raw 0 multiplier; a pass-through hook must not "fix" it.
		PricingCalendarFixture::set(self::calendar(array( self::period('p_aaaaaaaa', 'range', '01-01', '12-31', 0) )));
		add_filter(self::HOOK, static fn($rule) => $rule, 10);

		$this->assertSame(0.0, self::rule('2027-05-01')['value']);
		$this->assertSame(0, $this->log_lines());
	}

	public function test_lite_own_raw_values_unvalidated(): void
	{
		PricingCalendarFixture::set(
			self::calendar(
				array(
					self::period('p_aaaaaaaa', 'range', '01-01', '01-31', 0),
					self::period('p_bbbbbbbb', 'range', '02-01', '02-29', -1),
					self::period('p_cccccccc', 'range', '03-01', '03-31', 150),
				)
			)
		);

		$this->assertSame(0.0, self::rule('2027-01-10')['value']);
		$this->assertSame(-1.0, self::rule('2027-02-10')['value']);
		$this->assertSame(150.0, self::rule('2027-03-10')['value']);
		$this->assertSame(0, $this->log_lines());
	}

	// --- calendar state ------------------------------------------------------

	public function test_adapter_used_only_without_flag_and_option(): void
	{
		PricingCalendarFixture::legacy(
			array(
				'mhmrentiva_vehicle_seasonal_pricing'   => '1',
				'mhmrentiva_vehicle_base_price'         => 1.1,
				'mhmrentiva_vehicle_weekend_multiplier' => 1.3,
			)
		);

		$adapter = PricingCalendarMigration::build_from_legacy();
		$this->assertSame($adapter, PricingCalendar::current());
		$this->assertFalse(get_option(PricingCalendarStore::FLAG));
		$this->assertFalse(get_option(PricingCalendarStore::OPTION));
		$this->assertFalse(get_option(self::NOTICE), 'the adapter is not the missing-option case');

		// Once the option exists, it wins over the legacy settings.
		$stored                    = self::calendar(array());
		$stored['base_multiplier'] = 2.0;
		PricingCalendarFixture::set($stored);
		$this->assertSame(2.0, PricingCalendar::current()['base_multiplier']);

		// Option present without the flag: the option still wins.
		delete_option(PricingCalendarStore::FLAG);
		PricingCalendarStore::forget();
		$this->assertSame(2.0, PricingCalendar::current()['base_multiplier']);
	}

	public function test_flag_without_option_gives_explicit_default(): void
	{
		PricingCalendarFixture::legacy(array( 'mhmrentiva_vehicle_base_price' => 1.7 ));
		update_option(PricingCalendarStore::FLAG, '1');
		PricingCalendarStore::forget();

		$this->assertSame(PricingCalendar::explicit_default(), PricingCalendar::current());
		$this->assertSame('1', get_option(self::NOTICE));
		$this->assertSame(
			array(
				'version'         => 1,
				'enabled'         => false,
				'base_multiplier' => 1.0,
				'weekdays'        => array(
					1 => 1.0,
					2 => 1.0,
					3 => 1.0,
					4 => 1.0,
					5 => 1.0,
					6 => 1.0,
					7 => 1.0,
				),
				'periods'         => array(),
				'extensions'      => array(),
			),
			PricingCalendar::explicit_default()
		);
		$this->assertSame('none', self::rule('2027-05-01')['source']);
	}

	public function test_read_error_propagates_from_current_and_rule_for_date(): void
	{
		PricingCalendarStore::forget();
		PricingCalendar::reset_request_state();

		global $wpdb;
		$corrupt = 'a:1:{s:3:"bad";i:1;}';
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				PricingCalendarStore::OPTION,
				$corrupt
			)
		);
		PricingCalendarStore::forget();

		try {
			PricingCalendar::current();
			$this->fail('current() must throw');
		} catch (PricingUnavailable $e) {
			$this->assertSame('corrupt', $e->getMessage());
		}

		$this->expectException(PricingUnavailable::class);
		self::rule('2027-05-01');
	}

	public function test_store_forget_drops_the_resolved_calendar(): void
	{
		PricingCalendarFixture::set(self::calendar(array( self::period('p_aaaaaaaa', 'range', '01-01', '12-31', 1.5) )));
		$this->assertSame(1.5, self::rule('2027-05-01')['value']);

		// Rewritten behind the store's back: the request copy still serves the old value…
		update_option(PricingCalendarStore::OPTION, self::calendar(array( self::period('p_aaaaaaaa', 'range', '01-01', '12-31', 2.5) )));
		$this->assertSame(1.5, self::rule('2027-05-01')['value']);

		// …until the store forgets it; the resolved calendar follows.
		PricingCalendarStore::forget();
		$this->assertSame(2.5, self::rule('2027-05-01')['value']);
	}

	public function test_store_write_drops_the_resolved_calendar(): void
	{
		PricingCalendarFixture::set(self::calendar(array( self::period('p_aaaaaaaa', 'range', '01-01', '12-31', 1.5) )));
		$this->assertSame(1.5, self::rule('2027-05-01')['value']);

		$old = PricingCalendarStore::read()['raw'];
		$new = maybe_serialize(self::calendar(array( self::period('p_aaaaaaaa', 'range', '01-01', '12-31', 3.5) )));
		$this->assertSame('ok', PricingCalendarStore::compare_and_swap((string) $old, (string) $new));

		$this->assertSame(3.5, self::rule('2027-05-01')['value']);
	}

	public function test_weekday_multiplier_is_raw(): void
	{
		$calendar                = PricingCalendarFixture::neutral();
		$calendar['weekdays']['6'] = 1.25;
		$calendar['weekdays']['7'] = -2;

		$this->assertSame(1.25, PricingCalendar::weekday_multiplier($calendar, 6));
		$this->assertSame(-2.0, PricingCalendar::weekday_multiplier($calendar, 7));
		$this->assertSame(1.0, PricingCalendar::weekday_multiplier($calendar, 1));
		$this->assertSame(1.0, PricingCalendar::weekday_multiplier(array(), 3));
	}

	public function test_periods_are_indexed_once_per_request(): void
	{
		PricingCalendarFixture::set(self::calendar(array( self::period('p_aaaaaaaa', 'range', '01-01', '12-31', 1.5) )));

		self::rule('2027-05-01');
		$this->assertSame(1, PricingCalendar::index_builds(), 'Indexed on the first rule.');
		global $wpdb;
		$queries_before = $wpdb->num_queries;
		for ($day = 1; $day <= 28; $day++) {
			self::rule(sprintf('2027-02-%02d', $day));
			PricingCalendar::current();
		}
		$this->assertSame($queries_before, $wpdb->num_queries, 'no DB read per day');
		$this->assertSame(1, PricingCalendar::index_builds(), 'The index is built once per request.');

		// A store forget is a new resolution: built again, once.
		PricingCalendarStore::forget();
		self::rule('2027-05-01');
		self::rule('2027-05-02');
		$this->assertSame(2, PricingCalendar::index_builds());
	}

	/**
	 * Ruling R-b: the missing-calendar notice is raised once; once shown, a
	 * later rebuild in a new request does not raise it again.
	 */
	public function test_missing_notice_is_raised_once_across_requests(): void
	{
		PricingCalendarFixture::legacy(array());
		update_option(PricingCalendarStore::FLAG, '1');
		PricingCalendarStore::forget();

		PricingCalendar::current();
		$this->assertSame('1', get_option(self::NOTICE));

		// The notice renderer marks it shown.
		update_option(self::NOTICE, 'shown', false);

		// Next request: rebuilt, still missing.
		PricingCalendarStore::forget();
		PricingCalendar::reset_request_state();
		PricingCalendar::current();
		$this->assertSame('shown', get_option(self::NOTICE));
	}

	/**
	 * Ruling R-e: the log line names the vehicle, the date and the source the
	 * hook returned.
	 */
	public function test_broken_hook_log_names_vehicle_date_and_source(): void
	{
		PricingCalendarFixture::set(self::calendar(array( self::period('p_aaaaaaaa', 'range', '01-01', '12-31', 1.5) )));
		self::hook_returns(array( 'kind' => 'bogus', 'source' => 'pro_override' ));

		self::rule('2027-05-01', 42);

		clearstatcache();
		$log = (string) file_get_contents($this->log_file); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test temp file.
		$this->assertStringContainsString('vehicle 42', $log);
		$this->assertStringContainsString('2027-05-01', $log);
		$this->assertStringContainsString('source: pro_override', $log);

		PricingCalendar::reset_request_state();
		remove_all_filters(self::HOOK);
		self::hook_returns('not an array');
		self::rule('2027-05-02', 7);
		$log = (string) file_get_contents($this->log_file); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test temp file.
		$this->assertStringContainsString('source: none', $log);
	}

	public function test_with_calendar_applies_only_inside_the_callback(): void
	{
		$stored = self::calendar(array(), false);
		PricingCalendarFixture::set($stored);
		$rule  = static fn(): float => PricingCalendar::rule_for_date(0, '2027-08-14', array())['value'];
		$draft = static fn(float $multiplier): array => self::calendar(
			array( array( 'id' => 'p_00000001', 'kind' => 'range', 'name' => 'A', 'start' => '08-01', 'end' => '08-31', 'multiplier' => $multiplier ) )
		);

		$this->assertSame(1.0, $rule());
		$seen = PricingCalendar::with_calendar(
			$draft(2.0),
			static fn(): array => array( $rule(), PricingCalendar::with_calendar($draft(3.0), $rule), $rule(), PricingCalendar::current() )
		);
		$this->assertSame(array( 2.0, 3.0, 2.0, $draft(2.0) ), $seen);
		$this->assertSame(1.0, $rule());

		try {
			PricingCalendar::with_calendar(
				$draft(2.0),
				static function (): void {
					throw new \LogicException('stop');
				}
			);
			$this->fail('The exception must reach the caller.');
		} catch (\LogicException $e) {
			$this->assertSame($stored, PricingCalendar::current());
		}
	}
}
