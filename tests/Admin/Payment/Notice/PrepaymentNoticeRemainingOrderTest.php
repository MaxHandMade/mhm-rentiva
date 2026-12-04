<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Notice;

use MHMRentiva\Admin\Payment\Notice\PrepaymentNotice;
use MHMRentiva\Tests\Support\PrepaymentNoticeFixtures;
use WP_UnitTestCase;

/**
 * The remaining-amount order pays the balance of a booking already
 * confirmed: no prepayment notice, no record, no tick asked for. The first
 * order of a booking, paid again on the order-pay page, gets the notice.
 *
 * @covers \MHMRentiva\Admin\Payment\Notice\PrepaymentNotice
 */
final class PrepaymentNoticeRemainingOrderTest extends WP_UnitTestCase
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

	public function test_remaining_order_shows_no_prepayment_notice(): void
	{
		$this->enable_notice('checkbox');
		$booking = $this->booking();
		$order   = $this->rental_order(800.0, $booking, array( '_mhmrentiva_is_remaining_payment' => '1' ));
		update_post_meta($booking, '_mhmrentiva_remaining_order_id', $order->get_id());
		$this->pay_page($order);

		$this->assertSame('', $this->order_pay_html());

		$_POST = array();
		PrepaymentNotice::before_pay($order);

		$this->assertSame(0, wc_notice_count('error'), 'No tick is asked for on the balance.');
		$this->assertSame(array(), $this->rows($booking));
	}

	public function test_the_first_order_on_order_pay_shows_and_records_it(): void
	{
		$this->enable_notice();
		$booking = $this->booking();
		$order   = $this->rental_order(200.0, $booking);
		$this->pay_page($order);

		$html = $this->order_pay_html();
		$this->assertStringContainsString('When you confirm the booking you agree to make a prepayment of', $html);
		$_POST = $this->posted_fields($html);

		PrepaymentNotice::before_pay($order);

		$rows = $this->rows($booking);
		$this->assertCount(1, $rows);
		$this->assertSame('first', $rows[0]['order_kind']);
		$this->assertTrue($rows[0]['shown']);
	}

	public function test_order_pay_checkbox_unticked_stops_the_payment(): void
	{
		$this->enable_notice('checkbox');
		$booking = $this->booking();
		$order   = $this->rental_order(200.0, $booking);
		$this->pay_page($order);
		$_POST = $this->posted_fields($this->order_pay_html());

		PrepaymentNotice::before_pay($order);

		$this->assertSame(1, wc_notice_count('error'));
		$this->assertSame(array(), $this->rows($booking), 'Nothing is recorded for a refused attempt.');
	}

	public function test_a_shop_order_on_order_pay_is_left_alone(): void
	{
		$this->enable_notice('checkbox');
		$product = new \WC_Product_Simple();
		$product->set_regular_price('25');
		$product->save();
		$order = wc_create_order();
		$order->add_product($product, 1);
		$order->calculate_totals();
		$order->save();
		$this->pay_page($order);

		$this->assertSame('', $this->order_pay_html());
		PrepaymentNotice::before_pay($order);
		$this->assertSame(0, wc_notice_count('error'));
	}
}
