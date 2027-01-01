<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Remaining;

use MHMRentiva\Admin\Frontend\Shortcodes\BookingForm;
use MHMRentiva\Admin\Frontend\Shortcodes\Card\RvsCardView;
use MHMRentiva\Admin\Frontend\Shortcodes\ComparisonView;
use MHMRentiva\Admin\Frontend\Shortcodes\Rvs\VehicleDetailsView;
use MHMRentiva\Admin\Payment\Remaining\RemainingFreeze;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Admin\Vehicle\Deposit\DepositCalculator;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use MHMRentiva\Tests\Support\WooCommerceOptionSandbox;
use ReflectionMethod;
use MHMRentiva\Tests\Support\PricingCalendarFixture;
use WP_Ajax_UnitTestCase;

/**
 * A booking on an `online` vehicle keeps its remainder terms from the moment
 * it is made, and the deposit is offered only while there is a day left to pay
 * the remainder before the free-cancellation deadline.
 *
 * @covers \MHMRentiva\Admin\Payment\Remaining\RemainingFreeze
 * @covers \MHMRentiva\Admin\Vehicle\Deposit\DepositCalculator::calculate_booking_deposit
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge::calculate_totals
 */
final class RemainingFreezeTest extends WP_Ajax_UnitTestCase
{
	use WooCommerceFixtures;
	use WooCommerceOptionSandbox;

	/** @var string */
	protected $_last_response;

	private int $vehicle_id;

	/** @var array<string, mixed> */
	private array $settings = array();

	/** @var list<int> */
	private array $online_vehicles = array();

	public function setUp(): void
	{
		parent::setUp();
		BookingForm::register();

		$this->vehicle_id = (int) self::factory()->post->create(
			array(
				'post_type'   => 'mhmrentiva_vehicle',
				'post_status' => 'publish',
				'post_title'  => 'Online Sedan',
			)
		);
		update_post_meta($this->vehicle_id, '_mhmrentiva_price_per_day', '1000');
		update_post_meta($this->vehicle_id, '_mhmrentiva_vehicle_status', 'active');

		$this->settings = array(
			'mhmrentiva_rental_deposit_type'                 => 'percentage',
			'mhmrentiva_rental_deposit_rate'                 => 30,
			'mhmrentiva_vehicle_min_rental_days'             => 1,
			'mhmrentiva_vehicle_max_rental_days'             => 30,
			'mhmrentiva_booking_cancellation_deadline_hours' => 24,
		);
		add_filter('pre_option_mhmrentiva_settings', array( $this, 'settings_filter' ));
		// A migrated site whose calendar charges every day at the daily rate.
		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		add_filter('mhmrentiva_vehicle_remaining_policy', array( $this, 'policy_filter' ), 10, 2);

		$this->sandbox_option('woocommerce_calc_taxes', 'no');
		wp_set_current_user(0);
	}

	public function tearDown(): void
	{
		remove_filter('pre_option_mhmrentiva_settings', array( $this, 'settings_filter' ));
		remove_filter('mhmrentiva_vehicle_remaining_policy', array( $this, 'policy_filter' ), 10);
		$this->restore_sandboxed_options();
		if (function_exists('WC') && isset(WC()->cart)) {
			WC()->cart->empty_cart();
		}
		if (function_exists('wc_clear_notices')) {
			wc_clear_notices();
		}
		WooCommerceBridge::reset_request_state();
		parent::tearDown();
	}

	/**
	 * @return array<string, mixed>
	 */
	public function settings_filter(): array
	{
		return $this->settings;
	}

	/**
	 * @param mixed $policy
	 * @return mixed
	 */
	public function policy_filter($policy, $vehicle_id)
	{
		return in_array( (int) $vehicle_id, $this->online_vehicles, true) ? 'online' : $policy;
	}

	private function go_online(): void
	{
		$this->online_vehicles[] = $this->vehicle_id;
	}

	// ------------------------------------------------------------- freeze

