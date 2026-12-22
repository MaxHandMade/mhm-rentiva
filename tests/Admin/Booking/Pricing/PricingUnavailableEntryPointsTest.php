<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Pricing;

use MHMRentiva\Admin\Booking\Helpers\Util;
use MHMRentiva\Admin\Booking\Meta\BookingEditMetaBox;
use MHMRentiva\Admin\Booking\Meta\BookingEditNotice;
use MHMRentiva\Admin\Booking\Meta\BookingEditPriceFloor;
use MHMRentiva\Admin\Booking\Meta\BookingMeta;
use MHMRentiva\Admin\Booking\Meta\ManualBookingMetaBox;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendar;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendarMigration;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendarStore;
use MHMRentiva\Admin\Booking\Pricing\PricingUnavailable;
use MHMRentiva\Admin\Booking\Pricing\RentalPricing;
use MHMRentiva\Admin\Frontend\Shortcodes\BookingForm;
use MHMRentiva\Admin\Frontend\Shortcodes\CalendarView;
use MHMRentiva\Admin\Frontend\Shortcodes\Card\RvsCardView;
use MHMRentiva\Admin\Frontend\Shortcodes\Rvs\VehicleDetailsView;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Admin\REST\Availability;
use MHMRentiva\Admin\Vehicle\Deposit\DepositCalculator;
use MHMRentiva\Tests\Support\PricingCalendarFixture;
use MHMRentiva\Tests\Support\UserManagementCapabilities;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_Ajax_UnitTestCase;

/**
 * K3 Task 2.6 (spec §2, plan D14): a pricing calendar that cannot be read
 * stops every price at its entry point.
 *
 * (1) A customer or admin entry point that gives a price says so and creates
 * nothing (no cart line, booking, order, user or meta write); card, detail
 * and calendar views show the message instead of a price and no "Book".
 * (2) Paths that give no price keep working: availability answers without
 * its price fields. (3) The paid path books anyway and leaves a note.
 * Nowhere does a default price stand in. Each entry point logs once.
 *
 * The read error is injected as a corrupt stored row (`'corrupt'`) or a
 * failing SELECT (`'read'`, the store test's seam). The rule read Pro will
 * make (`mhmrentiva_min_rental_days` -> PricingCalendar) is stood in by a
 * filter that reads the calendar.
 *
 * @covers \MHMRentiva\Admin\Booking\Pricing\PricingUnavailable
 */
final class PricingUnavailableEntryPointsTest extends WP_Ajax_UnitTestCase
{
	use UserManagementCapabilities;
	use WooCommerceFixtures;

	/** @var string */
	protected $_last_response;

	private int $vehicle_id;

	/** @var list<array{0: string, 1: callable, 2: int}> */
	private array $filters = array();

	/** @var mixed */
	private $saved_settings;

	public function setUp(): void
	{
		parent::setUp();

		$this->saved_settings = get_option('mhmrentiva_settings', null);
		$this->vehicle_id     = $this->vehicle('Unreadable Sedan');
		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		PricingCalendar::reset_request_state();
		PricingUnavailable::reset_request_state();
		BookingMeta::reset_edit_availability_verdicts();
		BookingEditPriceFloor::reset();
		$this->forget_log_throttles();
		$_POST = array();
	}

	public function tearDown(): void
	{
		foreach ($this->filters as $filter) {
			remove_filter($filter[0], $filter[1], $filter[2]);
		}
		$this->filters = array();
		if (null === $this->saved_settings) {
			delete_option('mhmrentiva_settings');
		} else {
			update_option('mhmrentiva_settings', $this->saved_settings);
		}
		delete_option(PricingCalendarStore::OPTION);
		delete_option(PricingCalendarStore::FLAG);
		delete_option(PricingCalendarMigration::WELCOME_OPTION);
		delete_option(PricingCalendar::MISSING_NOTICE);
		PricingCalendarStore::forget();
		PricingCalendar::reset_request_state();
		PricingUnavailable::reset_request_state();
		BookingMeta::reset_edit_availability_verdicts();
		BookingEditPriceFloor::reset();
		$this->forget_log_throttles();
		delete_transient('mhmrentiva_booking_notice_' . get_current_user_id());
		if (function_exists('WC') && isset(WC()->cart)) {
			WC()->cart->empty_cart();
		}
		$_POST = array();
		parent::tearDown();
	}

