<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Notice;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use MHMRentiva\Admin\Payment\Notice\PrepaymentNotice;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\RequestCheckout;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\PickupFixtures;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * "You agree to make a prepayment" is not true of a request, so it is not
 * asked, not required and not recorded there.
 *
 * @covers \MHMRentiva\Admin\Payment\Notice\PrepaymentNotice
 */
final class PrepaymentNoticePayAtPickupTest extends WP_UnitTestCase
{
	use PickupFixtures;
	use WooCommerceFixtures;

	private int $vehicle_id;

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();
		$this->ensure_booking_product('1');
		$this->use_pickup_settings();
		$this->pickup_settings['mhmrentiva_prepayment_notice_enabled'] = '1';
		$this->pickup_settings['mhmrentiva_prepayment_notice_mode']    = 'checkbox';
		wc_load_cart();
		WC()->cart->empty_cart();
		wc_clear_notices();
		$this->vehicle_id = $this->pickup_vehicle();
	}

	public function tearDown(): void
	{
		PayAtPickup::release_for_tests(null);
		PrepaymentNotice::reset_for_tests();
		WC()->cart->empty_cart();
		wc_clear_notices();
		$_POST = array();
		parent::tearDown();
	}

	public function test_a_request_is_never_asked_for_the_notice(): void
	{
		$this->mode_on();
		$this->assertTrue(WooCommerceBridge::add_booking_data_to_cart($this->rental_data($this->vehicle_id), 200.0));
		$order = $this->rental_order(array( $this->rental_data($this->vehicle_id) ));

		$this->assertSame('', $this->html());
		$this->submit_unticked();
		$this->assertSame(0, wc_notice_count('error'));

		PrepaymentNotice::record_checkout($order);
		PrepaymentNotice::store_api_update_order($order, new \WP_REST_Request('POST', '/wc/store/v1/checkout'));
		$this->assertSame('', $order->get_meta(PrepaymentNotice::META));
	}

	/** @return array<string, array{0: string}> */
	public function card_rentals(): array
	{
		return array(
			'the mode is off'               => array( 'off' ),
			'the switch is off, raw value'  => array( 'raw' ),
			'the switch is off, our method' => array( 'named' ),
			'a vendor vehicle in the mode'  => array( 'vendor' ),
		);
	}

	/** @dataProvider card_rentals */
	public function test_a_card_rental_still_is(string $case): void
	{
		if (in_array($case, array( 'raw', 'named' ), true)) {
			$this->store_pickup_mode();
		} elseif ('vendor' === $case) {
			$this->mode_on();
			$this->vendor_vehicles($this->vehicle_id);
		}
		$this->assertTrue(WooCommerceBridge::add_booking_data_to_cart($this->rental_data($this->vehicle_id), 200.0));
		$order = $this->rental_order(array( $this->rental_data($this->vehicle_id) ), 'named' === $case ? PayAtPickup::GATEWAY_ID : 'bacs');

		$this->assertStringContainsString('name="mhmrentiva_prepayment_accepted"', $this->html());
		$this->submit_unticked();
		$this->assertSame(1, wc_notice_count('error'));

		PrepaymentNotice::record_checkout($order);
		$this->assertIsArray($order->get_meta(PrepaymentNotice::META));
		$this->expectException(RouteException::class);
		PrepaymentNotice::store_api_update_order($order, new \WP_REST_Request('POST', '/wc/store/v1/checkout'));
	}

	/** The page was opened as a request; nobody saw a box to tick on it. */
	public function test_one_notice_when_the_mode_was_turned_off_meanwhile(): void
	{
		$this->mode_on();
		$this->assertTrue(WooCommerceBridge::add_booking_data_to_cart($this->rental_data($this->vehicle_id), 200.0));
		$this->mode_off();

		$this->submit_unticked(PayAtPickup::GATEWAY_ID);
		$errors = new \WP_Error();
		RequestCheckout::refuse_at_checkout(array( 'payment_method' => PayAtPickup::GATEWAY_ID ), $errors);

		$this->assertSame(0, wc_notice_count('error'));
		$this->assertCount(1, $errors->get_error_messages());

		// Any other method is a rental that is paid for now.
		$this->submit_unticked('bacs');
		$this->assertSame(1, wc_notice_count('error'));

		// With the code switch off nothing else stops the order, so the box is asked for.
		wc_clear_notices();
		PayAtPickup::release_for_tests(false);
		$this->submit_unticked(PayAtPickup::GATEWAY_ID);
		$this->assertSame(1, wc_notice_count('error'));
	}

	private function html(): string
	{
		ob_start();
		PrepaymentNotice::render_checkout();

		return (string) ob_get_clean();
	}

	private function submit_unticked(string $method = 'bacs'): void
	{
		$_POST = array(
			'woocommerce-process-checkout-nonce' => wp_create_nonce('woocommerce-process_checkout'),
			'payment_method'                     => $method,
		);
		PrepaymentNotice::validate_checkout();
	}
}
