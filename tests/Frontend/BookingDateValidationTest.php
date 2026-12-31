<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Frontend;

use MHMRentiva\Admin\Booking\Helpers\Util;
use MHMRentiva\Admin\Frontend\Shortcodes\BookingForm;
use MHMRentiva\Admin\Frontend\Shortcodes\SearchResults;
use MHMRentiva\Admin\REST\Availability;
use MHMRentiva\Tests\Support\SiteClock;
use WP_Ajax_UnitTestCase;

/**
 * PR-A (customer + admin lens 2026-11-11, findings r2 #7 and admin #9):
 *
 * 1. A return before (or at) the pickup is refused as itself, not as "Invalid
 *    date/time format." -- parse_datetimes() used to swallow its own message.
 * 2. A pickup that has already passed is refused on every CUSTOMER surface
 *    (booking form submit, price, availability, search), while the operator's
 *    check still takes a past rental: an admin records rentals after the fact.
 * 3. The search names the date problem instead of "no cars are free".
 * 4. (6.8.0) The two date rules of the settings -- no same-day pickup, at most
 *    N days ahead -- are asked by the server on the same surfaces, not by the
 *    date picker alone.
 *
 * @covers \MHMRentiva\Admin\Booking\Helpers\Util::parse_datetimes
 * @covers \MHMRentiva\Admin\Booking\Helpers\Util::check_availability_with_alternatives
 * @covers \MHMRentiva\Admin\Booking\Helpers\Util::check_availability
 * @covers \MHMRentiva\Admin\Booking\Helpers\Util::pickup_has_passed
 * @covers \MHMRentiva\Admin\Booking\Helpers\Util::pickup_refusal
 * @covers \MHMRentiva\Admin\REST\Availability::check
 * @covers \MHMRentiva\Admin\REST\Availability::check_with_alternatives
 * @covers \MHMRentiva\Admin\Frontend\Shortcodes\BookingForm::ajax_booking_form
 * @covers \MHMRentiva\Admin\Frontend\Shortcodes\BookingForm::ajax_calculate_price
 * @covers \MHMRentiva\Admin\Frontend\Shortcodes\BookingForm::ajax_check_availability
 * @covers \MHMRentiva\Admin\Frontend\Shortcodes\SearchResults::empty_state
 * @covers \MHMRentiva\Admin\Frontend\Shortcodes\SearchResults::notice_html
 */
final class BookingDateValidationTest extends WP_Ajax_UnitTestCase
{
	use SiteClock;

	private const ORDER  = 'Return date must be after pickup date.';
	private const PAST   = 'The pickup time has already passed. Please choose a later date or time.';
	private const FORMAT = 'Invalid date/time format.';

	private const SAME_DAY = 'Same-day pickup is not available. Please choose a later date.';
	private const TOO_FAR  = 'Bookings can be made up to 30 days ahead.';

	private int $vehicle_id;

	/** @var string */
	protected $_last_response;

	public function setUp(): void
	{
		parent::setUp();

		// "Today, 23:59" is still to come: the refusals of a pickup later today
		// failed in the minute the suite ran at 23:59.
		$this->pin_site_hour(12);

		BookingForm::register();

		$this->vehicle_id = (int) self::factory()->post->create(
			array(
				'post_type'   => 'mhmrentiva_vehicle',
				'post_status' => 'publish',
				'post_title'  => 'Date Rule Sedan',
			)
		);
		update_post_meta($this->vehicle_id, '_mhmrentiva_price_per_day', '1000');
		update_post_meta($this->vehicle_id, '_mhmrentiva_vehicle_status', 'active');

		wp_set_current_user(0);
	}

	public function tearDown(): void
	{
		if (function_exists('WC') && isset(WC()->cart)) {
			WC()->cart->empty_cart();
		}
		delete_option('mhmrentiva_settings');
		parent::tearDown();
	}

	// ------------------------------------------------------ parse_datetimes

	public function test_a_return_before_the_pickup_is_named_not_called_a_format_error(): void
	{
		$result = Util::parse_datetimes($this->day(10), '10:00', $this->day(8), '10:00');

		$this->assertWPError($result);
		$this->assertSame(self::ORDER, $result->get_error_message());
	}

