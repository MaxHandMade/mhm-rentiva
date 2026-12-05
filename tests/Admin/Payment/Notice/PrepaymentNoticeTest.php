<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Notice;

use MHMRentiva\Admin\Payment\Notice\PrepaymentNotice;
use MHMRentiva\Tests\Support\PrepaymentNoticeFixtures;
use WP_UnitTestCase;

/**
 * The prepayment notice on the checkout: off by default, shown above the
 * Place order button when on, recorded with the order and copied to the
 * booking the order makes.
 *
 * @covers \MHMRentiva\Admin\Payment\Notice\PrepaymentNotice
 */
final class PrepaymentNoticeTest extends WP_UnitTestCase
{
	use PrepaymentNoticeFixtures;

	public function setUp(): void
	{
		parent::setUp();
		$this->set_up_notice();
	}

	public function tearDown(): void
	{
		$this->tear_down_notice();
		parent::tearDown();
	}

	public function test_disabled_changes_nothing(): void
	{
		$this->add_rental_to_cart();
		$_POST = array( 'mhmrentiva_prepayment_notice_version' => 'x' );

		$this->assertSame('', $this->checkout_html());

		PrepaymentNotice::validate_checkout();
		$this->assertSame(0, wc_notice_count('error'));

		$order = $this->rental_order();
		PrepaymentNotice::record_checkout($order);
		$this->assertSame('', $order->get_meta(PrepaymentNotice::META));

		$booking = $this->booking();
		PrepaymentNotice::copy_order_rows_to_booking($order->get_id(), $booking);
		$this->assertSame(array(), $this->rows($booking));
	}

	public function test_a_shop_cart_gets_no_notice(): void
	{
		$this->enable_notice();
		$product = new \WC_Product_Simple();
		$product->set_regular_price('25');
		$product->save();
		WC()->cart->add_to_cart($product->get_id(), 1);

		$this->assertSame('', $this->checkout_html());
	}

	public function test_the_default_text_names_the_amount_due_now(): void
	{
		$this->enable_notice();
		$this->add_rental_to_cart();

		$html = $this->checkout_html();

		$this->assertStringContainsString('When you confirm the booking you agree to make a prepayment of', $html);
		$plain = static fn (string $h): string => html_entity_decode(wp_strip_all_tags($h), ENT_QUOTES, 'UTF-8');
		$this->assertStringContainsString($plain(wc_price((float) WC()->cart->get_total('edit'))), $plain($html));
		$this->assertStringNotContainsString('{prepayment_amount}', $html);
		$this->assertStringNotContainsString('type="checkbox"', $html, 'Text mode asks for no tick.');
	}

	public function test_text_mode_records_shown_with_version(): void
	{
		$this->enable_notice();
		$this->add_rental_to_cart();
		$_POST = $this->posted_fields($this->checkout_html());
		$this->assertArrayHasKey('mhmrentiva_prepayment_notice_version', $_POST);

		$order = $this->rental_order(200.0);
		PrepaymentNotice::record_checkout($order);
		$order->save();
		$booking = $this->booking();
		PrepaymentNotice::copy_order_rows_to_booking($order->get_id(), $booking);

		$rows = $this->rows($booking);
		$this->assertCount(1, $rows);
		$row = $rows[0];
		$this->assertSame('checkout', $row['surface']);
		$this->assertSame($order->get_id(), $row['order_id']);
		$this->assertTrue($row['shown']);
		$this->assertFalse($row['version_mismatch']);
		$this->assertSame(PrepaymentNotice::version(), $row['notice_version']);
		$this->assertSame(12, strlen($row['notice_version']));
		$this->assertSame(20000, $row['amount_minor']);
		$this->assertSame(2, $row['decimals']);
		$this->assertSame($order->get_currency(), $row['currency']);
		$this->assertSame('text', $row['mode']);
		$this->assertTrue($row['accepted']);
		$this->assertSame('first', $row['order_kind']);
		$this->assertIsInt($row['at']);
	}

