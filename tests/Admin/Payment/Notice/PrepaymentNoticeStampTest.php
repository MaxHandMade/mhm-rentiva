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
		$_POST = $post;
		$order = $this->rental_order();
		PrepaymentNotice::record_checkout($order);
		$row = $order->get_meta(PrepaymentNotice::META);
		$this->assertIsArray($row);
		return $row;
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
		$at      = time() - 3 * HOUR_IN_SECONDS;
		$version = PrepaymentNotice::version();
		$post    = array(
			'mhmrentiva_prepayment_notice_version' => $version,
			'mhmrentiva_prepayment_notice_at'      => (string) $at,
			'mhmrentiva_prepayment_notice_stamp'   => PrepaymentNotice::stamp('checkout', $version, $at),
		);

		$this->assertSame('unverified', $this->record($post)['shown']);
	}

	public function test_a_fresh_signed_stamp_is_shown(): void
	{
		$at      = time() - HOUR_IN_SECONDS;
		$version = PrepaymentNotice::version();
		$post    = array(
			'mhmrentiva_prepayment_notice_version' => $version,
			'mhmrentiva_prepayment_notice_at'      => (string) $at,
			'mhmrentiva_prepayment_notice_stamp'   => PrepaymentNotice::stamp('checkout', $version, $at),
		);

		$this->assertTrue($this->record($post)['shown']);
	}

	public function test_version_mismatch_is_flagged(): void
	{
		// The page was printed before the text was changed in the settings.
		$at   = time();
		$post = array(
			'mhmrentiva_prepayment_notice_version' => 'aaaaaaaaaaaa',
			'mhmrentiva_prepayment_notice_at'      => (string) $at,
			'mhmrentiva_prepayment_notice_stamp'   => PrepaymentNotice::stamp('checkout', 'aaaaaaaaaaaa', $at),
		);

		$row = $this->record($post);
		$this->assertSame('unverified', $row['shown']);
		$this->assertTrue($row['version_mismatch']);
		$this->assertSame(PrepaymentNotice::version(), $row['notice_version'], 'The record names the text in force.');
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
