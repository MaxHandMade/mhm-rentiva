<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\WooCommerce;

use MHMRentiva\Admin\Payment\WooCommerce\RentalCheckoutLook;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * PR K Task 3 (R10, R12-R16): the hooks rvs-checkout.css relies on and the
 * words the cart, checkout and thank-you pages carry for one rental. Plugin
 * hooks are not registered under PHPUnit, so each test adds what it reads.
 *
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\RentalCheckoutLook
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge
 */
final class RentalCheckoutLookTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;

	private \WC_Product $product;

	/** @var mixed */
	private $scripts_before = null;

	public function setUp(): void
	{
		parent::setUp();

		$this->require_woocommerce();
		$this->product = $this->ensure_booking_product('100');

		wc_load_cart();
		WC()->cart->empty_cart();
		$this->scripts_before  = $GLOBALS['wp_scripts'] ?? null;
		$GLOBALS['wp_scripts'] = null;
	}

	public function tearDown(): void
	{
		if (function_exists('WC') && WC()->cart) {
			WC()->cart->empty_cart();
		}
		RentalCheckoutLook::close_cart_heads();
		$GLOBALS['wp_scripts'] = $this->scripts_before;
		remove_all_filters('woocommerce_is_checkout');
		remove_all_filters('woocommerce_is_cart');
		remove_all_filters('woocommerce_is_order_received_page');
		remove_all_filters('mhmrentiva_empty_cart_to_vehicles');
		remove_all_filters('mhmrentiva_vehicles_page_url');
		remove_all_actions('woocommerce_before_cart_table');
		remove_all_actions('woocommerce_after_cart_table');
		if (! has_action('woocommerce_cart_is_empty', 'wc_empty_cart_message')) {
			add_action('woocommerce_cart_is_empty', 'wc_empty_cart_message', 10);
		}
		unset($GLOBALS['wp']->query_vars['order-received'], $_GET['key']);
		update_option('woocommerce_calc_taxes', 'no');
		update_option('woocommerce_prices_include_tax', 'no');
		update_option('woocommerce_tax_display_cart', 'incl');
		delete_option('mhmrentiva_settings');
		wp_set_current_user(0);
		parent::tearDown();
	}

	/**
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	private function rental_data(array $extra = array()): array
	{
		return array_merge(
			array(
				'vehicle_id'         => self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish' )),
				'pickup_date'        => '2030-11-06',
				'pickup_time'        => '10:00',
				'dropoff_date'       => '2030-11-09',
				'dropoff_time'       => '10:00',
				'payment_type'       => 'deposit',
				'total_price'        => 1000.0,
				'deposit_amount'     => 200.0,
				'remaining_amount'   => 800.0,
				'deposit_percentage' => 20,
				'rental_days'        => 3,
			),
			$extra
		);
	}

	/**
	 * @param array<string, mixed> $extra
	 */
	private function add_rental(array $extra = array()): void
	{
		$key = WC()->cart->add_to_cart(
			$this->product->get_id(),
			1,
			0,
			array(),
			array(
				'mhmrentiva_booking_data'    => $this->rental_data($extra),
				'mhmrentiva_booking_price'   => 200.0,
				'mhmrentiva_booking_pending' => true,
			)
		);
		$this->assertIsString($key);
	}

	private function add_product(): void
	{
		$product = new \WC_Product_Simple();
		$product->set_name('Sunglasses');
		$product->set_regular_price('25');
		$product->save();

		$this->assertIsString(WC()->cart->add_to_cart($product->get_id(), 1));
	}

	/**
	 * @param array<string, mixed>|null $line
	 */
	private function order(?array $line, string $method = 'bacs', int $customer = 0): \WC_Order
	{
		$order = wc_create_order(array( 'customer_id' => $customer ));
		$item  = new \WC_Order_Item_Product();
		$item->set_product($this->product);
		$item->set_quantity(1);
		$item->set_total(200.0);
		if (null !== $line) {
			$item->add_meta_data('_mhmrentiva_booking_data', $line);
		}
		$order->add_item($item);
		$order->set_payment_method($method);
		$order->calculate_totals();
		$order->save();

		return $order;
	}

	private function capture(callable $draw): string
	{
		ob_start();
		$draw();

		return (string) ob_get_clean();
	}

	// ------------------------------------------------------------ line class

	public function test_a_rentiva_cart_line_carries_the_line_class_and_a_shop_line_does_not(): void
	{
		$this->assertSame('cart_item rvs-cart-line', RentalCheckoutLook::line_class('cart_item', array( 'mhmrentiva_booking_data' => array() )));
		$this->assertSame('cart_item rvs-cart-line', RentalCheckoutLook::line_class('cart_item', array( 'mhmrentiva_booking_id' => 5 )));
		$this->assertSame('cart_item', RentalCheckoutLook::line_class('cart_item', array( 'product_id' => 9 )));
	}

	public function test_a_rentiva_order_line_carries_the_line_class(): void
	{
		$rental = $this->order($this->rental_data());
		$shop   = $this->order(null);

		$this->assertSame('order_item rvs-cart-line', RentalCheckoutLook::order_line_class('order_item', current($rental->get_items())));
		$this->assertSame('order_item', RentalCheckoutLook::order_line_class('order_item', current($shop->get_items())));
	}

	// --------------------------------------------------- cart heads (canvas)

	public function test_one_rental_cart_names_its_columns_rental_and_due_now_and_nothing_after(): void
	{
		add_filter('woocommerce_is_cart', '__return_true');
		add_action('woocommerce_before_cart_table', array( RentalCheckoutLook::class, 'open_cart_heads' ), 10, 0);
		add_action('woocommerce_after_cart_table', array( RentalCheckoutLook::class, 'close_cart_heads' ), 10, 0);
		$this->add_rental();
		WC()->cart->calculate_totals();

		$html = $this->capture(static fn() => wc_get_template('cart/cart.php'));

		$this->assertMatchesRegularExpression('/<th scope="col" class="product-name">Rental<\/th>/', $html);
		$this->assertMatchesRegularExpression('/<th scope="col" class="product-subtotal">Due now<\/th>/', $html);
		$this->assertStringContainsString('data-title="Due now"', $html);
		$this->assertSame('Subtotal', __('Subtotal', 'woocommerce'), 'The window closed with the table.');
		$this->assertFalse(has_filter('gettext_woocommerce', array( RentalCheckoutLook::class, 'relabel_head' )));
	}

	public function test_a_mixed_cart_keeps_woocommerce_column_names(): void
	{
		add_filter('woocommerce_is_cart', '__return_true');
		$this->add_rental();
		$this->add_product();

		RentalCheckoutLook::open_cart_heads();

		$this->assertSame('Product', __('Product', 'woocommerce'));
		$this->assertFalse(has_filter('gettext_woocommerce', array( RentalCheckoutLook::class, 'relabel_head' )));
	}

	// ------------------------------------------------------ empty cart (R13)

	public function test_the_empty_cart_sends_the_customer_to_the_vehicles(): void
	{
		add_filter('mhmrentiva_vehicles_page_url', static fn() => 'http://example.org/vehicles/');

		$html = $this->capture(static fn() => RentalCheckoutLook::render_empty_cart());

		$this->assertStringContainsString('wc-empty-cart-message', $html, 'cart.js looks for this wrapper after the last removal (B2).');
		$this->assertStringContainsString('rvs-cart-empty', $html);
		$this->assertStringContainsString('href="http://example.org/vehicles/"', $html);
		$this->assertStringContainsString('Browse vehicles', $html);
		$this->assertFalse(has_action('woocommerce_cart_is_empty', 'wc_empty_cart_message'), 'WooCommerce\'s own notice is not drawn twice.');
		$this->assertSame('http://example.org/vehicles/', RentalCheckoutLook::return_to_shop_url('http://example.org/shop/'));
		$this->assertSame('Browse vehicles', RentalCheckoutLook::return_to_shop_text('Return to shop'));
	}

	public function test_a_shop_that_turns_it_off_keeps_woocommerce_empty_cart(): void
	{
		add_filter('mhmrentiva_empty_cart_to_vehicles', '__return_false');

		$this->assertSame('', $this->capture(static fn() => RentalCheckoutLook::render_empty_cart()));
		$this->assertSame(10, has_action('woocommerce_cart_is_empty', 'wc_empty_cart_message'));
		$this->assertSame('http://example.org/shop/', RentalCheckoutLook::return_to_shop_url('http://example.org/shop/'));
		$this->assertSame('Return to shop', RentalCheckoutLook::return_to_shop_text('Return to shop'));
	}

	// --------------------------------------------------- thank-you (R14, m1)

	public function test_a_rental_order_received_page_draws_its_heading_once_and_a_booking_sentence(): void
	{
		$order = $this->order($this->rental_data());

		// The journey draws the heading; the page title stays
		// WooCommerce's, so a theme that prints it never repeats the heading.
		RentalCheckoutLook::register();
		$this->assertFalse(has_filter('woocommerce_endpoint_order-received_title'));
		$html = $this->capture(static fn() => \MHMRentiva\Admin\Payment\WooCommerce\CheckoutJourney::render_thankyou($order->get_id()));
		$this->assertSame(1, substr_count($html, 'Your booking is received'));

		$this->assertStringContainsString('We have your booking', (string) RentalCheckoutLook::order_received_text('Thank you.', $order));
		$shop = $this->order(null);
		$this->assertSame('Thank you.', RentalCheckoutLook::order_received_text('Thank you.', $shop));
	}

	/** @return array<string,array{string,string}> status => the sentence the page must show */
	public function ended_statuses(): array
	{
		return array(
			// Both WooCommerce templates print their own failure message.
			'failed'    => array( 'failed', 'WOOCOMMERCE' ),
			// The classic template would say "Your order has been received".
			'cancelled' => array( 'cancelled', 'This booking has been cancelled.' ),
			'refunded'  => array( 'refunded', 'This booking has been refunded.' ),
		);
	}

	/**
	 * A rental order that ended without a booking -- payment failed, the order
	 * was cancelled or refunded -- says nothing of a booking received: neither
	 * the thank-you sentence nor the journey heading. A cancelled or refunded
	 * one says so, on the classic template too, whose own sentence for every
	 * status but failed is "Thank you. Your order has been received."
	 *
	 * @dataProvider ended_statuses
	 */
	public function test_an_order_that_ended_without_a_booking_does_not_say_it_has_one(string $status, string $sentence): void
	{
		$order = $this->order($this->rental_data());
		$order->set_status($status);
		$order->save();

		$woocommerce = 'Thank you. Your order has been received.';
		$this->assertSame('WOOCOMMERCE' === $sentence ? $woocommerce : $sentence, RentalCheckoutLook::order_received_text($woocommerce, $order), "$status: the thank-you sentence.");

		RentalCheckoutLook::register();
		$html = $this->capture(static fn() => \MHMRentiva\Admin\Payment\WooCommerce\CheckoutJourney::render_thankyou($order->get_id()));
		$this->assertStringNotContainsString('Your booking is received', $html, "$status: the journey heading says the booking is received.");
		$this->assertStringNotContainsString('rvs-journey__headline', $html, "$status: a journey heading is drawn.");
	}

	public function test_an_order_of_two_rentals_gets_the_journey_with_a_card_each(): void
	{
		$order = wc_create_order();
		foreach (array( 'Opel Corsa', 'Renault Clio' ) as $title) {
			$item = new \WC_Order_Item_Product();
			$item->set_product($this->product);
			$item->set_quantity(1);
			$item->set_total(200.0);
			$item->add_meta_data('_mhmrentiva_booking_data', $this->rental_data(array( 'vehicle_id' => self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish', 'post_title' => $title )) )));
			$order->add_item($item);
		}
		$order->set_payment_method('bacs');
		$order->calculate_totals();
		$order->save();

		$html = $this->capture(static fn() => \MHMRentiva\Admin\Payment\WooCommerce\CheckoutJourney::render_thankyou($order->get_id()));
		$this->assertStringContainsString('Your bookings are received', $html);
		$this->assertStringContainsString('Opel Corsa', $html);
		$this->assertStringContainsString('Renault Clio', $html);

		add_filter('woocommerce_is_order_received_page', '__return_true');
		$this->visit('order-received', $order);
		$this->assertContains('rvs-rental', \MHMRentiva\Admin\Payment\WooCommerce\CheckoutJourney::body_class(array()));

		$bank = $this->capture(static fn() => RentalCheckoutLook::render_bank_transfer($order->get_id()));
		$this->assertStringContainsString('To send', $bank);
		$this->assertStringContainsString($this->kept(wc_price( (float) $order->get_total())), $bank, 'The order total, both lines.');
	}

	public function test_a_wrong_order_key_says_nothing_about_the_order(): void
	{
		$order = $this->order($this->rental_data());
		add_filter('woocommerce_is_order_received_page', '__return_true');
		$GLOBALS['wp']->query_vars['order-received'] = (string) $order->get_id();

		$_GET['key'] = 'wc_order_guessed';
		$this->assertNotContains('rvs-rental', \MHMRentiva\Admin\Payment\WooCommerce\CheckoutJourney::body_class(array()), 'A wrong order key does not add the rental body class.');

		$this->visit('order-received', $order);
		$this->assertContains('rvs-rental', \MHMRentiva\Admin\Payment\WooCommerce\CheckoutJourney::body_class(array()));
	}

	/**
	 * A price as the template keeps it (PriceDisplay::allowed_html()).
	 */
	private function kept(string $price): string
	{
		return wp_kses($price, \MHMRentiva\Admin\Booking\Pricing\PriceDisplay::allowed_html());
	}

	private function visit(string $endpoint, \WC_Order $order): void
	{
		$GLOBALS['wp']->query_vars[ $endpoint ] = (string) $order->get_id();
		$_GET['key']                            = $order->get_order_key();
	}

	// ------------------------------------------------- bank transfer (R10)

	public function test_a_guest_bank_order_names_the_deposit_to_send_and_emails_the_receipt(): void
	{
		update_option('woocommerce_email_from_address', 'shop@example.org');
		$order = $this->order($this->rental_data());

		$html = $this->capture(static fn() => RentalCheckoutLook::render_bank_transfer($order->get_id()));

		$this->assertStringContainsString('Deposit to send (', $html);
		$this->assertStringContainsString('Due at pickup', $html);
		$this->assertStringContainsString('<strong>' . $order->get_order_number() . '</strong>', $html);
		$this->assertStringContainsString('mailto:shop@example.org', $html);
		$this->assertStringNotContainsString('Upload receipt', $html, 'A guest has no account page.');
	}

	/**
	 * The bank must receive the order's total. Prices without
	 * tax and a 20% rate, a coupon and a fee: the net snapshot deposit (200) is
	 * not what the order charges.
	 */
	public function test_the_figure_to_send_is_the_order_total_in_the_order_currency(): void
	{
		update_option('woocommerce_calc_taxes', 'yes');
		update_option('woocommerce_prices_include_tax', 'no');
		update_option('woocommerce_tax_display_cart', 'excl');
		\WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate'          => '20.0000',
				'tax_rate_name'     => 'KDV',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '1',
				'tax_rate_class'    => '',
			)
		);
		$coupon = new \WC_Coupon();
		$coupon->set_code('prk-ten');
		$coupon->set_discount_type('fixed_cart');
		$coupon->set_amount(10);
		$coupon->save();

		$order = $this->order($this->rental_data());
		$fee   = new \WC_Order_Item_Fee();
		$fee->set_name('Airport fee');
		$fee->set_total(30.0);
		$fee->set_tax_status('taxable');
		$order->add_item($fee);
		$order->set_currency('EUR');
		$order->calculate_totals();
		$order->apply_coupon('prk-ten');
		$order->save();
		$order = wc_get_order($order->get_id());

		$this->assertNotEqualsWithDelta(200.0, (float) $order->get_total(), 0.001, 'The setup: the order does not charge the net deposit.');
		$this->assertGreaterThan(0.0, (float) $order->get_total_tax());
		$this->assertGreaterThan(0.0, (float) $order->get_discount_total());

		$html = $this->capture(static fn() => RentalCheckoutLook::render_bank_transfer($order->get_id()));

		$this->assertStringContainsString('Deposit to send (', $html, 'The label still says deposit.');
		$this->assertStringContainsString($this->kept(wc_price( (float) $order->get_total(), array( 'currency' => 'EUR' ))), $html);
		$this->assertStringNotContainsString($this->kept(wc_price(200.0, array( 'currency' => 'EUR' ))), $html);

		// The summary card's deposit row above says the same figure.
		$summary = $this->capture(static fn() => \MHMRentiva\Admin\Payment\WooCommerce\CheckoutJourney::render_thankyou($order->get_id()));
		$this->assertStringContainsString($this->kept(wc_price( (float) $order->get_total(), array( 'currency' => 'EUR' ))), $summary);
	}

	/**
	 * PR bot P2: once the shop confirms the transfer (processing with a paid
	 * date, or completed), the thank-you page asks for no money and no receipt
	 * -- the deposit label already reads "Deposit paid" by the same rule.
	 */
	public function test_a_confirmed_bank_payment_asks_for_nothing_more(): void
	{
		foreach (array( 'processing', 'completed' ) as $status) {
			$order = $this->order($this->rental_data());
			$order->set_date_paid(time());
			$order->set_status($status);
			$order->save();

			$this->assertSame(\MHMRentiva\Admin\Payment\WooCommerce\RentalMoneyLabels::STATE_PAID, \MHMRentiva\Admin\Payment\WooCommerce\RentalMoneyLabels::order_state($order));
			$this->assertSame('', $this->capture(static fn() => RentalCheckoutLook::render_bank_transfer($order->get_id())), $status);
		}

		$waiting = $this->order($this->rental_data());
		$waiting->set_status('on-hold');
		$waiting->save();
		$this->assertStringContainsString('Deposit to send (', $this->capture(static fn() => RentalCheckoutLook::render_bank_transfer($waiting->get_id())), 'Still waiting: the card stays.');
	}

	/**
	 * A bank transfer has until the payment deadline: the sweep cancels an
	 * unpaid booking that long after it was made. The customer is told the
	 * time on the page that hands them the bank details.
	 */
	private function bank_order_with_booking(array $order_meta = array()): \WC_Order
	{
		$booking = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_booking',
			'post_status' => 'publish',
		));
		update_post_meta($booking, '_mhmrentiva_status', 'pending');
		update_post_meta($booking, '_mhmrentiva_payment_status', 'pending');

		$order = $this->order($this->rental_data());
		$order->update_meta_data('_mhmrentiva_booking_id', $booking);
		foreach ($order_meta as $key => $value) {
			$order->update_meta_data($key, $value);
		}
		$order->save();

		return $order;
	}

	private function deadline_settings(string $enabled, int $minutes = 30): void
	{
		\MHMRentiva\Admin\Settings\Core\SettingsCore::set('mhmrentiva_booking_auto_cancel_enabled', $enabled);
		\MHMRentiva\Admin\Settings\Core\SettingsCore::set('mhmrentiva_booking_payment_deadline_minutes', $minutes);
	}

	public function test_a_bank_transfer_names_the_time_its_booking_is_held_until(): void
	{
		$this->deadline_settings('1', 45);
		$order = $this->bank_order_with_booking();
		$post  = get_post(\MHMRentiva\Admin\Payment\WooCommerce\CheckoutJourney::booking_id_of($order));
		$until = strtotime($post->post_date_gmt . ' UTC') + 45 * MINUTE_IN_SECONDS;

		$html = $this->capture(static fn() => RentalCheckoutLook::render_bank_transfer($order->get_id()));

		$this->assertStringContainsString('Send by', $html);
		$this->assertStringContainsString(wp_date(get_option('date_format') . ' ' . get_option('time_format'), $until), $html, 'The day too, also when it is today: the page is read again later.');
		$this->assertStringContainsString('If the payment is not approved by then, the booking is cancelled automatically.', $html);
	}

	/**
	 * An order of two rentals names one booking in its own meta (the last
	 * one written). When that one is confirmed, the other is still swept:
	 * the card names the earliest deadline among the order's bookings.
	 */
	public function test_an_order_of_two_rentals_names_the_deadline_of_the_unpaid_one(): void
	{
		$this->deadline_settings('1', 30);
		$order   = $this->bank_order_with_booking();
		$pending = \MHMRentiva\Admin\Payment\WooCommerce\CheckoutJourney::booking_id_of($order);
		foreach ($order->get_items() as $item) {
			$item->update_meta_data('_mhmrentiva_booking_id', $pending);
			$item->save();
		}
		$confirmed = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($confirmed, '_mhmrentiva_status', 'confirmed');
		update_post_meta($confirmed, '_mhmrentiva_payment_status', 'paid');
		$order->update_meta_data('_mhmrentiva_booking_id', $confirmed);
		$order->save();

		$html = $this->capture(static fn() => RentalCheckoutLook::render_bank_transfer($order->get_id()));

		$this->assertStringContainsString('Send by', $html);
	}

	public function test_no_deadline_when_the_site_does_not_cancel_unpaid_bookings(): void
	{
		$this->deadline_settings('0');
		$order = $this->bank_order_with_booking();

		$html = $this->capture(static fn() => RentalCheckoutLook::render_bank_transfer($order->get_id()));

		$this->assertStringContainsString('Deposit to send (', $html, 'Precondition: the card renders.');
		$this->assertStringNotContainsString('Send by', $html);
	}

	public function test_no_deadline_for_a_remainder_transfer(): void
	{
		$this->deadline_settings('1');
		$order = $this->bank_order_with_booking(array( '_mhmrentiva_is_remaining_payment' => '1' ));

		$html = $this->capture(static fn() => RentalCheckoutLook::render_bank_transfer($order->get_id()));

		$this->assertStringNotContainsString('Send by', $html, 'A remainder transfer is never cancelled by the sweep.');
	}

	public function test_no_deadline_once_it_has_passed(): void
	{
		$this->deadline_settings('1', 30);
		$order   = $this->bank_order_with_booking();
		$booking = \MHMRentiva\Admin\Payment\WooCommerce\CheckoutJourney::booking_id_of($order);
		wp_update_post(array(
			'ID'            => $booking,
			'post_date'     => get_date_from_gmt(gmdate('Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS)),
			'post_date_gmt' => gmdate('Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS),
		));

		$html = $this->capture(static fn() => RentalCheckoutLook::render_bank_transfer($order->get_id()));

		$this->assertStringNotContainsString('Send by', $html);
	}

	/** The receipt is uploaded in My Account; while that page is a draft, it is emailed. */
	public function test_the_owner_of_a_bank_order_uploads_the_receipt_in_my_account(): void
	{
		$account = self::factory()->post->create(array( 'post_type' => 'page', 'post_status' => 'publish' ));
		update_option('woocommerce_myaccount_page_id', $account);
		$user = self::factory()->user->create(array( 'role' => 'customer' ));
		wp_set_current_user($user);
		$order = $this->order($this->rental_data(), 'bacs', $user);

		$html = $this->capture(static fn() => RentalCheckoutLook::render_bank_transfer($order->get_id()));

		$this->assertStringContainsString('Upload receipt', $html);
		$this->assertStringNotContainsString('mailto:', $html);

		wp_update_post(array( 'ID' => $account, 'post_status' => 'draft' ));
		$html = $this->capture(static fn() => RentalCheckoutLook::render_bank_transfer($order->get_id()));
		$this->assertStringNotContainsString('Upload receipt', $html);
		$this->assertStringContainsString('mailto:', $html);
	}

	public function test_a_full_payment_bank_order_names_the_total_to_send_without_pickup(): void
	{
		$order = $this->order($this->rental_data(array( 'payment_type' => 'full', 'deposit_amount' => 0.0, 'remaining_amount' => 0.0 )));

		$html = $this->capture(static fn() => RentalCheckoutLook::render_bank_transfer($order->get_id()));

		$this->assertStringContainsString('To send', $html);
		$this->assertStringNotContainsString('Due at pickup', $html);
	}

	public function test_no_transfer_card_for_a_shop_order_or_a_failed_rental(): void
	{
		$this->assertSame('', $this->capture(fn() => RentalCheckoutLook::render_bank_transfer($this->order(null)->get_id())));

		$failed = $this->order($this->rental_data());
		$failed->update_status('failed');
		$this->assertSame('', $this->capture(static fn() => RentalCheckoutLook::render_bank_transfer($failed->get_id())));
	}

	/**
	 * WooCommerce's bank transfer gateway prints "Our bank details" on every
	 * bacs thank-you page, whatever the status: on a rental that was cancelled,
	 * that asks the customer to send money for nothing. A rental order that
	 * ended without a booking drops it; a live one keeps it.
	 */
	public function test_an_ended_rental_does_not_show_the_shops_bank_details(): void
	{
		$gateway = WC()->payment_gateways()->payment_gateways()['bacs'] ?? null;
		$this->assertInstanceOf(\WC_Gateway_BACS::class, $gateway, 'PREMISE: the bank transfer gateway is loaded.');
		$callback = array( $gateway, 'thankyou_page' );
		add_action('woocommerce_thankyou_bacs', $callback); // As the gateway registers it (a hook reset between tests may drop it).
		RentalCheckoutLook::register();

		$live = $this->order($this->rental_data());
		$live->update_status('on-hold');
		RentalCheckoutLook::drop_bank_details_with_nothing_to_send($live->get_id());
		$this->assertSame(10, has_action('woocommerce_thankyou_bacs', $callback), 'A live rental keeps the bank details.');

		$cancelled = $this->order($this->rental_data());
		$cancelled->update_status('cancelled');
		RentalCheckoutLook::drop_bank_details_with_nothing_to_send($cancelled->get_id());
		$this->assertFalse(has_action('woocommerce_thankyou_bacs', $callback), 'A cancelled rental still shows the bank details.');

		$this->assertSame(1, has_action('woocommerce_thankyou_bacs', array( RentalCheckoutLook::class, 'drop_bank_details_with_nothing_to_send' )), 'It runs before the gateway (10).');
	}

	/**
	 * "Our bank details" and "make your payment" on a booking whose transfer the
	 * shop has confirmed ask for the money a second time.
	 *
	 * @dataProvider paid_bank_orders
	 * @param list<string> $lines
	 */
	public function test_a_paid_bank_order_shows_the_bank_details_only_for_the_shops_own_goods(array $lines, bool $kept): void
	{
		$callback = array( WC()->payment_gateways()->payment_gateways()['bacs'], 'thankyou_page' );
		add_action('woocommerce_thankyou_bacs', $callback); // As the gateway registers it.

		$order = $this->order('shop' === $lines[0] ? null : $this->rental_data('transfer' === $lines[0] ? array( 'booking_type' => 'transfer' ) : array()));
		foreach (array_slice($lines, 1) as $line) {
			$item = new \WC_Order_Item_Product();
			$item->set_product($this->product);
			$item->set_total(200.0);
			if ('shop' !== $line) {
				$item->add_meta_data('_mhmrentiva_booking_data', $this->rental_data());
			}
			$order->add_item($item);
		}
		$order->set_date_paid(time());
		$order->set_status('processing');
		$order->save();

		RentalCheckoutLook::drop_bank_details_with_nothing_to_send($order->get_id());

		$this->assertSame($kept ? 10 : false, has_action('woocommerce_thankyou_bacs', $callback));
	}

	/** @return array<string, array{0: list<string>, 1: bool}> */
	public static function paid_bank_orders(): array
	{
		return array(
			'one rental'            => array( array( 'rental' ), false ),
			'two rentals'           => array( array( 'rental', 'rental' ), false ),
			'a transfer'            => array( array( 'transfer' ), false ),
			'a rental and a shirt'  => array( array( 'rental', 'shop' ), true ),
			'the shop\'s own order' => array( array( 'shop' ), true ),
		);
	}

	public function test_a_cancelled_shop_order_keeps_woocommerces_bank_details(): void
	{
		$gateway  = WC()->payment_gateways()->payment_gateways()['bacs'];
		$callback = array( $gateway, 'thankyou_page' );
		add_action('woocommerce_thankyou_bacs', $callback); // As the gateway registers it.

		$shop = $this->order(null);
		$shop->update_status('cancelled');
		RentalCheckoutLook::drop_bank_details_with_nothing_to_send($shop->get_id());
		$this->assertSame(10, has_action('woocommerce_thankyou_bacs', $callback), 'Only rental orders are Rentiva\'s to change.');
	}

	// ----------------------------------------- block image script (m3, R12)

	public function test_the_block_image_script_loads_only_where_a_cart_block_renders_with_a_booking(): void
	{
		RentalCheckoutLook::with_block_image_injector('<div></div>');
		$this->assertFalse(wp_script_is('mhm-rentiva-woocommerce-cart-block', 'enqueued'), 'No booking, no script.');

		$this->add_rental();
		$this->assertSame('<div></div>', RentalCheckoutLook::with_block_image_injector('<div></div>'));
		$this->assertTrue(wp_script_is('mhm-rentiva-woocommerce-cart-block', 'enqueued'));
	}

	public function test_the_block_image_script_has_no_inline_styles(): void
	{
		$js = (string) file_get_contents(MHMRENTIVA_PLUGIN_PATH . 'assets/js/payment/woocommerce-cart-block.js');

		$this->assertStringNotContainsString('style.cssText', $js);
		$this->assertStringNotContainsString('console.log', $js);
	}

	// ---------------------------------------------------- R12 (no inline style)

	public function test_the_vehicle_thumbnail_is_sized_by_class(): void
	{
		$html = WooCommerceBridge::set_universal_vehicle_thumbnail('<img>', array( 'mhmrentiva_booking_data' => array( 'vehicle_id' => 0 ) ), 'k');

		$this->assertStringContainsString('rvs-cart-thumb', $html);
		$this->assertStringNotContainsString('style=', $html);
	}

	public function test_return_to_cart_sits_beside_the_heading_for_a_rental_and_inside_the_review_otherwise(): void
	{
		$this->add_rental();
		$beside = $this->capture(static fn() => WooCommerceBridge::add_return_to_cart_link());
		$inside = $this->capture(static fn() => WooCommerceBridge::add_return_to_cart_link_in_review());
		$this->assertStringContainsString('mhm-return-cart-link', $beside);
		$this->assertStringNotContainsString('style=', $beside);
		$this->assertSame('', $inside);

		$this->add_product();
		$this->assertSame('', $this->capture(static fn() => WooCommerceBridge::add_return_to_cart_link()));
		$this->assertStringContainsString('mhm-return-cart-link', $this->capture(static fn() => WooCommerceBridge::add_return_to_cart_link_in_review()));

		WC()->cart->empty_cart();
		$this->add_product();
		$this->assertSame('', $this->capture(static fn() => WooCommerceBridge::add_return_to_cart_link_in_review()), 'A shop order gets no link.');
	}

	// --------------------------------------------------- billing grid (canvas)

	public function test_a_booking_checkout_locale_keeps_the_canvas_field_order(): void
	{
		add_filter('woocommerce_is_checkout', '__return_true');
		$this->add_rental();

		$all = WooCommerceBridge::booking_address_locale(
			array(
				'TR' => array( 'postcode' => array( 'priority' => 65 ) ),
				'US' => array( 'state' => array( 'label' => 'State' ) ),
			)
		);
		$this->assertSame(31, $all['TR']['postcode']['priority']);
		$this->assertSame(array( 'form-row-last' ), $all['TR']['postcode']['class']);
		$this->assertSame(21, $all['US']['state']['priority']);
		$this->assertSame('State', $all['US']['state']['label'], 'Labels stay the country\'s.');
		$this->assertArrayNotHasKey('city', $all['US'], 'A country entry gains no field it did not set.');

		$default = WooCommerceBridge::booking_address_locale(array( 'first_name' => array( 'priority' => 10 ), 'phone' => array( 'priority' => 100, 'required' => false ) ));
		$this->assertSame(50, $default['phone']['priority']);
		$this->assertTrue($default['phone']['required'], 'The booking\'s phone is required.');
		$this->assertSame(51, $default['email']['priority']);
	}

	public function test_a_booking_checkout_names_a_missing_field_by_its_own_label(): void
	{
		// WC_Checkout::validate_posted_data() names it "Billing %s" ("Fatura Ad
		// gerekli bir alandır."); a booking's checkout asks for the renter.
		$this->add_rental();
		WooCommerceBridge::open_field_label_window();
		$during = sprintf(_x('Billing %s', 'checkout-validation', 'woocommerce'), 'Phone');
		WooCommerceBridge::close_field_label_window();

		$this->assertSame('Phone', $during);
		$this->assertSame('Billing Phone', sprintf(_x('Billing %s', 'checkout-validation', 'woocommerce'), 'Phone'), 'The window closes with validation.');

		WC()->cart->empty_cart();
		$this->add_product();
		WooCommerceBridge::open_field_label_window();
		$shop = sprintf(_x('Billing %s', 'checkout-validation', 'woocommerce'), 'Phone');
		WooCommerceBridge::close_field_label_window();
		$this->assertSame('Billing Phone', $shop, 'The shop\'s own orders keep WooCommerce\'s wording.');
	}

	public function test_the_default_locale_carries_the_booking_labels(): void
	{
		add_filter('woocommerce_is_checkout', '__return_true');
		$this->add_rental();

		$default = WooCommerceBridge::booking_address_locale(array( 'first_name' => array( 'priority' => 10 ), 'city' => array( 'label' => 'Town / City' ), 'state' => array( 'label' => 'State / County' ) ));

		$this->assertSame('District / Neighborhood', $default['city']['label'], 'address-i18n.js puts this back, not "Town / City".');
		$this->assertSame('City', $default['state']['label']);
	}

	public function test_a_shop_checkout_locale_is_untouched(): void
	{
		add_filter('woocommerce_is_checkout', '__return_true');
		$this->add_product();

		$locale = array( 'TR' => array( 'postcode' => array( 'priority' => 65 ) ) );
		$this->assertSame($locale, WooCommerceBridge::booking_address_locale($locale));
	}
}
