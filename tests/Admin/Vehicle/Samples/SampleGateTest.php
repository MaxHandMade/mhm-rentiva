<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Vehicle\Samples;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use MHMRentiva\Admin\Booking\Helpers\Util;
use MHMRentiva\Admin\Frontend\Shortcodes\AvailabilityCalendar;
use MHMRentiva\Admin\Frontend\Shortcodes\BookingForm;
use MHMRentiva\Admin\Frontend\Shortcodes\CalendarView;
use MHMRentiva\Admin\Frontend\Shortcodes\Card\RvsCardView;
use MHMRentiva\Admin\Frontend\Shortcodes\ComparisonView;
use MHMRentiva\Admin\Frontend\Shortcodes\VehicleDetails;
use MHMRentiva\Admin\Frontend\Shortcodes\VehiclesList;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Admin\Services\CompareService;
use MHMRentiva\Admin\Vehicle\Samples\SampleGate;
use MHMRentiva\Admin\Vehicle\Samples\SampleVehicles;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use ReflectionMethod;
use WP_Ajax_UnitTestCase;

/**
 * A sample vehicle is on show, not for rent: only an administrator, who tries
 * the site out, can book one. Refused everywhere before payment and never
 * after it, where a refusal would cancel an order somebody paid.
 *
 * @covers \MHMRentiva\Admin\Vehicle\Samples\SampleGate
 */
final class SampleGateTest extends WP_Ajax_UnitTestCase
{
	use WooCommerceFixtures;

	private const MESSAGE = 'This is a sample vehicle and cannot be rented.';

	private int $sample;
	private int $own;
	private int $admin;

	/** @var string */
	protected $_last_response;

	/** @var callable */
	private $no_transactions;

	public function setUp(): void
	{
		parent::setUp();

		// The vehicle's lock commits, which would leave this test's vehicles
		// behind for the next one.
		$this->no_transactions = static function ($query) {
			return in_array(strtoupper(trim( (string) $query)), array( 'START TRANSACTION', 'COMMIT', 'ROLLBACK' ), true) ? 'SELECT 1' : $query;
		};
		add_filter('query', $this->no_transactions);

		BookingForm::register();
		VehicleDetails::register();
		AvailabilityCalendar::register();
		add_action('woocommerce_store_api_checkout_order_processed', array( WooCommerceBridge::class, 'store_api_order_processed' ), 10, 1);
		add_action('woocommerce_checkout_order_processed', array( WooCommerceBridge::class, 'create_booking_from_order' ), 10, 3);

		$this->own    = $this->vehicle('Fiat Egea');
		$this->sample = $this->vehicle('Sample Tucson');
		update_post_meta($this->sample, SampleVehicles::META, 'tucson');

		$this->admin = (int) self::factory()->user->create(array( 'role' => 'administrator' ));
		wp_set_current_user(0);
	}

	public function tearDown(): void
	{
		remove_action('woocommerce_store_api_checkout_order_processed', array( WooCommerceBridge::class, 'store_api_order_processed' ), 10);
		remove_action('woocommerce_checkout_order_processed', array( WooCommerceBridge::class, 'create_booking_from_order' ), 10);
		if (function_exists('WC') && isset(WC()->cart)) {
			WC()->cart->empty_cart();
		}
		if (function_exists('wc_clear_notices')) {
			wc_clear_notices();
		}
		wp_set_current_user(0);
		// Before the parent's own ROLLBACK, which must reach the database.
		remove_filter('query', $this->no_transactions);
		parent::tearDown();
	}

	// ---- The rule -----------------------------------------------------------

	public function test_precheck_refuses_visitor_with_code_sample_vehicle(): void
	{
		$refused = $this->check($this->sample);

		$this->assertFalse($refused['ok']);
		$this->assertSame('sample_vehicle', $refused['code']);
		$this->assertSame(self::MESSAGE, $refused['message']);
		$this->assertTrue($this->check($this->own)['ok'], 'Positive control: the owner\'s vehicle is for rent.');
	}

