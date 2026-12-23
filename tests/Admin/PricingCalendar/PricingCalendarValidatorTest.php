<?php

declare(strict_types=1);

namespace MHMRentiva\Admin\PricingCalendar {

	/**
	 * Shadows the global function inside the validator's namespace, so a test
	 * can queue the bytes behind the next generated ids. Unqueued calls are
	 * really random.
	 */
	function random_bytes(int $length): string
	{
		return array_shift(\MHMRentiva\Tests\Admin\PricingCalendar\PricingCalendarValidatorTest::$queued_bytes) ?? \random_bytes($length);
	}
}

namespace MHMRentiva\Tests\Admin\PricingCalendar {

	use MHMRentiva\Admin\Booking\Pricing\PricingCalendar;
	use MHMRentiva\Admin\Booking\Pricing\PricingCalendarMigration;
	use MHMRentiva\Admin\PricingCalendar\PricingCalendarValidator;
	use MHMRentiva\Tests\Support\LegacyPricingScenarios;
	use MHMRentiva\Tests\Support\PricingCalendarFixture;
	use WP_Error;
	use WP_UnitTestCase;

	/**
	 * An untrusted calendar payload becomes the exact array to store, or a list
	 * of field errors (spec §2, §8.2, §8.3, §11.4, §11.10).
	 *
	 * @covers \MHMRentiva\Admin\PricingCalendar\PricingCalendarValidator
	 */
	final class PricingCalendarValidatorTest extends WP_UnitTestCase
	{
		private const HOOK = 'mhmrentiva_pricing_calendar_extensions';

		/**
		 * @var list<string> Raw 4-byte strings for the next generated ids.
		 */
		public static array $queued_bytes = array();

		/**
		 * @var mixed
		 */
		private $saved_settings;

		public function setUp(): void
		{
			parent::setUp();
			self::$queued_bytes   = array();
			$this->saved_settings = get_option('mhmrentiva_settings', null);
		}

		public function tearDown(): void
		{
			remove_all_filters(self::HOOK);
			if (null === $this->saved_settings) {
				delete_option('mhmrentiva_settings');
			} else {
				update_option('mhmrentiva_settings', $this->saved_settings);
			}
			parent::tearDown();
		}

		/**
		 * What a client sends back after reading $calendar over REST.
		 *
		 * @param array<string, mixed> $calendar
		 * @return array<string, mixed>
		 */
		private static function over_json(array $calendar): array
		{
			return json_decode( (string) wp_json_encode($calendar), true);
		}

		/**
		 * @param array<string, mixed> $overrides
		 * @return array<string, mixed>
		 */
		private static function row(string $id, string $kind, string $start, string $end, array $overrides = array()): array
		{
			return array_merge(
				array(
					'id'         => $id,
					'kind'       => $kind,
					'name'       => 'Row ' . $id,
					'start'      => $start,
					'end'        => $end,
					'multiplier' => 1.5,
				),
				$overrides
			);
		}

		/**
		 * @param list<array<string, mixed>> $periods
		 * @return array<string, mixed>
		 */
		private static function calendar(array $periods): array
		{
			$calendar            = PricingCalendar::explicit_default();
			$calendar['periods'] = $periods;
			return $calendar;
		}

		/**
		 * @param array<string, mixed>|WP_Error $result
		 * @return array<string, list<string>> path => messages
		 */
		private function errors($result): array
		{
			$this->assertInstanceOf(WP_Error::class, $result);
			$this->assertSame('mhmrentiva_invalid_calendar', $result->get_error_code());
			$data = $result->get_error_data();
			$this->assertSame(400, $data['status']);
			$this->assertTrue(array_is_list($data['fields']));
			$errors = array();
			foreach ($data['fields'] as $field) {
				$this->assertSame(array( 'path', 'message' ), array_keys($field));
				$this->assertNotSame('', $field['message']);
				$errors[ $field['path'] ][] = $field['message'];
			}
			return $errors;
		}

