<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\PricingCalendar;

use MHMRentiva\Admin\Booking\Helpers\Cache;
use MHMRentiva\Admin\Booking\Helpers\SiteTime;
use MHMRentiva\Admin\Booking\Helpers\Util;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendar;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendarMigration;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendarStore;
use MHMRentiva\Admin\Booking\Pricing\PricingUnavailable;
use MHMRentiva\Admin\Booking\Pricing\RentalPricing;
use MHMRentiva\Admin\Frontend\Shortcodes\SearchResults;
use MHMRentiva\Admin\PricingCalendar\REST\PricingCalendarRestController;
use MHMRentiva\Tests\Support\PricingCalendarFixture;
use MHMRentiva\Tests\Support\RentalDates;
use MHMRentiva\Tests\Support\SiteClock;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * The pricing calendar over REST: load, save, live preview (spec §8.2, §8.3,
 * §11.3, §11.10-12). Bodies and answers go through real JSON, as the screen
 * sends and reads them.
 *
 * @covers \MHMRentiva\Admin\PricingCalendar\REST\PricingCalendarRestController
 * @covers \MHMRentiva\Admin\PricingCalendar\PricingCalendarPreview
 */
final class PricingCalendarRestTest extends WP_UnitTestCase
{
	use SiteClock;

	private const EXTENSIONS_HOOK = 'mhmrentiva_pricing_calendar_extensions';
	private const SAVED_HOOK      = 'mhmrentiva_pricing_calendar_saved';

	private WP_REST_Server $server;

	public function setUp(): void
	{
		parent::setUp();
		add_action('rest_api_init', array( PricingCalendarRestController::class, 'register_routes' ));
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		$this->server   = $wp_rest_server;
		do_action('rest_api_init', $this->server);
		wp_set_current_user((int) self::factory()->user->create(array( 'role' => 'administrator' )));
	}

	public function tearDown(): void
	{
		global $wp_rest_server, $wp_rest_auth_cookie;
		$wp_rest_server      = null;
		$wp_rest_auth_cookie = null;
		remove_action('rest_api_init', array( PricingCalendarRestController::class, 'register_routes' ));
		remove_all_filters(self::EXTENSIONS_HOOK);
		remove_all_filters(self::SAVED_HOOK);
		remove_all_filters(PricingCalendar::RULE_HOOK);
		wp_set_current_user(0);
		PricingUnavailable::reset_request_state();
		parent::tearDown();
	}

	// ---- Helpers --------------------------------------------------------