	public function test_a_return_at_the_pickup_moment_is_a_return_before_it(): void
	{
		$result = Util::parse_datetimes($this->day(10), '10:00', $this->day(10), '10:00');

		$this->assertWPError($result);
		$this->assertSame(self::ORDER, $result->get_error_message());
	}

	public function test_a_broken_date_is_still_a_format_error(): void
	{
		$result = Util::parse_datetimes('10/12/2026', '10:00', $this->day(12), '10:00');

		$this->assertWPError($result);
		$this->assertSame(self::FORMAT, $result->get_error_message());
	}

	// ------------------------------------------- customer availability check

	public function test_the_form_check_names_reversed_dates(): void
	{
		$result = Util::check_availability_with_alternatives($this->vehicle_id, $this->day(10), '10:00', $this->day(8), '10:00');

		$this->assertFalse($result['ok']);
		$this->assertSame('invalid_dates', $result['code']);
		$this->assertSame(self::ORDER, $result['message']);
	}

	public function test_the_form_check_refuses_a_pickup_that_has_passed(): void
	{
		$result = Util::check_availability_with_alternatives($this->vehicle_id, $this->day(-1), '10:00', $this->day(2), '10:00');

		$this->assertFalse($result['ok']);
		$this->assertSame('past_pickup', $result['code']);
		$this->assertSame(self::PAST, $result['message']);
	}

	public function test_the_form_check_still_takes_a_future_pickup(): void
	{
		$result = Util::check_availability_with_alternatives($this->vehicle_id, $this->day(3), '10:00', $this->day(5), '10:00');

		$this->assertTrue($result['ok'], wp_json_encode($result));
	}

	public function test_the_operator_check_still_takes_a_rental_recorded_after_the_fact(): void
	{
		$result = Util::check_availability_for_operator($this->vehicle_id, $this->day(-5), '10:00', $this->day(-2), '10:00');

		$this->assertTrue($result['ok'], wp_json_encode($result));
	}

	/** Admin lens #9: the manual booking screen's server answer named a format error too. */
	public function test_the_operator_check_names_reversed_dates_too(): void
	{
		$result = Util::check_availability_for_operator($this->vehicle_id, $this->day(10), '10:00', $this->day(8), '10:00');

		$this->assertFalse($result['ok']);
		$this->assertSame(self::ORDER, $result['message']);
	}

	public function test_a_pickup_one_minute_ago_has_passed_and_one_in_a_minute_has_not(): void
	{
		$this->assertTrue(Util::pickup_has_passed(time() - MINUTE_IN_SECONDS));
		$this->assertFalse(Util::pickup_has_passed(time() + MINUTE_IN_SECONDS));
	}

	// ---------------------------------------------------- booking form AJAX

	public function test_the_booking_form_refuses_a_pickup_that_has_passed(): void
	{
		$response = $this->dispatch('mhmrentiva_booking_form', $this->day(-1), $this->day(2), $this->customer());

		$this->assertFalse($response['success'], wp_json_encode($response));
		$this->assertSame(self::PAST, $response['data']['message']);
	}

	public function test_the_booking_form_names_reversed_dates(): void
	{
		$response = $this->dispatch('mhmrentiva_booking_form', $this->day(10), $this->day(8), $this->customer());

		$this->assertFalse($response['success'], wp_json_encode($response));
		$this->assertSame(self::ORDER, $response['data']['message']);
	}

	public function test_the_price_is_not_quoted_for_a_pickup_that_has_passed(): void
	{
		$response = $this->dispatch('mhmrentiva_calculate_price', $this->day(-1), $this->day(2));

		$this->assertFalse($response['success'], wp_json_encode($response));
		$this->assertSame(self::PAST, $response['data']['message']);
	}

	public function test_the_price_still_quotes_a_future_pickup(): void
	{
		$response = $this->dispatch('mhmrentiva_calculate_price', $this->day(3), $this->day(5));

		$this->assertTrue($response['success'], wp_json_encode($response));
	}

