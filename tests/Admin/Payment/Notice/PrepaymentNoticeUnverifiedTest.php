<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Notice;

use MHMRentiva\Admin\Payment\Notice\PrepaymentNotice;
use MHMRentiva\Tests\Support\PrepaymentNoticeFixtures;
use WP_UnitTestCase;

/**
 * A theme that removed the checkout hook prints no notice and no hidden
 * fields: the record then says the notice could not be confirmed as shown,
 * never that it was.
 *
 * @covers \MHMRentiva\Admin\Payment\Notice\PrepaymentNotice
 */
final class PrepaymentNoticeUnverifiedTest extends WP_UnitTestCase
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

	public function test_removed_hook_gives_unverified(): void
	{
		$this->enable_notice();
		$this->add_rental_to_cart();
		$_POST = array(); // Nothing printed, nothing posted.

		$order = $this->rental_order();
		PrepaymentNotice::record_checkout($order);
		$row = $order->get_meta(PrepaymentNotice::META);

		$this->assertIsArray($row);
		$this->assertSame('unverified', $row['shown']);
		$this->assertFalse($row['version_mismatch']);
		$this->assertSame('checkout', $row['surface']);
	}
}