		/**
		 * @param array<string, mixed>|WP_Error $result
		 * @return array{calendar: array<string, mixed>, id_map: array<string, string>, deleted_ids: list<string>}
		 */
		private function ok($result): array
		{
			$this->assertIsArray($result, $result instanceof WP_Error ? (string) wp_json_encode($result->get_error_data()) : '');
			$this->assertSame(array( 'calendar', 'id_map', 'deleted_ids' ), array_keys($result));
			return $result;
		}

		// ---- Untouched data -------------------------------------------------

		public function legacy_scenarios(): array
		{
			$cases = array();
			foreach (LegacyPricingScenarios::all() as $name => $settings) {
				$cases[ $name ] = array( $settings );
			}
			return $cases;
		}

		/**
		 * @dataProvider legacy_scenarios
		 * @param array<string, mixed> $settings
		 */
		public function test_untouched_migrated_calendar_serializes_identically(array $settings): void
		{
			PricingCalendarFixture::legacy($settings);
			$stored = PricingCalendarMigration::build_from_legacy();

			$result = $this->ok(PricingCalendarValidator::validate(self::over_json($stored), $stored));

			$this->assertSame(serialize($stored), serialize($result['calendar']));
			$this->assertSame(array(), $result['id_map']);
			$this->assertSame(array(), $result['deleted_ids']);
		}

		public function test_untouched_default_calendar_serializes_identically(): void
		{
			$stored = PricingCalendar::explicit_default();
			$result = $this->ok(PricingCalendarValidator::validate(self::over_json($stored), $stored));
			$this->assertSame(serialize($stored), serialize($result['calendar']));
		}

		public function test_untouched_out_of_range_row_kept_raw(): void
		{
			$stored                    = self::calendar(
				array(
					self::row('p_00000001', 'range', '06-01', '08-31', array( 'multiplier' => 600.0 )),
					self::row('p_00000002', 'range', '09-01', '09-30', array( 'multiplier' => -1.0 )),
					self::row('p_00000003', 'range', '10-01', '10-31'),
				)
			);
			$stored['base_multiplier'] = 0.0;
			$stored['weekdays'][6]     = 250.0;

			$payload                             = self::over_json($stored);
			$payload['enabled']                  = true;
			$payload['periods'][2]['multiplier'] = 2;

			$calendar = $this->ok(PricingCalendarValidator::validate($payload, $stored))['calendar'];

			$expected                             = $stored;
			$expected['enabled']                  = true;
			$expected['periods'][2]['multiplier'] = 2.0;
			$this->assertSame(serialize($expected), serialize($calendar));
		}

		public function test_changed_row_is_checked_in_full(): void
		{
			$stored  = self::calendar(array( self::row('p_00000001', 'range', '06-01', '08-31', array( 'multiplier' => 0.0 )) ));
			$payload = self::over_json($stored);

			$payload['periods'][0]['name'] = 'Renamed';

			$this->assertSame(
				array( 'periods.0.multiplier' ),
				array_keys($this->errors(PricingCalendarValidator::validate($payload, $stored)))
			);
		}

		public function test_untouched_overlapping_rows_do_not_block_another_change(): void
		{
			$stored             = self::calendar(
				array(
					self::row('p_00000001', 'range', '06-01', '08-31'),
					self::row('p_00000002', 'range', '08-01', '09-30'),
				)
			);
			$payload            = self::over_json($stored);
			$payload['enabled'] = true;

			$calendar = $this->ok(PricingCalendarValidator::validate($payload, $stored))['calendar'];
			$this->assertSame($stored['periods'], $calendar['periods']);

			$payload['periods'][1]['end'] = '10-15';
			$this->assertSame(
				array( 'periods.1.start' ),
				array_keys($this->errors(PricingCalendarValidator::validate($payload, $stored)))
			);
		}

		// ---- Scalars --------------------------------------------------------

