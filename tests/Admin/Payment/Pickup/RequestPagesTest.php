<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Pickup;

use MHMRentiva\Admin\Frontend\Shortcodes\BookingForm;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\RequestPages;
use MHMRentiva\Admin\Payment\WooCommerce\CheckoutJourney;
use MHMRentiva\Admin\Payment\WooCommerce\RentalMoneyLabels;
use MHMRentiva\Tests\Support\PickupCheckouts;
use WP_UnitTestCase;

/**
 * The checkout and the cart of a rental request, drawn with WooCommerce's own
 * templates: nothing is due now, the whole amount is due at pickup.
 *
 * @covers \MHMRentiva\Admin\Payment\Pickup\RequestPages
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\CheckoutJourney
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\RentalMoneyLabels
 */
final class RequestPagesTest extends WP_UnitTestCase
{
	use PickupCheckouts;

	private int $second_vehicle;

	public function setUp(): void
	{
		parent::setUp();
		$this->set_up_checkouts();
		$this->second_vehicle = $this->pickup_vehicle('Renault Clio');
		CheckoutJourney::register();
		RequestPages::register();
		// WooCommerce adds its two forms once per process; the test case takes them off after each test.
		foreach (array( 'billing', 'shipping' ) as $form) {
			if (false === has_action('woocommerce_checkout_' . $form, array( WC()->checkout(), 'checkout_form_' . $form ))) {
				add_action('woocommerce_checkout_' . $form, array( WC()->checkout(), 'checkout_form_' . $form ));
			}
		}
	}

	public function tearDown(): void
	{
		RentalMoneyLabels::close_all();
		$this->tear_down_checkouts();
		parent::tearDown();
	}

	private function one(): void
	{
		$this->turn_on();
		$this->choose($this->rental_data($this->site_vehicle));
	}

	private function two(): void
	{
		$this->one();
		$this->choose($this->rental_data($this->second_vehicle, array( 'dropoff_date' => '2031-05-15', 'rental_days' => 3, 'total_price' => 300.0 )));
	}

	private function page(string $page, string $template): string
	{
		add_filter('woocommerce_is_' . $page, '__return_true');
		ob_start();
		wc_get_template($template, array( 'checkout' => WC()->checkout() ));
		$html = (string) ob_get_clean();
		remove_filter('woocommerce_is_' . $page, '__return_true');

		// WooCommerce's quantity field takes a new random id each time.
		return (string) preg_replace('/quantity_[0-9a-f]{13}/', 'quantity_x', $html);
	}

	private function checkout(): string
	{
		return $this->page('checkout', 'checkout/form-checkout.php');
	}

	private function cart(): string
	{
		return $this->page('cart', 'cart/cart.php');
	}

	/** The page as text, one space between words. */
	private function text(string $html): string
	{
		return trim( (string) preg_replace('/\s+/u', ' ', html_entity_decode(wp_strip_all_tags(str_replace('<', ' <', $html)), ENT_QUOTES)));
	}

	/** @return list<string> "Label amount" of the order table's rows, the lines left out. */
	private function totals(string $html): array
	{
		$this->assertSame(1, preg_match('#<table class="shop_table woocommerce-checkout-review-order-table">.*?<tfoot>(.*?)</tfoot>#s', $html, $m), 'WooCommerce drew its table.');
		preg_match_all('#<tr[^>]*>(.*?)</tr>#s', $m[1], $rows);

		return array_map(fn (string $row): string => $this->text($row), $rows[1]);
	}

	private function summary(string $html): string
	{
		$from = strpos($html, '<div class="rvs-journey__summary');
		$this->assertIsInt($from, 'The page draws the summary.');
		$depth = 0;
		preg_match_all('#<div\b|</div>#', $html, $tags, PREG_OFFSET_CAPTURE, $from);
		foreach ($tags[0] as list($tag, $at)) {
			$depth += '</div>' === $tag ? -1 : 1;
			if (0 === $depth) {
				return substr($html, $from, $at + 6 - $from);
			}
		}
		$this->fail('The summary is one closed element.');
	}

