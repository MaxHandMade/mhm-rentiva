<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Support;

use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\RequestCartRule;
use MHMRentiva\Admin\Payment\Pickup\RequestCheckout;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;

/**
 * A customer with a cart and a payment method, sent through WooCommerce's own
 * order creation (classic) and its own route (Store API).
 */
trait PickupCheckouts
{
	use PickupFixtures;
	use WooCommerceFixtures;

	protected int $site_vehicle;

	protected int $vendor_vehicle;

	/** @var list<int> Bookings left by earlier tests: the booking lock commits. */
	private array $earlier_bookings = array();

	protected function set_up_checkouts(): void
	{
		$this->require_woocommerce();
		$this->ensure_booking_product('1');
		$this->use_pickup_settings();
		$this->pickup_settings['mhmrentiva_rental_deposit_type'] = 'percentage';
		$this->pickup_settings['mhmrentiva_rental_deposit_rate'] = 10;
		// Read, not saved: the booking lock commits, and a saved option would stay for later classes.
		$options = array(
			'woocommerce_bacs_settings' => array( 'enabled' => 'yes', 'title' => 'Bank transfer' ),
			'woocommerce_cod_settings'  => array( 'enabled' => 'yes', 'title' => 'Cash on delivery', 'enable_for_virtual' => 'yes' ),
			'woocommerce_calc_taxes'    => 'no',
		);
		foreach ($options as $name => $value) {
			add_filter('pre_option_' . $name, static fn () => $value);
		}
		WooCommerceBridge::register();
		RequestCartRule::register();
		RequestCheckout::register();
		add_filter('woocommerce_store_api_disable_nonce_check', '__return_true');
		set_current_screen('front');
		wp_set_current_user(0);
		wc_load_cart();
		WC()->cart->empty_cart();
		WC()->session->set('order_awaiting_payment', null);
		WC()->session->set('store_api_draft_order', null);
		wc_clear_notices();
		WooCommerceBridge::reset_request_state();
		WC()->payment_gateways()->init();

		$this->earlier_bookings = $this->booking_ids();

		$this->site_vehicle   = $this->pickup_vehicle();
		$this->vendor_vehicle = $this->pickup_vehicle('Vendor Clio');
		$this->vendor_vehicles($this->vendor_vehicle);
	}

	protected function tear_down_checkouts(): void
	{
		WC()->cart->empty_cart();
		WC()->session->set('order_awaiting_payment', null);
		WC()->session->set('store_api_draft_order', null);
		wc_clear_notices();
		WooCommerceBridge::reset_request_state();
		unset($GLOBALS['wp']->query_vars['order-pay'], $_GET['key'], $_POST['woocommerce_pay'], $_POST['payment_method'], $_REQUEST['woocommerce-pay-nonce']);
		WC()->payment_gateways()->init();
	}

	/** The owner turns the mode on; the next request lists the gateways anew. */
	protected function turn_on(): void
	{
		$this->mode_on();
		WC()->payment_gateways()->init();
	}

	protected function turn_off(): void
	{
		$this->mode_off();
		WC()->payment_gateways()->init();
	}

	/** @param array<string, mixed> $data rental_data() or deposit_data(). */
	protected function choose(array $data): void
	{
		$this->assertTrue(WooCommerceBridge::add_booking_data_to_cart($data, (float) ( 'deposit' === $data['payment_type'] ? $data['deposit_amount'] : $data['total_price'] )));
		WC()->cart->calculate_totals();
	}

	/** Past the cart's own rules: a cart filled before the mode, or through another plugin. */
	protected function choose_product(): void
	{
		$this->assertIsString(WC()->cart->add_to_cart($this->shop_product(), 1));
		WC()->cart->calculate_totals();
	}

	protected function free_coupon(): void
	{
		$coupon = new \WC_Coupon();
		$coupon->set_code('everything');
		$coupon->set_discount_type('percent');
		$coupon->set_amount(100);
		$coupon->save();
		$this->assertTrue(WC()->cart->apply_coupon('everything'));
		$this->assertSame(0.0, (float) WC()->cart->get_total('edit'), 'Fixture: free.');
		wc_clear_notices();
	}

	/** @return array<string, string> */
	private function address(): array
	{
		return array(
			'first_name' => 'Jane',
			'last_name'  => 'Customer',
			'address_1'  => 'Street 1',
			'city'       => 'Istanbul',
			'postcode'   => '34000',
			'country'    => 'TR',
			'state'      => 'TR34',
			'email'      => $this->customer_email,
			'phone'      => '5551234567',
		);
	}

	/** The errors WC_Checkout collects for a submission with this method. */
	protected function classic_errors(string $method): \WP_Error
	{
		$errors = new \WP_Error();
		if (WC()->cart->needs_payment() && ! isset(WC()->payment_gateways()->get_available_payment_gateways()[ $method ])) {
			$errors->add('payment', 'Invalid payment method.');
		}
		do_action('woocommerce_after_checkout_validation', array( 'payment_method' => $method ), $errors);

		return $errors;
	}