	public function test_copying_twice_keeps_one_row(): void
	{
		$this->enable_notice();
		$this->add_rental_to_cart();
		$_POST = $this->posted_fields($this->checkout_html());
		$order = $this->rental_order();
		PrepaymentNotice::record_checkout($order);
		$order->save();
		$booking = $this->booking();

		PrepaymentNotice::copy_order_rows_to_booking($order->get_id(), $booking);
		PrepaymentNotice::copy_order_rows_to_booking($order->get_id(), $booking);

		$this->assertCount(1, $this->rows($booking));
	}

	public function test_checkbox_mode_blocks_unchecked(): void
	{
		$this->enable_notice('checkbox');
		$this->add_rental_to_cart();
		$html = $this->checkout_html();
		$this->assertStringContainsString('name="mhmrentiva_prepayment_accepted"', $html);
		$_POST = $this->posted_fields($html);

		PrepaymentNotice::validate_checkout();

		$this->assertSame(1, wc_notice_count('error'));
	}

	public function test_checkbox_mode_ticked_passes_and_records_accepted(): void
	{
		$this->enable_notice('checkbox');
		$this->add_rental_to_cart();
		$_POST = $this->posted_fields($this->checkout_html()) + array( 'mhmrentiva_prepayment_accepted' => '1' );

		PrepaymentNotice::validate_checkout();
		$this->assertSame(0, wc_notice_count('error'));

		$order = $this->rental_order();
		PrepaymentNotice::record_checkout($order);
		$row = $order->get_meta(PrepaymentNotice::META);
		$this->assertTrue($row['accepted']);
		$this->assertSame('checkbox', $row['mode']);
	}

	public function test_a_ticked_box_stays_ticked_when_the_checkout_redraws(): void
	{
		// The customer ticks, then changes the payment type: WooCommerce redraws
		// the payment block through update_order_review with the form in post_data.
		$this->enable_notice('checkbox');
		$this->add_rental_to_cart();
		add_filter('wp_doing_ajax', '__return_true');
		$_GET['wc-ajax'] = 'update_order_review';
		$_POST = array( 'security' => wp_create_nonce('update-order-review'), 'post_data' => 'billing_first_name=Ay%C5%9Fe&mhmrentiva_prepayment_accepted=1&payment_method=bacs' );

		$ticked = $this->checkout_html();

		$_POST    = array( 'security' => wp_create_nonce('update-order-review'), 'post_data' => 'billing_first_name=Ay%C5%9Fe&payment_method=bacs' );
		$unticked = $this->checkout_html();
		remove_filter('wp_doing_ajax', '__return_true');

		unset($_GET['wc-ajax']);
		$this->assertMatchesRegularExpression('/name="mhmrentiva_prepayment_accepted" value="1"\s+checked/', $ticked);
		$this->assertDoesNotMatchRegularExpression('/name="mhmrentiva_prepayment_accepted" value="1"\s+checked/', $unticked);
	}

	public function test_another_ajax_action_does_not_pre_tick_the_box(): void
	{
		$this->enable_notice('checkbox');
		$this->add_rental_to_cart();
		add_filter('wp_doing_ajax', '__return_true');
		$_GET['wc-ajax'] = 'some_other_action';
		$_POST           = array( 'security' => wp_create_nonce('update-order-review'), 'post_data' => 'mhmrentiva_prepayment_accepted=1' );

		$html = $this->checkout_html();
		remove_filter('wp_doing_ajax', '__return_true');
		unset($_GET['wc-ajax']);

		$this->assertDoesNotMatchRegularExpression('/value="1"\s+checked/', $html);
	}

	public function test_two_confirmations_in_the_same_second_are_both_kept(): void
	{
		$this->enable_notice();
		$this->add_rental_to_cart();
		$_POST   = $this->posted_fields($this->checkout_html());
		$booking = $this->booking();
		$order   = $this->rental_order(200.0, $booking);
		$this->pay_page($order);
		$_POST = $this->posted_fields($this->order_pay_html());

		PrepaymentNotice::before_pay($order);
		PrepaymentNotice::before_pay($order);

		$rows = $this->rows($booking);
		$this->assertCount(2, $rows);
		$this->assertNotSame($rows[0]['id'], $rows[1]['id']);
	}