	public function test_admin_passes_precheck(): void
	{
		wp_set_current_user($this->admin);
		$this->assertTrue($this->check($this->sample)['ok']);

		// The answer the administrator got is cached for the window; a visitor does not get it.
		wp_set_current_user(0);
		$this->assertSame('sample_vehicle', $this->check($this->sample)['code']);
	}

	/**
	 * @dataProvider roles_that_do_not_run_the_site
	 */
	public function test_customer_and_shop_manager_are_refused(string $role): void
	{
		if (null === get_role($role)) {
			add_role($role, $role, array( 'read' => true, 'manage_woocommerce' => 'shop_manager' === $role ));
		}
		wp_set_current_user( (int) self::factory()->user->create(array( 'role' => $role )));

		$this->assertTrue(SampleGate::refuses($this->sample));
		$this->assertFalse(SampleGate::refuses($this->own));
		$this->assertSame('sample_vehicle', $this->check($this->sample)['code']);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public function roles_that_do_not_run_the_site(): array
	{
		return array(
			'customer'     => array( 'customer' ),
			'shop manager' => array( 'shop_manager' ),
		);
	}

	public function test_the_form_check_says_why_instead_of_suggesting_other_dates(): void
	{
		$result = Util::check_availability_with_alternatives($this->sample, $this->date(10), '10:00', $this->date(12), '10:00');

		$this->assertSame('sample_vehicle', $result['code']);
		$this->assertSame(self::MESSAGE, $result['message']);
		$this->assertArrayNotHasKey('alternatives', $result);
	}

	public function test_deleting_the_theme_changes_nothing(): void
	{
		// No theme code is loaded here at all: the mark alone decides, and without it the vehicle is an ordinary one.
		$this->assertTrue(SampleGate::refuses($this->sample));
		delete_post_meta($this->sample, SampleVehicles::META);
		$this->assertFalse(SampleGate::refuses($this->sample));
		$this->assertTrue($this->check($this->sample)['ok']);
	}

	// ---- The booking form -----------------------------------------------------

	public function test_booking_form_submit_and_price_quote_refuse_visitor(): void
	{
		foreach (array( 'mhmrentiva_booking_form', 'mhmrentiva_calculate_price', 'mhmrentiva_check_availability' ) as $action) {
			$refused = $this->dispatch($action, 'mhmrentiva_booking_form_nonce', $this->sample);
			$this->assertFalse($refused['success'], $action);
			$this->assertSame(self::MESSAGE, $refused['data']['message'], $action);

			$allowed = $this->dispatch($action, 'mhmrentiva_booking_form_nonce', $this->own);
			$this->assertTrue($allowed['success'], $action . ' ' . wp_json_encode($allowed));
		}
	}

	public function test_booking_form_submit_and_price_quote_serve_the_administrator(): void
	{
		wp_set_current_user($this->admin);

		foreach (array( 'mhmrentiva_booking_form', 'mhmrentiva_calculate_price', 'mhmrentiva_check_availability' ) as $action) {
			$answer = $this->dispatch($action, 'mhmrentiva_booking_form_nonce', $this->sample);
			$this->assertTrue($answer['success'], $action . ' ' . wp_json_encode($answer));
		}
	}

	public function test_booking_form_does_not_offer_or_preselect_samples_to_visitor(): void
	{
		$offered  = new ReflectionMethod(BookingForm::class, 'get_available_vehicles');
		$selected = new ReflectionMethod(BookingForm::class, 'prepare_selected_vehicle');

		$ids = wp_list_pluck($offered->invoke(null), 'id');
		$this->assertContains($this->own, $ids);
		$this->assertNotContains($this->sample, $ids);
		$this->assertNull($selected->invoke(null, $this->sample));
		$this->assertIsArray($selected->invoke(null, $this->own));

		wp_set_current_user($this->admin);
		$this->assertContains($this->sample, wp_list_pluck($offered->invoke(null), 'id'));
		$this->assertIsArray($selected->invoke(null, $this->sample));
	}

	public function test_samples_are_not_offered_as_alternatives_to_visitor(): void
	{
		$this->assertNotContains($this->sample, $this->alternatives());

		wp_set_current_user($this->admin);
		$this->assertContains($this->sample, $this->alternatives());
	}

	public function test_a_fleet_of_samples_does_not_crowd_the_owners_vehicles_out_of_the_suggestions(): void
	{
		// The suggestions look at the 20 newest vehicles.
		for ($i = 0; $i < 20; $i++) {
			update_post_meta($this->vehicle('Sample ' . $i), SampleVehicles::META, 's' . $i);
		}
		$second = $this->vehicle('Renault Clio', '2020-01-01 00:00:00');

		$this->assertSame(array( $second ), $this->alternatives());
	}

	// ---- Cart, checkout, order ------------------------------------------------

	public function test_cart_does_not_take_a_sample_from_visitor(): void
	{
		$this->open_cart();

		$this->assertFalse(WooCommerceBridge::add_booking_data_to_cart($this->snapshot($this->sample), 100.0));
		$this->assertSame(array( self::MESSAGE ), $this->error_notices());
		$this->assertCount(0, WC()->cart->get_cart());
	}

	/**
	 * A line put in the cart while it was allowed (an administrator who logged
	 * out, a vehicle marked meanwhile) is refused at every later stop.
	 *
	 * @dataProvider kinds_of_line
	 * @param array<string, mixed> $kind
	 */
	public function test_cart_checkout_and_store_api_refuse_visitor(array $kind): void
	{
		$this->open_cart();
		$this->fill_cart_as_admin($kind);

		$errors = new \WP_Error();
		WooCommerceBridge::store_api_cart_errors($errors, WC()->cart);
		$this->assertSame(array( self::MESSAGE ), $errors->get_error_messages());

		WooCommerceBridge::validate_checkout_availability();
		$this->assertSame(array( self::MESSAGE ), $this->error_notices());
		$this->assertCount(1, WC()->cart->get_cart(), 'The checkout only stops; the cart page removes.');

		wc_clear_notices();
		WooCommerceBridge::validate_cart_availability();
		$this->assertSame(array( self::MESSAGE ), $this->error_notices());
		$this->assertCount(0, WC()->cart->get_cart());
	}

	/**
	 * @return array<string, array{array<string, mixed>}>
	 */
	public function kinds_of_line(): array
	{
		return array(
			'rental'                       => array( array() ),
			'transfer, by type'            => array( array( 'booking_type' => 'transfer' ) ),
			'transfer, by its origin only' => array( array( 'transfer_origin_id' => 7 ) ),
		);
	}

	public function test_cart_and_checkout_let_the_administrator_through(): void
	{
		$this->open_cart();
		$this->fill_cart_as_admin();
		wp_set_current_user($this->admin);

		WooCommerceBridge::validate_checkout_availability();
		WooCommerceBridge::validate_cart_availability();

		$this->assertSame(array(), $this->error_notices());
		$this->assertCount(1, WC()->cart->get_cart());
	}

	/**
	 * @dataProvider order_stops
	 * @param array<string, mixed> $kind
	 */
	public function test_order_is_halted_before_payment_for_visitor(string $hook, array $kind): void
	{
		$order = $this->order($kind);

		try {
			$this->place($hook, $order);
			$this->fail('The request must stop before the gateway.');
		} catch (RouteException $e) {
			$this->assertSame(self::MESSAGE, $e->getMessage());
		}

		$order = wc_get_order($order->get_id());
		$this->assertSame('pending', $order->get_status());
		$this->assertSame('', $order->get_meta('_mhmrentiva_booking_id'));
		$this->assertSame(array(), $this->bookings());
	}

	/**
	 * @return array<string, array{string, array<string, mixed>}>
	 */
	public function order_stops(): array
	{
		return array(
			'classic checkout'           => array( 'woocommerce_checkout_order_processed', array() ),
			'Store API'                  => array( 'woocommerce_store_api_checkout_order_processed', array() ),
			'classic checkout, transfer' => array( 'woocommerce_checkout_order_processed', array( 'booking_type' => 'transfer' ) ),
			'Store API, transfer'        => array( 'woocommerce_store_api_checkout_order_processed', array( 'booking_type' => 'transfer' ) ),
		);
	}

	public function test_administrators_order_is_booked(): void
	{
		wp_set_current_user($this->admin);
		$order = $this->order();

		$this->place('woocommerce_checkout_order_processed', $order);

		$this->assertCount(1, $this->bookings());
		$this->assertGreaterThan(0, (int) wc_get_order($order->get_id())->get_meta('_mhmrentiva_booking_id'));
	}

	/**
	 * After payment nobody is asked: the thank-you page may be opened without
	 * a session, and a refusal there would cancel an order that was paid.
	 *
	 * @dataProvider kinds_of_line
	 * @param array<string, mixed> $kind
	 */
	public function test_paid_order_without_session_is_not_cancelled(array $kind): void
	{
		$order = $this->order($kind);
		$order->update_status('processing');
		$this->assertSame(0, get_current_user_id());

		WooCommerceBridge::create_booking_from_order_fallback($order->get_id());

		$this->assertCount(1, $this->bookings());
		$this->assertSame('processing', wc_get_order($order->get_id())->get_status());
	}

	/**
	 * What a sample delete can meet: a visitor cannot make a booking between
	 * its last look and the delete, and an order placed before is seen.
	 */
	public function test_a_paid_order_line_of_either_kind_holds_the_sample_back(): void
	{
		$this->order(array( 'booking_type' => 'transfer', 'transfer_origin_id' => 7 ))->update_status('processing');

		$groups = SampleVehicles::groups();

		$this->assertSame(array( $this->sample ), wp_list_pluck($groups['booked'], 'id'));
		$this->assertSame(1, $groups['booked'][0]['orders']);
	}

	// ---- What a visitor sees --------------------------------------------------

	public function test_vehicle_page_shows_sample_note_instead_of_booking_card_to_visitor(): void
	{
		$html = $this->page($this->sample);

		$this->assertStringContainsString(self::MESSAGE, $html);
		$this->assertStringContainsString('Sample Tucson', $html);
		$this->assertStringNotContainsString('data-rvs-vd-window', $html);
		$this->assertStringNotContainsString('data-rvs-vd-continue', $html);
		$this->assertStringNotContainsString('data-rvs-vd-months', $html, 'No calendar to choose days on.');

		$own = $this->page($this->own);
		$this->assertStringContainsString('data-rvs-vd-window', $own);
		$this->assertStringNotContainsString(self::MESSAGE, $own);
	}

	public function test_admin_sees_booking_card(): void
	{
		wp_set_current_user($this->admin);
		$html = $this->page($this->sample);

		$this->assertStringContainsString('data-rvs-vd-window', $html);
		$this->assertStringContainsString('data-rvs-vd-months', $html);
		$this->assertStringNotContainsString(self::MESSAGE, $html);
	}

	public function test_a_page_without_a_booking_card_gets_no_note(): void
	{
		$this->assertStringNotContainsString(self::MESSAGE, $this->page($this->sample, ' show_booking="0"'));

		update_post_meta($this->sample, '_mhmrentiva_vehicle_service_type', 'transfer');
		$this->assertStringNotContainsString(self::MESSAGE, $this->page($this->sample));
	}

	public function test_cards_and_lists_still_show_the_sample(): void
	{
		$html = do_shortcode('[rentiva_vehicles_list]');
		$this->assertStringContainsString('Sample Tucson', $html);

		// The card is whole but for the button, which would lead to a form that refuses.
		$card = $this->card($this->sample);
		$this->assertSame('Sample Tucson', $card['title']);
		$this->assertTrue($card['price']['has_price']);
		$this->assertFalse($card['booking']['show']);
		$this->assertTrue($this->card($this->own)['booking']['show']);

		wp_set_current_user($this->admin);
		$this->assertTrue($this->card($this->sample)['booking']['show']);
	}

	public function test_the_old_card_has_no_booking_button_for_visitor(): void
	{
		$this->assertStringNotContainsString('mhm-btn-booking', $this->old_card($this->sample));
		$this->assertStringContainsString('mhm-btn-booking', $this->old_card($this->own));

		wp_set_current_user($this->admin);
		$this->assertStringContainsString('mhm-btn-booking', $this->old_card($this->sample));
	}

	public function test_a_sample_can_be_compared_but_not_chosen_there(): void
	{
		$this->assertTrue(CompareService::is_comparable($this->sample));

		$columns = new ReflectionMethod(ComparisonView::class, 'columns');
		$rows    = array_column($columns->invoke(null, array( $this->sample, $this->own ), array(), array(), null), 'booking_url', 'id');

		$this->assertSame('', $rows[ $this->sample ]);
		$this->assertNotSame('', $rows[ $this->own ]);
	}

	public function test_availability_calendar_does_not_offer_samples_to_visitor(): void
	{
		$this->assertSame(array( $this->own ), wp_list_pluck(CalendarView::vehicles(), 'id'));
		$this->assertSame($this->own, CalendarView::resolve_vehicle(''), 'The newest vehicle is a sample; the next one is shown.');
		$this->assertSame(0, CalendarView::resolve_vehicle( (string) $this->sample));
	}

	public function test_availability_calendar_offers_samples_to_the_administrator(): void
	{
		wp_set_current_user($this->admin);

		$this->assertContains($this->sample, wp_list_pluck(CalendarView::vehicles(), 'id'));
		$this->assertSame($this->sample, CalendarView::resolve_vehicle( (string) $this->sample));
	}

	/**
	 * @dataProvider vehicle_endpoints
	 */
	public function test_vehicle_endpoints_refuse_visitor(string $action, string $nonce): void
	{
		$refused = $this->dispatch($action, $nonce, $this->sample);

		$this->assertFalse($refused['success']);
		$this->assertSame(self::MESSAGE, $refused['data']['message']);
		$this->assertTrue($this->dispatch($action, $nonce, $this->own)['success']);
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public function vehicle_endpoints(): array
	{
		return array(
			'calendar months'       => array( 'mhmrentiva_calendar_months', 'mhmrentiva_availability_nonce' ),
			'calendar quote'        => array( 'mhmrentiva_calendar_quote', 'mhmrentiva_availability_nonce' ),
			'calendar vehicle info' => array( 'mhmrentiva_get_vehicle_info', 'mhmrentiva_availability_nonce' ),
			'vehicle page months'   => array( 'mhmrentiva_vd_months', 'mhmrentiva_vd_nonce' ),
			'vehicle page quote'    => array( 'mhmrentiva_vd_quote', 'mhmrentiva_vd_nonce' ),
		);
	}

	// ---- Helpers --------------------------------------------------------------

	private function vehicle(string $title, string $date = ''): int
	{
		$id = (int) self::factory()->post->create(
			array_filter(
				array(
					'post_type'   => 'mhmrentiva_vehicle',
					'post_status' => 'publish',
					'post_title'  => $title,
					'post_date'   => $date,
				)
			)
		);
		update_post_meta($id, '_mhmrentiva_price_per_day', '1000');
		update_post_meta($id, '_mhmrentiva_vehicle_status', 'active');

		return $id;
	}

	private function date(int $days_ahead): string
	{
		return gmdate('Y-m-d', strtotime('+' . $days_ahead . ' days'));
	}

	/**
	 * @return array<string, mixed>
	 */
	private function check(int $vehicle_id): array
	{
		return Util::check_availability($vehicle_id, $this->date(10), '10:00', $this->date(12), '10:00');
	}

	/**
	 * @return list<int>
	 */
	private function alternatives(): array
	{
		return array_map('intval', wp_list_pluck(Util::get_alternative_vehicles($this->own, $this->date(10), '10:00', $this->date(12), '10:00', 20), 'id'));
	}

	/**
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	private function snapshot(int $vehicle_id, array $extra = array()): array
	{
		return array_merge(
			array(
				'vehicle_id'          => $vehicle_id,
				'pickup_date'         => $this->date(5),
				'pickup_time'         => '10:00',
				'dropoff_date'        => $this->date(7),
				'dropoff_time'        => '10:00',
				'guests'              => 1,
				'customer_user_id'    => 0,
				'customer_name'       => 'Jane Customer',
				'customer_first_name' => 'Jane',
				'customer_last_name'  => 'Customer',
				'customer_email'      => 'jane@example.com',
				'customer_phone'      => '5551234567',
				'payment_type'        => 'full',
				'deposit_amount'      => 100.0,
				'remaining_amount'    => 0.0,
				'payment_display'     => 'Full',
				'total_price'         => 100.0,
				'rental_days'         => 2,
				'selected_addons'     => array(),
			),
			$extra
		);
	}

	private function open_cart(): void
	{
		$this->require_woocommerce();
		$this->ensure_booking_product();
		wc_load_cart();
		WC()->cart->empty_cart();
		wc_clear_notices();
	}

	/**
	 * @param array<string, mixed> $kind
	 */
	private function fill_cart_as_admin(array $kind = array()): void
	{
		wp_set_current_user($this->admin);
		$this->assertTrue(WooCommerceBridge::add_booking_data_to_cart($this->snapshot($this->sample, $kind), 100.0));
		wp_set_current_user(0);
		wc_clear_notices();
	}

	/**
	 * @return list<string>
	 */
	private function error_notices(): array
	{
		return array_values(array_map(static fn (array $notice): string => (string) $notice['notice'], wc_get_notices('error')));
	}

	/**
	 * An order of the sample as WooCommerce leaves it before payment.
	 *
	 * @param array<string, mixed> $kind
	 */
	private function order(array $kind = array()): \WC_Order
	{
		$this->require_woocommerce();
		$order = wc_create_order();
		$item  = new \WC_Order_Item_Product();
		$item->set_product($this->ensure_booking_product('100'));
		$item->set_quantity(1);
		$item->set_subtotal('100');
		$item->set_total('100');
		$item->add_meta_data('_mhmrentiva_booking_data', $this->snapshot($this->sample, $kind));
		$item->add_meta_data('_mhmrentiva_booking_pending', true);
		$order->add_item($item);
		$order->calculate_totals();
		$order->set_status('pending');
		$order->save();

		return $order;
	}

	private function place(string $hook, \WC_Order $order): void
	{
		if ('woocommerce_checkout_order_processed' === $hook) {
			do_action($hook, $order->get_id(), array(), $order);
			return;
		}
		do_action($hook, $order);
	}

	/**
	 * @return list<int>
	 */
	private function bookings(): array
	{
		return get_posts(
			array(
				'post_type'   => 'mhmrentiva_booking',
				'post_status' => 'any',
				'numberposts' => -1,
				'fields'      => 'ids',
				'meta_key'    => '_mhmrentiva_vehicle_id',
				'meta_value'  => $this->sample,
			)
		);
	}

	private function page(int $vehicle_id, string $atts = ''): string
	{
		return do_shortcode('[rentiva_vehicle_details vehicle_id="' . $vehicle_id . '" show_similar_vehicles="0"' . $atts . ']');
	}

	/**
	 * @return array<string, mixed>
	 */
	private function card(int $vehicle_id): array
	{
		return RvsCardView::from_vehicle(VehiclesList::get_vehicle_data_for_shortcode($vehicle_id, array()), array());
	}

	private function old_card(int $vehicle_id): string
	{
		return (string) \MHMRentiva\Admin\Core\Utilities\Templates::render(
			'partials/vehicle-card',
			array(
				'vehicle' => VehiclesList::get_vehicle_data_for_shortcode($vehicle_id, array()),
				'atts'    => array( 'show_booking_button' => '1' ),
				'layout'  => 'grid',
			),
			true
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function dispatch(string $action, string $nonce, int $vehicle_id): array
	{
		$_POST    = array(
			'action'        => $action,
			'nonce'         => wp_create_nonce($nonce),
			'vehicle_id'    => (string) $vehicle_id,
			'pickup_date'   => $this->date(10),
			'pickup_time'   => '10:00',
			'dropoff_date'  => $this->date(12),
			'dropoff_time'  => '10:00',
			'return_date'   => $this->date(12),
			'start_date'    => $this->date(10),
			'end_date'      => $this->date(12),
			'year'          => gmdate('Y'),
			'month'         => gmdate('n'),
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

		// priv and nopriv both fire here; the first document is the answer.
		$answer = json_decode($buffer, true);
		if (! is_array($answer)) {
			$answer = json_decode( (string) strstr($buffer, '}{"success"', true) . '}', true);
		}

		return is_array($answer) ? $answer : array( 'success' => null, 'raw' => $buffer );
	}
}