		public function test_new_values_are_stored_as_floats_in_the_stored_shape(): void
		{
			$stored                     = PricingCalendar::explicit_default();
			$payload                    = self::over_json($stored);
			$payload['base_multiplier'] = '1.25';
			$payload['weekdays'][7]     = 2;
			$payload['unknown']         = 'x';
			$payload['version']         = 9;
			$payload['revision']        = 'none';
			$payload['periods']         = array(
				self::row('tmp_1', 'special', '2027-12-28', '2028-01-03', array( 'multiplier' => 2, 'junk' => 1, 'label' => 'L', 'preset' => 'winter', 'part' => 2 )),
			);

			$result = $this->ok(PricingCalendarValidator::validate($payload, $stored));

			$expected                    = $stored;
			$expected['base_multiplier'] = 1.25;
			$expected['weekdays'][7]     = 2.0;
			$expected['periods']         = array(
				self::row($result['id_map']['tmp_1'], 'special', '2027-12-28', '2028-01-03', array( 'name' => 'Row tmp_1', 'multiplier' => 2.0 )),
			);
			$this->assertSame(serialize($expected), serialize($result['calendar']));
		}

		public function bad_multipliers(): array
		{
			return array(
				'below'   => array( 0.09 ),
				'above'   => array( 100.01 ),
				'zero'    => array( 0 ),
				'minus'   => array( -1 ),
				'text'    => array( 'abc' ),
				'empty'   => array( '' ),
				'comma'   => array( '1,2' ),
				'null'    => array( null ),
				'true'    => array( true ),
				'array'   => array( array( 1 ) ),
				'inf'     => array( INF ),
				'nan'     => array( NAN ),
				'big exp' => array( '1e999' ),
			);
		}

		/**
		 * @dataProvider bad_multipliers
		 * @param mixed $bad
		 */
		public function test_bad_multiplier_is_rejected_everywhere($bad): void
		{
			$stored  = PricingCalendar::explicit_default();
			$payload = self::over_json($stored);

			$payload['base_multiplier'] = $bad;
			$payload['weekdays'][3]     = $bad;
			$payload['periods']         = array( self::row('tmp_1', 'range', '06-01', '08-31', array( 'multiplier' => $bad )) );

			$this->assertSame(
				array( 'base_multiplier', 'weekdays.3', 'periods.0.multiplier' ),
				array_keys($this->errors(PricingCalendarValidator::validate($payload, $stored)))
			);
		}

		public function test_multiplier_bounds_are_inclusive(): void
		{
			$stored                     = PricingCalendar::explicit_default();
			$payload                    = self::over_json($stored);
			$payload['base_multiplier'] = 0.1;
			$payload['weekdays'][1]     = 100;
			$calendar                   = $this->ok(PricingCalendarValidator::validate($payload, $stored))['calendar'];
			$this->assertSame(0.1, $calendar['base_multiplier']);
			$this->assertSame(100.0, $calendar['weekdays'][1]);
		}

		public function test_empty_payload_is_an_error_not_an_empty_calendar(): void
		{
			$stored = PricingCalendarFixture::default_seasons(true);
			$paths  = array_keys($this->errors(PricingCalendarValidator::validate(array(), $stored)));
			$this->assertSame(
				array( 'enabled', 'base_multiplier', 'weekdays.1', 'weekdays.2', 'weekdays.3', 'weekdays.4', 'weekdays.5', 'weekdays.6', 'weekdays.7', 'periods' ),
				$paths
			);
		}

		public function test_enabled_must_be_a_boolean(): void
		{
			$stored             = PricingCalendar::explicit_default();
			$payload            = self::over_json($stored);
			$payload['enabled'] = 'false';
			$this->assertArrayHasKey('enabled', $this->errors(PricingCalendarValidator::validate($payload, $stored)));
		}

		// ---- Period fields --------------------------------------------------

		public function test_all_field_errors_are_reported_at_once(): void
		{
			$stored             = PricingCalendar::explicit_default();
			$payload            = self::over_json($stored);
			$payload['periods'] = array(
				self::row('tmp_1', 'range', '02-30', '6-1', array( 'name' => " <b></b>\n", 'multiplier' => 0 )),
				self::row('tmp_2', 'special', '2027-02-29', '2027-13-01', array( 'name' => str_repeat('ş', 101) )),
				self::row('tmp_3', 'special', '2027-05-02', '2027-05-01', array( 'name' => array( 'x' ) )),
				self::row('tmp_4', 'weekly', '05-02', '05-03'),
				'not a row',
			);

			$this->assertSame(
				array(
					'periods.0.name',
					'periods.0.start',
					'periods.0.end',
					'periods.0.multiplier',
					'periods.1.name',
					'periods.1.start',
					'periods.1.end',
					'periods.2.name',
					'periods.2.end',
					'periods.3.kind',
					'periods.4',
				),
				array_keys($this->errors(PricingCalendarValidator::validate($payload, $stored)))
			);
		}