	public function test_online_vehicle_freezes_three_metas(): void
	{
		$this->go_online();
		$this->settings['mhmrentiva_booking_cancellation_deadline_hours'] = 48;
		$booking_id = $this->booking_post('2031-03-10', '10:00');

		RemainingFreeze::apply($booking_id, $this->vehicle_id);

		$pickup = new \DateTimeImmutable('2031-03-10 10:00', wp_timezone());
		$this->assertSame('online', get_post_meta($booking_id, '_mhmrentiva_remaining_policy', true));
		$this->assertSame('48', get_post_meta($booking_id, '_mhmrentiva_remaining_window_hours', true));
		$this->assertSame(
			gmdate('Y-m-d H:i:s', $pickup->getTimestamp() - 48 * HOUR_IN_SECONDS),
			get_post_meta($booking_id, '_mhmrentiva_remaining_deadline', true)
		);
	}

	public function test_pickup_vehicle_writes_nothing(): void
	{
		$booking_id = $this->booking_post('2031-03-10', '10:00');

		RemainingFreeze::apply($booking_id, $this->vehicle_id);

		$this->assertSame('', get_post_meta($booking_id, '_mhmrentiva_remaining_policy', true));
		$this->assertSame('', get_post_meta($booking_id, '_mhmrentiva_remaining_window_hours', true));
		$this->assertSame('', get_post_meta($booking_id, '_mhmrentiva_remaining_deadline', true));
	}

	// ----------------------------------------------------- deposit window

	public function test_deposit_refused_inside_deadline_minus_24h(): void
	{
		$now = 1900000000;

		$this->assertTrue(RemainingFreeze::deposit_allowed($this->vehicle_id, $now + 47 * HOUR_IN_SECONDS, $now), 'A pickup vehicle always offers the deposit.');

		$this->go_online();
		$this->assertFalse(RemainingFreeze::deposit_allowed($this->vehicle_id, $now + 47 * HOUR_IN_SECONDS, $now), 'Pickup in 47h with 24h free cancellation: under a day left to pay.');
		$this->assertTrue(RemainingFreeze::deposit_allowed($this->vehicle_id, $now + 49 * HOUR_IN_SECONDS, $now), 'Pickup in 49h: more than a day left to pay.');
	}

	public function test_calculate_booking_deposit_forces_full_when_not_allowed(): void
	{
		$this->go_online();

		$late = DepositCalculator::calculate_booking_deposit($this->vehicle_id, 2, 'deposit', array(), time() + 47 * HOUR_IN_SECONDS);
		$this->assertSame('full', $late['payment_type']);
		$this->assertEqualsWithDelta(2000.0, (float) $late['deposit_amount'], 0.001);
		$this->assertEqualsWithDelta(0.0, (float) $late['remaining_amount'], 0.001);

		$early = DepositCalculator::calculate_booking_deposit($this->vehicle_id, 2, 'deposit', array(), time() + 10 * DAY_IN_SECONDS);
		$this->assertSame('deposit', $early['payment_type']);
		$this->assertEqualsWithDelta(600.0, (float) $early['deposit_amount'], 0.001);
	}

	public function test_form_hides_deposit_for_a_late_date(): void
	{
		$this->go_online();
		// Five days of free cancellation: a pickup three days out is already
		// past the deadline, one a month out is not.
		$this->settings['mhmrentiva_booking_cancellation_deadline_hours'] = 120;

		$late  = $this->dispatch('mhmrentiva_calculate_price', array( 'pickup_date' => $this->day(3), 'dropoff_date' => $this->day(5) ));
		$early = $this->dispatch('mhmrentiva_calculate_price', array( 'pickup_date' => $this->day(30), 'dropoff_date' => $this->day(32) ));

		$this->assertTrue($late['success'] ?? false, wp_json_encode($late));
		$this->assertSame('full', $late['data']['payment_type']);
		$this->assertStringNotContainsString('rvs-breakdown__deposit', (string) $late['data']['breakdown_html']);
		$this->assertSame('deposit', $early['data']['payment_type']);
		$this->assertStringContainsString('rvs-breakdown__deposit', (string) $early['data']['breakdown_html']);

		// The submission charges what the quote said.
		$this->require_woocommerce();
		$this->ensure_booking_product('1');
		wc_load_cart();
		WC()->cart->empty_cart();
		$submit = $this->dispatch(
			'mhmrentiva_booking_form',
			array(
				'pickup_date'         => $this->day(3),
				'dropoff_date'        => $this->day(5),
				'customer_first_name' => 'Jane',
				'customer_last_name'  => 'Doe',
				'customer_email'      => 'jane@example.com',
				'customer_phone'      => '5551112233',
			)
		);
		$this->assertTrue($submit['success'] ?? false, wp_json_encode($submit));
		$this->assertSame('full', $submit['data']['booking_data']['payment_type']);
		$this->assertEqualsWithDelta((float) $submit['data']['booking_data']['total_price'], (float) $submit['data']['booking_data']['deposit_amount'], 0.001);
		$this->assertSame('full', $this->cart_line()['mhmrentiva_booking_data']['payment_type']);
	}