	public function test_a_fresh_checkout_page_starts_unticked(): void
	{
		$this->enable_notice('checkbox');
		$this->add_rental_to_cart();
		$_POST = array( 'mhmrentiva_prepayment_accepted' => '1' ); // Not a redraw: no post_data.

		$this->assertDoesNotMatchRegularExpression('/value="1"\s+checked/', $this->checkout_html());
	}

	public function test_the_fingerprint_signed_is_the_one_of_the_sentence_printed(): void
	{
		// A filter whose output changes on every call: the page must sign
		// what it printed, not a second rendering.
		$this->enable_notice();
		$this->add_rental_to_cart();
		$calls = 0;
		add_filter('mhmrentiva_prepayment_notice_text', static function (string $t) use (&$calls): string {
			++$calls;
			return $t . ' #' . $calls;
		});

		$html = $this->checkout_html();
		preg_match('/<p class="mhm-prepayment-notice__text">(.*?)<\/p>/s', $html, $m);
		$printed = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');

		$this->assertSame(1, $calls, 'The sentence is built once per page.');
		$this->assertSame(substr(hash('sha256', $printed), 0, 16), $this->posted_fields($html)['mhmrentiva_prepayment_notice_texthash']);
	}

	public function test_an_array_in_a_hidden_field_is_unverified_without_a_warning(): void
	{
		$this->enable_notice();
		$this->add_rental_to_cart();
		$_POST = $this->posted_fields($this->checkout_html());
		$_POST['mhmrentiva_prepayment_notice_stamp'] = array( 'x' );

		$order = $this->rental_order();
		PrepaymentNotice::record_checkout($order);

		$this->assertSame('unverified', $order->get_meta(PrepaymentNotice::META)['shown']);
	}

	public function test_without_the_checkout_nonce_no_field_is_read(): void
	{
		$this->enable_notice('checkbox');
		$this->add_rental_to_cart();
		$_POST = $this->posted_fields($this->checkout_html()) + array( 'mhmrentiva_prepayment_accepted' => '1' );
		$_POST['woocommerce-process-checkout-nonce'] = 'not-a-nonce';
		unset($_POST['woocommerce-pay-nonce']);

		PrepaymentNotice::validate_checkout();
		$this->assertSame(1, wc_notice_count('error'), 'An unverified request is not a tick.');

		$order = $this->rental_order();
		PrepaymentNotice::record_checkout($order);
		$this->assertSame('unverified', $order->get_meta(PrepaymentNotice::META)['shown']);
		$this->assertFalse($order->get_meta(PrepaymentNotice::META)['accepted']);
	}

	public function test_a_guest_who_creates_an_account_at_checkout_is_recorded_as_shown(): void
	{
		// WooCommerce checks the nonce (made for user 0), runs
		// woocommerce_checkout_process, then logs the new customer in
		// (process_customer) before it creates the order: the nonce no longer
		// verifies for the user in force when the order is recorded.
		$this->enable_notice('checkbox');
		wp_set_current_user(0);
		$this->add_rental_to_cart();
		$_POST = $this->posted_fields($this->checkout_html()) + array( 'mhmrentiva_prepayment_accepted' => '1' );

		PrepaymentNotice::capture_checkout_request();
		PrepaymentNotice::validate_checkout();
		$this->assertSame(0, wc_notice_count('error'));

		wp_set_current_user(self::factory()->user->create(array( 'role' => 'customer' )));
		$order = $this->rental_order((float) WC()->cart->get_total('edit'));
		PrepaymentNotice::record_checkout($order);

		$row = $order->get_meta(PrepaymentNotice::META);
		$this->assertTrue($row['shown']);
		$this->assertTrue($row['accepted']);
	}

	public function test_a_captured_checkout_does_not_carry_over_to_another_order(): void
	{
		// Checkout A is captured (ticked) and fails before its order exists;
		// order B is then recorded in the same process without a capture of
		// its own, with another form's nonce that does not verify.
		$this->enable_notice('checkbox');
		wp_set_current_user(0);
		$this->add_rental_to_cart();
		$_POST = $this->posted_fields($this->checkout_html()) + array( 'mhmrentiva_prepayment_accepted' => '1' );
		PrepaymentNotice::capture_checkout_request();

		$_POST = array( 'woocommerce-process-checkout-nonce' => 'another-form' );
		$order = $this->rental_order();
		PrepaymentNotice::record_checkout($order);

		$row = $order->get_meta(PrepaymentNotice::META);
		$this->assertFalse($row['accepted']);
		$this->assertSame('unverified', $row['shown']);
	}