	private function money(float $amount): string
	{
		return $this->text(wc_price($amount));
	}

	/** @return list<string> */
	private function body_classes(string $page): array
	{
		add_filter('woocommerce_is_' . $page, '__return_true');
		$classes = get_body_class();
		remove_filter('woocommerce_is_' . $page, '__return_true');

		return $classes;
	}

	public function test_one_vehicle_draws_the_request_step(): void
	{
		$this->one();

		$html = $this->checkout();
		$text = $this->text($html);

		$this->assertStringContainsString('Step 2 Your details', $text);
		$this->assertStringContainsString('Step 3 Request received', $text);
		$this->assertStringNotContainsString('Details and payment', $text);
		$this->assertStringContainsString('Total ' . $this->money(200), $this->text($this->summary($html)));
		$this->assertStringNotContainsString('Remove', $this->text($this->summary($html)), 'The only vehicle has no link.');
		$this->assertStringContainsString('<h3 id="order_review_heading">Your request</h3>', $html);
		$this->assertSame(array( 'Due now ' . $this->money(0), 'Due at pickup ' . $this->money(200) ), array_slice($this->totals($html), -2));
		$this->assertStringContainsString('Payment at pickup', $text);
		$this->assertStringContainsString('No payment is taken on this page. You pay the whole ' . $this->money(200) . ' when you pick up the vehicle.', $text);
		$this->assertStringContainsString('the vehicle is held for you for 24 hours', $text);
		$this->assertStringContainsString('value="Send rental request"', $html, 'The button.');
		$this->assertStringContainsString('data-order_button_text="Send rental request"', $html, 'What WooCommerce writes on it once the method is chosen.');
		$this->assertStringContainsString('<h3>Your details</h3>', $html);
		$this->assertStringNotContainsString('Billing details', $text);
		$this->assertStringContainsString('placeholder="Flight time, hotel name and the like"', $html);
		$this->assertStringContainsString('mhm-return-cart-link', $html);
	}

	public function test_two_vehicles_stand_under_each_other_with_one_total(): void
	{
		$this->two();
		$keys = array_keys(WC()->cart->get_cart());

		$html    = $this->checkout();
		$summary = $this->summary($html);
		$text    = $this->text($summary);

		$this->assertSame(1, substr_count($html, 'class="rvs-journey__summary'), 'One element: WooCommerce replaces it.');
		$this->assertLessThan(strpos($text, 'Renault Clio'), strpos($text, 'Fiat Egea'));
		foreach (array( 'Fiat Egea', 'Renault Clio' ) as $i => $name) {
			$this->assertStringContainsString(esc_url(wc_get_cart_remove_url($keys[ $i ])), $summary);
			$this->assertStringContainsString('aria-label="Remove ' . $name . ' from the request"', $summary);
		}
		$this->assertStringContainsString('Total, 2 vehicles ' . $this->money(500), $text);
		$this->assertSame(1, substr_count($text, 'Total'));
		$this->assertSame('Due at pickup ' . $this->money(500), array_slice($this->totals($html), -1)[0]);
		$this->assertStringContainsString('You pay the whole ' . $this->money(500) . ' when you pick up the vehicles.', $this->text($html));
		$this->assertStringContainsString('the 2 vehicles are held for you for 24 hours', $this->text($html));
		$this->assertStringContainsString('<h3 id="order_review_heading">Your request</h3>', $html);
		foreach (array( 'checkout', 'cart' ) as $page) {
			$this->assertContains('rvs-rental', $this->body_classes($page));
		}
	}

	public function test_the_refreshed_part_equals_the_first_drawing(): void
	{
		$this->two();
		$this->free_coupon();
		add_filter('woocommerce_is_checkout', '__return_true');

		$fragments = apply_filters('woocommerce_update_order_review_fragments', array());
		ob_start();
		woocommerce_checkout_payment();
		$payment = $this->text( (string) ob_get_clean());

		$this->assertSame($this->text($this->summary($this->checkout())), $this->text($fragments[ CheckoutJourney::SUMMARY_SELECTOR ]));
		$this->assertSame($fragments[ CheckoutJourney::SUMMARY_SELECTOR ], $this->summary($fragments[ CheckoutJourney::SUMMARY_SELECTOR ]), 'One element, nothing around it.');
		$this->assertStringContainsString('You pay the whole ' . $this->money(0) . ' when you pick up the vehicles.', $payment, 'The amount follows the coupon.');
	}