		public function test_name_of_100_multibyte_characters_is_accepted(): void
		{
			$name    = str_repeat('ş', 100);
			$stored  = PricingCalendar::explicit_default();
			$payload = self::calendar(array( self::row('tmp_1', 'range', '06-01', '06-30', array( 'name' => $name )) ));
			$this->assertSame($name, $this->ok(PricingCalendarValidator::validate($payload, $stored))['calendar']['periods'][0]['name']);
		}

		public function test_date_with_a_trailing_newline_is_rejected(): void
		{
			$payload = self::calendar(array( self::row('tmp_1', 'range', "06-01\n", '06-30') ));
			$this->assertArrayHasKey('periods.0.start', $this->errors(PricingCalendarValidator::validate($payload, PricingCalendar::explicit_default())));
		}

		public function test_feb29_range_endpoint_valid(): void
		{
			$payload = self::calendar(
				array(
					self::row('tmp_1', 'range', '12-01', '02-29'),
					self::row('tmp_2', 'range', '03-01', '05-31'),
					self::row('tmp_3', 'special', '2028-02-29', '2028-02-29'),
				)
			);
			$this->ok(PricingCalendarValidator::validate($payload, PricingCalendar::explicit_default()));
		}

		public function test_too_many_periods_is_one_error(): void
		{
			$rows = array();
			for ($i = 0; $i < 201; $i++) {
				$rows[] = self::row('tmp_' . $i, 'range', '01-01', '12-31');
			}
			$errors = $this->errors(PricingCalendarValidator::validate(self::calendar($rows), PricingCalendar::explicit_default()));
			$this->assertSame(array( 'periods' ), array_keys($errors));
			$this->assertStringContainsString('200', $errors['periods'][0]);
		}

		public function test_periods_must_be_a_list(): void
		{
			$payload            = self::calendar(array());
			$payload['periods'] = array( 'a' => self::row('tmp_1', 'range', '01-01', '12-31') );
			$this->assertSame(array( 'periods' ), array_keys($this->errors(PricingCalendarValidator::validate($payload, PricingCalendar::explicit_default()))));
		}

		// ---- Overlap --------------------------------------------------------

		public function overlaps(): array
		{
			return array(
				'year wrap'             => array( 'range', '12-20', '01-05', '01-01', '01-10', true ),
				'both wrap'             => array( 'range', '12-20', '01-05', '11-01', '12-20', true ),
				'inside a wrap'         => array( 'range', '10-01', '03-31', '12-05', '12-06', true ),
				'shared last day'       => array( 'range', '06-01', '06-30', '06-30', '07-31', true ),
				'only 29 February'      => array( 'range', '02-29', '02-29', '02-01', '03-01', true ),
				'full year by wrap'     => array( 'range', '06-01', '05-31', '03-03', '03-03', true ),
				'neighbours'            => array( 'range', '06-01', '06-30', '07-01', '07-31', false ),
				'wrap and its gap'      => array( 'range', '12-20', '01-05', '01-06', '12-19', false ),
				'28 and 29 February'    => array( 'range', '02-01', '02-28', '02-29', '03-31', false ),
				'special shared day'    => array( 'special', '2027-12-31', '2028-01-01', '2028-01-01', '2028-01-05', true ),
				'special another year'  => array( 'special', '2027-06-01', '2027-06-10', '2028-06-01', '2028-06-10', false ),
				'special neighbours'    => array( 'special', '2027-06-01', '2027-06-10', '2027-06-11', '2027-06-12', false ),
			);
		}

