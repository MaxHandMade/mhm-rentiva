<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Meta;

use MHMRentiva\Admin\Booking\ListTable\BookingColumns;
use MHMRentiva\Admin\Booking\Meta\BookingDepositMetaBox;
use MHMRentiva\Admin\Payment\Core\PaymentMethodLabel;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * The payment box and the booking list name the order's real payment
 * method: a WooCommerce booking paid by bank transfer was shown as
 * "Offline" because its stored key is 'woocommerce'.
 *
 * @covers \MHMRentiva\Admin\Payment\Core\PaymentMethodLabel
 */
final class PaymentMethodShownTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;

	public function setUp(): void
	{
		parent::setUp();

		$this->require_woocommerce();
		wp_set_current_user((int) self::factory()->user->create(array( 'role' => 'administrator' )));
	}

	public function test_bacs_order_shows_gateway_title_and_offline_badge(): void
	{
		$booking_id = $this->booking_with_order('bacs', 'Direct bank transfer');

		$shown = PaymentMethodLabel::for_booking($booking_id);
		$this->assertSame(array( 'label' => 'Direct bank transfer', 'offline' => true ), $shown);
		$html = $this->box($booking_id);
		$this->assertStringContainsString('payment-method-badge offline">Direct bank transfer<', $html);
	}

	public function test_card_order_shows_gateway_title_and_online_badge(): void
	{
		$booking_id = $this->booking_with_order('stripe', 'Credit card');

		$this->assertSame(array( 'label' => 'Credit card', 'offline' => false ), PaymentMethodLabel::for_booking($booking_id));
		$this->assertStringContainsString('payment-method-badge online">Credit card<', $this->box($booking_id));
	}

	public function test_booking_without_order_uses_key_label(): void
	{
		$booking_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($booking_id, '_mhmrentiva_payment_method', 'cash');

		$this->assertSame(array( 'label' => 'Cash', 'offline' => true ), PaymentMethodLabel::for_booking($booking_id));
	}

	public function test_deleted_order_falls_back_to_key_label(): void
	{
		$booking_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($booking_id, '_mhmrentiva_payment_method', 'woocommerce');
		update_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', 99999999);

		$this->assertSame(array( 'label' => 'Online Payment', 'offline' => false ), PaymentMethodLabel::for_booking($booking_id));
	}

	public function test_list_column_matches_box(): void
	{
		$booking_id = $this->booking_with_order('bacs', 'Direct bank transfer');
		update_post_meta($booking_id, '_mhmrentiva_payment_gateway', 'woocommerce');

		ob_start();
		BookingColumns::render('mhmrentiva_booking_payment', $booking_id);
		$html = (string) ob_get_clean();

		$this->assertStringContainsString('mhm-gateway-pill">Direct bank transfer<', $html);
		$this->assertStringNotContainsString('Online Payment', $html);
	}

	private function booking_with_order(string $method, string $title): int
	{
		$booking_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($booking_id, '_mhmrentiva_payment_method', 'woocommerce');
		update_post_meta($booking_id, '_mhmrentiva_payment_type', 'full');
		$order = wc_create_order(array( 'status' => 'on-hold' ));
		$order->set_payment_method($method);
		$order->set_payment_method_title($title);
		$order->save();
		update_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', $order->get_id());

		return $booking_id;
	}

	private function box(int $booking_id): string
	{
		ob_start();
		BookingDepositMetaBox::render_deposit_management(get_post($booking_id));

		return (string) ob_get_clean();
	}
}