	public function test_details_card_hides_deposit_for_a_late_selected_date(): void
	{
		$this->go_online();
		$this->settings['mhmrentiva_booking_cancellation_deadline_hours'] = 120;

		$late  = VehicleDetailsView::booking($this->vehicle_id, array(), $this->window(3));
		$early = VehicleDetailsView::booking($this->vehicle_id, array(), $this->window(30));

		$this->assertNull($late['breakdown']['deposit']);
		$this->assertSame('Paid in full when booking', $late['deposit_text']);
		$this->assertNotNull($early['breakdown']['deposit']);
		$this->assertSame('Choose deposit or full payment at the payment step', $early['deposit_text']);
	}

	/**
	 * A vehicle paid for at pickup takes no money when it is booked, so no page
	 * may say it is paid in full then.
	 */
	public function test_a_vehicle_paid_at_pickup_says_so_on_every_page(): void
	{
		$this->settings['mhmrentiva_rental_deposit_type'] = 'pay_at_pickup';

		$page = VehicleDetailsView::booking($this->vehicle_id, array(), $this->window(30));
		$this->assertSame('You pay the whole amount when you pick up the vehicle.', $page['deposit_text']);

		$conditions = VehicleDetailsView::build($this->vehicle_id, array(), $this->window(30))['conditions'];
		$this->assertSame('Pay at pickup', $conditions[0]['title']);
		$this->assertSame('You pay the whole amount when you pick up the vehicle.', $conditions[0]['text']);

		$card = RvsCardView::from_vehicle(array( 'id' => $this->vehicle_id ), array());
		$this->assertStringStartsWith('Pay at pickup', $card['terms']);

		$this->assertSame('Pay at pickup', ComparisonView::cell($this->vehicle_id, 'deposit', 'details')['text']);
	}

	public function test_form_says_why_an_online_booking_cannot_join_the_cart(): void
	{
		$this->go_online();
		$this->require_woocommerce();
		$this->ensure_booking_product('1');
		wc_load_cart();
		WC()->cart->empty_cart();
		wc_clear_notices();
		$cart_page = (int) self::factory()->post->create(array( 'post_type' => 'page', 'post_status' => 'publish' ));
		add_filter('woocommerce_get_cart_page_id', static fn (): int => $cart_page);
		$product = new \WC_Product_Simple();
		$product->set_name('Sunglasses');
		$product->set_regular_price('25');
		$product->save();
		WC()->cart->add_to_cart($product->get_id(), 1);
		wc_add_notice('Earlier notice', 'success');

		$submit = $this->dispatch(
			'mhmrentiva_booking_form',
			array(
				'pickup_date'         => $this->day(30),
				'dropoff_date'        => $this->day(32),
				'customer_first_name' => 'Jane',
				'customer_last_name'  => 'Doe',
				'customer_email'      => 'jane@example.com',
				'customer_phone'      => '5551112233',
			)
		);

		$this->assertFalse($submit['success'] ?? true, (string) wp_json_encode($submit));
		$this->assertSame('This booking is paid on its own. Complete or remove the other items in your cart first, then add this booking again.', $submit['data']['message'] ?? '');
		$this->assertSame(array( 'url' => wc_get_cart_url(), 'label' => 'View cart' ), $submit['data']['link'] ?? null, 'The way out.');
		// Said on the form, not again on the next page.
		$this->assertSame(array(), wc_get_notices('error'));
		$this->assertSame(array( 'Earlier notice' ), array_column(wc_get_notices('success'), 'notice'));
		$this->assertCount(1, WC()->cart->get_cart());
	}