	// ------------------------------------------------------------- fixtures

	private function forget_log_throttles(): void
	{
		foreach (array( 'vehicle_card', 'calendar_view', 'booking_form_quote', 'availability' ) as $entry) {
			delete_transient(PricingUnavailable::LOG_THROTTLE_PREFIX . $entry);
		}
	}

	private function pricing_log_posts(): int
	{
		return count(get_posts(array(
			'post_type'   => \MHMRentiva\Admin\PostTypes\Logs\PostType::TYPE,
			'post_status' => 'any',
			'numberposts' => -1,
			'fields'      => 'ids',
			's'           => 'Pricing calendar could not be read',
		)));
	}

	private function vehicle(string $title): int
	{
		$id = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_vehicle',
			'post_status' => 'publish',
			'post_title'  => $title,
		));
		update_post_meta($id, '_mhmrentiva_vehicle_status', 'active');
		update_post_meta($id, '_mhmrentiva_price_per_day', '100');

		return $id;
	}

	/**
	 * The stored calendar row no longer decodes to a calendar ('corrupt').
	 */
	private function corrupt_calendar(): void
	{
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture: a raw row update_option() would serialize.
		$wpdb->update($wpdb->options, array( 'option_value' => 'not a calendar' ), array( 'option_name' => PricingCalendarStore::OPTION ));
		PricingCalendarStore::forget();
		PricingCalendar::reset_request_state();
	}

	/**
	 * The calendar SELECT fails with a database error ('read').
	 */
	private function failing_read(): void
	{
		global $wpdb;
		$break = static function (string $query) use ($wpdb): string {
			if (0 === strpos($query, 'SELECT option_value FROM ' . $wpdb->options) && false !== strpos($query, PricingCalendarStore::OPTION)) {
				return 'SELECT option_value FROM ' . $wpdb->prefix . 'mhmrentiva_no_such_table WHERE 1 = 1';
			}
			return $query;
		};
		$this->add_filter('query', $break, 10, 1);
		$wpdb->suppress_errors(true);
		PricingCalendarStore::forget();
		PricingCalendar::reset_request_state();
	}

	/**
	 * Pro's rule read (PR 4): the minimum days come through the calendar.
	 */
	private function rule_reads_calendar(): void
	{
		$this->add_filter(
			'mhmrentiva_min_rental_days',
			static function (int $min): int {
				PricingCalendar::current();
				return $min;
			},
			10,
			1
		);
	}

	private function add_filter(string $hook, callable $callback, int $priority, int $args): void
	{
		add_filter($hook, $callback, $priority, $args);
		$this->filters[] = array( $hook, $callback, $priority );
	}

	/**
	 * START TRANSACTION / COMMIT neutralised for one callback, so Locker::withLock()
	 * leaves the test's own transaction alone (AdminMinDaysTest's approach).
	 *
	 * @template T
	 * @param callable(): T $run
	 * @return T
	 */
	private function without_transactions(callable $run)
	{
		$neutral = static function ($query) {
			return preg_match('/^\s*(START TRANSACTION|COMMIT)\b/i', (string) $query) ? 'SELECT 1' : $query;
		};
		add_filter('query', $neutral);
		try {
			return $run();
		} finally {
			remove_filter('query', $neutral);
		}
	}

	private function date(int $days_ahead): string
	{
		return gmdate('Y-m-d', (int) strtotime('+' . $days_ahead . ' days'));
	}

	private function booking_count(): int
	{
		return count(get_posts(array(
			'post_type'   => 'mhmrentiva_booking',
			'post_status' => 'any',
			'numberposts' => -1,
			'fields'      => 'ids',
		)));
	}

	/**
	 * @param array<string, mixed> $post
	 * @return array<string, mixed>
	 */
	private function ajax(string $action, array $post): array
	{
		$_POST    = $post + array( 'action' => $action );
		$_REQUEST = $_POST;

		$ob_level             = ob_get_level();
		$this->_last_response = '';
		try {
			$this->_handleAjax($action);
		} catch (\WPAjaxDieContinueException | \WPAjaxDieStopException $e) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The payload is what is under test.
			unset($e);
		} finally {
			while (ob_get_level() > $ob_level) {
				ob_end_clean();
			}
			while (ob_get_level() < $ob_level) {
				ob_start();
			}
		}

		$raw    = (string) $this->_last_response;
		$second = strpos($raw, '{"success"', 1);
		$decoded = json_decode(false !== $second ? substr($raw, 0, $second) : $raw, true);

		return is_array($decoded) ? $decoded : array();
	}

	/**
	 * @param array<string, string> $extra
	 * @return array<string, mixed>
	 */
	private function form_post(array $extra = array()): array
	{
		return array_merge(
			array(
				'nonce'               => wp_create_nonce('mhmrentiva_booking_form_nonce'),
				'vehicle_id'          => (string) $this->vehicle_id,
				'pickup_date'         => $this->date(10),
				'pickup_time'         => '10:00',
				'dropoff_date'        => $this->date(12),
				'dropoff_time'        => '10:00',
				'addons'              => array(),
				'payment_type'        => 'full',
				'customer_first_name' => 'Jane',
				'customer_last_name'  => 'Doe',
				'customer_email'      => 'jane@example.com',
				'customer_phone'      => '5551112233',
			),
			$extra
		);
	}

	/**
	 * @param array<string, string> $extra
	 * @return array<string, mixed>
	 */
	private function manual_post(array $extra = array()): array
	{
		return array_merge(
			array(
				'nonce'        => wp_create_nonce('mhmrentiva_manual_booking_nonce'),
				'vehicle_id'   => (string) $this->vehicle_id,
				'pickup_date'  => '2027-10-10',
				'pickup_time'  => '10:00',
				'dropoff_date' => '2027-10-13',
				'dropoff_time' => '10:00',
				'payment_type' => 'full',
				'status'       => 'confirmed',
			),
			$extra
		);
	}

	private function admin(): void
	{
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));
	}

	private function rest(string $route, int $vehicle_id): \WP_REST_Response
	{
		$request = new \WP_REST_Request('GET', '/mhm-rentiva/v1/' . $route);
		$request->set_param('vehicle_id', $vehicle_id);
		$request->set_param('pickup_date', $this->date(20));
		$request->set_param('pickup_time', '10:00');
		$request->set_param('dropoff_date', $this->date(22));
		$request->set_param('dropoff_time', '10:00');

		return 'availability' === $route ? Availability::check($request) : Availability::check_with_alternatives($request);
	}

	/**
	 * A stored rental of $this->vehicle_id, priced at 100 a day.
	 */
	private function stored_booking(string $pickup, string $dropoff): int
	{
		$range = Util::parse_datetimes($pickup, '10:00', $dropoff, '10:00');

		return (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_booking',
			'post_status' => 'publish',
			'meta_input'  => array(
				'_mhmrentiva_vehicle_id'       => $this->vehicle_id,
				'_mhmrentiva_status'           => 'confirmed',
				'_mhmrentiva_payment_type'     => 'full',
				'_mhmrentiva_payment_status'   => 'pending',
				'_mhmrentiva_pickup_date'      => $pickup,
				'_mhmrentiva_dropoff_date'     => $dropoff,
				'_mhmrentiva_start_time'       => '10:00',
				'_mhmrentiva_end_time'         => '10:00',
				'_mhmrentiva_pickup_time'      => '10:00',
				'_mhmrentiva_dropoff_time'     => '10:00',
				'_mhmrentiva_start_ts'         => $range['start_ts'],
				'_mhmrentiva_end_ts'           => $range['end_ts'],
				'_mhmrentiva_total_price'      => '400',
				'_mhmrentiva_deposit_amount'   => '400',
				'_mhmrentiva_remaining_amount' => '0',
			),
		));
	}

	// ------------------------------------------------------- no fallback

	public function test_no_default_price_fallback_on_read_error(): void
	{
		$this->corrupt_calendar();

		foreach (array(
			'quote_for_days' => fn() => RentalPricing::quote_for_days($this->vehicle_id, 3, (int) strtotime('+10 days')),
			'deposit'        => fn() => DepositCalculator::calculate_booking_deposit($this->vehicle_id, 3, 'full', array(), (int) strtotime('+10 days')),
			'total_price'    => fn() => Util::total_price($this->vehicle_id, 3),
		) as $name => $price) {
			try {
				$value = $price();
				$this->fail($name . ' gave a price on an unreadable calendar: ' . wp_json_encode($value));
			} catch (PricingUnavailable $e) {
				$this->assertSame('corrupt', $e->getMessage(), $name);
			}
		}
	}

	public function test_read_error_is_logged_once_per_entry_point(): void
	{
		$this->corrupt_calendar();
		$card = array(
			'id'    => $this->vehicle_id,
			'title' => 'Unreadable Sedan',
		);

		RvsCardView::from_vehicle($card, array(), array( 'pickup_date' => $this->date(10), 'return_date' => $this->date(12) ));
		RvsCardView::from_vehicle($card, array(), array( 'pickup_date' => $this->date(10), 'return_date' => $this->date(12) ));

		$this->assertSame(2, PricingUnavailable::reported_count(), 'Both renders were refused.');
		$this->assertSame(array( 'vehicle_card' ), PricingUnavailable::logged_entries(), 'One log line for the entry point.');
	}

	/**
	 * Review fix: a broken calendar stays broken and the HTML cache is
	 * bypassed, so the plugin-log post (a database write) is capped at one per
	 * entry point per 15 minutes, across requests.
	 */
	public function test_log_post_is_throttled_per_entry_point_across_requests(): void
	{
		$this->corrupt_calendar();
		$card   = array(
			'id'    => $this->vehicle_id,
			'title' => 'Unreadable Sedan',
		);
		$before = $this->pricing_log_posts();

		// Two requests inside the window.
		RvsCardView::from_vehicle($card, array(), array());
		PricingUnavailable::reset_request_state();
		RvsCardView::from_vehicle($card, array(), array());

		$this->assertSame($before + 1, $this->pricing_log_posts(), 'One post in the window.');
		$this->assertNotFalse(get_transient(PricingUnavailable::LOG_THROTTLE_PREFIX . 'vehicle_card'));

		// Another entry point has its own window.
		PricingUnavailable::reset_request_state();
		CalendarView::vehicle_card($this->vehicle_id);
		$this->assertSame($before + 2, $this->pricing_log_posts(), 'calendar_view logs on its own.');
		delete_transient(PricingUnavailable::LOG_THROTTLE_PREFIX . 'calendar_view');

		// The window ends (transient expired): one more post.
		delete_transient(PricingUnavailable::LOG_THROTTLE_PREFIX . 'vehicle_card');
		PricingUnavailable::reset_request_state();
		RvsCardView::from_vehicle($card, array(), array());

		$this->assertSame($before + 3, $this->pricing_log_posts());
		$this->assertSame(1, PricingUnavailable::reported_count(), 'The refusal is counted whatever the throttle.');
	}

	// ----------------------------------------------- customer entry points

	public function test_booking_form_quote_answers_with_customer_message(): void
	{
		BookingForm::register();
		$this->corrupt_calendar();

		$response = $this->ajax('mhmrentiva_calculate_price', $this->form_post());

		$this->assertFalse($response['success'] ?? true, (string) $this->_last_response);
		$this->assertSame(PricingUnavailable::customer_message(), $response['data']['message'] ?? null);
		$this->assertArrayNotHasKey('total_price', (array) ( $response['data'] ?? array() ));
		$this->assertContains('booking_form_quote', PricingUnavailable::logged_entries());
	}

	public function test_booking_form_submit_creates_no_cart_line(): void
	{
		$this->require_woocommerce();
		$this->ensure_booking_product('100');
		wc_load_cart();
		WC()->cart->empty_cart();
		BookingForm::register();
		$this->corrupt_calendar();
		$before = $this->booking_count();

		$response = $this->ajax('mhmrentiva_booking_form', $this->form_post());

		$this->assertFalse($response['success'] ?? true, (string) $this->_last_response);
		$this->assertSame(PricingUnavailable::customer_message(), $response['data']['message'] ?? null);
		$this->assertTrue(WC()->cart->is_empty(), 'No cart line.');
		$this->assertSame($before, $this->booking_count(), 'No booking.');
	}

	public function test_booking_form_rule_read_error_answers_with_customer_message(): void
	{
		BookingForm::register();
		$this->rule_reads_calendar();
		$this->corrupt_calendar();

		$response = $this->ajax('mhmrentiva_check_availability', $this->form_post());

		$this->assertFalse($response['success'] ?? true, (string) $this->_last_response);
		$this->assertSame(PricingUnavailable::customer_message(), $response['data']['message'] ?? null);
	}

	public function test_card_shows_message_instead_of_price_and_no_booking(): void
	{
		$this->corrupt_calendar();
		$card = array(
			'id'    => $this->vehicle_id,
			'title' => 'Unreadable Sedan',
		);

		foreach (array( array(), array( 'pickup_date' => $this->date(10), 'return_date' => $this->date(12) ) ) as $dates) {
			$view = RvsCardView::from_vehicle($card, array(), $dates);

			$this->assertFalse($view['price']['has_price'], wp_json_encode($dates));
			$this->assertTrue($view['price']['unavailable']);
			$this->assertSame(esc_html(PricingUnavailable::customer_message()), $view['price']['primary_html']);
			$this->assertTrue($view['booking']['disabled'], 'No "Book" without a price.');
		}
	}

	public function test_card_template_disables_book_button(): void
	{
		$this->corrupt_calendar();
		$html = (string) \MHMRentiva\Admin\Core\Utilities\Templates::render(
			'partials/rvs-vehicle-card',
			array(
				'vehicle' => array(
					'id'           => $this->vehicle_id,
					'title'        => 'Unreadable Sedan',
					'availability' => array( 'is_available' => true ),
					'booking_url'  => 'http://example.org/rezervasyon/',
				),
				'atts'    => array(),
				'dates'   => array( 'pickup_date' => $this->date(10), 'return_date' => $this->date(12) ),
			),
			true
		);

		$this->assertStringContainsString(esc_html(PricingUnavailable::customer_message()), $html);
		$this->assertDoesNotMatchRegularExpression('/<a[^>]*data-testid="vehicle-book-btn"/', $html, 'No booking link.');
		$this->assertMatchesRegularExpression('/<button[^>]*data-testid="vehicle-book-btn"[^>]*disabled/', $html);
	}

	public function test_unpriced_shortcode_render_is_not_cached(): void
	{
		update_post_meta($this->vehicle_id, \MHMRentiva\Admin\Core\MetaKeys::VEHICLE_FEATURED, '1');
		$this->add_filter('mhmrentiva_shortcode_html_cache_enabled', '__return_true', 999, 0);
		$this->corrupt_calendar();

		$unpriced = do_shortcode('[rentiva_featured_vehicles]');

		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		PricingCalendar::reset_request_state();
		$priced = do_shortcode('[rentiva_featured_vehicles]');

		$message = esc_html(PricingUnavailable::customer_message());
		$this->assertStringContainsString($message, $unpriced);
		$this->assertStringNotContainsString($message, $priced, 'The unpriced render was not served from the HTML cache.');
		$this->assertMatchesRegularExpression('/<a[^>]*data-testid="vehicle-book-btn"/', $priced);
	}

	public function test_comparison_shows_message_and_no_select(): void
	{
		$other = $this->vehicle('Second Sedan');
		$this->corrupt_calendar();

		$html = do_shortcode('[rentiva_vehicle_comparison vehicle_ids="' . $this->vehicle_id . ',' . $other . '"]');

		$this->assertSame(2, substr_count($html, esc_html(PricingUnavailable::customer_message())), $html);
		$this->assertStringNotContainsString('rvs-compare__select', $html, 'No "Select" without a price.');
	}

	public function test_vehicle_details_booking_card_refuses_without_price(): void
	{
		$this->corrupt_calendar();
		$window = VehicleDetailsView::window(array( 'pickup_date' => $this->date(10), 'return_date' => $this->date(12) ));

		$booking = VehicleDetailsView::booking($this->vehicle_id, array(), $window);

		$this->assertFalse($booking['priced']);
		$this->assertFalse($booking['available'], '"Continue" is disabled.');
		$this->assertFalse($booking['taken']);
		$this->assertSame(PricingUnavailable::customer_message(), $booking['message']);
		$this->assertSame('price_unavailable', $booking['code']);
		$this->assertSame(array(), $booking['breakdown']['rows'], 'No breakdown, no default amount.');
		$this->assertSame(esc_html(PricingUnavailable::customer_message()), VehicleDetailsView::daily_price_html($this->vehicle_id));
	}

	public function test_calendar_view_shows_message_and_refuses_quote(): void
	{
		$this->corrupt_calendar();

		$card  = CalendarView::vehicle_card($this->vehicle_id);
		$quote = CalendarView::quote($this->vehicle_id, $this->date(10), $this->date(12));

		$this->assertSame(esc_html(PricingUnavailable::customer_message()), $card['price_html']);
		$this->assertFalse($quote['priced']);
		$this->assertFalse($quote['available']);
		$this->assertSame(PricingUnavailable::customer_message(), $quote['message']);
	}

	// ---------------------------------------------- availability (D14 2)

	public function test_availability_check_survives_unreadable_calendar(): void
	{
		$this->failing_read();

		$response = $this->rest('availability', $this->vehicle_id);
		$data     = $response->get_data();

		$this->assertSame(200, $response->get_status(), wp_json_encode($data));
		$this->assertTrue($data['ok']);
		$this->assertSame('ok', $data['code']);
		$this->assertArrayNotHasKey('price_per_day', $data);
		$this->assertArrayNotHasKey('total_price', $data);
		$this->assertTrue($data['price_unavailable']);
		$this->assertSame(PricingUnavailable::customer_message(), $data['message']);
		$this->assertSame(2, $data['days'], 'The availability answer is kept.');
	}

	public function test_unpriced_availability_is_not_cached(): void
	{
		$this->corrupt_calendar();
		Util::check_availability($this->vehicle_id, $this->date(20), '10:00', $this->date(22), '10:00');

		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		PricingCalendar::reset_request_state();
		$result = Util::check_availability($this->vehicle_id, $this->date(20), '10:00', $this->date(22), '10:00');

		$this->assertTrue($result['ok']);
		$this->assertArrayNotHasKey('price_unavailable', $result, 'The unpriced answer was not served from the cache.');
		$this->assertEqualsWithDelta(200.0, (float) $result['total_price'], 0.001);
	}

	public function test_with_alternatives_hides_prices_on_read_error(): void
	{
		$other = $this->vehicle('Free Hatchback');
		// The requested car is booked on the window: alternatives are offered.
		$range = Util::parse_datetimes($this->date(20), '10:00', $this->date(22), '10:00');
		self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_booking',
			'post_status' => 'publish',
			'meta_input'  => array(
				'_mhmrentiva_vehicle_id'   => $this->vehicle_id,
				'_mhmrentiva_status'       => 'confirmed',
				'_mhmrentiva_pickup_date'  => $this->date(20),
				'_mhmrentiva_dropoff_date' => $this->date(22),
				'_mhmrentiva_start_time'   => '10:00',
				'_mhmrentiva_end_time'     => '10:00',
				'_mhmrentiva_start_ts'     => $range['start_ts'],
				'_mhmrentiva_end_ts'       => $range['end_ts'],
			),
		));
		\MHMRentiva\Admin\Booking\Helpers\Cache::invalidateVehicle($this->vehicle_id);
		$this->corrupt_calendar();

		$taken = $this->rest('availability/with-alternatives', $this->vehicle_id)->get_data();
		$free  = $this->rest('availability/with-alternatives', $other);

		$this->assertFalse($taken['ok']);
		$this->assertSame('unavailable_with_alternatives', $taken['code'], wp_json_encode($taken));
		$this->assertTrue($taken['price_unavailable']);
		$this->assertNotEmpty($taken['alternatives']);
		foreach ($taken['alternatives'] as $alternative) {
			$this->assertArrayNotHasKey('total_price', $alternative);
			$this->assertTrue($alternative['price_unavailable']);
		}

		$this->assertSame(200, $free->get_status());
		$free = $free->get_data();
		$this->assertTrue($free['ok']);
		$this->assertArrayNotHasKey('total_price', $free);
		$this->assertArrayNotHasKey('price_per_day', $free);
		$this->assertTrue($free['price_unavailable']);
		$this->assertSame(PricingUnavailable::customer_message(), $free['message']);
	}

	// -------------------------------------------------- admin entry points

	public function test_manual_booking_quote_refused_with_admin_message(): void
	{
		ManualBookingMetaBox::register();
		$this->admin();
		$this->corrupt_calendar();

		$response = $this->ajax('mhmrentiva_calculate_manual_booking', $this->manual_post());

		$this->assertFalse($response['success'] ?? true, (string) $this->_last_response);
		$this->assertSame('pricing_unavailable', $response['data']['code'] ?? null);
		$this->assertSame(PricingUnavailable::admin_message(), $response['data']['message'] ?? null);
		$this->assertContains('manual_booking_quote', PricingUnavailable::logged_entries());
	}

	public function test_manual_booking_quote_rule_read_error_refused(): void
	{
		ManualBookingMetaBox::register();
		$this->admin();
		$this->rule_reads_calendar();
		$this->corrupt_calendar();

		$response = $this->ajax('mhmrentiva_calculate_manual_booking', $this->manual_post());

		$this->assertFalse($response['success'] ?? true, (string) $this->_last_response);
		$this->assertSame('pricing_unavailable', $response['data']['code'] ?? null);
	}

	public function test_manual_booking_create_writes_nothing(): void
	{
		// The request names a new customer; on a network that needs this switch.
		$this->allow_site_admins_to_create_users();
		ManualBookingMetaBox::register();
		$this->admin();
		$this->corrupt_calendar();
		$users_before    = count(get_users(array( 'fields' => 'ID' )));
		$bookings_before = $this->booking_count();

		$response = $this->without_transactions(fn() => $this->ajax(
			'mhmrentiva_create_manual_booking',
			$this->manual_post(array(
				'customer_id'             => 'new_customer',
				'new_customer_first_name' => 'Nora',
				'new_customer_last_name'  => 'New',
				'new_customer_email'      => 'nora.new@example.com',
				'new_customer_phone'      => '5550001122',
			))
		));

		$this->assertFalse($response['success'] ?? true, (string) $this->_last_response);
		$this->assertSame('pricing_unavailable', $response['data']['code'] ?? null);
		$this->assertSame($bookings_before, $this->booking_count(), 'No booking.');
		$this->assertSame($users_before, count(get_users(array( 'fields' => 'ID' ))), 'No customer account either.');
	}

	public function test_booking_edit_keeps_price_inputs_and_tells_admin(): void
	{
		$this->admin();
		$booking_id = $this->stored_booking('2027-03-10', '2027-03-14');
		$this->rule_reads_calendar();
		$this->corrupt_calendar();

		$_POST = array(
			'_wpnonce'                      => wp_create_nonce('update-post_' . $booking_id),
			'mhmrentiva_edit_vehicle_id'    => (string) $this->vehicle_id,
			'mhmrentiva_edit_pickup_date'   => '2027-03-10',
			'mhmrentiva_edit_pickup_time'   => '10:00',
			'mhmrentiva_edit_dropoff_date'  => '2027-03-12',
			'mhmrentiva_edit_dropoff_time'  => '10:00',
			'mhmrentiva_edit_status'        => 'confirmed',
			'mhmrentiva_edit_special_notes' => 'Desk note',
		);
		$this->without_transactions(static function () use ($booking_id): void {
			BookingEditMetaBox::save_booking_details($booking_id);
			BookingMeta::save_meta($booking_id, get_post($booking_id));
		});

		$this->assertSame('2027-03-14', get_post_meta($booking_id, '_mhmrentiva_dropoff_date', true), 'The dates stay.');
		$this->assertSame('400', (string) get_post_meta($booking_id, '_mhmrentiva_total_price', true), 'The total stays.');
		$this->assertSame('Desk note', get_post_meta($booking_id, '_mhmrentiva_special_notes', true), 'The rest of the Update is saved.');
		$this->assertStringContainsString('pricing calendar cannot be read', BookingEditNotice::peek($booking_id));
		$this->assertContains('booking_edit', PricingUnavailable::logged_entries());
	}

	public function test_edit_rule_read_error_refuses_the_edit(): void
	{
		$this->admin();
		$booking_id = $this->stored_booking('2027-03-10', '2027-03-14');
		$this->rule_reads_calendar();
		$this->corrupt_calendar();

		$allowed = $this->without_transactions(fn() => BookingMeta::guard_edit_availability($booking_id, $this->vehicle_id, '2027-03-10', '10:00', '2027-03-12', '10:00', 'confirmed'));

		$this->assertFalse($allowed, 'A rule that cannot be read does not let the move through.');
		$this->assertSame('pricing_unavailable', get_transient('mhmrentiva_booking_notice_' . get_current_user_id()));
	}

	public function test_recalculation_writes_nothing_and_tells_admin(): void
	{
		$this->admin();
		$booking_id = $this->stored_booking('2027-03-10', '2027-03-14');
		update_post_meta($booking_id, '_mhmrentiva_rental_days', '4');
		$this->corrupt_calendar();

		BookingMeta::recalculate_booking_costs($booking_id, '2027-03-10', '2027-03-12');

		$this->assertSame('400', (string) get_post_meta($booking_id, '_mhmrentiva_total_price', true));
		$this->assertSame('4', (string) get_post_meta($booking_id, '_mhmrentiva_rental_days', true));
		$this->assertSame('400', (string) get_post_meta($booking_id, '_mhmrentiva_deposit_amount', true));
		$this->assertStringContainsString('total was not recalculated', BookingEditNotice::peek($booking_id));
		$this->assertContains('booking_recalculation', PricingUnavailable::logged_entries());
	}

	// ------------------------------------------------------ paid (D14 3)

	public function test_paid_order_creates_booking_when_calendar_unreadable(): void
	{
		$this->require_woocommerce();
		$product = $this->ensure_booking_product('200');
		$data    = array(
			'vehicle_id'          => $this->vehicle_id,
			'pickup_date'         => $this->date(10),
			'pickup_time'         => '10:00',
			'dropoff_date'        => $this->date(12),
			'dropoff_time'        => '10:00',
			'guests'              => 1,
			'customer_user_id'    => 0,
			'customer_name'       => 'Jane Customer',
			'customer_first_name' => 'Jane',
			'customer_last_name'  => 'Customer',
			'customer_email'      => 'jane@example.com',
			'customer_phone'      => '5551234567',
			'payment_type'        => 'full',
			'deposit_amount'      => 200.0,
			'remaining_amount'    => 0,
			'payment_display'     => 'Full Payment',
			'total_price'         => 200.0,
			'rental_days'         => 2,
			'selected_addons'     => array(),
		);
		$order = wc_create_order();
		$item  = new \WC_Order_Item_Product();
		$item->set_product($product);
		$item->set_quantity(1);
		$item->set_subtotal(200.0);
		$item->set_total(200.0);
		$item->add_meta_data('_mhmrentiva_booking_data', $data);
		$item->add_meta_data('_mhmrentiva_booking_pending', true);
		$item->add_meta_data('_mhmrentiva_booking_price', 200.0);
		$item->add_meta_data('_mhmrentiva_rules_validated', '{"min_days":1}');
		$order->add_item($item);
		$order->calculate_totals();
		$order->save();

		$this->rule_reads_calendar();
		$this->corrupt_calendar();

		$this->without_transactions(static function () use ($order): void {
			WooCommerceBridge::create_booking_from_order($order->get_id());
		});

		$booking_id = (int) wc_get_order($order->get_id())->get_meta('_mhmrentiva_booking_id');
		$this->assertGreaterThan(0, $booking_id, 'A paid booking is made whatever the calendar says.');
		$this->assertEqualsWithDelta(200.0, (float) get_post_meta($booking_id, '_mhmrentiva_total_price', true), 0.001, 'The paid amount, not a recomputed one.');
		$notes = array_filter(
			(array) get_post_meta($booking_id, '_mhmrentiva_booking_history', true),
			static fn($entry): bool => is_array($entry) && 'rule_changed' === ( $entry['type'] ?? '' )
		);
		$this->assertCount(1, $notes, 'Staff are told the rule could not be read.');
	}
}
