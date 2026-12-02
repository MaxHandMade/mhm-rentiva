<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\PostTypes\Maintenance;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\PostTypes\Maintenance\AutoCancel;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use WP_UnitTestCase;

/**
 * AutoCancel::payment_deadline() is the time the customer is told to pay by
 * (bank transfer thank-you page). It must be the sweep's own rule: a booking
 * past it is cancelled by run(), one before it is not, and a booking the
 * sweep never selects has no deadline.
 */
final class PaymentDeadlineMatchesTheSweepTest extends WP_UnitTestCase
{
	public function setUp(): void
	{
		parent::setUp();
		SettingsCore::set('mhmrentiva_booking_auto_cancel_enabled', '1');
		SettingsCore::set('mhmrentiva_booking_payment_deadline_minutes', 30);
	}

	public function tearDown(): void
	{
		delete_option('mhmrentiva_settings');
		parent::tearDown();
	}

	private function unpaid_booking(int $minutes_ago): int
	{
		$gmt = gmdate('Y-m-d H:i:s', time() - $minutes_ago * MINUTE_IN_SECONDS);
		$id  = (int) self::factory()->post->create(array(
			'post_type'     => 'mhmrentiva_booking',
			'post_status'   => 'publish',
			'post_date'     => get_date_from_gmt($gmt),
			'post_date_gmt' => $gmt,
		));
		update_post_meta($id, '_mhmrentiva_status', 'pending');
		update_post_meta($id, '_mhmrentiva_payment_status', 'pending');

		return $id;
	}

	public function test_past_the_deadline_the_sweep_cancels_and_before_it_does_not(): void
	{
		$late  = $this->unpaid_booking(31);
		$early = $this->unpaid_booking(29);

		$this->assertLessThan(time(), AutoCancel::payment_deadline($late));
		$this->assertGreaterThan(time(), AutoCancel::payment_deadline($early));

		AutoCancel::run();

		$this->assertSame(Status::CANCELLED, Status::get($late));
		$this->assertSame(Status::PENDING, Status::get($early));
	}

	public function test_no_deadline_for_a_booking_the_sweep_does_not_select(): void
	{
		$confirmed = $this->unpaid_booking(5);
		update_post_meta($confirmed, '_mhmrentiva_status', 'confirmed');

		$offline = $this->unpaid_booking(5);
		update_post_meta($offline, '_mhmrentiva_created_via', 'admin_manual');
		update_post_meta($offline, '_mhmrentiva_payment_method', 'offline');

		$this->assertNull(AutoCancel::payment_deadline($confirmed));
		$this->assertNull(AutoCancel::payment_deadline($offline));
	}

	/**
	 * A booking parked for a human (refund review, or a terminal refund
	 * state) is skipped by both sweeps, so it has no deadline to promise.
	 */
	public function test_no_deadline_for_a_booking_parked_for_review(): void
	{
		$parked = $this->unpaid_booking(5);
		update_post_meta($parked, \MHMRentiva\Admin\Payment\Core\RefundStatus::META_KEY, \MHMRentiva\Admin\Payment\Core\RefundStatus::NEEDS_REVIEW);

		$this->assertNull(AutoCancel::payment_deadline($parked));
	}

	public function test_no_deadline_when_the_sweep_is_off(): void
	{
		SettingsCore::set('mhmrentiva_booking_auto_cancel_enabled', '0');

		$this->assertNull(AutoCancel::payment_deadline($this->unpaid_booking(5)));
	}
}