		/**
		 * @dataProvider overlaps
		 */
		public function test_overlap(string $kind, string $start_a, string $end_a, string $start_b, string $end_b, bool $overlaps): void
		{
			foreach (array( false, true ) as $swap) {
				$rows   = array( self::row('tmp_1', $kind, $start_a, $end_a), self::row('tmp_2', $kind, $start_b, $end_b) );
				$rows   = $swap ? array_reverse($rows) : $rows;
				$result = PricingCalendarValidator::validate(self::calendar($rows), PricingCalendar::explicit_default());
				if (! $overlaps) {
					$this->ok($result);
					continue;
				}
				// Both rows are new, so both carry the error, each naming the other.
				$errors = $this->errors($result);
				$this->assertSame(array( 'periods.0.start', 'periods.1.start' ), array_keys($errors));
				$this->assertStringContainsString($rows[1]['name'], $errors['periods.0.start'][0]);
				$this->assertStringContainsString($rows[0]['name'], $errors['periods.1.start'][0]);
			}
		}

		public function test_season_and_special_period_may_share_days(): void
		{
			$payload = self::calendar(
				array(
					self::row('tmp_1', 'range', '12-01', '02-29'),
					self::row('tmp_2', 'special', '2027-12-28', '2028-01-03'),
				)
			);
			$this->ok(PricingCalendarValidator::validate($payload, PricingCalendar::explicit_default()));
		}

		public function test_overlap_message_names_the_other_period_and_its_dates(): void
		{
			update_option('date_format', 'd.m.Y');
			$stored               = self::calendar(array( self::row('p_00000001', 'special', '2026-12-28', '2027-01-03', array( 'name' => 'New Year' )) ));
			$payload              = self::over_json($stored);
			$payload['periods'][] = self::row('tmp_1', 'special', '2027-01-02', '2027-01-08', array( 'name' => '50%s off' ));

			$this->assertSame(
				array( 'periods.1.start' => array( 'Overlaps New Year (28.12.2026 → 03.01.2027).' ) ),
				$this->errors(PricingCalendarValidator::validate($payload, $stored))
			);
		}

		public function test_overlap_message_shows_a_built_in_season_as_the_screen_does(): void
		{
			$stored                       = PricingCalendarFixture::default_seasons(true);
			$stored['periods'][3]['part'] = 2;
			$payload                      = self::over_json($stored);
			$payload['periods'][]         = self::row('tmp_1', 'range', '01-05', '01-08');

			$translate = static fn(string $translated, string $text): string => 'Winter' === $text ? 'Kış' : $translated;
			add_filter('gettext_mhm-rentiva', $translate, 10, 2);
			$errors = $this->errors(PricingCalendarValidator::validate($payload, $stored));
			remove_filter('gettext_mhm-rentiva', $translate, 10);

			$this->assertSame(array( 'periods.4.start' => array( 'Overlaps Kış (2) (1 December → 29 February).' ) ), $errors);
		}

		public function test_overlap_message_day_and_month_format_is_translatable(): void
		{
			$stored               = PricingCalendarFixture::default_seasons(true);
			$payload              = self::over_json($stored);
			$payload['periods'][] = self::row('tmp_1', 'range', '01-05', '01-08');

			$translate = static fn(string $translated, string $text, string $context): string => 'j F' === $text && '' !== $context ? 'F j' : $translated;
			add_filter('gettext_with_context_mhm-rentiva', $translate, 10, 3);
			$errors = $this->errors(PricingCalendarValidator::validate($payload, $stored));
			remove_filter('gettext_with_context_mhm-rentiva', $translate, 10);

			$this->assertSame(array( 'periods.4.start' => array( 'Overlaps Winter (December 1 → February 29).' ) ), $errors);
		}

		public function test_overlap_message_of_a_period_without_a_name(): void
		{
			update_option('date_format', 'd.m.Y');
			$payload = self::calendar(
				array(
					self::row('tmp_1', 'special', '2027-01-02', '2027-01-08'),
					self::row('tmp_2', 'special', '2027-01-05', '2027-01-09', array( 'name' => '' )),
				)
			);
			$errors  = $this->errors(PricingCalendarValidator::validate($payload, PricingCalendar::explicit_default()));

			$this->assertSame(array( 'Overlaps a period without a name (05.01.2027 → 09.01.2027).' ), $errors['periods.0.start']);
		}

