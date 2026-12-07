<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Remaining;

use MHMRentiva\Admin\Payment\Core\RefundLock;
use MHMRentiva\Admin\Payment\Core\RefundStatus;
use MHMRentiva\Admin\Payment\Remaining\RemainingAdminNotices;
use WP_UnitTestCase;

/**
 * The lasting "waiting for a refund review" notice: counts every booking
 * in review whatever parked it, so a review whose e-mail never arrived is
 * still seen; links to the booking list filtered to them.
 *
 * @covers \MHMRentiva\Admin\Payment\Remaining\RemainingAdminNotices
 */
final class RefundReviewNoticeTest extends WP_UnitTestCase
{
	private int $admin = 0;

	public function setUp(): void
	{
		parent::setUp();

		$this->admin = (int) self::factory()->user->create(array( 'role' => 'administrator' ));
		wp_set_current_user($this->admin);
		set_current_screen('edit-mhmrentiva_booking');
		if (false === has_action('mhmrentiva_refund_status_changed', array( RemainingAdminNotices::class, 'forget_review_count' ))) {
			add_action('mhmrentiva_refund_status_changed', array( RemainingAdminNotices::class, 'forget_review_count' ));
			add_action('trashed_post', array( RemainingAdminNotices::class, 'forget_review_count' ));
			add_action('untrashed_post', array( RemainingAdminNotices::class, 'forget_review_count' ));
		}
		RemainingAdminNotices::reset();
	}

	public function tearDown(): void
	{
		RemainingAdminNotices::reset();
		set_current_screen('front');

		global $wpdb;
		$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'mhmrentiva_refund_lock_%'");

		parent::tearDown();
	}

	public function test_notice_counts_every_review_surface(): void
	{
		$this->in_review('auto_cancel');
		$this->in_review('admin_deposit');
		$this->in_review('wc_order_cancelled');

		$this->assertSame(3, RemainingAdminNotices::count(RemainingAdminNotices::REFUND_REVIEW));
		$html = $this->rendered();
		$this->assertStringContainsString('3 bookings are waiting for a refund review', $html);
		$this->assertStringContainsString('mhmrentiva_remaining=refund_review', $html);
	}

	public function test_no_notice_when_nothing_waits(): void
	{
		$this->assertSame(0, RemainingAdminNotices::count(RemainingAdminNotices::REFUND_REVIEW));
		$this->assertStringNotContainsString('waiting for a refund review', $this->rendered());
	}

	public function test_filter_lists_only_bookings_in_review(): void
	{
		$waiting = $this->in_review('auto_cancel');
		$other   = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));

		$this->assertSame(array( $waiting ), RemainingAdminNotices::findings()[ RemainingAdminNotices::REFUND_REVIEW ]);
		$this->assertNotContains($other, RemainingAdminNotices::findings()[ RemainingAdminNotices::REFUND_REVIEW ]);
	}

	public function test_trashed_booking_is_not_counted(): void
	{
		$booking_id = $this->in_review('auto_cancel');
		wp_trash_post($booking_id);
		RemainingAdminNotices::reset();

		$this->assertSame(0, RemainingAdminNotices::count(RemainingAdminNotices::REFUND_REVIEW));
		$this->assertSame(array(), RemainingAdminNotices::findings()[ RemainingAdminNotices::REFUND_REVIEW ]);
	}

	public function test_notice_hidden_for_users_without_booking_access(): void
	{
		$this->in_review('auto_cancel');
		wp_set_current_user((int) self::factory()->user->create(array( 'role' => 'editor' )));

		$this->assertStringNotContainsString('waiting for a refund review', $this->rendered());
	}

	public function test_count_cache_is_cleared_by_a_refund_status_write(): void
	{
		$booking_id = $this->in_review('auto_cancel');
		$this->assertSame(1, RemainingAdminNotices::count(RemainingAdminNotices::REFUND_REVIEW));
		$this->assertSame(1, (int) get_transient(RemainingAdminNotices::REVIEW_COUNT_TRANSIENT), 'The count is kept for a minute.');

		$this->assertTrue(RefundLock::acquire($booking_id));
		RefundStatus::transition($booking_id, RefundStatus::NOT_REQUIRED, array( 'surface' => 'review_action' ));
		RefundLock::release($booking_id);

		$this->assertSame(0, RemainingAdminNotices::count(RemainingAdminNotices::REFUND_REVIEW), 'A closed review drops out at once.');
	}

	public function test_count_cache_follows_trash_and_restore(): void
	{
		$booking_id = $this->in_review('auto_cancel');
		$this->assertSame(1, RemainingAdminNotices::count(RemainingAdminNotices::REFUND_REVIEW));

		wp_trash_post($booking_id);
		$this->assertSame(0, RemainingAdminNotices::count(RemainingAdminNotices::REFUND_REVIEW));

		wp_untrash_post($booking_id);
		$this->assertSame(1, RemainingAdminNotices::count(RemainingAdminNotices::REFUND_REVIEW));
	}

	private function in_review(string $surface): int
	{
		$booking_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		$this->assertTrue(RefundLock::acquire($booking_id));
		$this->assertTrue(RefundStatus::transition($booking_id, RefundStatus::NEEDS_REVIEW, array( 'surface' => $surface )));
		RefundLock::release($booking_id);

		return $booking_id;
	}

	private function rendered(): string
	{
		RemainingAdminNotices::reset();
		ob_start();
		RemainingAdminNotices::render();

		return (string) ob_get_clean();
	}
}