	public function test_taking_the_refusal_keeps_other_notices_added_beside_it(): void
	{
		$this->require_woocommerce();
		wc_load_cart();
		wc_clear_notices();
		wc_add_notice('Earlier notice', 'success');
		$before = wc_get_notices();

		// The cart refuses and, in the same request, something else speaks too.
		wc_add_notice('This booking is paid on its own.', 'error');
		wc_add_notice('Another plugin says hello', 'notice');
		wc_add_notice('A second error', 'error');

		$take = new \ReflectionMethod(\MHMRentiva\Admin\Frontend\Shortcodes\BookingForm::class, 'take_cart_refusal');

		$this->assertSame(array( 'message' => 'This booking is paid on its own.', 'cart' => false ), $take->invoke(null, $before));
		// Only the refusal shown on the form leaves the queue.
		$this->assertSame(array( 'A second error' ), array_column(wc_get_notices('error'), 'notice'));
		$this->assertSame(array( 'Another plugin says hello' ), array_column(wc_get_notices('notice'), 'notice'));
		$this->assertSame(array( 'Earlier notice' ), array_column(wc_get_notices('success'), 'notice'));
	}

	public function test_card_still_shows_vehicle_rate(): void
	{
		$this->go_online();
		$this->settings['mhmrentiva_booking_cancellation_deadline_hours'] = 120;

		// Surfaces without a date keep saying the vehicle takes a deposit.
		$this->assertSame(30.0, (float) DepositCalculator::resolve_rate($this->vehicle_id));
		$this->assertSame('30', DepositCalculator::get_vehicle_deposit_value($this->vehicle_id));
		$this->assertEqualsWithDelta(300.0, (float) DepositCalculator::calculate_vehicle_deposit($this->vehicle_id, 1)['deposit_amount'], 0.001);

		$conditions = VehicleDetailsView::build($this->vehicle_id, array(), $this->window(3))['conditions'];
		$this->assertSame('Deposit 30%', $conditions[0]['title']);
	}

	// --------------------------------------------------------------- cart

	public function test_cart_reprices_a_deposit_line_that_crossed_the_cutoff(): void
	{
		$this->start_cart();
		$this->assertTrue(WooCommerceBridge::add_booking_data_to_cart($this->snapshot(3), 600.0));
		$this->go_online();

		WC()->cart->calculate_totals();

		$line = $this->cart_line();
		$this->assertSame('full', $line['mhmrentiva_booking_data']['payment_type']);
		$this->assertEqualsWithDelta(2000.0, (float) $line['mhmrentiva_booking_price'], 0.001);
		$this->assertEqualsWithDelta(2000.0, (float) $line['mhmrentiva_booking_data']['deposit_amount'], 0.001);
		$this->assertEqualsWithDelta(0.0, (float) $line['mhmrentiva_booking_data']['remaining_amount'], 0.001);
		$this->assertEqualsWithDelta(2000.0, (float) $line['line_total'], 0.001, 'The line is charged in full.');
		$this->assertEqualsWithDelta(2000.0, (float) WC()->cart->get_total('edit'), 0.001);
	}

	public function test_cart_keeps_a_deposit_line_with_time_left(): void
	{
		$this->start_cart();
		$this->go_online();
		WooCommerceBridge::add_booking_data_to_cart($this->snapshot(30), 600.0);

		WC()->cart->calculate_totals();

		$line = $this->cart_line();
		$this->assertSame('deposit', $line['mhmrentiva_booking_data']['payment_type']);
		$this->assertEqualsWithDelta(600.0, (float) WC()->cart->get_total('edit'), 0.001);
	}