	public function test_a_pickup_sooner_than_the_answer_time_promises_no_hours(): void
	{
		$this->two();
		$this->pickup_settings['mhmrentiva_booking_approval_hours'] = 48;
		$this->assertStringContainsString('the 2 vehicles are held for you for 48 hours', $this->text($this->checkout()));

		WC()->cart->empty_cart();
		$tomorrow = ( new \DateTimeImmutable('+30 hours', wp_timezone()) );
		$this->choose($this->rental_data($this->site_vehicle, array(
			'pickup_date'  => $tomorrow->format('Y-m-d'),
			'pickup_time'  => $tomorrow->format('H:i'),
			'dropoff_date' => $tomorrow->modify('+2 days')->format('Y-m-d'),
			'dropoff_time' => $tomorrow->format('H:i'),
		)));
		$one = $this->text($this->checkout());
		$this->assertStringContainsString('the vehicle is held for you until it is answered', $one);
		$this->assertStringNotContainsString('hours', $one);

		$this->choose($this->rental_data($this->second_vehicle));
		$two = $this->text($this->checkout());
		$this->assertStringContainsString('the 2 vehicles are held for you until it is answered', $two, 'One early pickup is enough.');
		$this->assertStringNotContainsString('hours', $two);
	}

	public function test_the_order_reads_due_at_pickup(): void
	{
		$this->turn_on();
		$order = $this->rental_order(array( $this->rental_data($this->site_vehicle) ));
		$order->set_status('on-hold');
		$order->save();

		$this->assertSame(RentalMoneyLabels::STATE_AT_PICKUP, RentalMoneyLabels::order_state($order));
		$this->turn_off();
		$this->assertSame(RentalMoneyLabels::STATE_AT_PICKUP, RentalMoneyLabels::order_state($order), 'The setting changes no order.');

		$order->set_date_paid(time());
		$order->set_status('processing');
		$this->assertSame(RentalMoneyLabels::STATE_PAID, RentalMoneyLabels::order_state($order));

		$order->set_status('cancelled');
		$this->assertSame(RentalMoneyLabels::STATE_DUE, RentalMoneyLabels::order_state($order));
	}

	public function test_the_cart_page_never_calls_the_amount_due_now(): void
	{
		$this->one();
		$one = $this->cart();
		$this->assertStringContainsString('rvs-cart-totals-card', $one, 'The breakdown stays.');
		$this->assertStringNotContainsString('Due now', $one);
		$this->assertMatchesRegularExpression('#<tr class="order-total">\s*<th>Due at pickup</th>#', $one);

		$this->two_more();
		$two = $this->cart();
		$this->assertStringNotContainsString('Due now', $two);
		$this->assertMatchesRegularExpression('#<tr class="order-total">\s*<th>Due at pickup</th>#', $two);

		WC()->cart->empty_cart();
		$this->turn_off();
		$this->choose($this->rental_data($this->site_vehicle));
		$this->assertMatchesRegularExpression('#<tr class="order-total">\s*<th>Due now</th>#', $this->cart(), 'A site that takes payments.');
	}

	private function two_more(): void
	{
		$this->choose($this->rental_data($this->second_vehicle));
	}

	public function test_the_line_names_how_a_request_is_paid(): void
	{
		$this->one();
		$this->assertStringContainsString('Payment Type: Pay at pickup', $this->text($this->cart()));
		$this->assertStringNotContainsString('Full Payment', $this->cart());

		$order = $this->classic(PayAtPickup::GATEWAY_ID);
		$item  = array_values($order->get_items())[0];
		$this->assertSame('Pay at pickup', $item->get_meta('Payment Type'));

		$this->turn_off();
		$this->choose($this->rental_data($this->site_vehicle, array( 'pickup_date' => '2031-06-09', 'dropoff_date' => '2031-06-11' )));
		$this->assertStringContainsString('Payment Type: Full Payment', $this->text($this->cart()));
	}