		/**
		 * Overlaps grow with the square of the number of periods, and the live
		 * preview sends the answer on every edit.
		 */
		public function test_at_most_three_overlap_errors_per_row(): void
		{
			$rows = array();
			for ($i = 0; $i < 200; $i++) {
				$rows[] = self::row('tmp_' . $i, 'special', '2027-01-01', '2027-01-31');
			}

			$errors = $this->errors(PricingCalendarValidator::validate(self::calendar($rows), PricingCalendar::explicit_default()));

			$this->assertCount(200, $errors);
			foreach ($errors as $path => $messages) {
				$this->assertCount(3, $messages, $path);
			}
			$this->assertStringContainsString('Row tmp_1 ', $errors['periods.0.start'][0], 'The first ones in the list are named.');
		}

		// ---- Ids ------------------------------------------------------------

		public function test_tmp_ids_mapped_existing_ids_unchanged(): void
		{
			$stored  = PricingCalendarFixture::default_seasons(true);
			$payload = self::over_json($stored);
			unset($payload['periods'][1]);
			$payload['periods'] = array_merge(
				array( self::row('tmp_7', 'special', '2027-07-01', '2027-07-05'), self::row('tmp_8', 'range', '06-01', '06-15') ),
				$payload['periods']
			);

			$result = $this->ok(PricingCalendarValidator::validate($payload, $stored));

			$this->assertSame(array( 'tmp_7', 'tmp_8' ), array_keys($result['id_map']));
			foreach ($result['id_map'] as $id) {
				$this->assertMatchesRegularExpression('/^p_[0-9a-f]{8}$/D', $id);
			}
			// The client's order is kept.
			$this->assertSame(
				array( $result['id_map']['tmp_7'], $result['id_map']['tmp_8'], 'p_0539cd1c', 'p_8d2442e9', 'p_1517d8e6' ),
				array_column($result['calendar']['periods'], 'id')
			);
			$this->assertSame(array( 'p_eb392658' ), $result['deleted_ids']);
		}

		public function test_generated_id_avoids_stored_deleted_and_new_ids(): void
		{
			$stored             = self::calendar(
				array(
					self::row('p_aaaaaaaa', 'range', '01-01', '01-31'),
					self::row('p_bbbbbbbb', 'range', '02-01', '02-29'),
				)
			);
			$payload            = self::over_json($stored);
			$payload['periods'] = array(
				$payload['periods'][0],
				self::row('tmp_1', 'range', '03-01', '03-31'),
				self::row('tmp_2', 'range', '04-01', '04-30'),
			);

			// Kept, deleted, free, just generated, free.
			self::$queued_bytes = array_map('hex2bin', array( 'aaaaaaaa', 'bbbbbbbb', 'cccccccc', 'cccccccc', 'dddddddd' ));

			$result = $this->ok(PricingCalendarValidator::validate($payload, $stored));
			$this->assertSame(array( 'tmp_1' => 'p_cccccccc', 'tmp_2' => 'p_dddddddd' ), $result['id_map']);
			$this->assertSame(array( 'p_bbbbbbbb' ), $result['deleted_ids']);
		}

		public function test_duplicate_ids_are_rejected(): void
		{
			$stored               = self::calendar(array( self::row('p_00000001', 'range', '01-01', '01-31') ));
			$payload              = self::over_json($stored);
			$payload['periods'][] = $payload['periods'][0];
			$payload['periods'][] = self::row('tmp_1', 'range', '03-01', '03-31');
			$payload['periods'][] = self::row('tmp_1', 'range', '04-01', '04-30');

			$this->assertSame(
				array( 'periods.1.id', 'periods.3.id' ),
				array_keys($this->errors(PricingCalendarValidator::validate($payload, $stored)))
			);
		}

		public function bad_ids(): array
		{
			return array(
				'deleted by someone else' => array( 'p_12345678' ),
				'upper case'              => array( 'p_ABCDEF12' ),
				'short'                   => array( 'p_1234' ),
				'temporary, no number'    => array( 'tmp_x' ),
				'trailing newline'        => array( "tmp_1\n" ),
				'empty'                   => array( '' ),
				'number'                  => array( 5 ),
				'array'                   => array( array( 'tmp_1' ) ),
				'null'                    => array( null ),
			);
		}