	public function test_the_availability_check_answers_past_pickup_with_its_own_code(): void
	{
		$response = $this->dispatch('mhmrentiva_check_availability', $this->day(-1), $this->day(2));

		$this->assertFalse($response['success'], wp_json_encode($response));
		$this->assertSame('past_pickup', $response['data']['code'] ?? '');
	}

	// --------------------------------------------------------------- search

	public function test_the_search_names_reversed_dates_instead_of_no_free_cars(): void
	{
		$params = array( 'pickup_date' => $this->day(10), 'return_date' => $this->day(8) );

		$this->assertSame('bad_dates', SearchResults::empty_state($params, 0));
		$this->assertSame('bad_dates', SearchResults::empty_state($params, 4), 'The catalogue lists, but the dates are still wrong.');
		$this->assertStringContainsString(self::ORDER, SearchResults::notice_html($params, array( 'vehicles' => array() ), 'bad_dates', '#'));
	}

	public function test_the_search_names_a_pickup_that_has_passed(): void
	{
		$params = array( 'pickup_date' => $this->day(-1), 'return_date' => $this->day(2) );

		$this->assertSame('bad_dates', SearchResults::empty_state($params, 0));
		$this->assertStringContainsString(self::PAST, SearchResults::notice_html($params, array( 'vehicles' => array() ), 'bad_dates', '#'));
	}

	public function test_the_search_keeps_its_states_for_good_dates(): void
	{
		$params = array( 'pickup_date' => $this->day(3), 'return_date' => $this->day(5) );

		$this->assertNull(SearchResults::empty_state($params, 4));
		$this->assertSame('no_results', SearchResults::empty_state($params, 0));
		$this->assertSame('not_searched', SearchResults::empty_state(array(), 4));
	}

	/** The minimum can be a period's own (the filter), as the vehicle page reads it. */
	public function test_the_search_names_a_rental_too_short_or_too_long(): void
	{
		$params = array( 'pickup_date' => $this->day(3), 'return_date' => $this->day(5) );
		$raise  = static fn(): int => 7;
		add_filter('mhmrentiva_min_rental_days', $raise);

		$this->assertSame('min_days', SearchResults::date_problem($params));
		$this->assertSame('bad_dates', SearchResults::empty_state($params, 0));
		$this->assertStringContainsString('Minimum rental period is 7 days.', SearchResults::notice_html($params, array( 'vehicles' => array() ), 'bad_dates', '#'));

		remove_filter('mhmrentiva_min_rental_days', $raise);
		$this->assertSame('', SearchResults::date_problem($params));

		$max    = (int) \MHMRentiva\Admin\Settings\Core\SettingsCore::get('mhmrentiva_vehicle_max_rental_days', 30);
		$params = array( 'pickup_date' => $this->day(3), 'return_date' => $this->day(4 + $max) );
		$this->assertSame('max_days', SearchResults::date_problem($params));
		$this->assertSame('', SearchResults::date_problem(array( 'pickup_date' => $this->day(3), 'return_date' => $this->day(3 + $max) )), 'The longest rental is still offered.');
	}

	public function test_the_search_names_a_date_the_rules_refuse(): void
	{
		$this->close_same_day_and_limit_to_30();

		foreach (self::refused_pickups() as $case => [$ahead, $time, $message]) {
			$params = array( 'pickup_date' => $this->day($ahead), 'return_date' => $this->day($ahead + 3), 'pickup_time' => $time );

			$this->assertSame('bad_dates', SearchResults::empty_state($params, 4), $case);
			$this->assertStringContainsString($message, SearchResults::notice_html($params, array( 'vehicles' => array() ), 'bad_dates', '#'), $case);
		}

		$params = array( 'pickup_date' => $this->day(30), 'return_date' => $this->day(33), 'pickup_time' => '10:00' );
		$this->assertNull(SearchResults::empty_state($params, 4), 'The last day of the limit can be booked.');
	}

	// ------------------------------- the settings' date rules, on the server

