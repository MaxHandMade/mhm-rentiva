<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Remaining;

use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * The payment link of a booking that was cancelled meanwhile: the order-pay
 * page says the booking can no longer be paid instead of drawing the pay form
 * (the submission was already refused; the page now says so up front).
 *
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge::refuse_cancelled_booking_pay_page
 */
final class CancelledBookingPayPageTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;

	private int $customer_id;

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();
		$this->customer_id = (int) self::factory()->user->create(array( 'role' => 'customer' ));
		wp_set_current_user($this->customer_id);
		wc_load_cart();
		update_option('woocommerce_bacs_settings', array( 'enabled' => 'yes' ));
		WC()->payment_gateways()->init();
	}

	public function tearDown(): void
	{
		global $wp;
		unset($wp->query_vars['order-pay']);
		unset($_GET['key'], $_GET['pay_for_order']);
		delete_option('woocommerce_bacs_settings');
		wp_set_current_user(0);
		parent::tearDown();
	}

	private function remaining_order(string $booking_status): \WC_Order
	{
		$booking_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($booking_id, '_mhmrentiva_status', $booking_status);
		update_post_meta($booking_id, '_mhmrentiva_remaining_policy', 'online');
		update_post_meta($booking_id, '_mhmrentiva_customer_user_id', $this->customer_id);

		$order = wc_create_order(array( 'customer_id' => $this->customer_id ));
		$item  = new \WC_Order_Item_Product();
		$item->set_product($this->ensure_booking_product('100'));
		$item->set_quantity(1);
		$item->set_total(900.0);
		$item->add_meta_data('_mhmrentiva_booking_id', $booking_id);
		$order->add_item($item);
		$order->update_meta_data('_mhmrentiva_booking_id', $booking_id);
		$order->update_meta_data('_mhmrentiva_is_remaining_payment', '1');
		$order->calculate_totals();
		$order->set_status('pending');
		$order->save();
		update_post_meta($booking_id, '_mhmrentiva_remaining_order_id', $order->get_id());

		return wc_get_order($order->get_id());
	}

	private function pay_page(\WC_Order $order): string
	{
		global $wp;
		$wp->query_vars['order-pay'] = (string) $order->get_id();
		$_GET['key']                 = $order->get_order_key();
		$_GET['pay_for_order']       = 'true';

		ob_start();
		\WC_Shortcode_Checkout::output(array());

		return (string) ob_get_clean();
	}

	public function test_the_pay_page_of_a_cancelled_booking_shows_the_refusal_not_the_form(): void
	{
		$order = $this->remaining_order('cancelled');

		$html = $this->pay_page($order);

		$this->assertStringContainsString('This booking was cancelled and can no longer be paid. Please make a new booking.', $html);
		$this->assertStringNotContainsString('id="place_order"', $html);
		$this->assertStringNotContainsString('it cannot be paid for', $html);
		// Nothing about the order itself changed.
		$this->assertTrue(wc_get_order($order->get_id())->has_status('pending'));
	}

	public function test_the_pay_page_of_an_open_booking_still_draws_the_form(): void
	{
		$html = $this->pay_page($this->remaining_order('confirmed'));

		$this->assertStringContainsString('id="place_order"', $html);
		$this->assertStringNotContainsString('can no longer be paid', $html);
	}

	public function test_the_refusal_is_for_that_page_only(): void
	{
		$order = $this->remaining_order('cancelled');
		$this->pay_page($order);

		// Elsewhere in the request (a gateway callback, My Account) WooCommerce
		// is asked as before; only the page's own form is withheld.
		$other = $this->remaining_order('cancelled');
		$this->assertTrue($other->needs_payment());
	}
}