		/**
		 * @dataProvider bad_ids
		 * @param mixed $id
		 */
		public function test_unknown_or_malformed_id_is_rejected($id): void
		{
			$payload                     = self::calendar(array( self::row('tmp_1', 'range', '01-01', '01-31') ));
			$payload['periods'][0]['id'] = $id;
			$this->assertSame(
				array( 'periods.0.id' ),
				array_keys($this->errors(PricingCalendarValidator::validate($payload, PricingCalendar::explicit_default())))
			);
		}

		public function test_kind_of_a_stored_period_cannot_change(): void
		{
			$stored                        = self::calendar(array( self::row('p_00000001', 'range', '01-01', '01-31') ));
			$payload                       = self::over_json($stored);
			$payload['periods'][0]['kind'] = 'special';
			$this->assertSame(
				array( 'periods.0.kind' ),
				array_keys($this->errors(PricingCalendarValidator::validate($payload, $stored)))
			);
		}

		public function test_rename_drops_preset_and_part(): void
		{
			$stored                              = PricingCalendarFixture::default_seasons(true);
			$payload                             = self::over_json($stored);
			$payload['periods'][0]['name']       = ' High   season ';
			$payload['periods'][1]['multiplier'] = 1.4;
			$payload['periods'][1]['preset']     = 'winter';
			$payload['periods'][1]['part']       = 9;
			$payload['periods'][2]['name']       = 'Autumn ';

			$periods = $this->ok(PricingCalendarValidator::validate($payload, $stored))['calendar']['periods'];

			$this->assertSame(
				array( 'id' => 'p_0539cd1c', 'kind' => 'range', 'name' => 'High season', 'start' => '03-01', 'end' => '05-31', 'multiplier' => 1.0 ),
				$periods[0]
			);
			// The name is the stored one, so its preset stays, from the stored row.
			$this->assertSame(array_merge($stored['periods'][1], array( 'multiplier' => 1.4 )), $periods[1]);
			// Whitespace alone is not a rename.
			$this->assertSame($stored['periods'][2], $periods[2]);
		}

		// ---- Extensions -----------------------------------------------------

		public function test_extensions_kept_when_no_owner_filter(): void
		{
			$stored               = PricingCalendar::explicit_default();
			$stored['extensions'] = array( 'owner' => array( 'min_days' => array( 'p_00000001' => 3 ) ) );
			$payload              = self::over_json($stored);

			$payload['extensions'] = array( 'owner' => array( 'min_days' => array( 'p_00000001' => 99 ) ), 'other' => 1 );
			$this->assertSame($stored['extensions'], $this->ok(PricingCalendarValidator::validate($payload, $stored))['calendar']['extensions']);

			unset($payload['extensions']);
			$this->assertSame($stored['extensions'], $this->ok(PricingCalendarValidator::validate($payload, $stored))['calendar']['extensions']);
		}

		public function test_extensions_filter_gets_stored_value_payload_map_and_deleted_ids(): void
		{
			$stored                = self::calendar(array( self::row('p_00000001', 'range', '01-01', '01-31') ));
			$stored['extensions']  = array( 'owner' => array( 'p_00000001' => 3 ) );
			$payload               = self::over_json($stored);
			$payload['periods']    = array( self::row('tmp_1', 'range', '03-01', '03-31'), self::row('tmp_2', 'range', '04-01', '04-30') );
			$payload['extensions'] = array( 'owner' => array( 'p_00000001' => 3, 'tmp_1' => 5, 'tmp_2' => 7 ) );

			$seen = null;
			add_filter(
				self::HOOK,
				static function ($extensions, $payload, $id_map, $deleted_ids) use (&$seen) {
					$seen = array( $extensions, $payload, $id_map, $deleted_ids );
					$out  = array();
					foreach ($payload['extensions']['owner'] as $id => $days) {
						if (! in_array($id, $deleted_ids, true)) {
							$out[ $id_map[ $id ] ?? $id ] = $days;
						}
					}
					$extensions['owner'] = $out;
					return $extensions;
				},
				20,
				4
			);

			$result = $this->ok(PricingCalendarValidator::validate($payload, $stored));

			$this->assertSame(array( $stored['extensions'], $payload, $result['id_map'], array( 'p_00000001' ) ), $seen);
			$this->assertSame(
				array( 'owner' => array( $result['id_map']['tmp_1'] => 5, $result['id_map']['tmp_2'] => 7 ) ),
				$result['calendar']['extensions']
			);
		}