	/** @return array<string, array{0: int, 1: string, 2: string}> Days ahead, pickup time, the refusal. */
	public static function refused_pickups(): array
	{
		return array(
			'today, same-day pickup off' => array( 0, '23:59', self::SAME_DAY ),
			'past the advance limit'     => array( 31, '10:00', self::TOO_FAR ),
		);
	}

	/** @return array<string, array{0: int}> */
	public static function allowed_pickups(): array
	{
		return array(
			'tomorrow'                  => array( 1 ),
			'the last day of the limit' => array( 30 ),
		);
	}

	/**
	 * @dataProvider refused_pickups
	 */
	public function test_the_booking_form_refuses_a_date_the_rules_refuse(int $ahead, string $time, string $message): void
	{
		$this->close_same_day_and_limit_to_30();
		$response = $this->dispatch('mhmrentiva_booking_form', $this->day($ahead), $this->day($ahead + 3), array( 'pickup_time' => $time ) + $this->customer());

		$this->assertFalse($response['success'], wp_json_encode($response));
		$this->assertSame($message, $response['data']['message']);
		$this->assertSame('pickup_date_refused', $response['data']['code'] ?? '');
	}

	/**
	 * @dataProvider refused_pickups
	 */
	public function test_the_price_is_not_quoted_for_a_date_the_rules_refuse(int $ahead, string $time, string $message): void
	{
		$this->close_same_day_and_limit_to_30();
		$response = $this->dispatch('mhmrentiva_calculate_price', $this->day($ahead), $this->day($ahead + 3), array( 'pickup_time' => $time ));

		$this->assertFalse($response['success'], wp_json_encode($response));
		$this->assertSame($message, $response['data']['message']);
	}

	/**
	 * @dataProvider refused_pickups
	 */
	public function test_the_availability_check_refuses_a_date_the_rules_refuse(int $ahead, string $time, string $message): void
	{
		$this->close_same_day_and_limit_to_30();
		$response = $this->dispatch('mhmrentiva_check_availability', $this->day($ahead), $this->day($ahead + 3), array( 'pickup_time' => $time ));

		$this->assertFalse($response['success'], wp_json_encode($response));
		$this->assertSame('pickup_date_refused', $response['data']['code'] ?? '');
		$this->assertSame($message, $response['data']['message']);
		$this->assertArrayNotHasKey('alternatives', $response['data'], 'No other car can be picked up on that date either.');
	}

	/**
	 * @dataProvider refused_pickups
	 */
	public function test_both_rest_routes_refuse_a_date_the_rules_refuse(int $ahead, string $time, string $message): void
	{
		$this->close_same_day_and_limit_to_30();

		foreach (array( 'check', 'check_with_alternatives' ) as $route) {
			$response = $this->rest($route, $ahead, $time);

			$this->assertSame(400, $response->get_status(), $route);
			$this->assertSame('pickup_date_refused', $response->get_data()['code'], $route);
			$this->assertSame($message, $response->get_data()['message'], $route);
			$this->assertArrayNotHasKey('total_price', $response->get_data(), $route);
		}
	}

	/** The plain route called a pickup in the past available and priced it. */
	public function test_both_rest_routes_refuse_a_pickup_that_has_passed(): void
	{
		foreach (array( 'check', 'check_with_alternatives' ) as $route) {
			$response = $this->rest($route, -1, '10:00');

			$this->assertSame(400, $response->get_status(), $route);
			$this->assertSame('past_pickup', $response->get_data()['code'], $route);
		}
	}

	/**
	 * @dataProvider allowed_pickups
	 */
	public function test_the_dates_the_rules_allow_still_pass(int $ahead): void
	{
		$this->close_same_day_and_limit_to_30();

		$this->assertTrue($this->dispatch('mhmrentiva_calculate_price', $this->day($ahead), $this->day($ahead + 3))['success']);
		$this->assertTrue($this->dispatch('mhmrentiva_check_availability', $this->day($ahead), $this->day($ahead + 3))['success']);
		$this->assertSame(200, $this->rest('check', $ahead, '10:00')->get_status());
		$this->assertSame(200, $this->rest('check_with_alternatives', $ahead, '10:00')->get_status());
	}

