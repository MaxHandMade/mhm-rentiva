<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Availability;

use MHMRentiva\Admin\Booking\Pricing\PricingCalendar;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendarStore;
use MHMRentiva\Admin\Booking\Pricing\PricingUnavailable;
use MHMRentiva\Admin\Booking\Helpers\SiteTime;
use MHMRentiva\Admin\Booking\Helpers\Util;
use MHMRentiva\Admin\Core\LocationContext;
use MHMRentiva\Admin\Core\MetaKeys;
use MHMRentiva\Admin\Frontend\Shortcodes\Card\RvsCardView;
use MHMRentiva\Admin\Frontend\Shortcodes\SearchResults;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use MHMRentiva\Admin\Vehicle\Samples\SampleGate;
use MHMRentiva\Admin\Vehicle\Taxonomies\VehicleCategory;
use MHMRentiva\Tests\Support\PricingCalendarFixture;
use MHMRentiva\Tests\Support\SiteClock;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use MHMRentiva\Tests\Support\WooCommerceOptionSandbox;
use WP_UnitTestCase;

/**
 * mhmrentiva_get_availability(): what a theme may print about a period.
 *
 * The answers must be the search's, the vehicle page's and the booking's own:
 * a vehicle called free here is one the booking accepts, at the total the
 * card shows.
 *
 * @covers \MHMRentiva\Admin\Booking\Availability\AvailabilitySummary
 * @covers ::mhmrentiva_get_availability
 */
final class AvailabilitySummaryTest extends WP_UnitTestCase
{
	use SiteClock;
	use WooCommerceFixtures;
	use WooCommerceOptionSandbox;

	/** @var array<string,mixed> */
	private array $settings = array();

	/** @var int[] */
	private array $rate_ids = array();

	public function setUp(): void
	{
		parent::setUp();
		$this->pin_site_timezone('Europe/Istanbul');
		// Known rules, whatever the test site stores.
		$this->settings = array(
			'mhmrentiva_booking_buffer_time'          => '60',
			'mhmrentiva_vehicle_advance_booking_days' => 365,
			'mhmrentiva_vehicle_min_rental_days'      => 1,
			'mhmrentiva_vehicle_max_rental_days'      => 30,
			'mhmrentiva_vehicle_allow_same_day'       => '1',
			'mhmrentiva_rental_deposit_type'          => 'full_payment',
			'mhmrentiva_default_rental_location'      => 0,
		);
		$read = fn($stored): array => $this->settings + ( is_array($stored) ? $stored : array() );
		add_filter('option_' . SettingsCore::OPTION_NAME, $read);
		add_filter('default_option_' . SettingsCore::OPTION_NAME, $read);
		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		LocationContext::flush();
	}

	public function tearDown(): void
	{
		foreach ($this->rate_ids as $rate_id) {
			\WC_Tax::_delete_tax_rate($rate_id);
		}
		$this->restore_sandboxed_options();
		remove_all_filters(PricingCalendar::RULE_HOOK);
		wp_set_current_user(0);
		parent::tearDown();
		LocationContext::flush();
	}

	// ------------------------------------------------------------- fixtures

	private static function day(int $ahead): string
	{
		return SiteTime::days_ahead($ahead);
	}

	/**
	 * The period of the tests: in ten days, four days, at 10:00.
	 *
	 * @param array<string,mixed> $extra
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function ask(array $extra = array())
	{
		return mhmrentiva_get_availability(
			$extra + array(
				'from' => self::day(10),
				'to'   => self::day(14),
				'time' => '10:00',
			)
		);
	}

	/**
	 * @param array<string,mixed> $extra
	 * @return array<string,mixed>
	 */
	private function answer(array $extra = array()): array
	{
		$answer = self::ask($extra);
		$this->assertIsArray($answer, is_wp_error($answer) ? $answer->get_error_code() : '');

		return $answer;
	}

	/**
	 * One vehicle's row.
	 *
	 * @param array<string,mixed> $extra
	 * @return array<string,mixed>
	 */
	private function row(int $vehicle, array $extra = array()): array
	{
		$rows = array_column($this->answer($extra)['vehicles'], null, 'id');
		$this->assertArrayHasKey($vehicle, $rows, 'The vehicle is not listed.');

		return $rows[ $vehicle ];
	}

	/**
	 * @param array<string,mixed> $extra
	 * @return list<int>
	 */
	private function ids(array $extra = array()): array
	{
		return array_column($this->answer($extra)['vehicles'], 'id');
	}

	private function assert_error(string $code, $answer): void
	{
		$this->assertWPError($answer);
		$this->assertSame($code, $answer->get_error_code());
		$this->assertNotSame('', $answer->get_error_message());
	}

