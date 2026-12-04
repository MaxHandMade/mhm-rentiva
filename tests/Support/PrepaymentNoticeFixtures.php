<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Support;

use MHMRentiva\Admin\Payment\Notice\PrepaymentNotice;

/**
 * Shared set-up for the prepayment notice tests: the setting, a rental order,
 * the hidden fields the notice prints, and clean-up of the request globals.
 */
trait PrepaymentNoticeFixtures
{
	use WooCommerceFixtures;

	private \WC_Product $product;

	protected function set_up_notice(): void
	{
		$this->require_woocommerce();
		$this->product = $this->ensure_booking_product('100');
		wc_load_cart();
		WC()->cart->empty_cart();
		wc_clear_notices();
	}

	protected function tear_down_notice(): void
	{
		PrepaymentNotice::reset_for_tests();
		delete_option('mhmrentiva_settings');
		remove_all_filters('mhmrentiva_prepayment_notice_text');
		remove_all_filters('woocommerce_is_checkout');
		if (function_exists('WC') && WC()->cart) {
			WC()->cart->empty_cart();
		}
		wc_clear_notices();
		unset($GLOBALS['wp']->query_vars['order-pay'], $_GET['key']);
		$_POST = array();
	}

	protected function enable_notice(string $mode = 'text', string $text = ''): void
	{
		$settings = array(
			'mhmrentiva_prepayment_notice_enabled' => '1',
			'mhmrentiva_prepayment_notice_mode'    => $mode,
		);
		if ('' !== $text) {
			$settings['mhmrentiva_prepayment_notice_text'] = $text;
		}
		update_option('mhmrentiva_settings', $settings);
	}

	/**
	 * @return array<string, mixed>
	 */
	protected function rental_data(): array
	{
		return array(
			'vehicle_id'       => self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish' )),
			'pickup_date'      => '2031-04-10',
			'pickup_time'      => '10:00',
			'dropoff_date'     => '2031-04-13',
			'dropoff_time'     => '10:00',
			'payment_type'     => 'deposit',
			'total_price'      => 1000.0,
			'deposit_amount'   => 200.0,
			'remaining_amount' => 800.0,
			'rental_days'      => 3,
		);
	}

	protected function add_rental_to_cart(): void
	{
		$key = WC()->cart->add_to_cart(
			$this->product->get_id(),
			1,
			0,
			array(),
			array(
				'mhmrentiva_booking_data'    => $this->rental_data(),
				'mhmrentiva_booking_price'   => 200.0,
				'mhmrentiva_booking_pending' => true,
			)
		);
		$this->assertIsString($key);
	}

	/**
	 * A pending rental order totalling $total, with a booking on its line when
	 * $booking_id is given.
	 *
	 * @param array<string, mixed> $meta
	 */
	protected function rental_order(float $total = 200.0, int $booking_id = 0, array $meta = array(), int $customer = 0): \WC_Order
	{
		$order = wc_create_order(array( 'customer_id' => $customer ));
		$item  = new \WC_Order_Item_Product();
		$item->set_product($this->product);
		$item->set_quantity(1);
		$item->set_subtotal($total);
		$item->set_total($total);
		$item->add_meta_data('_mhmrentiva_booking_data', $this->rental_data());
		if ($booking_id > 0) {
			$item->add_meta_data('_mhmrentiva_booking_id', $booking_id);
		} else {
			$item->add_meta_data('_mhmrentiva_booking_pending', true);
		}
		$order->add_item($item);
		foreach ($meta as $key => $value) {
			$order->update_meta_data($key, $value);
		}
		$order->calculate_totals();
		$order->set_status('pending');
		$order->save();

		return $order;
	}

	protected function booking(): int
	{
		return self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
	}

	protected function pay_page(\WC_Order $order): void
	{
		add_filter('woocommerce_is_checkout', '__return_true');
		$GLOBALS['wp']->query_vars['order-pay'] = (string) $order->get_id();
		$_GET['key']                            = $order->get_order_key();
	}

	/**
	 * The hidden fields as the notice printed them, parsed from its HTML.
	 *
	 * @return array<string, string>
	 */
	protected function posted_fields(string $html): array
	{
		preg_match_all('/<input type="hidden" name="(mhmrentiva_prepayment_notice_[a-z]+)" value="([^"]*)"/', $html, $m, PREG_SET_ORDER);
		$fields = array();
		foreach ($m as $field) {
			$fields[ $field[1] ] = html_entity_decode($field[2], ENT_QUOTES);
		}
		// The nonces WooCommerce posts with the checkout and the pay form;
		// the notice checks them again before reading a field.
		return $fields + $this->nonces();
	}

	/**
	 * @return array<string, string>
	 */
	protected function nonces(): array
	{
		return array( 'woocommerce-process-checkout-nonce' => wp_create_nonce('woocommerce-process_checkout'), 'woocommerce-pay-nonce' => wp_create_nonce('woocommerce-pay') );
	}

	protected function checkout_html(): string
	{
		ob_start();
		PrepaymentNotice::render_checkout();
		return (string) ob_get_clean();
	}

	protected function order_pay_html(): string
	{
		ob_start();
		PrepaymentNotice::render_order_pay();
		return (string) ob_get_clean();
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	protected function rows(int $booking_id): array
	{
		return array_values(array_filter((array) get_post_meta($booking_id, PrepaymentNotice::META, false), 'is_array'));
	}
}