		public function test_owner_errors_join_the_field_list(): void
		{
			$payload                    = self::over_json(PricingCalendar::explicit_default());
			$payload['base_multiplier'] = 0;
			add_filter(
				self::HOOK,
				static fn() => new WP_Error(
					'owner_error',
					'Bad',
					array( 'fields' => array( array( 'path' => 'extensions.owner.min_days.tmp_1', 'message' => 'Enter 1 or more.' ), 'junk' ) )
				)
			);
			$errors = $this->errors(PricingCalendarValidator::validate($payload, PricingCalendar::explicit_default()));
			$this->assertSame(array( 'base_multiplier', 'extensions.owner.min_days.tmp_1' ), array_keys($errors));
			$this->assertSame(array( 'Enter 1 or more.' ), $errors['extensions.owner.min_days.tmp_1']);
		}

		public function test_owner_error_without_fields_uses_its_message(): void
		{
			$payload = self::over_json(PricingCalendar::explicit_default());
			add_filter(self::HOOK, static fn() => new WP_Error('owner_error', 'Bad blob'));
			$this->assertSame(
				array( 'extensions' => array( 'Bad blob' ) ),
				$this->errors(PricingCalendarValidator::validate($payload, PricingCalendar::explicit_default()))
			);
		}

		public function test_filter_is_not_called_when_the_ids_cannot_be_mapped(): void
		{
			$called = 0;
			add_filter(
				self::HOOK,
				static function ($extensions) use (&$called) {
					++$called;
					return $extensions;
				}
			);
			$payload = self::calendar(array( self::row('p_12345678', 'range', '01-01', '01-31') ));
			$this->errors(PricingCalendarValidator::validate($payload, PricingCalendar::explicit_default()));
			$payload['periods'] = array( 'not a row' );
			$this->errors(PricingCalendarValidator::validate($payload, PricingCalendar::explicit_default()));
			$payload['periods'] = 'not a list';
			$this->errors(PricingCalendarValidator::validate($payload, PricingCalendar::explicit_default()));
			$this->assertSame(0, $called);
		}

		public function test_extensions_over_64kb_rejected(): void
		{
			// serialize() adds s:65536:"…"; around the text.
			$fits = str_repeat('a', 65536 - strlen('s:65526:"";'));
			$this->assertExtension($fits, true);
			$this->assertExtension($fits . 'a', false);
		}

		public function test_extensions_depth_and_types(): void
		{
			$this->assertExtension(array( array( array( array( 1, 'x', null, true, 1.5 ) ) ) ), true);
			$this->assertExtension(array( array( array( array( array() ) ) ) ), false);
			$this->assertExtension(array( 'o' => new \stdClass() ), false);
			$this->assertExtension(static fn() => 1, false);
			$this->assertExtension(array( INF ), false);
		}

		/**
		 * @param mixed $value
		 */
		private function assertExtension($value, bool $accepted): void
		{
			remove_all_filters(self::HOOK);
			add_filter(
				self::HOOK,
				static function ($extensions) use ($value) {
					$extensions['owner'] = $value;
					return $extensions;
				}
			);
			$stored = PricingCalendar::explicit_default();
			$result = PricingCalendarValidator::validate(self::over_json($stored), $stored);
			if ($accepted) {
				$this->assertSame($value, $this->ok($result)['calendar']['extensions']['owner']);
			} else {
				$this->assertSame(array( 'extensions.owner' ), array_keys($this->errors($result)));
			}
		}

		public function test_filter_returning_no_array_is_an_error(): void
		{
			add_filter(self::HOOK, '__return_null');
			$stored               = PricingCalendar::explicit_default();
			$stored['extensions'] = array( 'owner' => 1 );
			$this->assertSame(
				array( 'extensions' ),
				array_keys($this->errors(PricingCalendarValidator::validate(self::over_json($stored), $stored)))
			);
		}
	}
}
