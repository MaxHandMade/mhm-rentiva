<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Pickup;

use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\RequestCartRule;
use MHMRentiva\Admin\Payment\Remaining\RemainingCartRule;
use MHMRentiva\Admin\Payment\WooCommerce\CheckoutJourney;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\PickupFixtures;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * A rental request is sent without payment, so it never shares a cart with
 * something that has to be paid for. Requests share a cart with each other.
 *
 * @covers \MHMRentiva\Admin\Payment\Pickup\RequestCartRule
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge::add_booking_data_to_cart
 */
final class RequestCartRuleTest extends WP_UnitTestCase
{
	use PickupFixtures;
	use WooCommerceFixtures;

	private const IN_CART = 'Rental requests are sent on their own. Send the request in your cart or remove it, then continue.';

	private const ARRIVING = 'A rental request is sent on its own. Complete or remove the other items in your cart first, then send your request.';

	private int $site_vehicle;

	private int $vendor_vehicle;

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();
		$product = $this->ensure_booking_product('1');
		$product->set_sold_individually(true);
		$product->save();
		$this->use_pickup_settings();
		wc_load_cart();
		WC()->cart->empty_cart();
		wc_clear_notices();
		WooCommerceBridge::reset_request_state();

		$this->site_vehicle   = $this->pickup_vehicle();
		$this->vendor_vehicle = $this->pickup_vehicle('Vendor Clio');
		$this->vendor_vehicles($this->vendor_vehicle);
	}

	public function tearDown(): void
	{
		PayAtPickup::release_for_tests(null);
		WC()->cart->empty_cart();
		wc_clear_notices();
		WooCommerceBridge::reset_request_state();
		parent::tearDown();
	}

	/** @return array<string, array{0: string}> */
	public function others(): array
	{
		return array(
			'a shop product'   => array( 'product' ),
			'a transfer'       => array( 'transfer' ),
			'a vendor vehicle' => array( 'vendor' ),
		);
	}

	/** @dataProvider others */
	public function test_nothing_else_joins_a_request_and_the_cart_stays(string $other): void
	{
		$this->mode_on();
		$this->assertTrue($this->request($this->site_vehicle));
		$before = array_keys(WC()->cart->get_cart());

		$this->assertFalse($this->add($other));
		// A second click: still one sentence.
		$this->assertFalse($this->add($other));

		$this->assertSame($before, array_keys(WC()->cart->get_cart()));
		$this->assertSame(array( self::IN_CART ), $this->errors());
	}

	/** @dataProvider others */
	public function test_a_request_does_not_join_another_cart(string $other): void
	{
		$this->mode_on();
		$this->assertTrue($this->add($other));
		$before = array_keys(WC()->cart->get_cart());

		$this->assertFalse($this->request($this->site_vehicle));
		$this->assertFalse($this->request($this->site_vehicle));

		$this->assertSame($before, array_keys(WC()->cart->get_cart()));
		$this->assertSame(array( self::ARRIVING ), $this->errors());
	}

	public function test_two_site_vehicles_share_a_request(): void
	{
		$this->mode_on();
		$second = $this->pickup_vehicle('Second Egea');

		$this->assertTrue($this->request($this->site_vehicle));
		$this->assertTrue($this->request($second));
		$this->assertTrue($this->request($second, array( 'pickup_date' => '2031-05-19', 'dropoff_date' => '2031-05-21' )));

		do_action('woocommerce_check_cart_items');
		$this->assertCount(3, WC()->cart->get_cart());
		$this->assertFalse(RequestCartRule::is_mixed());
		$this->assertSame(array(), $this->errors());
		$this->assertFalse($this->store_api_errors()->has_errors());
	}

	public function test_the_same_rental_chosen_again_replaces_its_line(): void
	{
		$this->mode_on();

		$this->assertTrue($this->request($this->site_vehicle));
		$this->assertTrue($this->request($this->site_vehicle));
		$this->assertTrue($this->request($this->site_vehicle, array( 'dropoff_date' => '2031-05-15', 'total_price' => 300.0 )));

		$lines = array_values(WC()->cart->get_cart());
		$this->assertCount(1, $lines);
		$this->assertSame('2031-05-15', $lines[0]['mhmrentiva_booking_data']['dropoff_date']);
		$this->assertSame(array(), $this->errors());
	}

	/** A line the new one replaces does not stand in its way, whoever owned the vehicle when it was chosen. */
	public function test_a_replaced_line_is_not_another_item(): void
	{
		$this->mode_on();
		$this->assertTrue($this->add('vendor'));
		$key = (string) array_key_first(WC()->cart->get_cart());

		$this->assertFalse(RequestCartRule::admits_booking($this->rental_data($this->site_vehicle)));
		$this->assertTrue(RequestCartRule::admits_booking($this->rental_data($this->site_vehicle), array( $key )));
	}

	public function test_a_cart_mixed_before_the_mode_stops_on_checkout_and_store_api(): void
	{
		$this->assertTrue($this->request($this->site_vehicle));
		$this->assertTrue($this->add('product'));
		$this->mode_on();

		do_action('woocommerce_check_cart_items');
		do_action('woocommerce_check_cart_items');

		$this->assertSame(array( self::IN_CART ), $this->errors(), 'Said once.');
		$errors = $this->store_api_errors();
		$this->assertSame('mhmrentiva_request_not_alone', RequestCartRule::ERROR_CODE);
		$this->assertSame(array( self::IN_CART ), $errors->get_error_messages(RequestCartRule::ERROR_CODE));
		$this->assertCount(2, WC()->cart->get_cart());
	}

	/** Two rules refuse this cart; the customer reads one of them. */
	public function test_a_vendor_vehicle_paid_online_beside_a_request_gives_one_message(): void
	{
		add_filter('mhmrentiva_vehicle_remaining_policy', fn ($policy, $id) => $id === $this->vendor_vehicle ? 'online' : $policy, 10, 2);
		$this->force_line($this->rental_data($this->site_vehicle));
		$this->force_line($this->rental_data($this->vendor_vehicle));
		$this->mode_on();
		$this->assertTrue(RemainingCartRule::is_mixed(), 'Fixture: the online rule refuses this cart too.');

		do_action('woocommerce_check_cart_items');

		$this->assertSame(array( self::IN_CART ), $this->errors());
		$this->assertSame(array( RequestCartRule::ERROR_CODE ), $this->store_api_errors()->get_error_codes());

		// Neither may a third thing be added, for one reason.
		wc_clear_notices();
		$this->assertFalse($this->add('product'));
		$this->assertSame(array( self::IN_CART ), $this->errors());
	}

	public function test_a_coupon_is_valid_on_a_request(): void
	{
		$this->mode_on();
		$this->assertTrue($this->request($this->site_vehicle));
		$coupon = new \WC_Coupon();
		$coupon->set_code('request-ten');
		$coupon->set_discount_type('fixed_cart');
		$coupon->set_amount(10);
		$coupon->save();

		$this->assertTrue(WC()->cart->apply_coupon('request-ten'));
		$this->assertSame(190.0, (float) WC()->cart->get_total('edit'));
	}

	/** The request's own rules live in the classic form; the block page draws it whatever the cart setting says. */
	public function test_the_checkout_block_page_draws_the_classic_form_for_a_request(): void
	{
		$this->mode_on();
		$this->pickup_settings['mhmrentiva_classic_cart'] = '0';
		$this->assertTrue($this->request($this->site_vehicle));

		$drawn = CheckoutJourney::pre_render_block(null, array( 'blockName' => 'woocommerce/checkout' ));

		$this->assertIsString($drawn);
		$this->assertStringNotContainsString('wp-block-woocommerce-checkout', $drawn);
		$this->assertStringContainsString('woocommerce', $drawn);
	}

	public function test_switch_off_leaves_mixed_carts_alone(): void
	{
		$this->store_pickup_mode();

		$this->assertTrue($this->request($this->site_vehicle));
		$this->assertTrue($this->add('product'));
		$this->assertTrue($this->add('vendor'));
		do_action('woocommerce_check_cart_items');

		$this->assertFalse(RequestCartRule::is_mixed());
		$this->assertCount(3, WC()->cart->get_cart());
		$this->assertSame(array(), $this->errors());
		$this->assertFalse($this->store_api_errors()->has_errors());
	}

	// ----------------------------------------------------------- fixtures

	/** @param array<string, mixed> $extra */
	private function request(int $vehicle_id, array $extra = array()): bool
	{
		$data = $this->rental_data($vehicle_id, $extra);

		return WooCommerceBridge::add_booking_data_to_cart($data, (float) $data['total_price']);
	}

	private function add(string $other): bool
	{
		if ('product' === $other) {
			$product = $this->shop_product();

			return apply_filters('woocommerce_add_to_cart_validation', true, $product, 1)
				&& is_string(WC()->cart->add_to_cart($product, 1));
		}

		return 'transfer' === $other
			? $this->request($this->site_vehicle, array( 'booking_type' => 'transfer', 'pickup_date' => '2031-06-02', 'dropoff_date' => '2031-06-02', 'dropoff_time' => '12:00' ))
			: $this->request($this->vendor_vehicle);
	}

	/** @param array<string, mixed> $rental */
	private function force_line(array $rental): void
	{
		$this->assertIsString(WC()->cart->add_to_cart(WooCommerceBridge::get_booking_product_id(), 1, 0, array(), $this->line($rental)));
	}

	private function store_api_errors(): \WP_Error
	{
		$errors = new \WP_Error();
		do_action('woocommerce_store_api_cart_errors', $errors, WC()->cart);

		return $errors;
	}

	/** @return list<string> */
	private function errors(): array
	{
		return array_values(array_map(static fn ($notice): string => (string) $notice['notice'], wc_get_notices('error')));
	}
}