	/** A car nobody rents out gets no "try these instead" for a date nobody can book. */
	public function test_an_inactive_car_offers_no_other_car_on_a_refused_date(): void
	{
		$this->close_same_day_and_limit_to_30();
		update_post_meta($this->vehicle_id, '_mhmrentiva_vehicle_status', 'inactive');

		$result = Util::check_availability_with_alternatives($this->vehicle_id, $this->day(31), '10:00', $this->day(34), '10:00');

		$this->assertSame('pickup_date_refused', $result['code']);
		$this->assertArrayNotHasKey('alternatives', $result);
	}

	/** An operator books for today by phone, or a year and a half ahead. */
	public function test_the_operator_check_does_not_ask_the_date_rules(): void
	{
		$this->close_same_day_and_limit_to_30();

		foreach (array( 0, 31, 500 ) as $ahead) {
			$result = Util::check_availability_for_operator($this->vehicle_id, $this->day($ahead), '23:59', $this->day($ahead + 3), '23:59');
			$this->assertTrue($result['ok'], $ahead . ': ' . wp_json_encode($result));
		}
	}

	// -------------------------------------------------------------- helpers

	private function close_same_day_and_limit_to_30(): void
	{
		update_option(
			'mhmrentiva_settings',
			array(
				'mhmrentiva_vehicle_allow_same_day'       => '0',
				'mhmrentiva_vehicle_advance_booking_days' => '30',
			)
		);
	}

	private function rest(string $callback, int $ahead, string $time): \WP_REST_Response
	{
		$request = new \WP_REST_Request('GET', '/mhm-rentiva/v1/availability');
		$request->set_query_params(
			array(
				'vehicle_id'   => $this->vehicle_id,
				'pickup_date'  => $this->day($ahead),
				'pickup_time'  => $time,
				'dropoff_date' => $this->day($ahead + 3),
				'dropoff_time' => $time,
			)
		);

		return Availability::$callback($request);
	}

	/** A date in the site timezone, $days from today. */
	private function day(int $days): string
	{
		return wp_date('Y-m-d', strtotime(( $days >= 0 ? '+' : '' ) . $days . ' days'));
	}

	/** @return array<string, string> */
	private function customer(): array
	{
		return array(
			'customer_first_name' => 'Jane',
			'customer_last_name'  => 'Doe',
			'customer_email'      => 'jane@example.com',
			'customer_phone'      => '5551112233',
		);
	}

	/**
	 * @param array<string, string> $extra
	 * @return array<string, mixed>
	 */
	private function dispatch(string $action, string $pickup, string $dropoff, array $extra = array()): array
	{
		$_POST    = array_merge(
			array(
				'action'       => $action,
				'nonce'        => wp_create_nonce('mhmrentiva_booking_form_nonce'),
				'vehicle_id'   => (string) $this->vehicle_id,
				'pickup_date'  => $pickup,
				'pickup_time'  => '10:00',
				'dropoff_date' => $dropoff,
				'dropoff_time' => '10:00',
			),
			$extra
		);
		$_REQUEST = $_POST;

		$ob_level = ob_get_level();
		try {
			$this->_handleAjax($action);
		} catch (\WPAjaxDieContinueException | \WPAjaxDieStopException $e) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The payload, not the die, is what is under test.
			unset($e);
		} finally {
			while (ob_get_level() > $ob_level) {
				ob_end_clean();
			}
			while (ob_get_level() < $ob_level) {
				ob_start();
			}
		}

		$buffer               = (string) $this->_last_response;
		$this->_last_response = '';

		$start = strpos($buffer, '{');
		if (false === $start) {
			return array( 'success' => false );
		}
		// First JSON document (the second is a harness replay).
		$depth = 0;
		for ($i = $start, $len = strlen($buffer); $i < $len; $i++) {
			if ('{' === $buffer[ $i ]) {
				$depth++;
			} elseif ('}' === $buffer[ $i ] && 0 === --$depth) {
				$decoded = json_decode(substr($buffer, $start, $i - $start + 1), true);
				return is_array($decoded) ? $decoded : array( 'success' => false );
			}
		}

		return array( 'success' => false );
	}
}
