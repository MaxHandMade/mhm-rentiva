<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Pricing;

use MHMRentiva\Admin\Booking\Pricing\PricingCalendarStore;
use MHMRentiva\Admin\Booking\Pricing\PricingUnavailable;
use MHMRentiva\Tests\Support\PricingCalendarFixture;
use WP_UnitTestCase;

/**
 * The pricing calendar option is read straight from the database, once per
 * request and blog, and written only by a byte-exact compare-and-swap or a
 * plain INSERT (spec §2, §8.2 (3); plan Task 2.2).
 *
 * @covers \MHMRentiva\Admin\Booking\Pricing\PricingCalendarStore
 * @covers \MHMRentiva\Admin\Booking\Pricing\PricingUnavailable
 */
final class PricingCalendarStoreTest extends WP_UnitTestCase
{
	public function setUp(): void
	{
		parent::setUp();
		delete_option(PricingCalendarStore::OPTION);
		PricingCalendarStore::forget();
	}

	public function tearDown(): void
	{
		delete_option(PricingCalendarStore::OPTION);
		PricingCalendarStore::forget();
		parent::tearDown();
	}

	/**
	 * Writes a raw option_value row, bypassing serialization and caches.
	 */
	private static function put_raw(string $raw): void
	{
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				PricingCalendarStore::OPTION,
				$raw
			)
		);
		wp_cache_delete(PricingCalendarStore::OPTION, 'options');
		PricingCalendarStore::forget();
	}

	private static function db_raw(): ?string
	{
		global $wpdb;
		$value = $wpdb->get_var(
			$wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", PricingCalendarStore::OPTION)
		);
		return null === $value ? null : (string) $value;
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private static function calendar(array $overrides = array()): array
	{
		$calendar            = PricingCalendarFixture::neutral();
		$calendar['periods'] = array(
			array(
				'id'         => 'p_0a1b2c3d',
				'kind'       => 'range',
				'name'       => 'Kış',
				'start'      => '12-01',
				'end'        => '02-28',
				'multiplier' => 0.7,
			),
		);
		return array_replace($calendar, $overrides);
	}

	private function assert_unavailable(string $reason): void
	{
		try {
			PricingCalendarStore::read();
		} catch (PricingUnavailable $e) {
			$this->assertSame($reason, $e->getMessage());
			return;
		}
		$this->fail("read() must throw PricingUnavailable('{$reason}').");
	}

	public function test_missing_option_reads_as_absent(): void
	{
		$this->assertSame(
			array( 'exists' => false, 'raw' => null, 'data' => null ),
			PricingCalendarStore::read()
		);
	}

	public function test_valid_option_reads_raw_and_data(): void
	{
		$raw = serialize(self::calendar());
		self::put_raw($raw);

		$read = PricingCalendarStore::read();
		$this->assertTrue($read['exists']);
		$this->assertSame($raw, $read['raw']);
		$this->assertSame(self::calendar(), $read['data']);
	}

	public function test_empty_string_value_is_corrupt_not_absent(): void
	{
		self::put_raw('');
		$this->assert_unavailable('corrupt');
	}

	public function test_unserializable_value_is_corrupt(): void
	{
		self::put_raw('a:2:{s:7:"version";i:1;s:7:"enabled');
		$this->assert_unavailable('corrupt');
	}

	/**
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public function shape_errors(): array
	{
		$valid = self::calendar();

		$no_base = $valid;
		unset($no_base['base_multiplier']);

		$no_saturday = $valid;
		unset($no_saturday['weekdays']['6']);

		$array_multiplier                          = $valid;
		$array_multiplier['periods'][0]['multiplier'] = array( 1.2 );

		$season_kind                    = $valid;
		$season_kind['periods'][0]['kind'] = 'season';

		$non_list_periods            = $valid;
		$non_list_periods['periods'] = array( 'a' => $valid['periods'][0] );

		$int_start                       = $valid;
		$int_start['periods'][0]['start'] = 1201;

		$string_version            = $valid;
		$string_version['version'] = '1';

		$string_enabled            = $valid;
		$string_enabled['enabled'] = '1';

		$text_weekday                     = $valid;
		$text_weekday['weekdays']['3'] = 'abc';

		$string_extensions               = $valid;
		$string_extensions['extensions'] = '';

		$scalar_period            = $valid;
		$scalar_period['periods'] = array( 'p_0a1b2c3d' );

		return array(
			'base_multiplier missing'  => array( $no_base ),
			'weekdays is a string'     => array( array_replace($valid, array( 'weekdays' => '1111111' )) ),
			'weekday "6" missing'      => array( $no_saturday ),
			'weekday not numeric'      => array( $text_weekday ),
			'period multiplier array'  => array( $array_multiplier ),
			'period kind "season"'     => array( $season_kind ),
			'periods not a list'       => array( $non_list_periods ),
			'period start not string'  => array( $int_start ),
			'period not an array'      => array( $scalar_period ),
			'version not int'          => array( $string_version ),
			'enabled not bool'         => array( $string_enabled ),
			'extensions not array'     => array( $string_extensions ),
		);
	}

	/**
	 * @dataProvider shape_errors
	 *
	 * @param array<string, mixed> $calendar
	 */
	public function test_shape_errors_are_corrupt(array $calendar): void
	{
		self::put_raw(serialize($calendar));
		$this->assert_unavailable('corrupt');
	}

	public function test_read_for_edit_hands_out_the_raw_value_of_a_corrupt_row(): void
	{
		$this->assertSame(array( 'exists' => false, 'raw' => null, 'data' => null, 'corrupt' => false ), PricingCalendarStore::read_for_edit());

		foreach (array( '', 'x', serialize(array( 'version' => 1 )) ) as $raw) {
			delete_option(PricingCalendarStore::OPTION);
			self::put_raw($raw);
			$this->assertSame(array( 'exists' => true, 'raw' => $raw, 'data' => null, 'corrupt' => true ), PricingCalendarStore::read_for_edit());
			$this->assert_unavailable('corrupt');
		}
	}

	public function test_read_for_edit_does_not_use_the_request_copy(): void
	{
		global $wpdb;
		self::put_raw(serialize(self::calendar()));
		PricingCalendarStore::read();
		$raw = serialize(self::calendar(array( 'base_multiplier' => 2 )));
		$wpdb->update($wpdb->options, array( 'option_value' => $raw ), array( 'option_name' => PricingCalendarStore::OPTION ));

		$this->assertSame($raw, PricingCalendarStore::read_for_edit()['raw']);
	}

	public function test_out_of_range_values_are_not_corrupt(): void
	{
		$calendar                    = self::calendar(array( 'base_multiplier' => -1 ));
		$calendar['periods'][0]['multiplier'] = 0;
		self::put_raw(serialize($calendar));

		$this->assertSame($calendar, PricingCalendarStore::read()['data']);
	}

	public function test_injected_last_error_throws(): void
	{
		global $wpdb;

		$break = static function (string $query) use ($wpdb): string {
			if (0 === strpos($query, 'SELECT option_value FROM ' . $wpdb->options)) {
				return 'SELECT option_value FROM ' . $wpdb->prefix . 'mhmrentiva_no_such_table WHERE 1 = 1';
			}
			return $query;
		};
		add_filter('query', $break);
		$suppress = $wpdb->suppress_errors(true);
		try {
			$this->assert_unavailable('read');
		} finally {
			$wpdb->suppress_errors($suppress);
			remove_filter('query', $break);
		}
	}

	/**
	 * A lost connection: wpdb::query() returns false before it sets
	 * last_error, and wpdb::get_row() then answers null, as for no row (or
	 * the previous query's row, when wpdb was not ready at all).
	 */
	public function test_failed_query_without_last_error_throws(): void
	{
		global $wpdb;
		$real = $wpdb;

		foreach (array( 'flushed' => array(), 'stale' => array( (object) array( 'option_value' => serialize(self::calendar()) ) ) ) as $case => $last_result) {
			$fake = new class( $real, $last_result ) {
				/** @var \wpdb */
				private $real;
				/** @var string */
				public $options;
				/** @var string */
				public $last_error = '';
				/** @var array<int, object> */
				public $last_result;

				/** @param array<int, object> $last_result */
				public function __construct($real, array $last_result)
				{
					$this->real        = $real;
					$this->options     = $real->options;
					$this->last_result = $last_result;
				}

				/** @param mixed ...$args */
				public function prepare(string $query, ...$args)
				{
					return $this->real->prepare($query, ...$args);
				}

				/** @return false */
				public function query(string $query)
				{
					return false;
				}

				public function get_row(string $query)
				{
					$this->query($query);
					return $this->last_result[0] ?? null;
				}
			};

			PricingCalendarStore::forget();
			$GLOBALS['wpdb'] = $fake;
			try {
				$this->assert_unavailable('read');
			} finally {
				$GLOBALS['wpdb'] = $real;
			}
			// Nothing was remembered: the next read asks the database again.
			$this->assertFalse(PricingCalendarStore::read()['exists'], $case);
		}
	}

	public function test_reads_bypass_object_cache(): void
	{
		$fresh = self::calendar(array( 'base_multiplier' => 1.15 ));
		self::put_raw(serialize($fresh));
		wp_cache_set(PricingCalendarStore::OPTION, self::calendar(), 'options');

		$this->assertSame($fresh, PricingCalendarStore::read()['data']);
	}

	public function test_read_is_cached_for_the_request_until_forget(): void
	{
		$first = self::calendar();
		self::put_raw(serialize($first));
		$this->assertSame($first, PricingCalendarStore::read()['data']);

		global $wpdb;
		$second = self::calendar(array( 'base_multiplier' => 2 ));
		$wpdb->update($wpdb->options, array( 'option_value' => serialize($second) ), array( 'option_name' => PricingCalendarStore::OPTION ));

		$this->assertSame($first, PricingCalendarStore::read()['data'], 'One database read per request.');
		PricingCalendarStore::forget();
		$this->assertSame($second, PricingCalendarStore::read()['data']);
	}

	/**
	 * Review Focus 3: two blogs quoted in turn in one request each see their
	 * own calendar.
	 *
	 * @group multisite
	 */
	public function test_request_cache_is_per_blog(): void
	{
		if (! is_multisite()) {
			$this->markTestSkipped('multisite only (composer test:multisite)');
		}

		$main  = self::calendar(array( 'base_multiplier' => 1.1 ));
		$other = self::calendar(array( 'base_multiplier' => 3.3 ));
		self::put_raw(serialize($main));
		$this->assertSame($main, PricingCalendarStore::read()['data']);

		// Elementor (loaded by the test bootstrap) still hooks wpmu_new_blog,
		// deprecated since WP 5.1; creating a site fires it.
		$this->setExpectedDeprecated('wpmu_new_blog');
		$blog_id = (int) self::factory()->blog->create();
		switch_to_blog($blog_id);
		try {
			$this->assertFalse(PricingCalendarStore::read()['exists'], 'A fresh blog has no calendar, whatever the main blog cached.');
			PricingCalendarStore::forget();
			self::put_raw(serialize($other));
			$this->assertSame($other, PricingCalendarStore::read()['data']);
		} finally {
			restore_current_blog();
		}

		$this->assertSame($main, PricingCalendarStore::read()['data'], 'Forgetting the other blog keeps this blog\'s copy.');

		switch_to_blog($blog_id);
		try {
			$this->assertSame($other, PricingCalendarStore::read()['data']);
		} finally {
			restore_current_blog();
		}
	}

	public function test_revision(): void
	{
		$this->assertSame('none', PricingCalendarStore::revision(null));
		$this->assertSame(md5('abc'), PricingCalendarStore::revision('abc'));
	}

	public function test_cas_same_revision_twice_second_conflicts(): void
	{
		$old = serialize(self::calendar());
		self::put_raw($old);
		PricingCalendarStore::read();

		$first  = serialize(self::calendar(array( 'base_multiplier' => 1.2 )));
		$second = serialize(self::calendar(array( 'base_multiplier' => 1.3 )));

		$this->assertSame('ok', PricingCalendarStore::compare_and_swap($old, $first));
		$this->assertSame($first, PricingCalendarStore::read()['raw'], 'A successful write drops the request copy.');
		$this->assertSame('conflict', PricingCalendarStore::compare_and_swap($old, $second));
		$this->assertSame($first, self::db_raw());
	}

	public function test_cas_keeps_autoload_off_and_clears_option_caches(): void
	{
		global $wpdb;
		$old = serialize(self::calendar());
		self::put_raw($old);
		wp_cache_set(PricingCalendarStore::OPTION, 'stale', 'options');
		wp_cache_set('notoptions', array( PricingCalendarStore::OPTION => true, 'other_option' => true ), 'options');

		$new = serialize(self::calendar(array( 'enabled' => true )));
		$this->assertSame('ok', PricingCalendarStore::compare_and_swap($old, $new));

		$this->assertFalse(wp_cache_get(PricingCalendarStore::OPTION, 'options'));
		$this->assertSame(array( 'other_option' => true ), wp_cache_get('notoptions', 'options'));
		$this->assertSame(
			'no',
			$wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", PricingCalendarStore::OPTION))
		);
	}

	/**
	 * A copy of the option inside the cached alloptions array (left there by
	 * an earlier autoloaded state) must not outlive a write.
	 */
	public function test_writes_drop_the_option_from_cached_alloptions(): void
	{
		$old = serialize(self::calendar());
		self::put_raw($old);

		wp_cache_set('alloptions', array( PricingCalendarStore::OPTION => 'stale', 'other_option' => 'kept' ), 'options');
		$new = serialize(self::calendar(array( 'enabled' => true )));
		$this->assertSame('ok', PricingCalendarStore::compare_and_swap($old, $new));
		$this->assertSame(array( 'other_option' => 'kept' ), wp_cache_get('alloptions', 'options'), 'CAS');

		delete_option(PricingCalendarStore::OPTION);
		PricingCalendarStore::forget();
		wp_cache_set('alloptions', array( PricingCalendarStore::OPTION => 'stale', 'other_option' => 'kept' ), 'options');
		$this->assertSame('ok', PricingCalendarStore::insert($old));
		$this->assertSame(array( 'other_option' => 'kept' ), wp_cache_get('alloptions', 'options'), 'insert');

		// Absent from alloptions: the cached array is left as it was.
		delete_option(PricingCalendarStore::OPTION);
		PricingCalendarStore::forget();
		wp_cache_set('alloptions', array( 'other_option' => 'kept' ), 'options');
		$this->assertSame('ok', PricingCalendarStore::insert($old));
		$this->assertSame(array( 'other_option' => 'kept' ), wp_cache_get('alloptions', 'options'));
	}

	public function test_cas_case_only_change_is_not_equal(): void
	{
		$upper = serialize(self::calendar());
		$lower = str_replace('Kış', 'kış', $upper);
		$this->assertNotSame($upper, $lower);
		self::put_raw($upper);

		$this->assertSame('ok', PricingCalendarStore::compare_and_swap($upper, $lower));
		$this->assertSame($lower, self::db_raw());

		$this->assertSame(
			'conflict',
			PricingCalendarStore::compare_and_swap($upper, serialize(self::calendar(array( 'base_multiplier' => 9 )))),
			'A collation that folds case must not let the stale revision win.'
		);
		$this->assertSame($lower, self::db_raw());
	}

	public function test_cas_sql_error_is_error(): void
	{
		global $wpdb;
		$old = serialize(self::calendar());
		self::put_raw($old);

		$break = static function (string $query): string {
			return 0 === strpos($query, 'UPDATE ') ? 'UPDATE mhmrentiva_no_such_table SET x = 1' : $query;
		};
		add_filter('query', $break);
		$suppress = $wpdb->suppress_errors(true);
		try {
			$this->assertSame('error', PricingCalendarStore::compare_and_swap($old, serialize(self::calendar(array( 'enabled' => true )))));
		} finally {
			$wpdb->suppress_errors($suppress);
			remove_filter('query', $break);
		}
	}

	public function test_insert_writes_autoload_off(): void
	{
		global $wpdb;
		$raw = serialize(self::calendar());
		PricingCalendarStore::read();

		$this->assertSame('ok', PricingCalendarStore::insert($raw));
		$this->assertSame($raw, PricingCalendarStore::read()['raw'], 'A successful insert drops the request copy.');
		$this->assertSame(
			'no',
			$wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", PricingCalendarStore::OPTION))
		);
	}

	public function test_insert_twice_second_exists_first_kept(): void
	{
		global $wpdb;
		$first  = serialize(self::calendar());
		$second = serialize(self::calendar(array( 'enabled' => true )));

		$this->assertSame('ok', PricingCalendarStore::insert($first));
		$suppress = $wpdb->suppress_errors(true);
		try {
			$this->assertSame('exists', PricingCalendarStore::insert($second));
		} finally {
			$wpdb->suppress_errors($suppress);
		}
		$this->assertSame($first, self::db_raw());
	}

	public function test_insert_sql_error_is_error_not_exists(): void
	{
		global $wpdb;
		$break = static function (string $query): string {
			return 0 === strpos($query, 'INSERT INTO ') ? 'INSERT INTO mhmrentiva_no_such_table (x) VALUES (1)' : $query;
		};
		add_filter('query', $break);
		$suppress = $wpdb->suppress_errors(true);
		try {
			$this->assertSame('error', PricingCalendarStore::insert(serialize(self::calendar())));
		} finally {
			$wpdb->suppress_errors($suppress);
			remove_filter('query', $break);
		}
		$this->assertNull(self::db_raw());
	}

	/**
	 * The error number is read from the mysqli link only; when it cannot be
	 * read, a failed INSERT is an error, never "exists" (no text matching).
	 */
	public function test_errno_unknown_is_error_not_exists(): void
	{
		global $wpdb;
		$real = $wpdb;

		$this->assertSame('ok', PricingCalendarStore::insert(serialize(self::calendar())));

		// A duplicate-key failure whose number cannot be read: no mysqli link.
		$fake = new class( $real ) {
			/** @var \wpdb */
			private $real;
			/** @var string */
			public $options;
			/** @var string */
			public $last_error = '';
			/** @var null */
			public $dbh = null;

			public function __construct($real)
			{
				$this->real    = $real;
				$this->options = $real->options;
			}

			/** @param mixed ...$args */
			public function prepare(string $query, ...$args)
			{
				return $this->real->prepare($query, ...$args);
			}

			/** @return false */
			public function query(string $query)
			{
				$this->last_error = "Duplicate entry 'mhmrentiva_pricing_periods' for key 'option_name'";
				return false;
			}
		};

		$GLOBALS['wpdb'] = $fake;
		try {
			$result = PricingCalendarStore::insert(serialize(self::calendar(array( 'enabled' => true ))));
		} finally {
			$GLOBALS['wpdb'] = $real;
		}
		$this->assertSame('error', $result);
	}

	public function test_customer_message(): void
	{
		$this->assertSame(
			'Prices cannot be calculated right now. Please try again.',
			PricingUnavailable::customer_message()
		);
		$this->assertInstanceOf(\RuntimeException::class, new PricingUnavailable('read'));
	}

	/**
	 * With a persistent object cache another request may have written an
	 * option since this one loaded alloptions: that value must survive.
	 */
	public function test_drop_cached_option_keeps_what_another_request_wrote(): void
	{
		global $wp_object_cache;
		$before          = $wp_object_cache;
		$wp_object_cache = new class() extends \WP_Object_Cache {
			/** @var array<string, array<string, mixed>> */
			public array $shared = array();
			public function get($key, $group = 'default', $force = false, &$found = null) {
				if ($force && isset($this->shared[ $key ])) {
					$this->set($key, $this->shared[ $key ], $group);
				}
				return parent::get($key, $group, $force, $found);
			}
		};
		try {
			foreach (array( 'alloptions', 'notoptions' ) as $key) {
				wp_cache_set($key, array( 'dropped' => 'x', 'other' => 'old' ), 'options');
				$wp_object_cache->shared[ $key ] = array( 'dropped' => 'x', 'other' => 'new' );
			}
			PricingCalendarStore::drop_cached_option('dropped');
			$this->assertSame(array( 'other' => 'new' ), wp_cache_get('alloptions', 'options'));
			$this->assertSame(array( 'other' => 'new' ), wp_cache_get('notoptions', 'options'));
		} finally {
			$wp_object_cache = $before;
		}
	}

	public function test_a_write_is_ok_when_the_object_cache_throws(): void
	{
		global $wp_object_cache;
		$before          = $wp_object_cache;
		$wp_object_cache = new class() extends \WP_Object_Cache {
			public function delete($key, $group = 'default', $deprecated = false) {
				throw new \RuntimeException('object cache is down');
			}
		};
		$first  = serialize(self::calendar());
		$second = serialize(self::calendar(array( 'enabled' => true )));
		try {
			PricingCalendarStore::read();
			$this->assertSame('ok', PricingCalendarStore::insert($first));
			$this->assertSame($first, PricingCalendarStore::read()['raw'], 'The request copy is dropped.');
			$this->assertSame('ok', PricingCalendarStore::compare_and_swap($first, $second));
			$this->assertSame($second, PricingCalendarStore::read()['raw'], 'The request copy is dropped.');
		} finally {
			$wp_object_cache = $before;
		}
	}
}