	public function test_a_captured_checkout_does_not_carry_over_to_an_unticked_form_with_the_same_nonce(): void
	{
		// Same user, same session, same form nonce -- but B did not tick.
		$this->enable_notice('checkbox');
		wp_set_current_user(0);
		$this->add_rental_to_cart();
		$fields = $this->posted_fields($this->checkout_html());
		$_POST  = $fields + array( 'mhmrentiva_prepayment_accepted' => '1' );
		PrepaymentNotice::capture_checkout_request();

		wp_set_current_user(self::factory()->user->create(array( 'role' => 'customer' )));
		$_POST = $fields; // The same nonce, no tick.
		$order = $this->rental_order();
		PrepaymentNotice::record_checkout($order);

		$this->assertFalse($order->get_meta(PrepaymentNotice::META)['accepted']);
	}

	public function test_a_form_too_deep_for_json_still_gets_its_own_fingerprint(): void
	{
		// wp_json_encode() answers false past its depth limit; two such forms
		// must not share one fingerprint.
		$deep = static function (string $leaf): array {
			$value = $leaf;
			for ($i = 0; $i < 600; $i++) {
				$value = array( $value );
			}
			return $value;
		};
		$this->enable_notice('checkbox');
		wp_set_current_user(0);
		$this->add_rental_to_cart();
		$fields = $this->posted_fields($this->checkout_html());
		$_POST  = $fields + array( 'mhmrentiva_prepayment_accepted' => '1', 'deep' => $deep('a') );
		PrepaymentNotice::capture_checkout_request();

		wp_set_current_user(self::factory()->user->create(array( 'role' => 'customer' )));
		$_POST = $fields + array( 'deep' => $deep('b') ); // Same nonce, no tick.
		$order = $this->rental_order();
		PrepaymentNotice::record_checkout($order);

		$this->assertFalse($order->get_meta(PrepaymentNotice::META)['accepted']);
	}

	public function test_a_redraw_does_not_tick_the_box_for_another_value_than_one(): void
	{
		$this->enable_notice('checkbox');
		$this->add_rental_to_cart();
		add_filter('wp_doing_ajax', '__return_true');
		$_GET['wc-ajax'] = 'update_order_review';
		$_POST           = array( 'security' => wp_create_nonce('update-order-review'), 'post_data' => 'mhmrentiva_prepayment_accepted=2' );

		$html = $this->checkout_html();
		remove_filter('wp_doing_ajax', '__return_true');
		unset($_GET['wc-ajax']);

		$this->assertDoesNotMatchRegularExpression('/value="1"\s+checked/', $html);
	}

	public function test_a_zero_in_the_box_field_is_not_a_tick(): void
	{
		$this->enable_notice('checkbox');
		$this->add_rental_to_cart();
		$_POST = $this->posted_fields($this->checkout_html()) + array( 'mhmrentiva_prepayment_accepted' => '0' );

		PrepaymentNotice::validate_checkout();

		$this->assertSame(1, wc_notice_count('error'));
	}

	public function test_a_shop_cart_is_not_held_by_the_checkbox(): void
	{
		$this->enable_notice('checkbox');
		$product = new \WC_Product_Simple();
		$product->set_regular_price('25');
		$product->save();
		WC()->cart->add_to_cart($product->get_id(), 1);

		PrepaymentNotice::validate_checkout();

		$this->assertSame(0, wc_notice_count('error'));
	}

	public function test_the_text_passes_its_filter_and_is_escaped(): void
	{
		$this->enable_notice('text', 'Pay {prepayment_amount} now <script>x</script>');
		$this->add_rental_to_cart();
		add_filter('mhmrentiva_prepayment_notice_text', static fn (string $t, array $c): string => $t . ' [' . $c['surface'] . ']', 10, 2);

		$html = $this->checkout_html();

		$this->assertStringContainsString('[checkout]', $html);
		$this->assertStringNotContainsString('<script>', $html);
	}
}
