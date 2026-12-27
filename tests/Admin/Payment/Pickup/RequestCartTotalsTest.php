<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Pickup;

use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\PickupFixtures;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * A request says one amount: the whole price, due at pickup. A line filled
 * before the mode was turned on loses its deposit, and nobody is asked to
 * confirm a payment they are not making.
 *
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge::calculate_totals
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge::ajax_update_payment_type
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge::display_payment_type_field
 */
final class RequestCartTotalsTest extends WP_UnitTestCase
{
	use PickupFixtures;
	use WooCommerceFixtures;

	private int $site_vehicle;

	private int $vendor_vehicle;

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();
		$this->ensure_booking_product('1');
		$this->use_pickup_settings();
		$this->pickup_settings = array(
			'mhmrentiva_rental_deposit_type' => 'percentage',
			'mhmrentiva_rental_deposit_rate' => 10,
		);
		wc_load_cart();
		WC()->cart->empty_cart();
		wc_clear_notices();
		set_current_screen('front');
		WooCommerceBridge::reset_request_state();

		$this->site_vehicle   = $this->pickup_vehicle();
		$this->vendor_vehicle = $this->pickup_vehicle('Vendor Clio');
		$this->vendor_vehicles($this->vendor_vehicle);
	}

	public function tearDown(): void
	{
		PayAtPickup::release_for_tests(null);
		unset($_POST['payment_type'], $_POST['nonce'], $_REQUEST['nonce']);
		WC()->cart->empty_cart();
		wc_clear_notices();
		WooCommerceBridge::reset_request_state();
		parent::tearDown();
	}

	public function test_a_deposit_line_becomes_the_full_amount_without_a_price_warning(): void
	{
		$key = $this->add_deposit($this->site_vehicle);
		$this->assertSame(20.0, $this->total(), 'Fixture: the deposit is charged.');

		$this->mode_on();

		$this->assertSame(200.0, $this->total());
		$this->assert_request_line($key);
		$this->assertSame(0, wc_notice_count());
		$errors = $this->store_api_checkout_errors();
		$this->assertFalse($errors->has_errors(), (string) wp_json_encode($errors->get_error_messages()));
	}

	public function test_a_line_switched_to_full_forgets_its_deposit(): void
	{
		$key = $this->add_deposit($this->site_vehicle);
		$this->choose_payment('full');
		$this->assertSame(20.0, (float) $this->data($key)['deposit_amount'], 'Fixture: the way back is kept.');

		$this->mode_on();
		$this->total();

		$this->assert_request_line($key);
	}

	/** "The full amount is now due" was true for a payment; nobody pays now. */
	public function test_a_lost_deposit_is_not_announced_on_a_request(): void
	{
		$key = $this->add_deposit($this->site_vehicle);
		WC()->cart->cart_contents[ $key ][ WooCommerceBridge::PRICE_UNCONFIRMED ]         = 'deposit';
		WC()->cart->cart_contents[ $key ][ WooCommerceBridge::PRICE_UNCONFIRMED_CLASSIC ] = 'deposit';

		$this->mode_on();
		$this->total();

		$this->assert_request_line($key);
	}

	public function test_a_changed_price_is_still_announced(): void
	{
		$key = $this->add_deposit($this->site_vehicle);
		$this->mode_on();
		update_post_meta($this->site_vehicle, '_mhmrentiva_price_per_day', '150');

		$this->assertSame(300.0, $this->total());

		$this->assertSame('full', $this->data($key)['payment_type']);
		$this->assertTrue(WC()->cart->cart_contents[ $key ][ WooCommerceBridge::PRICE_UNCONFIRMED ]);
		$this->assertSame(array( 'The price of your rental changed. Please check the new total.' ), $this->store_api_checkout_errors()->get_error_messages('mhmrentiva_price_changed'));
	}

	public function test_the_customer_cannot_choose_a_deposit_by_ajax(): void
	{
		$key = $this->add_deposit($this->site_vehicle);
		$this->mode_on();

		// A checkout page opened before the mode still draws the choice.
		$this->choose_payment('deposit');

		$this->assertSame(200.0, $this->total());
		$this->assert_request_line($key);
	}

	public function test_no_payment_type_choice_is_drawn(): void
	{
		$this->add_deposit($this->site_vehicle);
		$this->assertStringContainsString('value="deposit"', $this->choice_html(), 'Fixture: the choice is drawn without the mode.');

		$this->mode_on();
		$this->total();

		$this->assertSame('', $this->choice_html());
	}

	public function test_a_vendor_line_keeps_its_deposit(): void
	{
		$key = $this->add_deposit($this->vendor_vehicle);
		$this->mode_on();

		$this->assertSame(20.0, $this->total());
		$this->assertSame('deposit', $this->data($key)['payment_type']);
		$this->assertStringContainsString('value="deposit"', $this->choice_html());

		$this->choose_payment('full');
		$this->assertSame(200.0, $this->total());
		$this->choose_payment('deposit');
		$this->assertSame(20.0, $this->total());
	}

	/** The vehicle has a rate of its own: 6.8.0 reads an unknown setting value as "no deposit" for the others. */
	public function test_switch_off_keeps_the_deposit_and_the_choice(): void
	{
		update_post_meta($this->site_vehicle, '_mhmrentiva_deposit', '10');
		$key = $this->add_deposit($this->site_vehicle);
		$this->store_pickup_mode();

		$this->assertSame(20.0, $this->total());
		$this->assertSame('deposit', $this->data($key)['payment_type']);
		$this->assertStringContainsString('value="deposit"', $this->choice_html());
		$this->choose_payment('full');
		$this->assertSame(200.0, $this->total());
		$this->choose_payment('deposit');
		$this->assertSame(20.0, $this->total());
	}

	// ----------------------------------------------------------- fixtures

	private function add_deposit(int $vehicle_id): string
	{
		$this->assertTrue(WooCommerceBridge::add_booking_data_to_cart($this->deposit_data($vehicle_id), 20.0));

		return (string) array_key_last(WC()->cart->get_cart());
	}

	private function total(): float
	{
		WC()->cart->calculate_totals();

		return (float) WC()->cart->get_total('edit');
	}

	/** @return array<string, mixed> */
	private function data(string $key): array
	{
		return WC()->cart->cart_contents[ $key ]['mhmrentiva_booking_data'];
	}

	private function assert_request_line(string $key): void
	{
		$line = WC()->cart->cart_contents[ $key ];
		$data = $line['mhmrentiva_booking_data'];
		$this->assertSame('full', $data['payment_type']);
		$this->assertSame(200.0, (float) $data['deposit_amount'], 'No deposit apart from the total.');
		$this->assertSame(0.0, (float) $data['remaining_amount']);
		$this->assertSame(200.0, (float) $line['mhmrentiva_booking_price']);
		$this->assertArrayNotHasKey(WooCommerceBridge::PRICE_UNCONFIRMED, $line);
		$this->assertArrayNotHasKey(WooCommerceBridge::PRICE_UNCONFIRMED_CLASSIC, $line);
	}

	private function choice_html(): string
	{
		ob_start();
		WooCommerceBridge::display_payment_type_field();

		return (string) ob_get_clean();
	}

	private function choose_payment(string $type): void
	{
		$_POST['payment_type'] = $type;
		$_POST['nonce']        = wp_create_nonce('mhmrentiva_booking_payment_type');
		$_REQUEST['nonce']     = $_POST['nonce'];
		$die                   = static fn () => static function (): void {
			throw new \WPAjaxDieContinueException();
		};
		add_filter('wp_doing_ajax', '__return_true');
		add_filter('wp_die_ajax_handler', $die);
		ob_start();
		try {
			WooCommerceBridge::ajax_update_payment_type();
		} catch (\WPAjaxDieContinueException $e) {
			unset($e);
		} finally {
			$body = (string) ob_get_clean();
			remove_filter('wp_die_ajax_handler', $die);
			remove_filter('wp_doing_ajax', '__return_true');
		}
		$this->assertTrue(json_decode($body, true)['success'] ?? false, $body);
	}
}
