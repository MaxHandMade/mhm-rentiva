<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Frontend\Account;

use MHMRentiva\Admin\Frontend\Account\AccountRenderer;
use MHMRentiva\Admin\Payment\Core\PaymentMethodLabel;
use WP_UnitTestCase;

/**
 * A payment row without a WooCommerce order names its method in words the
 * customer reads, never the stored key ("Offline").
 *
 * @covers \MHMRentiva\Admin\Payment\Core\PaymentMethodLabel
 * @covers \MHMRentiva\Admin\Frontend\Account\AccountRenderer
 */
final class PaymentHistoryMethodLabelTest extends WP_UnitTestCase
{
	public function test_known_keys_have_labels(): void
	{
		$this->assertSame('Offline Payment', PaymentMethodLabel::for_key('offline'));
		$this->assertSame('Online Payment', PaymentMethodLabel::for_key('online'));
		$this->assertSame('Online Payment', PaymentMethodLabel::for_key('woocommerce'));
		$this->assertSame('Bank Transfer', PaymentMethodLabel::for_key('bank_transfer'));
		$this->assertSame('Cash', PaymentMethodLabel::for_key('cash'));
		$this->assertSame('Credit Card', PaymentMethodLabel::for_key('credit_card'));
	}

	public function test_unknown_key_is_humanised(): void
	{
		$this->assertSame('Pay At Desk', PaymentMethodLabel::for_key('pay_at_desk'));
		$this->assertSame('', PaymentMethodLabel::for_key(''));
	}

	public function test_offline_manual_booking_row_names_the_method(): void
	{
		$customer = (int) self::factory()->user->create(array( 'role' => 'customer' ));
		$booking  = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_booking',
			'post_status' => 'publish',
		));
		update_post_meta($booking, '_mhmrentiva_customer_user_id', $customer);
		update_post_meta($booking, '_mhmrentiva_status', 'pending');
		update_post_meta($booking, '_mhmrentiva_payment_status', 'pending');
		update_post_meta($booking, '_mhmrentiva_payment_type', 'deposit');
		update_post_meta($booking, '_mhmrentiva_payment_method', 'offline');
		update_post_meta($booking, '_mhmrentiva_payment_gateway', 'offline');
		update_post_meta($booking, '_mhmrentiva_created_via', 'admin_manual');
		update_post_meta($booking, '_mhmrentiva_total_price', 1000);
		update_post_meta($booking, '_mhmrentiva_deposit_amount', 100);
		update_post_meta($booking, '_mhmrentiva_remaining_amount', 900);

		$method = new \ReflectionMethod(AccountRenderer::class, 'get_user_payments');
		$method->setAccessible(true);
		$result = $method->invoke(null, $customer, 10, 1);
		$rows   = $result['items'];

		$this->assertNotEmpty($rows, 'the booking must produce a payment row');
		$row = $rows[0];
		$this->assertSame('Offline Payment', $row['method']);
	}
}
