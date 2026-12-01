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
}
