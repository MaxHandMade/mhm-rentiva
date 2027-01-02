<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\ListTable;

use MHMRentiva\Admin\Booking\ListTable\BookingColumns;
use WP_UnitTestCase;

/**
 * The Remaining Amount column painted a cancelled or refunded booking's
 * leftover balance in the debt red, as if the customer still owed it. Nobody
 * collects it any more: the figure stays visible but reads as void.
 */
final class BookingColumnsVoidRemainingTest extends WP_UnitTestCase
{
	private function remaining_cell(string $status): string
	{
		$id = self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking' ));
		update_post_meta($id, '_mhmrentiva_payment_type', 'deposit');
		update_post_meta($id, '_mhmrentiva_remaining_amount', '2632.50');
		update_post_meta($id, '_mhmrentiva_status', $status);

		ob_start();
		BookingColumns::render('mhmrentiva_booking_remaining', $id);
		return (string) ob_get_clean();
	}

	/** @return array<string, array{string}> */
	public function void_statuses(): array
	{
		return array(
			'cancelled' => array( 'cancelled' ),
			'refunded'  => array( 'refunded' ),
		);
	}

	/** @dataProvider void_statuses */
	public function test_a_void_booking_balance_is_not_shown_as_debt(string $status): void
	{
		$cell = $this->remaining_cell($status);
		$this->assertStringContainsString('remaining-amount is-void', $cell);
		// The figure itself stays on screen (separators follow the shop's settings).
		$this->assertMatchesRegularExpression('/2\D?632\D50/', $cell);
		$this->assertStringNotContainsString('Paid', $cell);
	}

	public function test_a_live_booking_balance_stays_debt(): void
	{
		$cell = $this->remaining_cell('confirmed');
		$this->assertStringContainsString('class="remaining-amount"', $cell);
		$this->assertStringNotContainsString('is-void', $cell);
	}

	private function full_payment_cell(string $payment, string $status = 'pending', string $total = '2632.50'): string
	{
		$id = self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking' ));
		update_post_meta($id, '_mhmrentiva_payment_type', 'full');
		update_post_meta($id, '_mhmrentiva_remaining_amount', '0');
		update_post_meta($id, '_mhmrentiva_total_price', $total);
		update_post_meta($id, '_mhmrentiva_payment_status', $payment);
		update_post_meta($id, '_mhmrentiva_status', $status);

		ob_start();
		BookingColumns::render('mhmrentiva_booking_remaining', $id);
		return (string) ob_get_clean();
	}

	/** @return array<string, array{string}> */
	public function unpaid_payments(): array
	{
		return array(
			'waits for the payment'  => array( 'pending' ),
			'receipt to be checked'  => array( 'pending_verification' ),
			'the payment failed'     => array( 'failed' ),
			'nothing was recorded'   => array( 'unpaid' ),
		);
	}

	/**
	 * A booking to be paid in full read "Paid" before any money came.
	 *
	 * @dataProvider unpaid_payments
	 */
	public function test_a_full_payment_that_has_not_come_is_still_owed(string $payment): void
	{
		$cell = $this->full_payment_cell($payment);
		$this->assertStringContainsString('class="remaining-amount"', $cell);
		$this->assertMatchesRegularExpression('/2\D?632\D50/', $cell);
		$this->assertStringNotContainsString('Paid', $cell);
	}

	public function test_a_full_payment_that_came_reads_paid(): void
	{
		foreach (array( 'paid', 'completed', 'partially_refunded' ) as $payment) {
			$this->assertStringContainsString('Paid', $this->full_payment_cell($payment, 'confirmed'), $payment);
		}
	}

	/** A booking staff entered without an amount read "Paid" beside a payment that waits. */
	public function test_a_booking_without_an_amount_is_neither_owed_nor_paid(): void
	{
		$cell = $this->full_payment_cell('pending', 'pending', '0');
		$this->assertStringContainsString('&mdash;', $cell);
		$this->assertStringNotContainsString('Paid', $cell);
		$this->assertStringContainsString('Paid', $this->full_payment_cell('paid', 'confirmed', '0'));
	}

	/** Staff opened it again after its payment had run out: the customer owes it. */
	public function test_a_booking_opened_again_is_owed_again(): void
	{
		$cell = $this->full_payment_cell('cancelled', 'confirmed');
		$this->assertStringContainsString('class="remaining-amount"', $cell);
		$this->assertStringNotContainsString('Paid', $cell);
	}

	public function test_a_closed_full_payment_is_void_or_refunded(): void
	{
		$this->assertStringContainsString('is-void', $this->full_payment_cell('cancelled', 'cancelled'));
		$this->assertStringContainsString('is-void', $this->full_payment_cell('pending', 'cancelled'));
		$this->assertStringContainsString('Refunded', $this->full_payment_cell('refunded', 'cancelled'));
	}
}
