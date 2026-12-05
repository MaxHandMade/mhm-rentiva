<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Notice;

use MHMRentiva\Admin\Payment\Notice\PrepaymentNotice;
use WP_UnitTestCase;

/**
 * The amount is kept in minor units of the store's precision, with that
 * precision beside it, so a record reads the same whatever the currency.
 *
 * @covers \MHMRentiva\Admin\Payment\Notice\PrepaymentNotice
 */
final class PrepaymentNoticeAmountTest extends WP_UnitTestCase
{
	public function test_minor_units_follow_price_decimals(): void
	{
		$this->assertSame(13, PrepaymentNotice::amount_minor(12.5, 0));
		$this->assertSame(1235, PrepaymentNotice::amount_minor(12.345, 2));
		$this->assertSame(20000, PrepaymentNotice::amount_minor(200.0, 2));
		$this->assertSame(12346, PrepaymentNotice::amount_minor(12.3456, 3));
		$this->assertSame(0, PrepaymentNotice::amount_minor(0.0, 2));
	}

	public function test_float_noise_does_not_lose_a_cent(): void
	{
		// 0.1 + 0.2 is 0.30000000000000004; 19.99 * 100 is 1998.9999999999998.
		$this->assertSame(30, PrepaymentNotice::amount_minor(0.1 + 0.2, 2));
		$this->assertSame(1999, PrepaymentNotice::amount_minor(19.99, 2));
	}
}
