<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Pricing;

use MHMRentiva\Admin\Booking\Helpers\Util;
use MHMRentiva\Admin\Booking\Meta\BookingMeta;
use MHMRentiva\Admin\Booking\Pricing\PriceDisplay;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendar;
use MHMRentiva\Admin\Booking\Pricing\RentalPricing;
use MHMRentiva\Admin\Frontend\Shortcodes\BookingForm;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Admin\Vehicle\Deposit\DepositCalculator;
use MHMRentiva\Tests\Support\PricingCalendarFixture;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use MHMRentiva\Tests\Support\WooCommerceOptionSandbox;
use WP_UnitTestCase;

/**
 * PR 0 invariant: what the booking form shows is what the checkout charges.
 *
 * The form quotes DepositCalculator's amount through PriceDisplay::for_cart()
 * (WooCommerce's 'cart' tax display); the submit path puts the same
 * DepositCalculator amount in the cart. With the same input and the same tax
 * location (store base), the two numbers must agree -- for a full payment
 * and for a deposit, with one or two tax rates, tax-exclusive or -inclusive.
 *
 * Fixture: 1000/day, Monday -> Thursday in July, summer multiplier 1.3 on
 * = 3 x 1300 = 3900 in the store's price-entry convention. The site is
 * migrated: the pricing calendar holds the 6.6.2 default seasons with the
 * switch on and Saturday/Sunday at 1.2 (PricingCalendarFixture).
 *
 * K3 spec §11.2: five calendar cases -- across a season boundary, a special
 * period inside a season, a weekday multiplier below 1, a fixed day price
 * (Pro's period override, simulated through the rule hook) on a Saturday,
 * and a percentage deposit -- each priced the same by the form, the cart,
 * the order and the remainder.
 *
 * @covers \MHMRentiva\Admin\Booking\Pricing\PriceDisplay
 * @covers \MHMRentiva\Admin\Vehicle\Deposit\DepositCalculator::calculate_booking_deposit
 */
final class QuoteEqualsCheckoutTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;
	use WooCommerceOptionSandbox;

	private int $vehicle_id;

	private int $start_ts;

	/** @var int[] */
	private array $rate_ids = array();

	/** This test hooked the order-line meta writer itself. */
	private bool $order_meta_hooked = false;

	public function setUp(): void
	{
		parent::setUp();
		$this->lift_the_advance_limit();
		$this->require_woocommerce();

		$this->vehicle_id = self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_vehicle',
			'post_status' => 'publish',
			'post_title'  => 'Fiat Egea',
		));
		update_post_meta($this->vehicle_id, '_mhmrentiva_price_per_day', '1000');

		PricingCalendarFixture::set(PricingCalendarFixture::default_seasons(true));
		$this->set_deposit_rate(10);

		$this->start_ts = (int) strtotime('2037-07-13 07:00:00 UTC');

		$this->ensure_booking_product('1');

		$this->sandbox_option('woocommerce_calc_taxes', 'yes');
		$this->sandbox_option('woocommerce_prices_include_tax', 'no');
		$this->sandbox_option('woocommerce_tax_based_on', 'base');
		$this->sandbox_option('woocommerce_default_customer_address', 'base');
		$this->sandbox_option('woocommerce_tax_display_cart', 'incl');
		$this->sandbox_option('woocommerce_tax_display_shop', 'excl');
		$this->sandbox_option('woocommerce_price_display_suffix', '');

		$this->rate_ids[] = $this->insert_rate('20.0000', 1);

		wc_load_cart();
		WC()->cart->empty_cart();
	}

	public function tearDown(): void
	{
		if (function_exists('WC') && WC()->cart) {
			WC()->cart->empty_cart();
		}
		foreach ($this->rate_ids as $rate_id) {
			\WC_Tax::_delete_tax_rate($rate_id);
		}
		remove_all_filters(PricingCalendar::RULE_HOOK);
		if ($this->order_meta_hooked) {
			remove_action('woocommerce_checkout_create_order_line_item', array( WooCommerceBridge::class, 'add_order_item_meta' ), 10);
		}
		delete_option('mhmrentiva_settings');
		$this->restore_sandboxed_options();
		parent::tearDown();
	}

	private function set_deposit_rate(int $rate): void
	{
		$settings                                   = get_option('mhmrentiva_settings', array());
		$settings['mhmrentiva_rental_deposit_type'] = 'percentage';
		$settings['mhmrentiva_rental_deposit_rate'] = $rate;
		update_option('mhmrentiva_settings', $settings);
	}

	private function insert_rate(string $rate, int $priority): int
	{
		return (int) \WC_Tax::_insert_tax_rate(array(
			'tax_rate_country'  => '',
			'tax_rate_state'    => '',
			'tax_rate'          => $rate,
			'tax_rate_name'     => 'VAT ' . $priority,
			'tax_rate_priority' => $priority,
			'tax_rate_compound' => 0,
			'tax_rate_shipping' => 1,
			'tax_rate_order'    => $priority,
			'tax_rate_class'    => '',
		));
	}

	/**
	 * @return array<string, mixed>
	 */
	private function quote(string $payment_type): array
	{
		return DepositCalculator::calculate_booking_deposit($this->vehicle_id, 3, $payment_type, array(), $this->start_ts);
	}

	/**
	 * The submit path: the amount due now goes into the cart.
	 *
	 * @param array<string, mixed> $quote
	 */
	private function checkout_total(array $quote): float
	{
		$added = WooCommerceBridge::add_booking_data_to_cart(
			array(
				'vehicle_id'   => $this->vehicle_id,
				'pickup_date'  => '2037-07-13',
				'pickup_time'  => '10:00',
				'dropoff_date' => '2037-07-16',
				'dropoff_time' => '10:00',
				'payment_type' => $quote['payment_type'],
				'total_price'  => $quote['total_amount'],
			),
			(float) $quote['deposit_amount']
		);
		$this->assertTrue($added, 'The booking could not be added to the cart.');

		WC()->cart->calculate_totals();

		return (float) WC()->cart->get_total('edit');
	}

	/**
	 * The checkout total of a full-payment rental priced at exactly $amount:
	 * one Tuesday in spring (multiplier 1.0, no weekend day) at $amount a day.
	 * The cart charges a rental line its current price (K3 Task 2.7), so the
	 * line must really cost what the rounding case needs.
	 */
	private function amount_checkout_total(float $amount): float
	{
		update_post_meta($this->vehicle_id, '_mhmrentiva_price_per_day', (string) $amount);

		$added = WooCommerceBridge::add_booking_data_to_cart(
			array(
				'vehicle_id'   => $this->vehicle_id,
				'pickup_date'  => '2037-04-14',
				'pickup_time'  => '10:00',
				'dropoff_date' => '2037-04-15',
				'dropoff_time' => '10:00',
				'payment_type' => 'full',
				'total_price'  => $amount,
			),
			$amount
		);
		$this->assertTrue($added, 'The booking could not be added to the cart.');

		WC()->cart->calculate_totals();
		$line = current(WC()->cart->get_cart());
		$this->assertEqualsWithDelta($amount, (float) $line['mhmrentiva_booking_price'], 0.0001, 'Sanity: the rental is priced at the amount under test.');

		return (float) WC()->cart->get_total('edit');
	}

	/**
	 * Cent-level parity with WC_Cart_Totals across the settings that change
	 * its rounding. 1002.53 inclusive at 20% + 5% with line rounding is the
	 * case wc_get_price_to_display() gets a cent wrong (1002.53 vs 1002.52).
	 *
	 * @return array<string, array{0: float, 1: string, 2: bool, 3: string}>
	 */
	public static function rounding_matrix(): array
	{
		$rows = array();
		foreach (array( 1002.53, 99.99, 1234.57, 3900.0 ) as $amount) {
			foreach (array( 'yes', 'no' ) as $includes) {
				foreach (array( false, true ) as $two_rates) {
					foreach (array( 'no', 'yes' ) as $round_at_subtotal) {
						$rows[ sprintf('%s incl=%s two=%d sub=%s', $amount, $includes, (int) $two_rates, $round_at_subtotal) ] = array( $amount, $includes, $two_rates, $round_at_subtotal );
					}
				}
			}
		}
		return $rows;
	}

	/**
	 * @dataProvider rounding_matrix
	 */
	public function test_cart_display_equals_checkout_to_the_cent(float $amount, string $includes, bool $two_rates, string $round_at_subtotal): void
	{
		$this->sandbox_option('woocommerce_prices_include_tax', $includes);
		$this->sandbox_option('woocommerce_tax_round_at_subtotal', $round_at_subtotal);
		if ($two_rates) {
			$this->rate_ids[] = $this->insert_rate('5.0000', 2);
		}

		$shown = PriceDisplay::for_cart($amount)['amount'];

		$this->assertEqualsWithDelta(
			$this->amount_checkout_total($amount),
			$shown,
			0.0001
		);
	}

	/**
	 * Store base TR 20%, customer in DE 19%, prices entered with tax: WooCommerce
	 * re-bases the price for the customer's rate (non-base location adjustment).
	 */
	public function test_non_base_location_matches_checkout(): void
	{
		foreach ($this->rate_ids as $rate_id) {
			\WC_Tax::_delete_tax_rate($rate_id);
		}
		$this->rate_ids   = array();
		$this->rate_ids[] = $this->insert_country_rate('TR', '20.0000');
		$this->rate_ids[] = $this->insert_country_rate('DE', '19.0000');
		$this->sandbox_option('woocommerce_default_country', 'TR');
		$this->sandbox_option('woocommerce_prices_include_tax', 'yes');
		$this->sandbox_option('woocommerce_tax_based_on', 'billing');
		$previous = array( WC()->customer->get_billing_country(), WC()->customer->get_shipping_country() );
		WC()->customer->set_billing_country('DE');
		WC()->customer->set_shipping_country('DE');

		try {
			$shown    = PriceDisplay::for_cart(1002.53)['amount'];
			$checkout = $this->amount_checkout_total(1002.53);
		} finally {
			WC()->customer->set_billing_country($previous[0]);
			WC()->customer->set_shipping_country($previous[1]);
		}

		$this->assertNotEqualsWithDelta(1002.53, $checkout, 0.001, 'Sanity: the adjustment must change the price in this fixture.');
		$this->assertEqualsWithDelta($checkout, $shown, 0.0001);
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function entry_conventions(): array
	{
		return array(
			'prices with tax'    => array( 'yes' ),
			'prices without tax' => array( 'no' ),
		);
	}

	/**
	 * @dataProvider entry_conventions
	 */
	public function test_vat_exempt_customer_matches_checkout(string $includes): void
	{
		$this->sandbox_option('woocommerce_prices_include_tax', $includes);
		$previous = WC()->customer->get_is_vat_exempt();
		WC()->customer->set_is_vat_exempt(true);

		try {
			$shown    = PriceDisplay::for_cart(1002.53)['amount'];
			$checkout = $this->amount_checkout_total(1002.53);

			$this->sandbox_option('woocommerce_tax_display_cart', 'excl');
			$label = PriceDisplay::for_cart(1002.53)['tax_label'];
		} finally {
			WC()->customer->set_is_vat_exempt($previous);
		}

		$this->assertEqualsWithDelta($checkout, $shown, 0.0001);
		$this->assertSame('', $label, 'An exempt customer pays the figure shown: no "(ex. VAT)".');
	}

	public function test_suffix_keeps_wc_price_bdi_markup(): void
	{
		$suffix = static fn() => ' <small class="woocommerce-price-suffix"><bdi>1.200,00</bdi></small>';
		add_filter('woocommerce_get_price_suffix', $suffix);

		$out = PriceDisplay::for_cart(1000.0)['suffix'];

		remove_filter('woocommerce_get_price_suffix', $suffix);

		$this->assertStringContainsString('<bdi>1.200,00</bdi>', $out);
	}

	public function test_exclusive_deposit_carries_the_tax_label(): void
	{
		$this->sandbox_option('woocommerce_tax_display_cart', 'excl');

		$this->assertStringContainsString(esc_html(WC()->countries->ex_tax_or_vat()), PriceDisplay::for_cart(390.0)['tax_label']);

		$this->sandbox_option('woocommerce_tax_display_cart', 'incl');
		$this->assertSame('', PriceDisplay::for_cart(390.0)['tax_label']);
	}

	private function insert_country_rate(string $country, string $rate): int
	{
		return (int) \WC_Tax::_insert_tax_rate(array(
			'tax_rate_country'  => $country,
			'tax_rate_state'    => '',
			'tax_rate'          => $rate,
			'tax_rate_name'     => 'VAT ' . $country,
			'tax_rate_priority' => 1,
			'tax_rate_compound' => 0,
			'tax_rate_shipping' => 1,
			'tax_rate_order'    => 1,
			'tax_rate_class'    => '',
		));
	}

	public function test_full_payment_quote_equals_checkout_total(): void
	{
		$quote = $this->quote('full');

		$this->assertEqualsWithDelta(3900.0, (float) $quote['total_amount'], 0.001, 'Season is charged, not only shown.');
		$shown = PriceDisplay::for_cart((float) $quote['total_amount'])['amount'];

		$this->assertEqualsWithDelta(4680.0, $shown, 0.01);
		$this->assertEqualsWithDelta($shown, $this->checkout_total($quote), 0.01);
	}

	public function test_full_payment_with_two_rates(): void
	{
		$this->rate_ids[] = $this->insert_rate('5.0000', 2);

		$quote = $this->quote('full');
		$shown = PriceDisplay::for_cart((float) $quote['total_amount'])['amount'];

		$this->assertEqualsWithDelta(4875.0, $shown, 0.01, 'Both rates apply, not only the first.');
		$this->assertEqualsWithDelta($shown, $this->checkout_total($quote), 0.01);
	}

	public function test_deposit_quote_equals_checkout_deposit(): void
	{
		$quote = $this->quote('deposit');

		$this->assertSame('deposit', $quote['payment_type']);
		$this->assertEqualsWithDelta(390.0, (float) $quote['deposit_amount'], 0.001);

		$shown = PriceDisplay::for_cart((float) $quote['deposit_amount'])['amount'];

		$this->assertEqualsWithDelta(468.0, $shown, 0.01);
		$this->assertEqualsWithDelta($shown, $this->checkout_total($quote), 0.01);
	}

	public function test_tax_inclusive_store_total_unchanged(): void
	{
		$this->sandbox_option('woocommerce_prices_include_tax', 'yes');

		$quote = $this->quote('full');
		$shown = PriceDisplay::for_cart((float) $quote['total_amount'])['amount'];

		$this->assertEqualsWithDelta(3900.0, $shown, 0.01);
		$this->assertEqualsWithDelta(3900.0, $this->checkout_total($quote), 0.01);
	}

	public function test_exclusive_cart_display_matches_cart_subtotal_and_says_so(): void
	{
		$this->sandbox_option('woocommerce_tax_display_cart', 'excl');

		$quote   = $this->quote('full');
		$display = PriceDisplay::for_cart((float) $quote['total_amount']);

		$this->checkout_total($quote);

		$this->assertEqualsWithDelta((float) WC()->cart->get_subtotal(), $display['amount'], 0.01);
		$this->assertStringContainsString('tax_label', $display['suffix'], 'A tax-exclusive figure must be labelled as such.');
	}

	public function test_suffix_from_filters_is_sanitised(): void
	{
		$this->sandbox_option('woocommerce_tax_display_cart', 'excl');
		$label  = static fn() => '<img src=x onerror="alert(1)">VAT';
		$suffix = static fn() => '<small>incl.</small><script>alert(2)</script>';
		add_filter('woocommerce_countries_ex_tax_or_vat', $label);
		add_filter('woocommerce_get_price_suffix', $suffix);

		$out = PriceDisplay::for_cart(100.0)['suffix'];

		remove_filter('woocommerce_countries_ex_tax_or_vat', $label);
		remove_filter('woocommerce_get_price_suffix', $suffix);

		$this->assertStringNotContainsString('onerror', $out);
		$this->assertStringNotContainsString('<script', $out);
		$this->assertStringContainsString('<small>incl.</small>', $out);
	}

	public function test_quote_uses_cart_display_context_not_shop(): void
	{
		$this->assertEqualsWithDelta(3900.0, PriceDisplay::for_shop(3900.0)['amount'], 0.01);
		$this->assertEqualsWithDelta(4680.0, PriceDisplay::for_cart(3900.0)['amount'], 0.01);
	}

	public function test_stored_total_equals_full_amount(): void
	{
		// Re-pricing a booking from wp-admin writes the stored total from the
		// same computation the form quoted: season included.
		$booking_id = self::factory()->post->create(array(
			'post_type'  => 'mhmrentiva_booking',
			'meta_input' => array(
				'_mhmrentiva_vehicle_id'   => $this->vehicle_id,
				'_mhmrentiva_payment_type' => 'deposit',
				'_mhmrentiva_start_time'   => '10:00',
				'_mhmrentiva_end_time'     => '10:00',
			),
		));

		BookingMeta::recalculate_booking_costs($booking_id, '2037-07-13', '2037-07-16');

		$full = RentalPricing::quote_for_days($this->vehicle_id, 3, $this->start_ts)->full_amount;
		$this->assertEqualsWithDelta(3900.0, $full, 0.001);
		$this->assertEqualsWithDelta($full, (float) get_post_meta($booking_id, '_mhmrentiva_total_price', true), 0.001);
		$this->assertEqualsWithDelta($full, Util::total_price($this->vehicle_id, 3, $this->start_ts), 0.001);
	}

	public function test_legacy_rentiva_tax_settings_are_ignored(): void
	{
		$this->sandbox_option('woocommerce_calc_taxes', 'no');
		$settings                                     = get_option('mhmrentiva_settings');
		$settings['mhmrentiva_vehicle_tax_rate']      = 18;
		$settings['mhmrentiva_vehicle_tax_inclusive'] = '0';
		update_option('mhmrentiva_settings', $settings);

		$quote = $this->quote('full');

		$this->assertEqualsWithDelta(3900.0, PriceDisplay::for_cart((float) $quote['total_amount'])['amount'], 0.01);
		$this->assertEqualsWithDelta(3900.0, $this->checkout_total($quote), 0.01);
	}

	// ------------------------------------------------ spec §11.2 calendar cases

	/**
	 * Monday 30 Aug -> Thursday 2 Sep 2038: two summer days (1.3) and the
	 * first autumn day (1.1) = 1300 + 1300 + 1100.
	 */
	public function test_rental_across_a_season_boundary_prices_alike_everywhere(): void
	{
		$this->assert_form_cart_order_remaining('2038-08-30', '2038-09-02', 'full', 3700.0, 0.0);
	}

	/**
	 * A one-day special period (x2.0) on Tuesday 13 Jul 2038, inside summer:
	 * the special replaces the season that day = 1300 + 2000 + 1300.
	 */
	public function test_special_period_inside_a_season_prices_alike_everywhere(): void
	{
		$calendar              = PricingCalendarFixture::default_seasons(true);
		$calendar['periods'][] = array( 'id' => 'p_00000a01', 'kind' => 'special', 'name' => 'Fair', 'start' => '2038-07-13', 'end' => '2038-07-13', 'multiplier' => 2.0 );
		PricingCalendarFixture::set($calendar);

		$this->assert_form_cart_order_remaining('2038-07-12', '2038-07-15', 'full', 4600.0, 0.0);
	}

	/**
	 * Tuesday at 0.8 (a negative day difference): Monday 12 -> Thursday 15
	 * Jul 2038 = 1300 + 1040 + 1300.
	 */
	public function test_weekday_multiplier_below_one_prices_alike_everywhere(): void
	{
		$calendar                  = PricingCalendarFixture::default_seasons(true);
		$calendar['weekdays']['2'] = 0.8;
		PricingCalendarFixture::set($calendar);

		$this->assert_form_cart_order_remaining('2038-07-12', '2038-07-15', 'full', 3640.0, 0.0);
	}

	/**
	 * Pro's fixed day price, simulated in Lite through the rule hook: Saturday
	 * 17 Jul 2038 costs 500 flat, the weekend multiplier not applied. Friday
	 * 16 -> Monday 19 = 1300 + 500 + 1300 x 1.2.
	 */
	public function test_fixed_day_price_on_a_saturday_prices_alike_everywhere(): void
	{
		add_filter(
			PricingCalendar::RULE_HOOK,
			static function (array $rule, int $vehicle_id, string $date): array {
				if ('2038-07-17' !== $date) {
					return $rule;
				}
				return array(
					'kind'      => 'fixed',
					'value'     => 500.0,
					'period_id' => $rule['period_id'],
					'source'    => 'test_fixed',
					'weekday'   => false,
				);
			},
			10,
			3
		);

		$this->assert_form_cart_order_remaining('2038-07-16', '2038-07-19', 'full', 3360.0, 0.0);
	}

	/**
	 * A 10% deposit of a summer rental: 390 now, 3510 at pickup.
	 */
	public function test_percentage_deposit_prices_alike_everywhere(): void
	{
		$this->assert_form_cart_order_remaining('2038-07-12', '2038-07-15', 'deposit', 3900.0, 390.0);
	}

	/**
	 * One rental, 10:00 to 10:00, without tax so every figure is the price
	 * itself: the form's quote (BookingForm::payment_fields(), what the form
	 * shows and submits), the cart line (not repriced: the cart agrees), the
	 * order line written at checkout and its remainder carry the same cents.
	 */
	private function assert_form_cart_order_remaining(string $pickup, string $dropoff, string $payment_type, float $total, float $deposit): void
	{
		$this->sandbox_option('woocommerce_calc_taxes', 'no');
		if (false === has_action('woocommerce_checkout_create_order_line_item', array( WooCommerceBridge::class, 'add_order_item_meta' ))) {
			add_action('woocommerce_checkout_create_order_line_item', array( WooCommerceBridge::class, 'add_order_item_meta' ), 10, 4);
			$this->order_meta_hooked = true;
		}

		$span = Util::parse_datetimes($pickup, '10:00', $dropoff, '10:00');
		$this->assertIsArray($span);
		$form = BookingForm::payment_fields($this->vehicle_id, (int) $span['start_ts'], (int) $span['end_ts'], array(), array(), $payment_type);
		$this->assertIsArray($form, 'The form could not price the rental.');
		$this->assertSame($payment_type, $form['payment_type']);
		$this->assertSame(self::cents($total), self::cents($form['total_price']), 'Form total.');
		$now = 'deposit' === $payment_type ? $deposit : $total;
		$this->assertSame(self::cents($now), self::cents($form['amount_to_pay']), 'Form, due now.');
		$remaining = 'deposit' === $payment_type ? $total - $deposit : 0.0;
		$this->assertSame(self::cents($remaining), self::cents($form['remaining_amount']), 'Form, at pickup.');

		$added = WooCommerceBridge::add_booking_data_to_cart(
			array(
				'vehicle_id'         => $this->vehicle_id,
				'pickup_date'        => $pickup,
				'pickup_time'        => '10:00',
				'dropoff_date'       => $dropoff,
				'dropoff_time'       => '10:00',
				'payment_type'       => $form['payment_type'],
				'total_price'        => $form['total_price'],
				'deposit_amount'     => $form['deposit_amount'],
				'remaining_amount'   => $form['remaining_amount'],
				'deposit_type'       => $form['deposit_type'],
				'deposit_percentage' => $form['deposit_percentage'],
				'payment_display'    => $form['payment_display'],
				'rental_days'        => Util::rental_days((int) $span['start_ts'], (int) $span['end_ts']),
			),
			(float) $form['amount_to_pay']
		);
		$this->assertTrue($added, 'The booking could not be added to the cart.');
		WC()->cart->calculate_totals();

		$line = current(WC()->cart->get_cart());
		$this->assertArrayNotHasKey(WooCommerceBridge::PRICE_UNCONFIRMED, $line, 'The cart re-quoted the line and found the same price.');
		$this->assertSame(self::cents($total), self::cents($line['mhmrentiva_booking_data']['total_price']), 'Cart line total.');
		$this->assertSame(self::cents($now), self::cents($line['mhmrentiva_booking_price']), 'Cart line, charged now.');
		$this->assertSame(self::cents($now), self::cents(WC()->cart->get_total('edit')), 'Cart total.');

		$order_id = WC()->checkout()->create_order(
			array(
				'payment_method'     => 'bacs',
				'billing_first_name' => 'Jane',
				'billing_last_name'  => 'Customer',
				'billing_email'      => 'jane@example.com',
				'billing_phone'      => '5551234567',
				'billing_country'    => 'TR',
			)
		);
		$this->assertIsInt($order_id, 'create_order() failed.');
		$order = wc_get_order($order_id);
		$item  = current($order->get_items());
		$data  = $item->get_meta('_mhmrentiva_booking_data');
		$this->assertIsArray($data, 'The order line carries the booking snapshot.');
		$this->assertSame(self::cents($total), self::cents($data['total_price']), 'Order line total.');
		$this->assertSame(self::cents($now), self::cents($order->get_total()), 'Order total, charged now.');
		$this->assertSame(self::cents($remaining), self::cents($data['remaining_amount']), 'Order line, at pickup.');
		$this->assertSame(self::cents($total), self::cents($order->get_total()) + self::cents($data['remaining_amount']), 'Charged now + remainder = the quoted total.');
	}

	/**
	 * @param mixed $amount
	 */
	private static function cents($amount): int
	{
		return (int) round((float) $amount * 100);
	}
}