	/**
	 * @param array<string, mixed>|null $body
	 * @return array{status: int, json: string, data: mixed}
	 */
	private function send(string $method, string $path = '', ?array $body = null): array
	{
		// Every REST call is its own request.
		PricingCalendarStore::forget();
		PricingCalendar::reset_request_state();

		$request = new WP_REST_Request($method, '/mhm-rentiva/v1/pricing-calendar' . $path);
		if (null !== $body) {
			$request->set_header('Content-Type', 'application/json');
			$request->set_body((string) wp_json_encode($body));
		}
		$response = $this->server->dispatch($request);
		$json     = (string) wp_json_encode($this->server->response_to_data($response, false));
		return array(
			'status' => $response->get_status(),
			'json'   => $json,
			'data'   => json_decode($json, true),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function get_ok(): array
	{
		$answer = $this->send('GET');
		$this->assertSame(200, $answer['status'], $answer['json']);
		return $answer['data'];
	}

	/**
	 * @param array<string, mixed> $draft
	 * @param array<string, mixed>|null $lookup
	 * @return array<string, mixed>
	 */
	private function preview_ok(array $draft, ?array $lookup = null): array
	{
		$body = array( 'draft' => $draft );
		if (null !== $lookup) {
			$body['lookup'] = $lookup;
		}
		$answer = $this->send('POST', '/preview', $body);
		$this->assertSame(200, $answer['status'], $answer['json']);
		return $answer['data'];
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private static function row(string $id, string $kind, string $start, string $end, float $multiplier = 1.5, array $overrides = array()): array
	{
		return array_merge(
			array(
				'id'         => $id,
				'kind'       => $kind,
				'name'       => 'Row ' . $id,
				'start'      => $start,
				'end'        => $end,
				'multiplier' => $multiplier,
			),
			$overrides
		);
	}

	private static function db_raw(): ?string
	{
		return PricingCalendarStore::read_raw(PricingCalendarStore::OPTION);
	}

	private static function put_raw(string $raw): void
	{
		global $wpdb;
		$wpdb->replace($wpdb->options, array( 'option_name' => PricingCalendarStore::OPTION, 'option_value' => $raw, 'autoload' => 'no' ));
		wp_cache_delete(PricingCalendarStore::OPTION, 'options');
		PricingCalendarStore::forget();
	}

	/**
	 * Run $fn while every query that starts with $prefix is sent to a table
	 * that does not exist.
	 *
	 * @template T
	 * @param callable(): T $fn
	 * @return T
	 */
	private static function with_broken_query(string $prefix, callable $fn)
	{
		global $wpdb;
		$break = static function (string $query) use ($prefix): string {
			$is_target = 0 === strpos($query, $prefix) && false !== strpos($query, PricingCalendarStore::OPTION);
			return $is_target ? 'SELECT x FROM mhmrentiva_no_such_table' : $query;
		};
		add_filter('query', $break);
		$suppress = $wpdb->suppress_errors(true);
		try {
			return $fn();
		} finally {
			$wpdb->suppress_errors($suppress);
			remove_filter('query', $break);
		}
	}

	/**
	 * @return \ArrayObject<int, array<int, mixed>> One entry per `saved` action, its arguments.
	 */
	private static function record_saves(): \ArrayObject
	{
		$saves = new \ArrayObject();
		add_action(
			self::SAVED_HOOK,
			static function (...$args) use ($saves): void {
				$saves->append($args);
			},
			10,
			2
		);
		return $saves;
	}

	// ---- Access ---------------------------------------------------------

	/**
	 * @return list<array{string, string}>
	 */
	private static function routes(): array
	{
		return array( array( 'GET', '' ), array( 'PUT', '' ), array( 'POST', '/preview' ), array( 'POST', '/welcome-dismiss' ) );
	}

	public function test_anonymous_is_401_and_other_roles_403(): void
	{
		PricingCalendarFixture::set(PricingCalendarFixture::default_seasons(true));
		$before = self::db_raw();
		$body   = array( 'revision' => md5((string) $before), 'draft' => array() );

		foreach (array( 401 => 0, 403 => (int) self::factory()->user->create(array( 'role' => 'subscriber' )) ) as $status => $user) {
			wp_set_current_user($user);
			foreach (self::routes() as [ $method, $path ]) {
				$this->assertSame($status, $this->send($method, $path, 'GET' === $method ? null : $body)['status'], $method . $path);
			}
		}
		$this->assertSame($before, self::db_raw());
	}

	public function test_cookie_request_without_a_nonce_is_refused(): void
	{
		global $wp_rest_auth_cookie;
		$wp_rest_auth_cookie = true;
		unset($_REQUEST['_wpnonce'], $_SERVER['HTTP_X_WP_NONCE']);
		$this->assertTrue(rest_cookie_check_errors(null));

		foreach (self::routes() as [ $method, $path ]) {
			$this->assertSame(401, $this->send($method, $path, 'GET' === $method ? null : array( 'revision' => 'none', 'draft' => array() ))['status'], $method . $path);
		}
	}

	// ---- GET ------------------------------------------------------------

	public function test_get_returns_the_stored_calendar(): void
	{
		$calendar                       = PricingCalendarFixture::default_seasons(true);
		$calendar['periods'][3]['part'] = 2;
		PricingCalendarFixture::set($calendar);

		$translate = static fn(string $translated, string $text): string => 'Winter' === $text ? 'Kış' : $translated;
		add_filter('gettext_mhm-rentiva', $translate, 10, 2);
		$body = $this->get_ok();
		remove_filter('gettext_mhm-rentiva', $translate, 10);

		$this->assertSame(array( 'revision', 'enabled', 'base_multiplier', 'weekdays', 'periods', 'extensions', 'notices' ), array_keys($body));
		$this->assertSame(md5((string) self::db_raw()), $body['revision']);
		$this->assertTrue($body['enabled']);
		$this->assertEquals(1.2, $body['weekdays']['6']);
		$this->assertSame(array( 'Spring', 'Summer', 'Autumn', 'Kış (2)' ), array_column($body['periods'], 'label'));
		$this->assertSame('Winter', $body['periods'][3]['name']);
		$this->assertSame(array( 'welcome' => null, 'missing' => false, 'corrupt' => false ), $body['notices']);
	}

	public function test_maps_are_json_objects(): void
	{
		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		$json = $this->send('GET')['json'];

		$this->assertStringContainsString('"weekdays":{"1":1,"2":1,"3":1,"4":1,"5":1,"6":1,"7":1}', str_replace('.0', '', $json));
		$this->assertStringContainsString('"extensions":{}', $json);
		$this->assertStringContainsString('"periods":[]', $json);
	}

	public function test_get_of_a_missing_calendar_is_the_explicit_default(): void
	{
		update_option(PricingCalendarStore::FLAG, '1');
		$body = $this->get_ok();

		$this->assertSame('none', $body['revision']);
		$this->assertFalse($body['enabled']);
		$this->assertSame(array(), $body['periods']);
		$this->assertTrue($body['notices']['missing']);
		$this->assertFalse($body['notices']['corrupt']);
	}

	public function test_get_before_the_migration_shows_the_calendar_in_force(): void
	{
		PricingCalendarFixture::legacy(array( 'mhmrentiva_vehicle_base_price' => 1.15 ));
		$body = $this->get_ok();

		$this->assertSame('none', $body['revision']);
		$this->assertSame(1.15, $body['base_multiplier']);
		$this->assertCount(4, $body['periods']);
		$this->assertFalse($body['notices']['missing']);
		$this->assertNull(self::db_raw(), 'Reading does not migrate.');
	}

	/**
	 * The migration of another request finishes between the two reads of one
	 * GET, whichever comes first: the calendar is there, not missing.
	 */
	public function test_get_while_the_migration_finishes_does_not_report_a_missing_calendar(): void
	{
		$finish = static function (): void {
			global $wpdb;
			foreach (array( PricingCalendarStore::OPTION => serialize(PricingCalendarFixture::weekend(1.7)), PricingCalendarStore::FLAG => '1' ) as $name => $value) {
				$wpdb->replace($wpdb->options, array( 'option_name' => $name, 'option_value' => $value, 'autoload' => 'no' ));
				PricingCalendarStore::drop_cached_option($name);
			}
		};

		PricingCalendarFixture::legacy(array());
		$before_flag = static function ($value) use (&$before_flag, $finish) {
			remove_filter('pre_option_' . PricingCalendarStore::FLAG, $before_flag);
			$finish();
			return $value;
		};
		add_filter('pre_option_' . PricingCalendarStore::FLAG, $before_flag);
		$this->assertFalse($this->get_ok()['notices']['missing'], 'before the flag is read');

		PricingCalendarFixture::legacy(array());
		$before_row = static function (string $query) use (&$before_row, $finish): string {
			if (0 === strpos($query, 'SELECT option_value') && false !== strpos($query, PricingCalendarStore::OPTION)) {
				remove_filter('query', $before_row);
				$finish();
			}
			return $query;
		};
		add_filter('query', $before_row);
		$body = $this->get_ok();
		$this->assertFalse($body['notices']['missing'], 'before the row is read');
		$this->assertSame(1.7, $body['weekdays']['6']);
	}

	public function test_get_welcome_notice(): void
	{
		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		foreach (array( 'enabled' => 'enabled', 'disabled' => 'disabled', 'other' => null ) as $stored => $shown) {
			update_option(PricingCalendarMigration::WELCOME_OPTION, $stored);
			$this->assertSame($shown, $this->get_ok()['notices']['welcome']);
		}
	}

	public function test_welcome_dismiss_is_idempotent(): void
	{
		update_option(PricingCalendarMigration::WELCOME_OPTION, 'enabled');
		for ($i = 0; $i < 2; $i++) {
			$answer = $this->send('POST', '/welcome-dismiss');
			$this->assertSame(200, $answer['status']);
			$this->assertSame(array( 'welcome' => null ), $answer['data']);
			$this->assertFalse(get_option(PricingCalendarMigration::WELCOME_OPTION));
		}
	}

	// ---- PUT: what is written -------------------------------------------

	public function test_put_of_an_untouched_get_body_writes_nothing(): void
	{
		$calendar               = PricingCalendarFixture::default_seasons(true);
		$calendar['extensions'] = array( 'owner' => array( 'list' => array(), 'map' => array( 'p_0539cd1c' => 3 ) ) );
		PricingCalendarFixture::set($calendar);
		$before     = self::db_raw();
		Cache::bump_generation('avail');
		$generation = get_option('mhmrentiva_cache_gen_avail');
		update_option(PricingCalendar::MISSING_NOTICE, 'shown');
		set_transient(SearchResults::FILTERS_CACHE_KEY, array( 'x' ), 60);
		$saves = self::record_saves();

		$writes = 0;
		$count  = static function (string $query) use (&$writes): string {
			$writes += (int) preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE)/i', $query);
			return $query;
		};
		$body = $this->get_ok();
		add_filter('query', $count);
		$answer = $this->send('PUT', '', $body);
		remove_filter('query', $count);

		$this->assertSame(200, $answer['status'], $answer['json']);
		$this->assertSame($body, $answer['data']);
		$this->assertSame(0, $writes);
		$this->assertSame($before, self::db_raw());
		$this->assertCount(0, $saves);
		$this->assertSame($generation, get_option('mhmrentiva_cache_gen_avail'));
		$this->assertSame(array( 'x' ), get_transient(SearchResults::FILTERS_CACHE_KEY));
	}

	public function test_put_saves_and_answers_the_new_calendar(): void
	{
		PricingCalendarFixture::set(PricingCalendarFixture::default_seasons(true));
		update_option(PricingCalendar::MISSING_NOTICE, 'shown');
		$saves = self::record_saves();
		$body  = $this->get_ok();
		unset($body['periods'][0]);
		$body['periods']         = array_values($body['periods']);
		$body['periods'][]       = self::row('tmp_1', 'special', '2027-07-01', '2027-07-05');
		$body['base_multiplier'] = 1.1;

		$answer = $this->send('PUT', '', $body);

		$this->assertSame(200, $answer['status'], $answer['json']);
		$this->assertSame(md5((string) self::db_raw()), $answer['data']['revision']);
		$this->assertNotSame($body['revision'], $answer['data']['revision']);
		$this->assertSame($answer['data'], $this->get_ok(), 'The answer is what a reload shows.');
		$id = $answer['data']['periods'][3]['id'];
		$this->assertMatchesRegularExpression('/^p_[0-9a-f]{8}$/D', $id);

		$this->assertCount(1, $saves);
		$this->assertSame(array( unserialize((string) self::db_raw()), array( 'p_0539cd1c' ) ), $saves[0]);
		$this->assertFalse(get_option(PricingCalendar::MISSING_NOTICE));
		$this->assertSame(200, $this->send('PUT', '', $answer['data'])['status'], 'The answer can be saved again.');
	}

	public function test_first_save_of_a_missing_calendar_creates_it(): void
	{
		update_option(PricingCalendarStore::FLAG, '1');
		update_option(PricingCalendar::MISSING_NOTICE, '1');
		$body = $this->get_ok();

		$answer = $this->send('PUT', '', $body);

		$this->assertSame(200, $answer['status'], $answer['json']);
		$this->assertSame(serialize(PricingCalendar::explicit_default()), self::db_raw());
		$this->assertFalse($answer['data']['notices']['missing']);
		$this->assertFalse(get_option(PricingCalendar::MISSING_NOTICE));
	}

	public function test_saved_price_beats_a_stale_object_cache(): void
	{
		$vehicle = $this->vehicle(100.0);
		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		$body                    = $this->get_ok();
		$body['base_multiplier'] = 2;
		wp_cache_set(PricingCalendarStore::OPTION, PricingCalendarFixture::neutral(), 'options');
		$this->assertSame(200, $this->send('PUT', '', $body)['status']);
		wp_cache_set(PricingCalendarStore::OPTION, PricingCalendarFixture::neutral(), 'options');

		$this->assertSame(200.0, $this->one_day($vehicle, '2027-08-14'));
	}

	public function test_settings_tab_save_racing_calendar_save_keeps_price(): void
	{
		$vehicle  = $this->vehicle(100.0);
		$settings = (array) get_option('mhmrentiva_settings', array());
		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		$body                    = $this->get_ok();
		$body['base_multiplier'] = 1.5;
		$this->assertSame(200, $this->send('PUT', '', $body)['status']);

		// A Settings save that had read its array before the calendar was saved.
		$settings['mhmrentiva_vehicle_base_price']       = 9;
		$settings['mhmrentiva_vehicle_seasonal_pricing'] = '1';
		update_option('mhmrentiva_settings', $settings);

		$this->assertSame(150.0, $this->one_day($vehicle, '2027-08-14'));
	}

	// ---- PUT: caches and listeners --------------------------------------

	public function test_put_clears_the_price_caches(): void
	{
		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		Cache::bump_generation('avail');
		$generation = get_option('mhmrentiva_cache_gen_avail');
		$html       = 'mhmrentiva_rv_cache_v_' . SearchResults::SHORTCODE;
		set_transient($html, 'v1', 60);
		set_transient(SearchResults::FILTERS_CACHE_KEY, array( 'x' ), 60);
		$body            = $this->get_ok();
		$body['enabled'] = true;

		$this->assertSame(200, $this->send('PUT', '', $body)['status']);

		$this->assertNotSame($generation, get_option('mhmrentiva_cache_gen_avail'));
		$this->assertFalse(get_transient($html));
		$this->assertFalse(get_transient(SearchResults::FILTERS_CACHE_KEY));
	}

	public function test_a_failure_after_the_write_still_answers_saved(): void
	{
		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		set_transient(SearchResults::FILTERS_CACHE_KEY, array( 'x' ), 60);
		$body            = $this->get_ok();
		$body['enabled'] = true;
		$throw           = static function (): void {
			throw new \RuntimeException('cache backend is down');
		};
		add_filter('pre_update_option_mhmrentiva_cache_gen_avail', $throw);
		add_action(self::SAVED_HOOK, $throw);

		$answer = $this->send('PUT', '', $body);
		remove_filter('pre_update_option_mhmrentiva_cache_gen_avail', $throw);

		$this->assertSame(200, $answer['status'], $answer['json']);
		$this->assertTrue(unserialize((string) self::db_raw())['enabled']);
		$this->assertFalse(get_transient(SearchResults::FILTERS_CACHE_KEY), 'The other caches are cleared.');
	}

	/**
	 * @return array<string, array{bool}>
	 */
	public function stored_or_not(): array
	{
		return array( 'update' => array( true ), 'insert' => array( false ) );
	}

	/**
	 * @dataProvider stored_or_not
	 */
	public function test_an_object_cache_that_throws_does_not_undo_a_save(bool $stored): void
	{
		if ($stored) {
			PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		} else {
			update_option(PricingCalendarStore::FLAG, '1');
		}
		$vehicle                 = $this->vehicle(100.0);
		$body                    = $this->get_ok();
		$body['base_multiplier'] = 2;
		$saves                   = self::record_saves();

		global $wp_object_cache;
		$before          = $wp_object_cache;
		$wp_object_cache = new class() extends \WP_Object_Cache {
			public function delete($key, $group = 'default', $deprecated = false) {
				throw new \RuntimeException('object cache is down');
			}
		};
		try {
			$answer = $this->send('PUT', '', $body);
			$start  = (int) SiteTime::instant('2027-08-18', '10:00');
			// No reset here: the request that saved must see its own save.
			$price = RentalPricing::quote_for_days($vehicle, 1, $start)->full_amount;
		} finally {
			$wp_object_cache = $before;
		}

		$this->assertSame(200, $answer['status'], $answer['json']);
		$this->assertSame(md5((string) self::db_raw()), $answer['data']['revision']);
		$this->assertNotSame($body['revision'], $answer['data']['revision']);
		$this->assertEquals(2, $answer['data']['base_multiplier']);
		$this->assertCount(1, $saves);
		$this->assertSame(200.0, $price);
	}

	// ---- PUT: conflicts -------------------------------------------------

	private function assert_conflict(array $answer): void
	{
		$this->assertSame(409, $answer['status'], $answer['json']);
		$this->assertSame('mhmrentiva_calendar_conflict', $answer['data']['code']);
		$this->assertNotSame('', $answer['data']['message']);
	}

	public function test_second_save_of_one_revision_conflicts(): void
	{
		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		$first                    = $this->get_ok();
		$second                   = $first;
		$first['base_multiplier'] = 1.2;
		// However late it arrives: there is no lock that could expire.
		$second['base_multiplier'] = 1.3;

		$this->assertSame(200, $this->send('PUT', '', $first)['status']);
		$after = self::db_raw();
		$this->assert_conflict($this->send('PUT', '', $second));
		$this->assertSame($after, self::db_raw());
	}

	public function test_a_save_that_changed_only_letter_case_conflicts(): void
	{
		$calendar            = PricingCalendarFixture::neutral();
		$calendar['periods'] = array( self::row('p_00000001', 'range', '01-01', '01-31', 1.5, array( 'name' => 'Peak' )) );
		PricingCalendarFixture::set($calendar);
		$body                       = $this->get_ok();
		$calendar['periods'][0]['name'] = 'peak';
		self::put_raw(serialize($calendar));

		$body['base_multiplier'] = 2;
		$this->assert_conflict($this->send('PUT', '', $body));
		$this->assertSame(serialize($calendar), self::db_raw());
	}

	public function test_a_write_between_read_and_save_conflicts(): void
	{
		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		$body                    = $this->get_ok();
		$body['base_multiplier'] = 2;
		$other                   = serialize(PricingCalendarFixture::weekend(1.7));
		add_filter(
			self::EXTENSIONS_HOOK,
			static function (array $extensions) use ($other): array {
				self::put_raw($other);
				return $extensions;
			}
		);

		$this->assert_conflict($this->send('PUT', '', $body));
		$this->assertSame($other, self::db_raw());
	}

	public function test_two_first_saves_one_conflicts(): void
	{
		update_option(PricingCalendarStore::FLAG, '1');
		$body  = $this->get_ok();
		$other = serialize(PricingCalendarFixture::weekend(1.7));
		add_filter(
			self::EXTENSIONS_HOOK,
			static function (array $extensions) use ($other): array {
				self::put_raw($other);
				return $extensions;
			}
		);

		global $wpdb;
		$suppress = $wpdb->suppress_errors(true);
		$answer   = $this->send('PUT', '', $body);
		$wpdb->suppress_errors($suppress);

		$this->assert_conflict($answer);
		$this->assertSame($other, self::db_raw());
	}

	public function test_revision_must_look_like_one(): void
	{
		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		$body = $this->get_ok();
		foreach (array( null, '', 'NONE', 'abc', 5 ) as $revision) {
			$body['revision'] = $revision;
			$this->assertSame(400, $this->send('PUT', '', $body)['status'], wp_json_encode($revision));
		}
	}

	// ---- PUT: refusals --------------------------------------------------

	public function test_invalid_calendar_is_400_and_writes_nothing(): void
	{
		PricingCalendarFixture::set(PricingCalendarFixture::default_seasons(true));
		$before                           = self::db_raw();
		$body                             = $this->get_ok();
		$body['base_multiplier']          = 0;
		$body['periods'][1]['multiplier'] = 500;

		$put     = $this->send('PUT', '', $body);
		$preview = $this->send('POST', '/preview', array( 'draft' => $body ));

		$this->assertSame(400, $put['status']);
		$this->assertSame('mhmrentiva_invalid_calendar', $put['data']['code']);
		$this->assertSame(array( 'base_multiplier', 'periods.1.multiplier' ), array_column($put['data']['data']['fields'], 'path'));
		$this->assertSame($put, $preview, 'The preview refuses a draft exactly as the save does.');
		$this->assertSame($before, self::db_raw());
	}

	public function test_body_without_calendar_fields_is_400(): void
	{
		PricingCalendarFixture::set(PricingCalendarFixture::default_seasons(true));
		$before = (string) self::db_raw();
		$this->assertSame('mhmrentiva_invalid_calendar', $this->send('PUT', '', array( 'revision' => md5($before) ))['data']['code']);
		$this->assertSame(400, $this->send('POST', '/preview', array())['status']);
		$this->assertSame(400, $this->send('POST', '/preview', array( 'draft' => 'x' ))['status']);
		$this->assertSame($before, self::db_raw());
	}

	public function test_extension_owner_refusal_is_400_and_writes_nothing(): void
	{
		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		$before                  = self::db_raw();
		$body                    = $this->get_ok();
		$body['base_multiplier'] = 2;
		add_filter(
			self::EXTENSIONS_HOOK,
			static fn() => new \WP_Error('x', 'No.', array( 'fields' => array( array( 'path' => 'extensions.owner.days', 'message' => 'Bad days.' ) ) ))
		);

		$answer = $this->send('PUT', '', $body);
		$this->assertSame(400, $answer['status']);
		$this->assertSame(array( array( 'path' => 'extensions.owner.days', 'message' => 'Bad days.' ) ), $answer['data']['data']['fields']);
		$this->assertSame($before, self::db_raw());
	}

	public function test_extensions_without_their_owner_keep_the_stored_value(): void
	{
		$calendar               = PricingCalendarFixture::neutral();
		$calendar['extensions'] = array( 'owner' => array( 'days' => 3 ) );
		PricingCalendarFixture::set($calendar);
		$body                                = $this->get_ok();
		$body['base_multiplier']             = 2;
		$body['extensions']['owner']['days'] = 9;
		$body['extensions']['other']         = 'x';

		$answer = $this->send('PUT', '', $body);
		$this->assertSame(200, $answer['status']);
		$this->assertSame($calendar['extensions'], $answer['data']['extensions']);
		$this->assertSame($calendar['extensions'], unserialize((string) self::db_raw())['extensions']);
	}

	public function test_owner_data_of_two_new_periods_lands_on_their_ids(): void
	{
		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		add_filter(
			self::EXTENSIONS_HOOK,
			static function (array $extensions, array $payload, array $id_map): array {
				foreach ($payload['extensions']['owner'] as $tmp => $days) {
					$extensions['owner'][ $id_map[ $tmp ] ] = $days;
				}
				return $extensions;
			},
			10,
			3
		);
		$body               = $this->get_ok();
		$body['periods']    = array( self::row('tmp_1', 'range', '01-01', '01-31'), self::row('tmp_2', 'range', '02-01', '02-29') );
		$body['extensions'] = array( 'owner' => array( 'tmp_2' => 7, 'tmp_1' => 3 ) );

		$data = $this->send('PUT', '', $body)['data'];
		$this->assertSame(3, $data['extensions']['owner'][ $data['periods'][0]['id'] ]);
		$this->assertSame(7, $data['extensions']['owner'][ $data['periods'][1]['id'] ]);
	}

	// ---- PUT and the migration ------------------------------------------

	public function test_put_before_the_migration_migrates_first_and_keeps_it(): void
	{
		PricingCalendarFixture::legacy(array( 'mhmrentiva_vehicle_base_price' => 1.15 ));
		$body                    = $this->get_ok();
		$body['base_multiplier'] = 3;

		$this->assert_conflict($this->send('PUT', '', $body));
		$this->assertSame('1', get_option(PricingCalendarStore::FLAG));
		$this->assertSame(1.15, unserialize((string) self::db_raw())['base_multiplier']);

		$body                    = $this->get_ok();
		$body['base_multiplier'] = 3;
		$this->assertSame(200, $this->send('PUT', '', $body)['status']);
	}

	public function test_put_is_503_while_the_migration_cannot_finish(): void
	{
		PricingCalendarFixture::legacy(array());
		$body   = $this->get_ok();
		$answer = self::with_broken_query('INSERT INTO', fn(): array => $this->send('PUT', '', $body));

		$this->assertSame(503, $answer['status'], $answer['json']);
		$this->assertSame('mhmrentiva_calendar_update_pending', $answer['data']['code']);
		$this->assertSame('Finish the plugin update first.', $answer['data']['message']);
		$this->assertNull(self::db_raw());
		$this->assertFalse(get_option(PricingCalendarStore::FLAG));
	}

	/**
	 * Before the database update the old settings may still sit under their
	 * earlier option name: a migration now would store the defaults for good.
	 *
	 * @dataProvider rows_before_the_update
	 */
	public function test_put_is_503_until_the_database_update_has_run(?string $raw): void
	{
		PricingCalendarFixture::legacy(array());
		if (null !== $raw) {
			self::put_raw($raw);
		}
		$body    = $this->get_ok();
		$stamped = get_option('mhmrentiva_db_version');
		update_option('mhmrentiva_db_version', '4.10.0');

		$answer = $this->send('PUT', '', $body);

		$this->assertSame(503, $answer['status'], $answer['json']);
		$this->assertSame('mhmrentiva_calendar_update_pending', $answer['data']['code']);
		$this->assertSame($raw, self::db_raw());
		$this->assertFalse(get_option(PricingCalendarStore::FLAG));

		update_option('mhmrentiva_db_version', $stamped);
		PricingCalendarFixture::legacy(array( 'mhmrentiva_vehicle_base_price' => 1.15 ));
		$this->assert_conflict($this->send('PUT', '', $body));
		$this->assertSame(1.15, unserialize((string) self::db_raw())['base_multiplier'], 'The renamed settings are what is migrated.');
	}

	/**
	 * @return array<string, array{?string}>
	 */
	public function rows_before_the_update(): array
	{
		return array( 'no calendar' => array( null ), 'a damaged one' => array( 'a:0:{}' ) );
	}

	// ---- Corrupt row and database errors --------------------------------

	/**
	 * @return array<string, array{string, bool}>
	 */
	public function corrupt_rows(): array
	{
		return array(
			'cut short'               => array( 'a:2:{s:7:"version";i:1;s:7:"enabled', true ),
			'empty'                   => array( '', true ),
			'migration never finished' => array( 'a:0:{}', false ),
		);
	}

	/**
	 * @dataProvider corrupt_rows
	 */
	public function test_corrupt_row_can_be_seen_and_replaced(string $raw, bool $migrated): void
	{
		PricingCalendarFixture::legacy(array());
		if ($migrated) {
			update_option(PricingCalendarStore::FLAG, '1');
		}
		self::put_raw($raw);

		$body = $this->get_ok();
		$this->assertSame(md5($raw), $body['revision']);
		$this->assertSame(array(), $body['periods']);
		$this->assertTrue($body['notices']['corrupt']);
		$this->assertFalse($body['notices']['missing']);

		$stale             = $body;
		$stale['revision'] = md5('other');
		$this->assert_conflict($this->send('PUT', '', $stale));
		$this->assertSame($raw, self::db_raw());

		$answer = $this->send('PUT', '', $body);
		$this->assertSame(200, $answer['status'], $answer['json']);
		$this->assertFalse($answer['data']['notices']['corrupt']);
		$this->assertSame(serialize(PricingCalendar::explicit_default()), self::db_raw());
		$this->assertSame('1', get_option(PricingCalendarStore::FLAG));
	}

	public function test_preview_of_a_corrupt_row_has_no_saved_price(): void
	{
		update_option(PricingCalendarStore::FLAG, '1');
		self::put_raw('x');
		$data = $this->preview_ok($this->get_ok(), array( 'date' => '2027-08-14', 'daily_price' => 100 ));
		$this->assertNull($data['lookup']['saved'], 'Nothing is priced while the stored calendar is damaged.');
		$this->assertEquals(100, $data['lookup']['draft']['total']);
	}

	public function test_database_read_error_is_500_never_a_default(): void
	{
		PricingCalendarFixture::set(PricingCalendarFixture::default_seasons(true));
		$body   = $this->get_ok();
		$before = self::db_raw();

		foreach (array( array( 'GET', '', null ), array( 'PUT', '', $body ), array( 'POST', '/preview', array( 'draft' => $body ) ) ) as [ $method, $path, $sent ]) {
			$answer = self::with_broken_query('SELECT option_value', fn(): array => $this->send($method, $path, $sent));
			$this->assertSame(500, $answer['status'], $method . $path);
			$this->assertSame('mhmrentiva_calendar_unavailable', $answer['data']['code']);
			$this->assertSame(PricingUnavailable::admin_message(), $answer['data']['message']);
		}
		$this->assertSame(array( 'pricing_calendar_load', 'pricing_calendar_save', 'pricing_calendar_preview' ), PricingUnavailable::logged_entries());
		$this->assertSame($before, self::db_raw());
	}

	public function test_failed_write_is_500(): void
	{
		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		$body            = $this->get_ok();
		$before          = self::db_raw();
		$body['enabled'] = true;
		$saves           = self::record_saves();

		$answer = self::with_broken_query('UPDATE', fn(): array => $this->send('PUT', '', $body));

		// The replacement is a SELECT on a missing table: the statement fails.
		$this->assertSame(500, $answer['status'], $answer['json']);
		$this->assertSame('mhmrentiva_calendar_not_saved', $answer['data']['code']);
		$this->assertSame($before, self::db_raw());
		$this->assertCount(0, $saves);
	}

	public function test_a_throwing_extension_owner_is_500_not_a_fatal(): void
	{
		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		$body   = $this->get_ok();
		$before = self::db_raw();
		add_filter(
			self::EXTENSIONS_HOOK,
			static function (): array {
				throw new \LogicException('owner bug');
			}
		);
		$answer = $this->send('PUT', '', $body);
		$this->assertSame(500, $answer['status']);
		$this->assertSame('mhmrentiva_calendar_failed', $answer['data']['code']);
		$this->assertStringNotContainsString('owner bug', $answer['json']);
		$this->assertSame($before, self::db_raw());
	}

	// ---- Preview: days --------------------------------------------------

	public function test_preview_days_cover_twelve_calendar_months_of_the_site(): void
	{
		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		$body = $this->get_ok();
		foreach (array( 'Pacific/Kiritimati', 'Pacific/Pago_Pago', 'America/Sao_Paulo' ) as $zone) {
			$this->pin_site_timezone($zone);
			$days  = $this->preview_ok($body)['days'];
			$first = SiteTime::month_start();
			$end   = new \DateTimeImmutable($first . ' +12 months', new \DateTimeZone('UTC'));
			$dates = array_column($days, 'date');
			$this->assertSame($first, $dates[0]);
			$this->assertSame($end->modify('-1 day')->format('Y-m-d'), end($dates));
			$this->assertCount((int) $end->diff(new \DateTimeImmutable($first, new \DateTimeZone('UTC')))->days, array_unique($dates));
		}
	}

	public function test_preview_days_show_the_draft_with_the_switch_on(): void
	{
		PricingCalendarFixture::set(PricingCalendarFixture::default_seasons(false));
		$special                           = ( new \DateTimeImmutable(SiteTime::month_start(), new \DateTimeZone('UTC')) )->modify('+3 months')->format('Y-m-');
		$draft                             = $this->get_ok();
		$draft['periods'][1]['multiplier'] = 1.4;
		$draft['periods'][]                = self::row('tmp_5', 'special', $special . '10', $special . '12', 2.0, array( 'name' => 'Fair' ));
		$before                            = self::db_raw();

		$days = array_column($this->preview_ok($draft)['days'], null, 'date');

		$this->assertSame(array( 'date', 'kind', 'value', 'period_id', 'source', 'label', 'saved' ), array_keys(reset($days)));
		$this->assertEquals(
			array( 'date' => $special . '11', 'kind' => 'multiplier', 'value' => 2, 'period_id' => 'tmp_5', 'source' => 'special', 'label' => 'Fair', 'saved' => false ),
			$days[ $special . '11' ]
		);
		foreach ($days as $date => $day) {
			if ('p_eb392658' === $day['period_id']) {
				$this->assertSame(array( 1.4, 'range', 'Summer', false ), array( $day['value'], $day['source'], $day['label'], $day['saved'] ), 'A changed season is not saved yet.');
			} elseif ('p_1517d8e6' === $day['period_id']) {
				$this->assertSame(array( 0.8, 'Winter', true ), array( $day['value'], $day['label'], $day['saved'] ));
			}
		}
		$this->assertContains('p_eb392658', array_column($days, 'period_id'));
		$this->assertContains('p_1517d8e6', array_column($days, 'period_id'));
		$this->assertSame($before, self::db_raw());
	}

	public function test_preview_day_without_a_period(): void
	{
		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		$day = $this->preview_ok($this->get_ok())['days'][0];
		$this->assertEquals(array( 'date' => SiteTime::month_start(), 'kind' => 'multiplier', 'value' => 1, 'period_id' => null, 'source' => 'none', 'label' => null, 'saved' => true ), $day);
	}

	public function test_preview_context_of_the_rule_filter(): void
	{
		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		$seen = array();
		add_filter(
			PricingCalendar::RULE_HOOK,
			static function (array $rule, int $vehicle_id, string $date, array $context) use (&$seen): array {
				$seen[] = array( $vehicle_id, $context );
				return $rule;
			},
			10,
			4
		);
		$this->preview_ok($this->get_ok());
		[ $vehicle_id, $context ] = $seen[0];
		$this->assertSame(0, $vehicle_id);
		$this->assertEqualsWithDelta(time(), $context['booked_ts'], 5);
		unset($context['booked_ts']);
		$this->assertSame(array( 'start_ts' => 0, 'days' => 0, 'vehicle_id' => 0, 'booking_id' => null, 'purpose' => 'preview' ), $context);
	}

	public function test_preview_rule_equals_quote_rule_same_date(): void
	{
		$vehicle  = $this->vehicle(100.0);
		$calendar = PricingCalendarFixture::default_seasons(true);
		PricingCalendarFixture::set($calendar);
		$days = $this->preview_ok($this->get_ok())['days'];

		PricingCalendarStore::forget();
		$start = (int) SiteTime::instant($days[0]['date'], '10:00');
		$quote = RentalPricing::quote_for_days($vehicle, count($days), $start);
		foreach ($quote->day_lines as $i => $line) {
			$this->assertSame($line['date'], $days[ $i ]['date']);
			$this->assertSame($line['period_id'], $days[ $i ]['period_id']);
			$this->assertSame($line['rule_source'], $days[ $i ]['source']);
			$this->assertSame($line['standard'], 100.0 * $days[ $i ]['value']);
		}
	}

	// ---- Preview: one day -----------------------------------------------

	private function vehicle(float $price): int
	{
		$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish' ));
		update_post_meta($id, '_mhmrentiva_price_per_day', $price);
		return $id;
	}

	private function one_day(int $vehicle, string $date): float
	{
		PricingCalendarStore::forget();
		PricingCalendar::reset_request_state();
		$start = (int) SiteTime::instant($date, '10:00');
		return RentalPricing::quote($vehicle, $start, (int) SiteTime::instant(( new \DateTimeImmutable($date) )->modify('+1 day')->format('Y-m-d'), '10:00'))->full_amount;
	}

	/**
	 * 2027-08-14 is a Saturday, 2027-08-18 a Wednesday.
	 *
	 * @return array<string, array{array<string, mixed>, string, list<array{string, float|int, string}>}>
	 */
	public function priced_days(): array
	{
		$season  = array( 'periods' => array( self::row('tmp_1', 'range', '08-01', '08-31', 1.3, array( 'name' => 'Summer' )) ) );
		$special = array( 'periods' => array_merge($season['periods'], array( self::row('tmp_2', 'special', '2027-08-14', '2027-08-14', 1.7, array( 'name' => 'Fair' )) )) );
		$day     = static fn(int $iso, float $value): array => array( 'weekdays' => array( $iso => $value ) + array_fill(1, 7, 1) );
		return array(
			'season'                  => array( $season, '2027-08-18', array( array( 'Summer', 1.3, 'period' ) ) ),
			'season and Saturday'     => array( $season + $day(6, 1.2), '2027-08-14', array( array( 'Summer', 1.3, 'period' ), array( 'Saturday', 1.2, 'weekday' ) ) ),
			'special replaces season' => array( $special, '2027-08-14', array( array( 'Fair', 1.7, 'period' ) ) ),
			'weekday below 1'         => array( $day(3, 0.85), '2027-08-18', array( array( 'Wednesday', 0.85, 'weekday' ) ) ),
			'base'                    => array( array( 'base_multiplier' => 1.15 ), '2027-08-18', array( array( 'Base price multiplier', 1.15, 'base' ) ) ),
			'everything'              => array( $special + $day(6, 0.9) + array( 'base_multiplier' => 1.07 ), '2027-08-14', array( array( 'Base price multiplier', 1.07, 'base' ), array( 'Fair', 1.7, 'period' ), array( 'Saturday', 0.9, 'weekday' ) ) ),
			'nothing'                 => array( array(), '2027-08-18', array() ),
		);
	}

	/**
	 * @dataProvider priced_days
	 *
	 * @param array<string, mixed>                  $change
	 * @param list<array{string, float|int, string}> $steps
	 */
	public function test_preview_total_is_the_charge_once_the_draft_is_stored(array $change, string $date, array $steps): void
	{
		$price   = 133.37;
		$vehicle = $this->vehicle($price);
		PricingCalendarFixture::set(PricingCalendarFixture::weekend(1.25));
		$before = $this->one_day($vehicle, $date);
		$body   = $this->get_ok();
		$draft  = array_replace($body, array( 'enabled' => true, 'weekdays' => array_fill(1, 7, 1) ), $change);

		$lookup = $this->preview_ok($draft, array( 'date' => $date, 'daily_price' => $price ))['lookup'];
		$this->assertSame(array( 'date', 'weekday_label', 'draft', 'saved', 'if_enabled' ), array_keys($lookup));
		$this->assertSame($date, $lookup['date']);
		$this->assertSame($steps, array_map(static fn(array $step): array => array( $step['label'], $step['value'], $step['type'] ), $lookup['draft']['steps']));
		$this->assertNull($lookup['if_enabled']);
		$this->assertSame($before, (float) $lookup['saved']['total'], 'saved: what is charged today');

		$draft['revision'] = $body['revision'];
		$this->assertSame(200, $this->send('PUT', '', $draft)['status']);
		$this->assertSame($this->one_day($vehicle, $date), (float) $lookup['draft']['total'], 'draft: what will be charged');
	}

	/**
	 * What another plugin's rule filter may answer for every day.
	 *
	 * @return array<string, array{array<string, mixed>, list<array{string, float|int, string}>}>
	 */
	public function rules_of_another_plugin(): array
	{
		$other = 'Price rule of another plugin';
		return array(
			'fixed'              => array( array( 'kind' => 'fixed', 'value' => 500, 'weekday' => false, 'source' => 'other' ), array( array( $other, 500, 'fixed' ) ) ),
			'changed multiplier' => array( array( 'value' => 1.45, 'source' => 'other' ), array( array( 'Base price multiplier', 1.15, 'base' ), array( $other, 1.45, 'period' ), array( 'Saturday', 1.25, 'weekday' ) ) ),
			'broken value'       => array( array( 'value' => -1 ), array( array( 'Base price multiplier', 1.15, 'base' ), array( 'Saturday', 1.25, 'weekday' ) ) ),
		);
	}

	/**
	 * @dataProvider rules_of_another_plugin
	 *
	 * @param array<string, mixed>                   $change
	 * @param list<array{string, float|int, string}> $steps
	 */
	public function test_preview_with_a_rule_filter_equals_the_quote(array $change, array $steps): void
	{
		$calendar                    = PricingCalendarFixture::weekend(1.25);
		$calendar['enabled']         = true;
		$calendar['base_multiplier'] = 1.15;
		PricingCalendarFixture::set($calendar);
		add_filter(PricingCalendar::RULE_HOOK, static fn(array $rule): array => array_replace($rule, $change));

		foreach (array( 133.37, 0.0 ) as $price) {
			$lookup = $this->preview_ok($this->get_ok(), array( 'date' => '2027-08-14', 'daily_price' => $price ))['lookup'];
			$quote  = $this->one_day($this->vehicle($price), '2027-08-14');
			$this->assertSame($quote, (float) $lookup['draft']['total'], (string) $price);
			$this->assertSame($quote, (float) $lookup['saved']['total'], (string) $price);
			if ($price > 0) {
				$this->assertSame($steps, array_map(static fn(array $step): array => array( $step['label'], $step['value'], $step['type'] ), $lookup['draft']['steps']));
			} else {
				$this->assertNotContains('fixed', array_column($lookup['draft']['steps'], 'type'), 'A vehicle without a price cannot have a fixed day price.');
			}
		}
	}

	public function test_preview_days_accept_a_fixed_rule_without_a_log_line(): void
	{
		$calendar            = PricingCalendarFixture::neutral();
		$calendar['enabled'] = true;
		$calendar['periods'] = array( self::row('p_00000001', 'range', '01-01', '12-31', 1.3, array( 'name' => 'All year' )) );
		PricingCalendarFixture::set($calendar);
		add_filter(
			PricingCalendar::RULE_HOOK,
			static fn(array $rule): array => array_replace($rule, array( 'kind' => 'fixed', 'value' => 500, 'weekday' => false, 'source' => 'other' ))
		);

		$file   = (string) wp_tempnam('rv-preview-log');
		$before = (string) ini_set('error_log', $file); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Captures the log lines of this call.
		$days   = $this->preview_ok($this->get_ok())['days'];
		ini_set('error_log', $before); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Restore.
		$log = (string) file_get_contents($file);
		unlink($file); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test temp file.

		$this->assertSame('', $log);
		$this->assertSame(array( 'fixed' ), array_values(array_unique(array_column($days, 'kind'))));
		$this->assertEquals(
			array( 'date' => SiteTime::month_start(), 'kind' => 'fixed', 'value' => 500, 'period_id' => 'p_00000001', 'source' => 'other', 'label' => 'All year', 'saved' => true ),
			$days[0]
		);
	}

	/**
	 * A rule listener may price a real vehicle while a draft is in force. That
	 * answer must not become the one customers are given.
	 */
	public function test_draft_prices_stay_out_of_the_availability_cache(): void
	{
		$vehicle = $this->vehicle(100.0);
		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		$window = array( RentalDates::day(), '10:00', RentalDates::day(1), '10:00' );
		$seen   = array();
		$listen = static function (array $rule) use (&$listen, &$seen, $vehicle, $window): array {
			remove_filter(PricingCalendar::RULE_HOOK, $listen);
			$seen[] = Util::check_availability($vehicle, ...$window)['total_price'];
			return $rule;
		};
		$draft                    = $this->get_ok();
		$draft['base_multiplier'] = 5;

		// Nothing cached: the draft price must not be written.
		add_filter(PricingCalendar::RULE_HOOK, $listen);
		$this->preview_ok($draft);
		$this->assertEquals(100, Util::check_availability($vehicle, ...$window)['total_price']);

		// The stored price is cached now: the draft must not read it.
		add_filter(PricingCalendar::RULE_HOOK, $listen);
		$this->preview_ok($draft);
		$this->assertEquals(array( 500, 500 ), $seen);
		$this->assertEquals(100, Util::check_availability($vehicle, ...$window)['total_price']);
	}

	public function test_lookup_with_the_switch_off_also_shows_it_on(): void
	{
		$vehicle = $this->vehicle(100.0);
		PricingCalendarFixture::set(PricingCalendarFixture::default_seasons(false));
		$draft  = $this->get_ok();
		$lookup = $this->preview_ok($draft, array( 'date' => '2027-08-14', 'daily_price' => '100' ))['lookup'];

		$this->assertSame('Saturday', $lookup['weekday_label']);
		$this->assertSame($this->one_day($vehicle, '2027-08-14'), (float) $lookup['draft']['total']);
		$this->assertSame(array( 'Saturday' ), array_column($lookup['draft']['steps'], 'label'));
		$this->assertSame(array( 'Summer', 'Saturday' ), array_column($lookup['if_enabled']['steps'], 'label'));

		PricingCalendarFixture::set(PricingCalendarFixture::default_seasons(true));
		$this->assertSame($this->one_day($vehicle, '2027-08-14'), (float) $lookup['if_enabled']['total']);
	}

	public function test_a_base_multiplier_the_engine_ignores_is_not_a_step(): void
	{
		$calendar                    = PricingCalendarFixture::neutral();
		$calendar['base_multiplier'] = 0.0;
		PricingCalendarFixture::set($calendar);
		$lookup = $this->preview_ok($this->get_ok(), array( 'date' => '2027-08-18', 'daily_price' => 100 ))['lookup'];
		$this->assertSame(array(), $lookup['draft']['steps']);
		$this->assertEquals(100, $lookup['draft']['total']);
	}

	public function test_bad_lookup_is_400_with_field_paths(): void
	{
		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		$draft = $this->get_ok();
		$cases = array(
			array( array( 'date' => '2027-02-30', 'daily_price' => 100 ), array( 'lookup.date' ) ),
			array( array( 'date' => '2027-02-20', 'daily_price' => -1 ), array( 'lookup.daily_price' ) ),
			array( array( 'date' => array( 'x' ), 'daily_price' => 'abc' ), array( 'lookup.date', 'lookup.daily_price' ) ),
			array( array(), array( 'lookup.date', 'lookup.daily_price' ) ),
			array( array( 'date' => '2027-02-20', 'daily_price' => 1e300 ), array( 'lookup.daily_price' ) ),
		);
		foreach ($cases as [ $lookup, $paths ]) {
			$answer = $this->send('POST', '/preview', array( 'draft' => $draft, 'lookup' => $lookup ));
			$this->assertSame(400, $answer['status'], $answer['json']);
			$this->assertSame('mhmrentiva_invalid_calendar', $answer['data']['code']);
			$this->assertSame($paths, array_column($answer['data']['data']['fields'], 'path'));
		}
		$answer = $this->send('POST', '/preview', array( 'draft' => $draft, 'lookup' => null ));
		$this->assertSame(200, $answer['status']);
		$this->assertNull($answer['data']['lookup']);
	}

	public function test_preview_writes_nothing_and_fires_no_save(): void
	{
		PricingCalendarFixture::set(PricingCalendarFixture::default_seasons(false));
		$draft              = $this->get_ok();
		$draft['periods'][] = self::row('tmp_1', 'special', '2027-07-01', '2027-07-05');
		$saves              = self::record_saves();
		$writes             = array();
		$watch              = static function (string $query) use (&$writes): string {
			if (1 === preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE)/i', $query)) {
				$writes[] = $query;
			}
			return $query;
		};
		add_filter('query', $watch);
		$this->preview_ok($draft, array( 'date' => '2027-07-02', 'daily_price' => 100 ));
		remove_filter('query', $watch);

		$this->assertSame(array(), $writes);
		$this->assertCount(0, $saves);
	}

	public function test_preview_restores_the_request_calendar_when_a_hook_throws(): void
	{
		$stored = PricingCalendarFixture::default_seasons(false);
		PricingCalendarFixture::set($stored);
		$draft                    = $this->get_ok();
		$draft['base_multiplier'] = 5;
		$throw                    = static function (): array {
			throw new \RuntimeException('hook bug');
		};
		add_filter(PricingCalendar::RULE_HOOK, $throw);
		$answer = $this->send('POST', '/preview', array( 'draft' => $draft ));
		remove_filter(PricingCalendar::RULE_HOOK, $throw);

		$this->assertSame(500, $answer['status']);
		$this->assertSame('mhmrentiva_calendar_failed', $answer['data']['code']);
		$this->assertSame($stored, PricingCalendar::current());

		$this->preview_ok($draft);
		$this->assertSame($stored, PricingCalendar::current());
	}
}