	public function test_checkout_refused_once_after_repricing(): void
	{
		$notice = 'The deposit is no longer available for this pickup time, so the full amount is now due. Please check the new total and place the order again.';

		// Classic checkout.
		$this->start_cart();
		WooCommerceBridge::add_booking_data_to_cart($this->snapshot(3), 600.0);
		$this->go_online();
		WC()->cart->calculate_totals();

		$first = new \WP_Error();
		WooCommerceBridge::refuse_repriced_rental_at_checkout(array(), $first);
		$this->assertSame(array( $notice ), $first->get_error_messages());

		WC()->cart->calculate_totals();
		$second = new \WP_Error();
		WooCommerceBridge::refuse_repriced_rental_at_checkout(array(), $second);
		$this->assertFalse($second->has_errors(), 'The new total stands; the next attempt goes through.');

		// Store API checkout.
		$this->online_vehicles = array();
		WC()->cart->empty_cart();
		WooCommerceBridge::add_booking_data_to_cart($this->snapshot(3), 600.0);
		$this->go_online();
		WC()->cart->calculate_totals();

		$first = $this->store_api_checkout_errors();
		$this->assertContains($notice, $first->get_error_messages());

		WC()->cart->calculate_totals();
		$second = $this->store_api_checkout_errors();
		$this->assertNotContains($notice, $second->get_error_messages());
	}

	// ------------------------------------------------------------- writer

	public function test_writer_refuses_inconsistent_deposit_line(): void
	{
		$this->require_woocommerce();
		$product = $this->ensure_booking_product('1');
		add_action('woocommerce_checkout_order_processed', array( WooCommerceBridge::class, 'create_booking_from_order' ), 10, 3);

		// A deposit snapshot on a line that charges the full amount.
		$order = wc_create_order();
		$item  = new \WC_Order_Item_Product();
		$item->set_product($product);
		$item->set_quantity(1);
		$item->set_subtotal(2000.0);
		$item->set_total(2000.0);
		$item->add_meta_data('_mhmrentiva_booking_data', $this->snapshot(30));
		$item->add_meta_data('_mhmrentiva_booking_pending', true);
		$item->add_meta_data('_mhmrentiva_booking_price', 2000.0);
		$order->add_item($item);
		$order->calculate_totals();
		$order->save();

		$thrown = null;
		try {
			do_action('woocommerce_checkout_order_processed', $order->get_id(), array(), $order);
		} catch (\Exception $e) {
			$thrown = $e;
		}
		remove_action('woocommerce_checkout_order_processed', array( WooCommerceBridge::class, 'create_booking_from_order' ), 10);

		$this->assertNotNull($thrown, 'The checkout is stopped before any payment.');
		$this->assertSame(0, (int) wc_get_order($order->get_id())->get_meta('_mhmrentiva_booking_id'));
		$this->assertSame(0, $this->bookings_of_vehicle(), 'No booking is written from an inconsistent line.');
	}

	public function test_fallback_refuses_inconsistent_deposit_line_like_the_sibling_refusal(): void
	{
		$this->require_woocommerce();
		$product = $this->ensure_booking_product('1');

		// Paid, and the order-placed hooks never booked it: the thank-you
		// fallback is the writer, and it can no longer stop the payment.
		$order = wc_create_order();
		$item  = new \WC_Order_Item_Product();
		$item->set_product($product);
		$item->set_quantity(1);
		$item->set_subtotal(2000.0);
		$item->set_total(2000.0);
		$item->add_meta_data('_mhmrentiva_booking_data', $this->snapshot(30));
		$item->add_meta_data('_mhmrentiva_booking_pending', true);
		$item->add_meta_data('_mhmrentiva_booking_price', 2000.0);
		$order->add_item($item);
		$order->calculate_totals();
		$order->set_status('processing');
		$order->save();

		WooCommerceBridge::create_booking_from_order_fallback($order->get_id());

		$order = wc_get_order($order->get_id());
		$this->assertSame('cancelled', $order->get_status(), 'Cancelled, as a refused rental is after payment.');
		$notes = array_map(static fn($note): string => (string) $note->content, wc_get_order_notes(array( 'order_id' => $order->get_id() )));
		$this->assertNotEmpty(array_filter($notes, static fn(string $note): bool => str_contains($note, 'does not match the deposit')), implode(' | ', $notes));
		$this->assertSame(0, (int) $order->get_meta('_mhmrentiva_booking_id'));
		$this->assertSame(0, $this->bookings_of_vehicle());
	}

