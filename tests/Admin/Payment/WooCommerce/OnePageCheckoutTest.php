<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\WooCommerce;

use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\WooCommerce\CheckoutJourney;
use MHMRentiva\Admin\Payment\WooCommerce\OnePageBooking;
use MHMRentiva\Admin\Payment\WooCommerce\OnePageCheckout;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\CanonicalHtml;
use MHMRentiva\Tests\Support\OnePageFixtures;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use MHMRentiva\Tests\Support\WooCommerceOptionSandbox;
use WP_UnitTestCase;

/**
 * One-page booking on the checkout: a change rides on WooCommerce's refresh, and
 * no order is placed on dates, extras, a total or an agreement the page did not
 * show.
 *
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\OnePageCheckout
 */
final class OnePageCheckoutTest extends WP_UnitTestCase
{
	use OnePageFixtures;
	use WooCommerceFixtures;
	use WooCommerceOptionSandbox;

	private int $seat;

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();
		$product = $this->ensure_booking_product();
		$product->set_sold_individually(true);
		$product->save();
		WC()->cart->empty_cart();
		wc_clear_notices();
		$this->sandbox_option('woocommerce_calc_taxes', 'no');
		$this->sandbox_option('woocommerce_checkout_page_id', self::factory()->post->create(array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Checkout' )));
		wp_set_current_user(0);
		$this->open_one_page();
		$this->seat = $this->addon('Child seat', false, 3);
		$this->assertTrue(OnePageBooking::enter($this->vehicle_id, $this->from, $this->to, '10:00')['ok']);
		WC()->cart->calculate_totals();
	}

	public function tearDown(): void
	{
		$_POST = array();
		WC()->session->set('order_awaiting_payment', null);
		WC()->session->set('refresh_totals', null);
		WC()->session->set('reload_checkout', null);
		WC()->cart->empty_cart();
		wc_clear_notices();
		$this->close_one_page();
		$this->restore_sandboxed_options();
		parent::tearDown();
	}

	// ---------------------------------------------------------- the refresh

	public function test_the_same_selection_leaves_the_line_and_asks_for_no_price(): void
	{
		$this->refresh($this->page());
		$before = $this->line();
		$asked  = 0;
		add_filter('query', static function (string $sql) use (&$asked): string {
			$asked += str_contains($sql, 'FOR UPDATE') ? 1 : 0;

			return $sql;
		});

		$this->refresh($this->page());

		$this->assertSame($before['mhmrentiva_booking_data'], $this->data(), 'The time of the agreement too.');
		$this->assertSame(0, $asked, 'No locked availability check for an address change.');
	}

	public function test_new_dates_time_and_extras_reach_the_line_before_the_totals(): void
	{
		$key = (string) array_key_first(WC()->cart->get_cart());
		$this->refresh($this->page(array( 'mhmrentiva_dropoff_date' => $this->day(45), 'mhmrentiva_pickup_time' => '14:00', 'addons' => array( (string) $this->seat ), 'addon_qty' => array( $this->seat => '2' ) )));
		WC()->cart->calculate_totals();

		$this->assertSame($key, (string) array_key_first(WC()->cart->get_cart()));
		$data = $this->data();
		$this->assertSame(array( $this->from, $this->day(45), '14:00', '14:00' ), array( $data['pickup_date'], $data['dropoff_date'], $data['pickup_time'], $data['dropoff_time'] ));
		$this->assertSame(array( array( $this->seat ), array( $this->seat => 2 ) ), array( $data['selected_addons'], $data['addon_quantities'] ));
		$this->assertEqualsWithDelta(520.0, (float) $data['total_price'], 0.001);
		$this->assertEqualsWithDelta(104.0, (float) WC()->cart->get_total('edit'), 0.001);
		$this->assertTrue($this->line()[ WooCommerceBridge::TERMS_DUE ]);
	}

	public function test_a_refused_change_keeps_the_rental_and_says_why(): void
	{
		$this->refresh($this->page());
		$before = $this->data();
		$this->booking($this->day(50), $this->day(55));

		$this->refresh($this->page(array( 'mhmrentiva_pickup_date' => $this->day(51), 'mhmrentiva_dropoff_date' => $this->day(53) )));

		$this->assertSame($before, $this->data());
		$this->assertNotEmpty($this->line()[ OnePageCheckout::REFUSED ]);
		$status = $this->fragments()['.rvs-op-status'];
		$this->assertStringContainsString('data-state="error"', $status);
		$this->assertStringContainsString(esc_html($this->line()[ OnePageCheckout::REFUSED ]), $status);

		// Another car is free then: this page lists none, and does not announce any.
		$this->vehicle('Spare Sedan');
		$this->refresh($this->page(array( 'mhmrentiva_pickup_date' => $this->day(51), 'mhmrentiva_dropoff_date' => $this->day(54) )));
		$this->assertSame('Vehicle is not available for the selected dates. Please choose different dates.', $this->line()[ OnePageCheckout::REFUSED ]);

		// Back to the dates of the line: nothing is left of it.
		$this->refresh($this->page());
		$this->assertArrayNotHasKey(OnePageCheckout::REFUSED, $this->line());
		$this->assertStringContainsString('data-state="ok"', $this->fragments()['.rvs-op-status']);
	}

	public function test_a_missing_date_and_too_long_a_rental_are_refused(): void
	{
		foreach (array( '', $this->day(80) ) as $return) {
			$this->refresh($this->page(array( 'mhmrentiva_dropoff_date' => $return )));
			$this->assertNotEmpty($this->line()[ OnePageCheckout::REFUSED ], $return);
			$this->assertSame($this->to, $this->data()['dropoff_date']);
		}
	}

	public function test_changes_have_a_limit_of_their_own(): void
	{
		for ($i = 0; $i < 30; $i++) {
			$this->refresh($this->page(array( 'mhmrentiva_pickup_time' => 0 === $i % 2 ? '11:00' : '10:00' )));
			$this->assertArrayNotHasKey(OnePageCheckout::REFUSED, $this->line(), (string) $i);
		}
		$this->refresh($this->page(array( 'mhmrentiva_pickup_time' => '15:00' )));
		$this->assertNotEmpty($this->line()[ OnePageCheckout::REFUSED ]);
		$this->assertSame('10:00', $this->data()['pickup_time']);
	}

	public function test_full_payment_survives_a_change_and_the_deposit_stays_on_offer(): void
	{
		$this->refresh($this->page(array( 'mhmrentiva_booking_payment_type' => 'full', 'mhmrentiva_dropoff_date' => $this->day(44) )));

		$data = $this->data();
		$this->assertSame('full', $data['payment_type']);
		$this->assertEqualsWithDelta(400.0, (float) $this->line()['mhmrentiva_booking_price'], 0.001);
		$this->assertEqualsWithDelta(80.0, (float) $data['deposit_amount'], 0.001);
	}

	public function test_a_page_without_the_fields_changes_nothing(): void
	{
		$before = $this->data();
		$this->refresh(array( 'billing_city' => 'Istanbul', 'mhmrentiva_dropoff_date' => $this->day(44) ));
		$this->assertSame($before, $this->data());
	}

	public function test_a_service_no_longer_sold_leaves_the_line_with_the_next_change(): void
	{
		$this->refresh($this->page(array( 'addons' => array( (string) $this->seat ) )));
		update_post_meta($this->seat, 'mhmrentiva_addon_enabled', '0');

		$this->refresh($this->page(array( 'addons' => array( (string) $this->seat ) )));

		$this->assertSame(array(), $this->data()['selected_addons']);
		$this->assertEqualsWithDelta(300.0, (float) $this->data()['total_price'], 0.001);
	}

	// -------------------------------------------------------------- the order

	public function test_an_order_on_what_the_page_shows_is_let_through(): void
	{
		$this->assertSame(array(), $this->order($this->page())->get_error_messages());
		$this->assertNull(WC()->session->get('refresh_totals'));
	}

	public function test_an_order_ahead_of_its_refresh_is_changed_and_refused_once(): void
	{
		$page   = $this->page(array( 'mhmrentiva_dropoff_date' => $this->day(45) ));
		$errors = $this->order($page);

		$this->assertSame(array( 'mhmrentiva_one_page_change' ), $errors->get_error_codes());
		$this->assertSame($this->day(45), $this->data()['dropoff_date']);
		$this->assertEqualsWithDelta(100.0, (float) WC()->cart->get_total('edit'), 0.001);
		$this->assertTrue(WC()->session->get('refresh_totals'));

		$this->assertSame(array(), $this->order($page)->get_error_messages());
	}

	public function test_an_order_on_refused_dates_is_refused_every_time(): void
	{
		$this->booking($this->day(50), $this->day(55));
		$page = $this->page(array( 'mhmrentiva_pickup_date' => $this->day(51), 'mhmrentiva_dropoff_date' => $this->day(53) ));
		$this->refresh($page);

		foreach (array( 1, 2 ) as $attempt) {
			$this->assertSame(array( 'mhmrentiva_one_page_change' ), $this->order($page)->get_error_codes(), (string) $attempt);
		}
		$this->assertSame($this->from, $this->data()['pickup_date']);
	}

	public function test_a_payment_button_without_the_fields_pays_the_line_unless_the_page_asks_for_other_dates(): void
	{
		$this->refresh($this->page());
		$this->assertSame(array(), $this->order(array())->get_error_messages());
		$this->assertSame(array(), $this->store_order()->get_error_messages());

		$this->refresh($this->page(array( 'mhmrentiva_dropoff_date' => $this->day(80) )));
		$this->assertSame(array( 'mhmrentiva_one_page_change' ), $this->order(array())->get_error_codes());
		$this->assertSame(array( 'mhmrentiva_one_page_change' ), $this->store_order()->get_error_codes());
	}

	public function test_a_cart_changed_in_another_tab_is_not_paid_from_this_page(): void
	{
		$shop = new \WC_Product_Simple();
		$shop->set_regular_price('5');
		$shop->save();
		WC()->cart->add_to_cart($shop->get_id());

		$this->assertSame(array( 'mhmrentiva_one_page_cart' ), $this->order($this->page())->get_error_codes());

		$this->refresh($this->page());
		$this->assertTrue(WC()->session->get('reload_checkout'), 'The next answer has the page loaded again.');
	}

	public function test_a_refusal_does_not_outlive_the_page_it_was_for(): void
	{
		$this->refresh($this->page(array( 'mhmrentiva_dropoff_date' => $this->day(80) )));
		$this->assertNotEmpty($this->line()[ OnePageCheckout::REFUSED ]);

		// Two steps by now: this page has no dates to put back.
		$this->settings[ OnePageBooking::OPTION_KEY ] = '0';
		$this->draw('woocommerce_checkout_before_customer_details');

		$this->assertSame(array(), $this->order(array())->get_error_messages());
	}

	public function test_another_vehicle_chosen_in_another_tab_is_not_paid_from_this_page(): void
	{
		$page  = $this->page();
		$quote = $this->quote();
		$other = $this->vehicle('Other Sedan');
		$this->assertTrue(OnePageBooking::enter($other, $this->from, $this->to, '10:00')['ok']);
		WC()->cart->calculate_totals();
		$before = $this->data();

		$this->refresh(array( 'mhmrentiva_dropoff_date' => $this->day(45) ) + $page);
		$this->assertTrue(WC()->session->get('reload_checkout'));
		$this->assertSame($before['dropoff_date'], $this->data()['dropoff_date'], 'The dates of one car are not put on the other.');

		$this->assertSame(array( 'mhmrentiva_one_page_cart' ), $this->order($page, $quote)->get_error_codes());
		$this->assertSame($other, $this->data()['vehicle_id']);
	}

	public function test_a_change_whose_answer_never_arrived_is_not_paid_unseen(): void
	{
		$page  = $this->page(array( 'mhmrentiva_dropoff_date' => $this->day(45) ));
		$shown = $this->quote();
		$this->refresh($page);
		WC()->cart->calculate_totals();

		$this->assertSame(array( 'mhmrentiva_one_page_change' ), $this->order($page, $shown)->get_error_codes());
		$this->assertTrue(WC()->session->get('refresh_totals'));
		$this->assertSame(array(), $this->order($page)->get_error_messages());
	}

	public function test_a_coupon_taken_off_in_another_tab_is_not_paid_unseen(): void
	{
		$coupon = new \WC_Coupon();
		$coupon->set_code('rental10');
		$coupon->set_discount_type('fixed_cart');
		$coupon->set_amount('10');
		$coupon->save();
		$this->assertTrue(WC()->cart->apply_coupon('rental10'));
		wc_clear_notices();
		$shown = $this->quote();
		$this->assertSame(array(), $this->order($this->page(), $shown)->get_error_messages());

		WC()->cart->remove_coupon('rental10');
		WC()->cart->calculate_totals();
		$this->assertSame(array( 'mhmrentiva_one_page_change' ), $this->order($this->page(), $shown)->get_error_codes());
		$this->assertSame(array(), $this->order($this->page())->get_error_messages());
	}

	// ---------------------------------------------------------- the agreement

	public function test_no_order_without_the_agreement(): void
	{
		$none = $this->order($this->page(array( 'terms_accepted' => null )));
		$this->assertSame(array( 'mhmrentiva_agreement' ), $none->get_error_codes());
		$old = $this->order($this->page(array( 'terms_version' => str_repeat('a', 64) )));
		$this->assertSame(array( 'mhmrentiva_agreement' ), $old->get_error_codes());
		$this->assertNotSame($none->get_error_message(), $old->get_error_message());
		$this->assertSame(array( 'mhmrentiva_agreement' ), $this->order(array())->get_error_codes(), 'No box in the request, none accepted before.');
		$this->assertSame(array( 'mhmrentiva_agreement' ), $this->store_order()->get_error_codes());
		$this->assertArrayNotHasKey('terms_accepted_at', $this->data());
	}

	public function test_the_tick_is_kept_on_the_line_and_taken_off_with_it(): void
	{
		$this->refresh($this->page());
		$this->assertSame('Terms', $this->data()['terms_text']);
		$this->assertSame(hash('sha256', 'Terms'), $this->data()['terms_version']);

		$this->refresh($this->page(array( 'mhmrentiva_dropoff_date' => $this->day(44) )));
		$this->assertSame('Terms', $this->data()['terms_text'], 'Other dates, the same agreement.');

		$this->refresh($this->page(array( 'mhmrentiva_dropoff_date' => $this->day(44), 'terms_accepted' => null )));
		$this->assertArrayNotHasKey('terms_accepted_at', $this->data());
	}

	public function test_the_agreement_reaches_the_order_line(): void
	{
		$this->order($this->page());
		$item = new \WC_Order_Item_Product();
		WooCommerceBridge::add_order_item_meta($item, (string) array_key_first(WC()->cart->get_cart()), $this->line(), new \WC_Order());

		$this->assertSame('Terms', $item->get_meta('_mhmrentiva_booking_data', true)['terms_text']);
	}

	public function test_a_line_from_before_the_agreement_is_asked_for_it_once_it_changes(): void
	{
		$key = (string) array_key_first(WC()->cart->get_cart());
		unset(WC()->cart->cart_contents[ $key ][ WooCommerceBridge::TERMS_DUE ]);

		$this->refresh($this->page(array( 'mhmrentiva_dropoff_date' => $this->day(45), 'terms_accepted' => null, 'terms_version' => null )));

		$this->assertStringContainsString('data-rvs-agreement-consent', $this->draw('woocommerce_review_order_before_submit'));
		$this->assertSame(array( 'mhmrentiva_agreement' ), $this->order($this->page(array( 'mhmrentiva_dropoff_date' => $this->day(45), 'terms_accepted' => null )))->get_error_codes());
	}

	public function test_a_change_does_not_carry_over_the_acceptance_of_an_older_text(): void
	{
		$key  = (string) array_key_first(WC()->cart->get_cart());
		$line = &WC()->cart->cart_contents[ $key ];
		unset($line[ WooCommerceBridge::TERMS_DUE ]);
		$line['mhmrentiva_booking_data'] += array( 'terms_accepted_at' => '2026-01-01 10:00:00', 'terms_version' => hash('sha256', 'Older'), 'terms_text' => 'Older' );
		unset($line);

		$changed = array( 'mhmrentiva_dropoff_date' => $this->day(45), 'terms_accepted' => null );
		$this->refresh($this->page($changed + array( 'terms_version' => null )));

		$this->assertArrayNotHasKey('terms_accepted_at', $this->data());
		$this->assertSame(array( 'mhmrentiva_agreement' ), $this->order($this->page($changed))->get_error_codes());
	}

	public function test_a_line_that_ends_in_two_steps_is_still_asked_for_it(): void
	{
		$this->settings[ OnePageBooking::OPTION_KEY ] = '0';

		$this->assertStringContainsString('data-rvs-agreement-consent', $this->draw('woocommerce_review_order_before_submit'));
		$this->assertSame(array( 'mhmrentiva_agreement' ), $this->order(array( 'terms_version' => hash('sha256', 'Terms') ))->get_error_codes());
	}

	public function test_an_agreement_switched_off_is_not_asked_for(): void
	{
		$this->settings['mhmrentiva_rental_agreement_enabled'] = '0';

		$this->assertStringNotContainsString('data-rvs-agreement', $this->draw('woocommerce_review_order_before_submit'));
		$this->assertSame(array(), $this->order($this->page(array( 'terms_accepted' => null, 'terms_version' => null )))->get_error_messages());
	}

	// --------------------------------------------------------------- the page

	public function test_the_fields_show_the_rental_of_the_line(): void
	{
		$this->refresh($this->page(array( 'addons' => array( (string) $this->seat ), 'addon_qty' => array( $this->seat => '2' ) )));
		$html = $this->draw('woocommerce_checkout_before_customer_details');

		$this->assertSame(1, CanonicalHtml::count_tags($html, '<input type="hidden" name="mhmrentiva_one_page" value="' . $this->vehicle_id . '">'));
		$this->assertSame(1, CanonicalHtml::count_tags($html, '<input type="hidden" name="mhmrentiva_pickup_date" value="' . $this->from . '" data-rvs-iso-pickup>'));
		$this->assertStringContainsString('name="mhmrentiva_pickup_time"', $html);
		$this->assertMatchesRegularExpression('/name="addon_qty\[' . $this->seat . '\]" value="2">/', $html);
		$this->assertStringNotContainsString('name="pickup_date"', $html);
		$this->assertStringNotContainsString('name="dropoff_time"', $html);
	}

	public function test_every_fragment_is_one_element_its_key_finds(): void
	{
		$fragments = $this->fragments();
		foreach (array( '.rvs-op-status', '.rvs-op-tablemark', '.rvs-op-summary', '.rvs-op-due', '.rvs-op-note' ) as $key) {
			$this->assertArrayHasKey($key, $fragments);
			$dom = new \DOMDocument();
			$dom->loadHTML('<?xml encoding="utf-8"?><body>' . $fragments[ $key ] . '</body>', LIBXML_NOERROR);
			$body = $dom->getElementsByTagName('body')->item(0);
			$this->assertSame(1, $body->childNodes->length, $key);
			$this->assertStringContainsString(substr($key, 1), (string) $body->firstChild->getAttribute('class'));
		}
		$this->assertArrayHasKey('#mhm-booking-payment-type', $fragments);
		$this->assertArrayNotHasKey(CheckoutJourney::SUMMARY_SELECTOR, $fragments);
	}

	public function test_the_summary_adds_up_to_the_line_and_names_what_is_due(): void
	{
		$fragments = $this->fragments();
		$this->assertStringContainsString(self::plain(wc_price(300)), self::plain($fragments['.rvs-op-summary']));
		$this->assertStringContainsString(self::plain(wc_price(60)), self::plain($fragments['.rvs-op-due']));
		$this->assertStringContainsString(self::plain(wc_price(240)), self::plain($fragments['.rvs-op-note']));
		$this->assertStringContainsString('data-plain="1"', $fragments['.rvs-op-tablemark']);

		// A price moved since: the card keeps the line's own total.
		update_post_meta($this->vehicle_id, '_mhmrentiva_price_per_day', '150');
		$this->assertStringContainsString(self::plain(wc_price(300)), self::plain($this->fragments()['.rvs-op-summary']));
	}

	public function test_a_fee_brings_the_order_table_back(): void
	{
		$fee = static function (\WC_Cart $cart): void {
			$cart->add_fee('Card fee', 7);
		};
		add_action('woocommerce_cart_calculate_fees', $fee);
		WC()->cart->calculate_totals();
		$fragments = $this->fragments();
		remove_action('woocommerce_cart_calculate_fees', $fee);

		$this->assertStringContainsString('data-plain="0"', $fragments['.rvs-op-tablemark']);
		$this->assertStringContainsString(self::plain(wc_price(67)), self::plain($fragments['.rvs-op-due']));
	}

	public function test_a_retried_order_shows_the_rental_without_fields(): void
	{
		$order = $this->unpaid_order();

		$html = $this->draw('woocommerce_checkout_before_customer_details');
		$this->assertStringContainsString('rvs-op-fixed', $html);
		$this->assertStringNotContainsString('mhmrentiva_one_page', $html);

		// A page not reloaded since the card failed still posts them.
		$this->assertSame(array(), $this->order($this->page())->get_error_messages());
		$before = $this->data();
		$this->assertSame(array( 'mhmrentiva_one_page_change' ), $this->order($this->page(array( 'mhmrentiva_dropoff_date' => $this->day(45) )))->get_error_codes());
		$this->assertSame($before, $this->data());
		$this->draw('woocommerce_checkout_before_customer_details');

		// Loaded again, the box is empty: the time of the agreement stays, and
		// with it the cart hash that lets WooCommerce resume this order.
		$hash = WC()->cart->get_cart_hash();
		$this->refresh(array( 'terms_version' => hash('sha256', 'Terms') ));
		$this->assertSame($hash, WC()->cart->get_cart_hash());
		$this->assertSame(array( 'mhmrentiva_agreement' ), $this->order(array( 'terms_version' => hash('sha256', 'Terms') ))->get_error_codes(), 'Still asked for on the page.');
		$order->delete(true);
	}

	/**
	 * Its own process: WooCommerce keeps the answer to "is this the checkout page"
	 * for the whole request (CartCheckoutUtils), and other tests ask it too.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_page_loads_its_parts_and_only_there(): void
	{
		$page = (int) self::factory()->post->create(array( 'post_type' => 'page', 'post_content' => '[woocommerce_checkout]' ));
		update_option('woocommerce_checkout_page_id', $page);
		$this->go_to(get_permalink($page));

		$this->assertContains('rvs-one-page', get_body_class());
		OnePageCheckout::enqueue_assets();
		$this->assertTrue(wp_script_is('mhm-rentiva-checkout-one-page', 'enqueued'));
		$this->assertTrue(wp_script_is('mhm-rentiva-checkout-agreement', 'enqueued'));
		$this->assertContains('mhm-rentiva-booking-form', wp_scripts()->registered['mhm-rentiva-checkout-one-page']->deps);

		wp_dequeue_script('mhm-rentiva-checkout-one-page');
		wp_dequeue_script('mhm-rentiva-checkout-agreement');
		$this->settings[ OnePageBooking::OPTION_KEY ] = '0';
		OnePageCheckout::enqueue_assets();
		$this->assertNotContains('rvs-one-page', get_body_class());
		$this->assertFalse(wp_script_is('mhm-rentiva-checkout-one-page', 'enqueued'));
		$this->assertTrue(wp_script_is('mhm-rentiva-checkout-agreement', 'enqueued'), 'The line is still asked for its agreement.');
	}

	public function test_phone_and_email_come_before_the_billing_address(): void
	{
		$fields = static fn(): array => WooCommerceBridge::reorder_checkout_fields(array( 'billing' => array_fill_keys(array( 'billing_country', 'billing_phone', 'billing_email' ), array()) ))['billing'];

		$this->assertLessThan($fields()['billing_country']['priority'], $fields()['billing_email']['priority']);
		$this->assertLessThan($fields()['billing_email']['priority'], $fields()['billing_phone']['priority']);
		$country = woocommerce_form_field('billing_country', array( 'type' => 'country', 'return' => true, 'priority' => 20 ));
		$this->assertStringStartsWith('<p class="form-row form-row-wide rvs-op-sub" data-priority="19">Billing address</p>', $country);
		$this->assertStringNotContainsString('rvs-op-sub', woocommerce_form_field('billing_phone', array( 'return' => true )));

		$this->settings[ OnePageBooking::OPTION_KEY ] = '0';
		$this->assertGreaterThan($fields()['billing_country']['priority'], $fields()['billing_email']['priority']);
		$this->assertStringNotContainsString('rvs-op-sub', woocommerce_form_field('billing_country', array( 'type' => 'country', 'return' => true )));
	}

	public function test_switched_off_the_checkout_is_todays(): void
	{
		$this->settings[ OnePageBooking::OPTION_KEY ] = '0';

		$this->assertSame('', trim($this->draw('woocommerce_checkout_before_customer_details')));
		$this->assertSame('', trim($this->draw('woocommerce_checkout_after_order_review')));
		$this->assertStringContainsString('mhm-return-cart-link', $this->draw('woocommerce_checkout_before_order_review'));
		$this->assertStringContainsString('rvs-journey__summary', $this->draw('woocommerce_before_checkout_form'));
		$this->assertSame('Place order', apply_filters('woocommerce_order_button_text', 'Place order'));
		$keys = array_keys($this->fragments());
		$this->assertSame(array( '#mhm-booking-payment-type', CheckoutJourney::SUMMARY_SELECTOR ), $keys);
	}

	public function test_a_request_paid_at_pickup_keeps_its_own_checkout(): void
	{
		$this->settings[ PayAtPickup::TYPE_OPTION_KEY ] = PayAtPickup::VALUE;
		$this->assertTrue(PayAtPickup::applies_to_vehicle($this->vehicle_id));

		$this->assertNull(OnePageBooking::checkout_line());
	}

	// ---------------------------------------------------------------- helpers

	/**
	 * What the page posts, filled in from the line's first state.
	 *
	 * @param array<string, mixed> $changes Null leaves a field out.
	 * @return array<string, mixed>
	 */
	private function page(array $changes = array()): array
	{
		return array_filter(
			array_merge(
				array(
					'mhmrentiva_one_page'     => (string) $this->vehicle_id,
					'mhmrentiva_pickup_date'  => $this->from,
					'mhmrentiva_dropoff_date' => $this->to,
					'mhmrentiva_pickup_time'  => '10:00',
					'terms_accepted'          => '1',
					'terms_version'           => hash('sha256', 'Terms'),
					'billing_first_name'      => "O'Neil",
				),
				$changes
			),
			static fn($value): bool => null !== $value
		);
	}

	/** @param array<string, mixed> $page */
	private function refresh(array $page): void
	{
		do_action('woocommerce_checkout_update_order_review', http_build_query($page));
	}

	/** @param array<string, mixed> $page */
	private function order(array $page, ?string $quote = null): \WP_Error
	{
		if (isset($page['mhmrentiva_one_page'])) {
			$page['mhmrentiva_one_page_quote'] = $quote ?? $this->quote();
		}
		WC()->session->set('refresh_totals', null);
		$_POST  = wp_slash($page + array( 'woocommerce-process-checkout-nonce' => wp_create_nonce('woocommerce-process_checkout') ));
		$errors = new \WP_Error();
		do_action('woocommerce_after_checkout_validation', array(), $errors);
		$_POST = array();

		return $errors;
	}

	private function store_order(): \WP_Error
	{
		$request = new \WP_REST_Request('POST', '/wc/store/v1/checkout');
		$errors  = new \WP_Error();
		WooCommerceBridge::enter_store_checkout(null, array(), $request);
		do_action('woocommerce_store_api_cart_errors', $errors, WC()->cart);
		WooCommerceBridge::leave_store_checkout(null, array(), $request);

		return $errors;
	}

	/** What the page says it shows, as its last answer left it. */
	private function quote(): string
	{
		return 1 === preg_match('/value="([^"]+)"/', $this->fragments()['.rvs-op-quote'] ?? '', $found) ? $found[1] : '';
	}

	/** @return array<string, string> */
	private function fragments(): array
	{
		return apply_filters('woocommerce_update_order_review_fragments', array());
	}

	private function draw(string $hook): string
	{
		ob_start();
		do_action($hook, WC()->checkout());

		return (string) ob_get_clean();
	}

	/** The order of a first attempt whose payment did not go through, its booking made. */
	private function unpaid_order(): \WC_Order
	{
		$order = wc_create_order();
		$item  = new \WC_Order_Item_Product();
		$item->set_product_id(WooCommerceBridge::get_booking_product_id());
		$item->set_quantity(1);
		$item->set_subtotal('60');
		$item->set_total('60');
		$item->add_meta_data('_mhmrentiva_booking_data', $this->data());
		$item->add_meta_data('_mhmrentiva_booking_pending', true);
		$order->add_item($item);
		$order->calculate_totals();
		$order->set_status('pending');
		$order->set_billing_email('guest@example.test');
		$order->set_billing_first_name('Guest');
		$order->save();
		do_action('woocommerce_checkout_order_processed', $order->get_id(), array(), $order);
		WC()->session->set('order_awaiting_payment', $order->get_id());

		return wc_get_order($order->get_id());
	}

	/** @return array<string, mixed> */
	private function line(): array
	{
		return $this->lines()[0];
	}

	/** @return array<string, mixed> */
	private function data(): array
	{
		return $this->line()['mhmrentiva_booking_data'];
	}

	/** What a reader sees: the dollar sign is &#036; or &#36; depending on the WordPress version. */
	private static function plain(string $html): string
	{
		return html_entity_decode(wp_strip_all_tags($html), ENT_QUOTES, 'UTF-8');
	}
}
