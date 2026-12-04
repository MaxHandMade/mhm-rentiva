<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Notice;

use MHMRentiva\Admin\Payment\Notice\PrepaymentNotice;
use MHMRentiva\Tests\Support\PrepaymentNoticeFixtures;
use WP_UnitTestCase;

/**
 * "Shown" is recorded only for fields the notice itself printed: a stamp
 * signed by the site, under two hours old, for the current text.
 *
 * @covers \MHMRentiva\Admin\Payment\Notice\PrepaymentNotice
 */
final class PrepaymentNoticeStampTest extends WP_UnitTestCase
{
	use PrepaymentNoticeFixtures;

	public function setUp(): void
	{
		parent::setUp();
		$this->set_up_notice();
		$this->enable_notice();
		$this->add_rental_to_cart();
	}

	public function tearDown(): void
	{
		$this->tear_down_notice();
		parent::tearDown();
	}

	/**
	 * @param array<string, string> $post
	 * @return array<string, mixed>
	 */
	private function record(array $post): array
	{
		$_POST = $post + $this->nonces();
		$order = $this->rental_order();
		PrepaymentNotice::record_checkout($order);
		$row = $order->get_meta(PrepaymentNotice::META);
		$this->assertIsArray($row);
		return $row;
	}

	/**
	 * Hidden fields as the notice would print them for a 200.00 checkout,
	 * with the given version and time.
	 *
	 * @return array<string, string>
	 */
	private function signed(string $version, int $at): array
	{
		$text = PrepaymentNotice::text_hash(array( 'surface' => 'checkout', 'amount' => 200.0, 'currency' => get_woocommerce_currency() ));

		return array(
			'mhmrentiva_prepayment_notice_version' => $version,
			'mhmrentiva_prepayment_notice_at'      => (string) $at,
			'mhmrentiva_prepayment_notice_amount'  => '20000',
			'mhmrentiva_prepayment_notice_texthash' => $text,
			'mhmrentiva_prepayment_notice_stamp'   => PrepaymentNotice::stamp('checkout', $version, $at, 20000, get_woocommerce_currency(), $text),
		);
	}

	public function test_forged_stamp_is_unverified(): void
	{
		$post = $this->posted_fields($this->checkout_html());
		$post['mhmrentiva_prepayment_notice_stamp'] = str_repeat('0', 64);

		$this->assertSame('unverified', $this->record($post)['shown']);
	}

	public function test_a_moved_time_breaks_the_stamp(): void
	{
		$post = $this->posted_fields($this->checkout_html());
		$post['mhmrentiva_prepayment_notice_at'] = (string) ( (int) $post['mhmrentiva_prepayment_notice_at'] + 1 );

		$this->assertSame('unverified', $this->record($post)['shown']);
	}

	public function test_stale_stamp_is_unverified(): void
	{
		$post = $this->signed(PrepaymentNotice::version(), time() - 3 * HOUR_IN_SECONDS);

		$this->assertSame('unverified', $this->record($post)['shown']);
	}

	public function test_a_fresh_signed_stamp_is_shown(): void
	{
		$post = $this->signed(PrepaymentNotice::version(), time() - HOUR_IN_SECONDS);

		$this->assertTrue($this->record($post)['shown']);
	}

	public function test_version_mismatch_is_flagged(): void
	{
		// The page was printed before the text was changed in the settings.
		$post = $this->signed('aaaaaaaaaaaa', time());

		$row = $this->record($post);
		$this->assertSame('unverified', $row['shown']);
		$this->assertTrue($row['version_mismatch']);
		$this->assertSame(PrepaymentNotice::version(), $row['notice_version'], 'The record names the text in force.');
	}

	public function test_a_stamp_for_another_amount_is_unverified(): void
	{
		// The page showed the cart total; the order placed carries another one
		// (the cart changed in another tab): the record must not say the
		// customer was shown the amount on the order.
		$_POST = $this->posted_fields($this->checkout_html());
		$order = $this->rental_order(350.0);
		PrepaymentNotice::record_checkout($order);
		$row = $order->get_meta(PrepaymentNotice::META);

		$this->assertSame('unverified', $row['shown']);
		$this->assertTrue($row['amount_mismatch']);
		$this->assertSame(35000, $row['amount_minor'], 'The record carries the amount of the order.');
	}

	public function test_the_cart_amount_matching_the_order_is_shown(): void
	{
		$_POST = $this->posted_fields($this->checkout_html());
		$order = $this->rental_order((float) WC()->cart->get_total('edit'));
		PrepaymentNotice::record_checkout($order);
		$row = $order->get_meta(PrepaymentNotice::META);

		$this->assertTrue($row['shown']);
		$this->assertFalse($row['amount_mismatch']);
	}

	public function test_a_text_changed_by_the_filter_after_display_is_flagged(): void
	{
		$_POST = $this->posted_fields($this->checkout_html());
		add_filter('mhmrentiva_prepayment_notice_text', static fn (string $t): string => $t . ' (changed)');

		$row = $this->record($_POST);

		$this->assertSame('unverified', $row['shown']);
		$this->assertTrue($row['version_mismatch']);
	}

	public function test_a_checkout_stamp_does_not_verify_on_order_pay(): void
	{
		$booking = $this->booking();
		$order   = $this->rental_order(200.0, $booking);
		$_POST   = $this->posted_fields($this->checkout_html());

		PrepaymentNotice::before_pay($order);

		$rows = $this->rows($booking);
		$this->assertCount(1, $rows);
		$this->assertSame('unverified', $rows[0]['shown']);
	}

	public function test_guest_order_pay_without_session_records_shown(): void
	{
		// A guest with an empty cart: nothing about the notice lives in the
		// session, the signed hidden fields carry it.
		WC()->cart->empty_cart();
		WC()->session->set('mhmrentiva_unrelated', null);
		wp_set_current_user(0);
		$booking = $this->booking();
		$order   = $this->rental_order(150.0, $booking);
		$this->pay_page($order);

		$html = $this->order_pay_html();
		$this->assertStringContainsString('When you confirm the booking you agree to make a prepayment of', $html);
		$_POST = $this->posted_fields($html);

		PrepaymentNotice::before_pay($order);

		$rows = $this->rows($booking);
		$this->assertCount(1, $rows);
		$this->assertSame('order_pay', $rows[0]['surface']);
		$this->assertSame($order->get_id(), $rows[0]['order_id']);
		$this->assertTrue($rows[0]['shown']);
		$this->assertSame(15000, $rows[0]['amount_minor']);
		$this->assertSame('first', $rows[0]['order_kind']);
	}
}