	/**
	 * WC_Checkout::process_checkout() after its validation: WooCommerce writes
	 * or resumes the order, the plugin books, the gateway answers. The gateway
	 * can be told to stop before it answers (a card that was not entered).
	 *
	 * @throws \Exception When the plugin stops the order.
	 */
	protected function classic(string $method, bool $gateway_answers = true): \WC_Order
	{
		// process_checkout() has announced itself by now; its listeners (the
		// validation) are not what these tests send again.
		global $wp_actions;
		$announced                                  = $wp_actions['woocommerce_checkout_process'] ?? 0;
		$wp_actions['woocommerce_checkout_process'] = $announced + 1; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		try {
			return $this->place_classic($method, $gateway_answers);
		} finally {
			$wp_actions['woocommerce_checkout_process'] = $announced; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
	}

	private function place_classic(string $method, bool $gateway_answers): \WC_Order
	{
		$data = array( 'payment_method' => $method, 'createaccount' => 0, 'order_comments' => '', 'ship_to_different_address' => false, 'shipping_method' => '', 'terms' => 0 );
		foreach ($this->address() as $key => $value) {
			$data[ 'billing_' . $key ] = $value;
		}
		WC()->cart->calculate_totals();
		$order_id = WC()->checkout()->create_order($data);
		$this->assertIsInt($order_id, is_wp_error($order_id) ? $order_id->get_error_message() : '');
		$order = wc_get_order($order_id);
		do_action('woocommerce_checkout_order_processed', $order_id, $data, $order);
		if (apply_filters('woocommerce_cart_needs_payment', $order->needs_payment(), WC()->cart)) {
			WC()->session->set('order_awaiting_payment', $order_id);
			if ($gateway_answers) {
				$result = WC()->payment_gateways()->get_available_payment_gateways()[ $method ]->process_payment($order_id);
				$this->assertSame('success', $result['result']);
			}
		} else {
			$order->payment_complete();
		}

		return wc_get_order($order_id);
	}

	/**
	 * POST /wc/store/v1/checkout, or /checkout/{id} for an order that exists.
	 *
	 * @param string|null $method Null sends no method at all.
	 */
	protected function store_api(?string $method, ?\WC_Order $order = null): \WP_REST_Response
	{
		$body = array( 'billing_address' => $this->address(), 'shipping_address' => $this->address() );
		if (null !== $method) {
			$body['payment_method'] = $method;
		}
		if (null !== $order) {
			$body += array( 'key' => $order->get_order_key(), 'billing_email' => $this->customer_email );
		}
		$request = new \WP_REST_Request('POST', '/wc/store/v1/checkout' . ( null !== $order ? '/' . $order->get_id() : '' ));
		$request->set_header('Content-Type', 'application/json');
		$request->set_body( (string) wp_json_encode($body));

		// WooCommerce tells a Store API request by its address.
		$address                = $_SERVER['REQUEST_URI'] ?? null;
		$_SERVER['REQUEST_URI'] = '/' . rest_get_url_prefix() . $request->get_route();
		// A server of its own, as every request has: one left by an earlier test
		// lists that test's payment methods, and WooCommerce's payment handler,
		// hooked while that server started, went with that test's hooks.
		$server                    = $GLOBALS['wp_rest_server'] ?? null;
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		try {
			return rest_get_server()->dispatch($request);
		} finally {
			$GLOBALS['wp_rest_server'] = $server; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			if (null === $address) {
				unset($_SERVER['REQUEST_URI']);
			} else {
				$_SERVER['REQUEST_URI'] = $address;
			}
		}
	}

	/** Place the cart by either route; the order as it ends. */
	protected function send(string $route, string $method): \WC_Order
	{
		if ('classic' === $route) {
			return $this->classic($method);
		}
		$response = $this->store_api($method);
		$this->assertSame(200, $response->get_status(), (string) wp_json_encode($response->get_data()));

		return wc_get_order( (int) $response->get_data()['order_id']);
	}

	/** @return list<int> The bookings this test made. */
	protected function all_bookings(): array
	{
		return array_values(array_diff($this->booking_ids(), $this->earlier_bookings));
	}

	/** @return list<int> */
	private function booking_ids(): array
	{
		return array_map('intval', get_posts(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC' )));
	}

	/** An order that exists, for a guest who can pay it. */
	protected function guest_order(\WC_Order $order, string $method = ''): \WC_Order
	{
		$order->set_billing_email($this->customer_email);
		$order->set_payment_method($method);
		$order->set_status('pending');
		$order->save();

		return wc_get_order($order->get_id());
	}

	/** The classic order-pay form, posted with this method. */
	protected function pay_form(\WC_Order $order, string $method): void
	{
		$GLOBALS['wp']->query_vars['order-pay'] = (string) $order->get_id();
		$_GET['key']                            = $order->get_order_key();
		$_POST['woocommerce_pay']               = '1';
		$_POST['payment_method']                = $method;
		$_REQUEST['woocommerce-pay-nonce']      = wp_create_nonce('woocommerce-pay');
		wc_clear_notices();
		// A payment that went through redirects and exits; pay_action() catches an Exception.
		$paid = static function (): string {
			throw new \AssertionError('The payment went through.');
		};
		add_filter('wp_redirect', $paid);
		$level = ob_get_level();
		\WC_Form_Handler::pay_action();
		remove_filter('wp_redirect', $paid);
		while (ob_get_level() > $level) {
			ob_end_clean();
		}
	}

	/** The order-pay page of this order. */
	protected function pay_page(\WC_Order $order): void
	{
		add_filter('woocommerce_is_checkout', '__return_true');
		$GLOBALS['wp']->query_vars['order-pay'] = (string) $order->get_id();
		$_GET['key']                            = $order->get_order_key();
	}

	/** @return list<string> */
	protected function offered(): array
	{
		return array_map('strval', array_keys(WC()->payment_gateways()->get_available_payment_gateways()));
	}

	/** @return list<string> */
	protected function error_notices(): array
	{
		return array_values(array_map(static fn ($notice): string => (string) $notice['notice'], wc_get_notices('error')));
	}
}