	public function test_no_label_outlives_the_page(): void
	{
		$this->two();
		$this->checkout();
		$this->cart();
		$this->assertSame('Total', __('Total', 'woocommerce'));
		$this->assertSame('Your order', __('Your order', 'woocommerce'));

		// A theme's template that leaves out the closing hooks.
		do_action('woocommerce_checkout_before_order_review_heading');
		$this->assertSame('Your request', __('Your order', 'woocommerce'));
		RentalMoneyLabels::close_all();
		$this->assertSame('Your order', __('Your order', 'woocommerce'));
	}

	/**
	 * @return array<string, array{0: list<string>}>
	 */
	public static function other_carts(): array
	{
		return array(
			'one rental'            => array( array( 'site' ) ),
			'two rentals'           => array( array( 'site', 'vendor' ) ),
			'a rental and a product' => array( array( 'site', 'product' ) ),
			'a transfer'            => array( array( 'transfer' ) ),
		);
	}

	/**
	 * @dataProvider other_carts
	 * @param list<string> $lines
	 */
	public function test_with_the_mode_off_the_checkout_is_todays(array $lines): void
	{
		foreach ($lines as $line) {
			switch ($line) {
				case 'product':
					$this->choose_product();
					break;
				case 'transfer':
					$this->choose($this->rental_data($this->site_vehicle, array( 'booking_type' => 'transfer', 'origin_id' => 5, 'destination_id' => 6 )));
					break;
				default:
					$this->choose($this->rental_data('site' === $line ? $this->site_vehicle : $this->vendor_vehicle));
			}
		}

		$with = $this->checkout() . $this->cart() . wp_json_encode($this->body_classes('checkout'));
		$this->assertSame(array(), RequestPages::cart_rentals());
		$this->without_request_pages();
		$without = $this->checkout() . $this->cart() . wp_json_encode($this->body_classes('checkout'));

		$this->assertSame($without, $with);
		$this->assertStringNotContainsString('rental request', $with);
	}

	/** Every hook RequestPages::register() added, taken off. */
	private function without_request_pages(): void
	{
		global $wp_filter;
		$removed = 0;
		foreach ($wp_filter as $name => $hook) {
			foreach ($hook->callbacks as $priority => $callbacks) {
				foreach ($callbacks as $callback) {
					if (is_array($callback['function']) && RequestPages::class === $callback['function'][0]) {
						remove_filter( (string) $name, $callback['function'], $priority);
						++$removed;
					}
				}
			}
		}
		$this->assertGreaterThan(0, $removed, 'Fixture: they were there.');
	}

	public function test_a_vendor_rental_is_no_request_with_the_mode_on(): void
	{
		$this->turn_on();
		$this->choose($this->rental_data($this->vendor_vehicle));

		$this->assertSame(array(), RequestPages::cart_rentals());
		$this->assertStringContainsString('Details and payment', $this->checkout());
		$this->assertNotContains('rvs-request', $this->body_classes('checkout'));
	}

	public function test_the_booking_form_names_the_steps_of_a_request(): void
	{
		$this->turn_on();
		$site   = $this->text(BookingForm::render(array( 'vehicle_id' => (string) $this->site_vehicle )));
		$vendor = $this->text(BookingForm::render(array( 'vehicle_id' => (string) $this->vendor_vehicle )));
		$this->assertStringContainsString('Step 2 Your details', $site);
		$this->assertStringContainsString('Step 3 Request received', $site);
		$this->assertStringContainsString('Step 2 Details and payment', $vendor);

		$this->turn_off();
		$this->assertStringContainsString('Step 2 Details and payment', $this->text(BookingForm::render(array( 'vehicle_id' => (string) $this->site_vehicle ))));
		$this->assertTrue(PayAtPickup::released(), 'Fixture: only the setting was changed.');
	}
}