	/**
	 * @param array<string,mixed> $meta
	 * @param array<string,mixed> $post
	 */
	private function vehicle(float $price = 1000.0, array $meta = array(), array $post = array()): int
	{
		$id   = (int) self::factory()->post->create($post + array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish' ));
		$meta = $meta + array( '_mhmrentiva_vehicle_status' => 'active', '_mhmrentiva_price_per_day' => $price );
		foreach ($meta as $key => $value) {
			update_post_meta($id, $key, $value);
		}

		return $id;
	}

	private function booking(int $vehicle, string $from, string $to, string $time = '10:00'): void
	{
		$id     = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		$fields = array(
			'vehicle_id'   => $vehicle,
			'status'       => 'confirmed',
			'pickup_date'  => $from,
			'pickup_time'  => '10:00',
			'dropoff_date' => $to,
			'dropoff_time' => $time,
			'start_ts'     => SiteTime::instant($from, '10:00'),
			'end_ts'       => SiteTime::instant($to, $time),
		);
		foreach ($fields as $key => $value) {
			update_post_meta($id, '_mhmrentiva_' . $key, $value);
		}
	}

	/** Books the vehicle over the tests' period; free again on day 12 at 14:00, 15:00 with the buffer. */
	private function book(int $vehicle): void
	{
		$this->booking($vehicle, self::day(9), self::day(12), '14:00');
	}

	private function category(string $name, int ...$vehicles): int
	{
		$term = (int) self::factory()->term->create(array( 'taxonomy' => VehicleCategory::TAXONOMY, 'name' => $name ));
		foreach ($vehicles as $vehicle) {
			wp_set_object_terms($vehicle, $term, VehicleCategory::TAXONOMY, true);
		}

		return $term;
	}

	/**
	 * @param array<int,string> $cities id => city.
	 */
	private function points(array $cities): void
	{
		add_filter(
			'mhmrentiva_locations',
			static function () use ($cities): array {
				$rows = array();
				foreach ($cities as $id => $city) {
					$rows[] = array( 'id' => $id, 'name' => $city . ' Office', 'city' => $city );
				}

				return $rows;
			}
		);
		LocationContext::flush();
	}

	private function required_addon(float $price): int
	{
		$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_addon', 'post_status' => 'publish' ));
		update_post_meta($id, 'mhmrentiva_addon_price', $price);
		update_post_meta($id, 'mhmrentiva_addon_required', '1');
		update_post_meta($id, '_mhmrentiva_addon_pricing_type', 'per_booking');

		return $id;
	}

	private function corrupt_calendar(): void
	{
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture: a raw row update_option() would serialize.
		$wpdb->update($wpdb->options, array( 'option_value' => 'not a calendar' ), array( 'option_name' => PricingCalendarStore::OPTION ));
		PricingCalendarStore::forget();
		PricingCalendar::reset_request_state();
	}

	private function tax(string $display): void
	{
		$this->require_woocommerce();
		$this->ensure_booking_product('1');
		$this->sandbox_option('woocommerce_calc_taxes', 'yes');
		$this->sandbox_option('woocommerce_prices_include_tax', 'no');
		$this->sandbox_option('woocommerce_tax_based_on', 'base');
		$this->sandbox_option('woocommerce_default_customer_address', 'base');
		$this->sandbox_option('woocommerce_tax_display_shop', $display);
		$this->rate_ids[] = (int) \WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate_state'    => '',
				'tax_rate'          => '20.0000',
				'tax_rate_name'     => 'VAT',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 1,
				'tax_rate_class'    => '',
			)
		);
	}

	// ------------------------------------------------------- input (T1)

	/**
	 * @return array<string, array{0: array<string,mixed>, 1: string}>
	 */
	public static function refused_input(): array
	{
		return array(
			'no dates'             => array( array( 'from' => '', 'to' => '' ), 'invalid_dates' ),
			'a list as a date'     => array( array( 'from' => array( '2027-01-10' ) ), 'invalid_dates' ),
			'a list as the time'   => array( array( 'time' => array( '10:00' ) ), 'invalid_dates' ),
			'another date format'  => array( array( 'from' => '10.01.2027' ), 'invalid_dates' ),
			'a day that is not'    => array( array( 'from' => '2027-02-30' ), 'invalid_dates' ),
			'another time format'  => array( array( 'time' => '9:00' ), 'invalid_dates' ),
			'seconds'              => array( array( 'time' => '10:00:00' ), 'invalid_dates' ),
			'an hour that is not'  => array( array( 'time' => '25:00' ), 'invalid_dates' ),
			'details for the fleet' => array( array( 'details' => true ), 'details_need_vehicles' ),
			'details for 51'       => array( array( 'details' => true, 'vehicles' => range(1, 51) ), 'details_need_vehicles' ),
		);
	}

	/**
	 * @dataProvider refused_input
	 *
	 * @param array<string,mixed> $extra
	 */
	public function test_input_that_cannot_be_read_is_an_error(array $extra, string $code): void
	{
		$this->assert_error($code, self::ask($extra));
	}

	public function test_the_dates_are_required(): void
	{
		$this->assert_error('invalid_dates', mhmrentiva_get_availability(array()));
	}

	public function test_a_return_before_or_at_the_pickup_is_an_error(): void
	{
		$this->assert_error('invalid_dates', self::ask(array( 'to' => self::day(9) )));
		$this->assert_error('invalid_dates', self::ask(array( 'to' => self::day(10) )));
	}

	public function test_a_period_past_a_year_is_not_priced(): void
	{
		$this->assertIsArray(self::ask(array( 'to' => self::day(376) )));
		$this->assert_error('too_long', self::ask(array( 'to' => self::day(377) )));
	}

	public function test_a_call_before_wordpress_is_ready_says_so(): void
	{
		global $wp_actions;
		$fired = $wp_actions['wp_loaded'] ?? null;
		unset($wp_actions['wp_loaded']);
		$this->setExpectedIncorrectUsage('mhmrentiva_get_availability');
		try {
			$this->assert_error('too_early', self::ask());
		} finally {
			$wp_actions['wp_loaded'] = $fired ?? 1; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Put back what the test took away.
		}
	}

	public function test_the_period_comes_back_as_it_was_read(): void
	{
		$answer = $this->answer(array( 'time' => '10:07' ));

		$this->assertSame(array( self::day(10), self::day(14), '10:07', 4 ), array( $answer['from'], $answer['to'], $answer['time'], $answer['days'] ));
	}

	public function test_an_empty_time_is_the_sites_pickup_time(): void
	{
		add_filter('mhmrentiva_default_pickup_time', static fn(): string => '09:30');
		$this->assertSame('09:30', $this->answer(array( 'time' => '' ))['time']);

		add_filter('mhmrentiva_default_pickup_time', static fn(): string => 'noon', 20);
		$this->assertSame('10:00', $this->answer(array( 'time' => '' ))['time']);
	}

	public function test_days_across_a_clock_change_are_calendar_days(): void
	{
		$this->pin_site_timezone('Europe/Berlin');
		$this->settings['mhmrentiva_vehicle_advance_booking_days'] = 0;
		$vehicle = $this->vehicle(100.0);
		$year    = (int) wp_date('Y') + 1;
		$sunday  = new \DateTimeImmutable("last sunday of march {$year}", wp_timezone());

		$answer = $this->answer(array( 'from' => $sunday->modify('-1 day')->format('Y-m-d'), 'to' => $sunday->modify('+2 days')->format('Y-m-d') ));

		$this->assertSame(3, $answer['days']);
		$this->assertSame(300.0, $answer['vehicles'][0]['total']);
		$this->assertSame($vehicle, $answer['vehicles'][0]['id']);
	}

	// ------------------------------------------------ listed vehicles (T2)

	public function test_only_vehicles_a_visitor_can_rent_are_listed(): void
	{
		$old    = $this->vehicle(1000.0, array(), array( 'post_date' => '2026-01-01 10:00:00' ));
		$new    = $this->vehicle(1000.0, array(), array( 'post_date' => '2026-02-01 10:00:00' ));
		$second = $this->vehicle(1000.0, array(), array( 'post_date' => '2026-01-01 10:00:00' ));
		$this->vehicle(1000.0, array(), array( 'post_status' => 'draft' ));
		$this->vehicle(1000.0, array(), array( 'post_password' => 'secret' ));
		$this->vehicle(1000.0, array( '_mhmrentiva_vehicle_status' => 'maintenance' ));
		$this->vehicle(1000.0, array( '_mhmrentiva_vehicle_service_type' => 'transfer' ));
		$this->vehicle(1000.0, array( MetaKeys::VEHICLE_LIFECYCLE_STATUS => 'paused' ));
		// Its listing is active, the vehicle itself is not: the booking refuses it.
		$this->vehicle(1000.0, array( MetaKeys::VEHICLE_LIFECYCLE_STATUS => 'active', '_mhmrentiva_vehicle_status' => 'maintenance' ));

		$this->assertSame(array( $new, $second, $old ), $this->ids(), 'Newest first, then by id.');
	}

	public function test_the_vehicles_argument_narrows_and_never_means_all(): void
	{
		$one = $this->vehicle();
		$two = $this->vehicle();
		$off = $this->vehicle(1000.0, array(), array( 'post_status' => 'draft' ));

		$this->assertSame(array( $one ), $this->ids(array( 'vehicles' => array( $one, $off ) )));
		$this->assertSame(array( $two ), $this->ids(array( 'vehicles' => (string) $two )));
		$this->assertSame(array(), $this->ids(array( 'vehicles' => array( $off ) )));
		$this->assertSame(array(), $this->ids(array( 'vehicles' => array( 'x' ) )));
		$this->assertCount(2, $this->ids(array( 'vehicles' => array() )));
	}

	public function test_the_query_filter_narrows_but_cannot_open(): void
	{
		$shown  = $this->vehicle();
		$hidden = $this->vehicle();
		$draft  = $this->vehicle(1000.0, array(), array( 'post_status' => 'draft' ));
		$ride   = $this->vehicle(1000.0, array( '_mhmrentiva_vehicle_service_type' => 'transfer' ));
		$seen   = array();
		$narrow = static function (array $args, string $context, array $params, array $atts) use (&$seen, $hidden): array {
			$seen                 = array( $context, $params, $atts );
			$args['post__not_in'] = array( $hidden );
			return $args;
		};
		add_filter('mhmrentiva_vehicle_query_args', $narrow, 10, 4);
		$this->assertSame(array( $shown ), $this->ids());
		$this->assertSame(
			array( 'availability', array( 'pickup_date' => self::day(10), 'return_date' => self::day(14), 'pickup_time' => '10:00' ), array() ),
			$seen
		);
		remove_filter('mhmrentiva_vehicle_query_args', $narrow, 10);

		add_filter(
			'mhmrentiva_vehicle_query_args',
			static fn(array $args): array => array( 'post_status' => 'any', 'has_password' => null, 'posts_per_page' => 1, 'fields' => 'all', 'meta_query' => array() ) + $args
		);
		$ids = $this->ids();
		$this->assertSame(array( $hidden, $shown ), $ids);
		$this->assertNotContains($draft, $ids);
		$this->assertNotContains($ride, $ids);
		add_filter('mhmrentiva_vehicle_query_args', static fn(array $args): array => array( 'post__in' => array( $hidden, $shown ) ) + $args, 20);
		$this->assertSame(array( $shown ), $this->ids(array( 'vehicles' => array( $shown ) )), 'A filter\'s own list does not widen the requested one.');
	}

	public function test_a_language_plugin_keeps_the_list_to_one_language(): void
	{
		$here  = $this->vehicle();
		$other = $this->vehicle();
		add_filter('posts_where', static fn(string $where): string => $where . " AND {$GLOBALS['wpdb']->posts}.ID <> {$other}");

		$this->assertSame(array( $here ), $this->ids());
	}

	public function test_a_pickup_point_narrows_every_number(): void
	{
		$this->points(array( 3 => 'Izmir', 7 => 'Ankara' ));
		$izmir  = $this->vehicle(1000.0, array( '_mhmrentiva_location_id' => 3 ));
		$ankara = $this->vehicle(500.0, array( '_mhmrentiva_location_id' => 7 ));
		$none   = $this->vehicle(100.0);

		$all = $this->answer();
		$this->assertSame(
			array(
				3 => array( 'name' => 'Izmir Office', 'city' => 'Izmir', 'vehicle_count' => 1, 'free_count' => 1, 'lowest_total' => 4000.0 ),
				7 => array( 'name' => 'Ankara Office', 'city' => 'Ankara', 'vehicle_count' => 1, 'free_count' => 1, 'lowest_total' => 2000.0 ),
			),
			$all['locations']
		);
		$this->assertSame(array( 3, 400.0 ), array( $all['vehicle_count'], $all['lowest_total'] ));
		$this->assertSame(0, $this->row($none)['location']);

		$one = $this->answer(array( 'location' => 3 ));
		$this->assertSame(array( 1, 1, 4000.0, array( 3 ), array( $izmir ) ), array( $one['vehicle_count'], $one['free_count'], $one['lowest_total'], array_keys($one['locations']), array_column($one['vehicles'], 'id') ));
		$this->assertEqualsCanonicalizing(array( $izmir, $ankara ), $this->ids(array( 'location' => array( 3, 7 ) )));
		$this->assertCount(3, $this->ids(array( 'location' => 99 )), 'A point nobody can pick is ignored, as in the search.');
	}

	public function test_a_site_with_one_point_has_nothing_to_choose(): void
	{
		$this->points(array( 3 => 'Izmir' ));
		$vehicle = $this->vehicle();

		$this->assertSame(array( $vehicle ), $this->ids(array( 'location' => 3 )));
		$this->assertSame(3, $this->row($vehicle)['location']);
	}

	// ------------------------------------------------ state and total (T3)

	public function test_free_booked_and_refused(): void
	{
		$free    = $this->vehicle(1000.0);
		$booked  = $this->vehicle(100.0);
		$refused = $this->vehicle(50.0, array( MetaKeys::VEHICLE_SAMPLE => '1' ));
		$this->book($booked);

		$answer = $this->answer();
		$rows   = array_column($answer['vehicles'], null, 'id');

		$this->assertSame(array( 'free', '', 4000.0 ), array( $rows[ $free ]['state'], $rows[ $free ]['refusal'], $rows[ $free ]['total'] ));
		$this->assertSame(array( 'booked', '', null ), array( $rows[ $booked ]['state'], $rows[ $booked ]['refusal'], $rows[ $booked ]['total'] ));
		$this->assertSame(array( 'refused', SampleGate::message(), null ), array( $rows[ $refused ]['state'], $rows[ $refused ]['refusal'], $rows[ $refused ]['total'] ));
		$this->assertSame(array( '', 3, 1, 4000.0, true ), array( $answer['refusal'], $answer['vehicle_count'], $answer['free_count'], $answer['lowest_total'], $answer['priced'] ));
	}

	public function test_a_sample_is_free_for_the_administrator(): void
	{
		$sample = $this->vehicle(50.0, array( MetaKeys::VEHICLE_SAMPLE => '1' ));
		wp_set_current_user((int) self::factory()->user->create(array( 'role' => 'administrator' )));

		$this->assertSame('free', $this->row($sample)['state']);
	}

	public function test_the_buffer_after_a_return_keeps_a_vehicle_booked(): void
	{
		$vehicle = $this->vehicle();
		$this->booking($vehicle, self::day(8), self::day(10), '09:30');

		$this->assertSame('booked', $this->row($vehicle)['state']);
		$this->assertSame('free', $this->row($vehicle, array( 'time' => '10:30' ))['state']);
	}

	public function test_the_rental_length_is_the_forms_rule(): void
	{
		$vehicle = $this->vehicle();
		$raised  = $this->vehicle();
		$booked  = $this->vehicle();
		$this->book($booked);
		$paths = array();
		add_filter(
			'mhmrentiva_min_rental_days',
			static function (int $min, int $id, int $start, int $end, array $context) use ($raised, $booked, &$paths): int {
				$paths[] = $context['path'] ?? '';
				return in_array($id, array( $raised, $booked ), true) ? 7 : $min;
			},
			10,
			5
		);

		$this->assertSame('free', $this->row($vehicle)['state']);
		$row = $this->row($raised);
		$this->assertSame('refused', $row['state']);
		$this->assertStringContainsString('7', $row['refusal']);
		$this->assertSame('refused', $this->row($booked)['state'], 'A refusal comes before "booked".');
		$this->assertSame(array( 'form' ), array_values(array_unique($paths)));

		$this->settings['mhmrentiva_vehicle_max_rental_days'] = 3;
		$this->assertStringContainsString('3', $this->row($vehicle)['refusal']);
	}

	public function test_a_period_nobody_can_book_refuses_every_vehicle(): void
	{
		$this->pin_site_hour(12);
		$this->category('Compact', $this->vehicle());
		$this->vehicle();

		$past = $this->answer(array( 'from' => self::day(0), 'to' => self::day(2), 'time' => '08:00' ));
		$this->assertSame(Util::past_pickup_message(), $past['refusal']);
		$this->assertSame(array( 2, 0, null ), array( $past['vehicle_count'], $past['free_count'], $past['lowest_total'] ));
		$this->assertSame(array( 'refused' ), array_values(array_unique(array_column($past['vehicles'], 'state'))));
		$this->assertSame(array( $past['refusal'] ), array_values(array_unique(array_column($past['vehicles'], 'refusal'))));

		$today = array( 'from' => self::day(0), 'to' => self::day(2), 'time' => '18:00' );
		$this->assertSame('', $this->answer($today)['refusal']);
		$this->settings['mhmrentiva_vehicle_allow_same_day'] = '0';
		$this->assertNotSame('', $this->answer($today)['refusal']);

		$this->settings['mhmrentiva_vehicle_advance_booking_days'] = 5;
		$this->assertNotSame('', $this->answer()['refusal']);
	}

	public function test_the_total_follows_the_pricing_calendar(): void
	{
		$vehicle             = $this->vehicle(1000.0);
		$calendar            = PricingCalendarFixture::neutral();
		$calendar['enabled'] = true;
		$calendar['periods'] = array(
			array( 'id' => 'p_0539cd1c', 'kind' => 'special', 'name' => 'Holiday', 'start' => self::day(12), 'end' => self::day(20), 'multiplier' => 1.5 ),
		);
		PricingCalendarFixture::set($calendar);

		$this->assertSame(5000.0, $this->row($vehicle)['total'], 'Two days at 1000, two at 1500.');
	}

	public function test_required_services_are_in_the_total(): void
	{
		$this->required_addon(250.0);
		$priced   = $this->vehicle(1000.0);
		$unpriced = $this->vehicle(0.0);

		$this->assertSame(4250.0, $this->row($priced)['total']);
		$row = $this->row($unpriced);
		$this->assertSame(array( 'free', null ), array( $row['state'], $row['total'] ), 'The service alone is not the price of a vehicle without one.');
		$this->assertSame(4250.0, $this->answer()['lowest_total']);
	}

	public function test_amounts_follow_the_shops_tax_display(): void
	{
		$vehicle = $this->vehicle(1000.0);
		$this->tax('incl');
		$this->assertEqualsWithDelta(4800.0, $this->row($vehicle)['total'], 0.001);
		$this->assertEqualsWithDelta(4800.0, $this->answer()['lowest_total'], 0.001);

		$this->sandbox_option('woocommerce_tax_display_shop', 'excl');
		$this->assertEqualsWithDelta(4000.0, $this->row($vehicle)['total'], 0.001);
	}

	public function test_an_unreadable_calendar_takes_the_amounts_and_leaves_the_states(): void
	{
		$free   = $this->vehicle(1000.0);
		$booked = $this->vehicle(1000.0);
		$this->book($booked);
		$this->corrupt_calendar();
		$log      = ini_set('error_log', '/dev/null');
		$reported = PricingUnavailable::reported_count();
		try {
			$answer = $this->answer(array( 'vehicles' => array( $free, $booked ), 'details' => true ));
		} finally {
			ini_set('error_log', (string) $log);
		}
		$rows = array_column($answer['vehicles'], null, 'id');

		$this->assertFalse($answer['priced']);
		$this->assertNull($answer['lowest_total']);
		$this->assertSame(array( 'free', null, null, null ), array( $rows[ $free ]['state'], $rows[ $free ]['total'], $rows[ $free ]['daily'], $rows[ $free ]['deposit'] ));
		$this->assertSame('booked', $rows[ $booked ]['state']);
		$this->assertIsArray($rows[ $booked ]['next']);
		$this->assertSame(1, PricingUnavailable::reported_count() - $reported, 'Reported once, not once per vehicle.');
	}

	public function test_a_calendar_that_breaks_half_way_leaves_no_amount_behind(): void
	{
		$this->vehicle(1000.0);
		$second = $this->vehicle(1000.0);
		$first  = $this->vehicle(1000.0);
		$ids    = $this->ids();
		$log    = ini_set('error_log', '/dev/null');
		add_filter(
			PricingCalendar::RULE_HOOK,
			static function ($rule, $vehicle_id) use ($ids) {
				if ((int) $vehicle_id === $ids[1]) {
					throw new PricingUnavailable('read');
				}
				return $rule;
			},
			10,
			2
		);
		try {
			$answer = $this->answer();
		} finally {
			ini_set('error_log', (string) $log);
		}

		$this->assertSame(array( $first, $second ), array_slice($ids, 0, 2));
		$this->assertSame(array( null, null, null ), array_column($answer['vehicles'], 'total'));
		$this->assertSame(array( false, null, 3 ), array( $answer['priced'], $answer['lowest_total'], $answer['free_count'] ));
	}

	public function test_a_vehicle_counts_in_each_of_its_categories(): void
	{
		$cheap  = $this->vehicle(500.0);
		$both   = $this->vehicle(1000.0);
		$booked = $this->vehicle(100.0);
		$this->book($booked);
		$suv     = $this->category('SUV & 4x4', $cheap, $both, $booked);
		$premium = $this->category('Premium', $both);

		$answer = $this->answer();
		$this->assertSame(array( 'name' => 'SUV & 4x4', 'vehicle_count' => 3, 'free_count' => 2, 'lowest_total' => 2000.0 ), $answer['categories'][ $suv ], 'A name is plain text.');
		$this->assertSame(array( 'name' => 'Premium', 'vehicle_count' => 1, 'free_count' => 1, 'lowest_total' => 4000.0 ), $answer['categories'][ $premium ]);
		$this->assertSame(wp_list_pluck(get_the_terms($both, VehicleCategory::TAXONOMY), 'term_id'), $this->row($both)['categories']);
	}

	// ------------------------------------------------------- details (T4)

	public function test_details(): void
	{
		$vehicle = $this->vehicle(
			1000.0,
			array(
				'_mhmrentiva_seats'          => '5',
				'_mhmrentiva_transmission'   => 'auto',
				'_mhmrentiva_fuel_type'      => 'diesel',
				'_mhmrentiva_rating_average' => '4.5',
				'_mhmrentiva_rating_count'   => '12',
			)
		);
		$row     = $this->row($vehicle, array( 'vehicles' => array( $vehicle ), 'details' => true ));

		$this->assertSame(
			array(
				'id'           => $vehicle,
				'state'        => 'free',
				'refusal'      => '',
				'total'        => 4000.0,
				'categories'   => array(),
				'location'     => 0,
				'daily'        => 1000.0,
				'deposit'      => null,
				'remaining'    => null,
				'next'         => null,
				'seats'        => '5',
				'transmission' => \MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper::get_transmission_label('auto'),
				'fuel'         => \MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper::get_fuel_type_label('diesel'),
				'rating'       => 4.5,
				'reviews'      => 12,
			),
			$row,
			'The shape of a detailed row is a contract.'
		);
	}

	public function test_deposit_and_remainder_add_up_to_the_total(): void
	{
		$vehicle = $this->vehicle(1000.0);
		$ask     = array( 'vehicles' => array( $vehicle ), 'details' => true );

		$this->settings['mhmrentiva_rental_deposit_type'] = 'percentage';
		$this->settings['mhmrentiva_rental_deposit_rate'] = 10;
		$row = $this->row($vehicle, $ask);
		$this->assertEqualsWithDelta(400.0, $row['deposit'], 0.001);
		$this->assertEqualsWithDelta(3600.0, $row['remaining'], 0.001);

		$service = $this->required_addon(100.0);
		$row     = $this->row($vehicle, $ask);
		$this->assertEqualsWithDelta(410.0, $row['deposit'], 0.001, 'The required service is in the deposit too.');
		$this->assertEqualsWithDelta($row['total'], $row['deposit'] + $row['remaining'], 0.001);
		wp_delete_post($service, true);

		$this->tax('incl');
		$row = $this->row($vehicle, $ask);
		$this->assertEqualsWithDelta(480.0, $row['deposit'], 0.001);
		$this->assertEqualsWithDelta($row['total'], $row['deposit'] + $row['remaining'], 0.001);

		$this->settings['mhmrentiva_rental_deposit_rate'] = 100;
		$row = $this->row($vehicle, $ask);
		$this->assertSame(array( null, null ), array( $row['deposit'], $row['remaining'] ), 'The whole amount is not a deposit.');
	}

	public function test_the_remainder_keeps_the_stores_decimals(): void
	{
		update_option('woocommerce_price_num_decimals', '3');
		$this->settings['mhmrentiva_rental_deposit_type'] = 'percentage';
		$this->settings['mhmrentiva_rental_deposit_rate'] = 10;
		$vehicle = $this->vehicle(100.05);

		$row = $this->answer(
			array(
				'to'       => self::day(11),
				'vehicles' => $vehicle,
				'details'  => true,
			)
		)['vehicles'][0];

		$this->assertEqualsWithDelta(10.005, $row['deposit'], 0.00001);
		$this->assertEqualsWithDelta(90.045, $row['remaining'], 0.00001);
	}

	public function test_a_booked_vehicle_says_when_it_is_free_next(): void
	{
		$vehicle = $this->vehicle();
		$this->book($vehicle);
		$ask = array( 'vehicles' => array( $vehicle ), 'details' => true );

		$next = $this->row($vehicle, $ask)['next'];
		$this->assertSame(array( 'from' => self::day(12), 'to' => self::day(16), 'time' => '15:00' ), $next);
		$this->assertSame('free', $this->row($vehicle, $next)['state'], 'The period it names is one the vehicle is free on.');

		// The period found is one the booking would refuse: no promise.
		$start = SiteTime::instant($next['from'], $next['time']);
		add_filter('mhmrentiva_min_rental_days', static fn(int $min, int $id, int $from): int => $from === $start ? 9 : $min, 10, 3);
		$row = $this->row($vehicle, $ask);
		$this->assertSame(array( 'booked', null ), array( $row['state'], $row['next'] ));
	}

	public function test_a_vehicle_without_a_price_has_no_amounts(): void
	{
		$this->required_addon(250.0);
		$this->settings['mhmrentiva_rental_deposit_type'] = 'percentage';
		$this->settings['mhmrentiva_rental_deposit_rate'] = 10;
		$vehicle = $this->vehicle(0.0);

		$row = $this->row($vehicle, array( 'vehicles' => array( $vehicle ), 'details' => true ));
		$this->assertSame(array( 'free', null, null, null, null ), array( $row['state'], $row['total'], $row['daily'], $row['deposit'], $row['remaining'] ));
	}

	// ------------------------------------------ anchors and budget (T5)

	public function test_the_shape_is_a_contract(): void
	{
		$this->vehicle(1000.0);
		$answer = $this->answer();

		$this->assertSame(
			array( 'from', 'to', 'time', 'days', 'refusal', 'vehicle_count', 'free_count', 'lowest_total', 'priced', 'categories', 'locations', 'vehicles' ),
			array_keys($answer)
		);
		$this->assertSame(array( 'id', 'state', 'refusal', 'total', 'categories', 'location' ), array_keys($answer['vehicles'][0]));
	}

	public function test_the_totals_are_the_cards_and_the_free_ones_the_searchs(): void
	{
		$this->required_addon(150.0);
		$this->tax('incl');
		PricingCalendarFixture::set(PricingCalendarFixture::weekend(1.2));
		$plain   = $this->vehicle(990.0);
		$listed  = $this->vehicle(1234.5, array( MetaKeys::VEHICLE_LIFECYCLE_STATUS => 'active' ));
		$booked  = $this->vehicle(100.0);
		$sample  = $this->vehicle(100.0, array( MetaKeys::VEHICLE_SAMPLE => '1' ));
		$secret  = $this->vehicle(100.0, array(), array( 'post_password' => 'secret' ));
		$service = $this->vehicle(100.0, array( MetaKeys::VEHICLE_LIFECYCLE_STATUS => 'active', '_mhmrentiva_vehicle_status' => 'maintenance' ));
		$long    = $this->vehicle(100.0);
		add_filter('mhmrentiva_min_rental_days', static fn(int $min, int $id): int => $long === $id ? 9 : $min, 10, 2);
		$this->book($booked);
		$dates = array( 'pickup_date' => self::day(10), 'return_date' => self::day(14), 'pickup_time' => '10:00' );

		// WordPress 7.0's kses writes the currency sign as &#036;, wc_price() as &#36;.
		$text = static fn(string $html): string => html_entity_decode(wp_strip_all_tags($html));

		$free = array();
		foreach ($this->answer()['vehicles'] as $row) {
			if ('free' === $row['state']) {
				$free[] = $row['id'];
				$card   = RvsCardView::from_vehicle(array( 'id' => $row['id'] ), array(), $dates)['price'];
				$this->assertTrue($card['is_total']);
				$this->assertStringContainsString(
					$text(wc_price($row['total'])),
					$text($card['primary_html'])
				);
			}
		}
		$this->assertEqualsCanonicalizing(array( $plain, $listed ), $free);

		$params = $dates + array_fill_keys(array( 'min_price', 'max_price', 'year_min', 'year_max', 'mileage_max', 'sort' ), '');
		$search = ( new \ReflectionMethod(SearchResults::class, 'perform_search') )->invoke(null, $params, array( 'results_per_page' => 50 ));
		$found  = array_column($search['vehicles'], 'id');
		$this->assertEqualsCanonicalizing(
			array(),
			array_diff($free, $found),
			'Every vehicle called free is in the search.'
		);
		// What the search lists and the booking refuses, by name.
		$this->assertEqualsCanonicalizing(array( $sample, $service, $long ), array_diff($found, $free));
		$this->assertNotContains($secret, $found, 'A vehicle with a password is in neither.');
	}

	/**
	 * @testWith [false]
	 *           [true]
	 */
	public function test_the_queries_do_not_grow_with_the_fleet(bool $first_booking_made): void
	{
		global $wpdb;
		if ($first_booking_made) {
			$this->ensure_booking_product('1');
		}
		$this->points(array( 3 => 'Izmir', 7 => 'Ankara' ));
		$author = (int) self::factory()->user->create();
		$count  = function () use ($wpdb): int {
			wp_cache_flush();
			LocationContext::flush();
			PricingCalendarStore::forget();
			PricingCalendar::reset_request_state();
			$before = $wpdb->num_queries;
			$this->answer();
			return $wpdb->num_queries - $before;
		};
		$make   = function (int $n) use ($author): void {
			for ($i = 0; $i < $n; $i++) {
				$id = $this->vehicle(1000.0 + $i, array( '_mhmrentiva_location_id' => 0 === $i % 2 ? 3 : 0 ), array( 'post_author' => $author ));
				$this->category('Class ' . $id, $id);
			}
		};

		$make(5);
		$this->answer(); // What is read once per request is not the fleet's.
		$few = $count();
		$make(55);
		$many = $count();

		$this->assertCount(60, $this->ids());
		$this->assertSame($few, $many);
		$this->assertLessThan(40, $many);
	}
}