	public function test_writer_accepts_a_consistent_deposit_line(): void
	{
		$this->require_woocommerce();
		$method = new ReflectionMethod(WooCommerceBridge::class, 'create_booking_from_data');

		$booking_id = $method->invoke(null, $this->snapshot(30), 999, false, 600.0);

		$this->assertIsInt($booking_id);
		$this->assertSame('deposit', get_post_meta($booking_id, '_mhmrentiva_payment_type', true));
	}

	// ----------------------------------------------------------- fixtures

	private function day(int $offset): string
	{
		return wp_date('Y-m-d', time() + $offset * DAY_IN_SECONDS);
	}

	/**
	 * @return array<string, string>
	 */
	private function window(int $offset): array
	{
		return array(
			'pickup_date'     => $this->day($offset),
			'pickup_time'     => '10:00',
			'return_date'     => $this->day($offset + 2),
			'pickup_location' => '',
		);
	}

	private function booking_post(string $date, string $time): int
	{
		$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($id, '_mhmrentiva_vehicle_id', (string) $this->vehicle_id);
		update_post_meta($id, '_mhmrentiva_pickup_date', $date);
		update_post_meta($id, '_mhmrentiva_pickup_time', $time);

		return $id;
	}

	/**
	 * A two-day rental snapshot at 30%: 2000 total, 600 deposit.
	 *
	 * @return array<string, mixed>
	 */
	private function snapshot(int $offset): array
	{
		return array(
			'vehicle_id'          => $this->vehicle_id,
			'pickup_date'         => $this->day($offset),
			'pickup_time'         => '10:00',
			'dropoff_date'        => $this->day($offset + 2),
			'dropoff_time'        => '10:00',
			'guests'              => 1,
			'customer_user_id'    => 0,
			'customer_name'       => 'Jane Doe',
			'customer_first_name' => 'Jane',
			'customer_last_name'  => 'Doe',
			'customer_email'      => 'jane@example.com',
			'customer_phone'      => '5551112233',
			'payment_type'        => 'deposit',
			'deposit_amount'      => 600.0,
			'remaining_amount'    => 1400.0,
			'deposit_type'        => 'percentage',
			'payment_display'     => 'Deposit',
			'total_price'         => 2000.0,
			'rental_days'         => 2,
			'selected_addons'     => array(),
		);
	}

	private function start_cart(): void
	{
		$this->require_woocommerce();
		$this->ensure_booking_product('1');
		wc_load_cart();
		WC()->cart->empty_cart();
		// The checkout runs on the front end; the AJAX harness leaves an admin screen.
		set_current_screen('front');
		// Five days of free cancellation: a pickup three days out is past the
		// deadline, one a month out is not.
		$this->settings['mhmrentiva_booking_cancellation_deadline_hours'] = 120;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function cart_line(): array
	{
		foreach (WC()->cart->get_cart() as $item) {
			if (isset($item['mhmrentiva_booking_data'])) {
				return $item;
			}
		}
		$this->fail('No booking reached the cart.');
	}

	private function bookings_of_vehicle(): int
	{
		return count(
			get_posts(
				array(
					'post_type'   => 'mhmrentiva_booking',
					'post_status' => 'any',
					'numberposts' => -1,
					'fields'      => 'ids',
					'meta_key'    => '_mhmrentiva_vehicle_id',
					'meta_value'  => $this->vehicle_id,
				)
			)
		);
	}

	/**
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	private function dispatch(string $action, array $extra = array()): array
	{
		$_POST    = array_merge(
			array(
				'action'       => $action,
				'nonce'        => wp_create_nonce('mhmrentiva_booking_form_nonce'),
				'vehicle_id'   => (string) $this->vehicle_id,
				'pickup_date'  => $this->day(10),
				'pickup_time'  => '10:00',
				'dropoff_date' => $this->day(12),
				'dropoff_time' => '10:00',
				'addons'       => array(),
				'payment_type' => 'deposit',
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

		$raw                  = (string) $this->_last_response;
		$this->_last_response = '';

		$second   = strpos($raw, '{"success"', 1);
		$response = json_decode(false !== $second ? substr($raw, 0, $second) : $raw, true);
		$this->assertIsArray($response, 'AJAX response must decode: ' . $raw);

		return $response;
	}
}
