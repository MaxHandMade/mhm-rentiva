<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Legal;

use MHMRentiva\Admin\Booking\Legal\LegalDelivery;
use MHMRentiva\Admin\Booking\Legal\LegalLock;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use WP_UnitTestCase;

/**
 * When a booking is kept whole: only a booking the renter has a document of,
 * or a paid one that went ahead, and only while a retention period is set.
 *
 * @covers \MHMRentiva\Admin\Booking\Legal\LegalLock
 */
final class LegalLockTest extends WP_UnitTestCase
{
	public function setUp(): void
	{
		parent::setUp();
		update_option('mhmrentiva_settings', array( 'mhmrentiva_legal_retention_years' => 5 ));
	}

	public function tearDown(): void
	{
		remove_all_filters('mhmrentiva_legal_lock_allows_delete');
		parent::tearDown();
	}

	private function booking(string $status, string $payment = ''): int
	{
		$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($id, '_mhmrentiva_status', $status);
		if ('' !== $payment) {
			update_post_meta($id, '_mhmrentiva_payment_status', $payment);
		}

		return $id;
	}

	private function delivered_doc(int $id): array
	{
		$doc = LegalRecord::seal($id, 'handover_pickup', array( 'note' => 'x' ), 'req-' . $id);
		LegalDelivery::record($id, $doc['doc_id'], array( 'method' => 'printed', 'handed_by' => 1 ));

		return $doc;
	}

	public function test_unpaid_auto_cancelled_booking_is_not_locked(): void
	{
		$id = $this->booking('cancelled', 'unpaid');
		LegalRecord::seal($id, 'rental_agreement', array( 'a' => 1 ), 'agreement:online');

		$this->assertFalse(LegalLock::starts_for($id));
		$this->assertFalse(LegalLock::is_locked($id));
	}

	public function test_unsigned_draft_is_not_locked(): void
	{
		$id = $this->booking('pending', 'unpaid');

		$this->assertFalse(LegalLock::is_locked($id));
		$this->assertSame('', get_post_meta($id, LegalLock::STARTED_META, true));
	}

	public function test_delivered_document_locks(): void
	{
		$id  = $this->booking('cancelled', 'unpaid');
		$doc = $this->delivered_doc($id);

		$this->assertTrue(LegalLock::starts_for($id));
		$this->assertTrue(LegalLock::is_locked($id));
		$this->assertSame($doc['retain_until'], LegalLock::retain_until($id));
		$this->assertFalse(LegalLock::is_locked($id, strtotime($doc['retain_until'] . ' 00:00:00 UTC') + DAY_IN_SECONDS));
	}

	public function test_no_retention_period_means_no_lock(): void
	{
		update_option('mhmrentiva_settings', array( 'mhmrentiva_legal_retention_years' => 0 ));
		$id = $this->booking('completed', 'paid');
		$this->delivered_doc($id);

		$this->assertFalse(LegalLock::is_locked($id));
		$this->assertNull(LegalLock::retain_until($id));
	}

	public function test_shortening_years_does_not_shorten_existing(): void
	{
		$id     = $this->booking('completed', 'paid');
		$before = LegalLock::retain_until($id);
		$this->assertNotNull($before);

		update_option('mhmrentiva_settings', array( 'mhmrentiva_legal_retention_years' => 1 ));

		$this->assertSame($before, LegalLock::retain_until($id));
		$this->assertTrue(LegalLock::is_locked($id));
	}

	public function test_paid_booking_without_documents_gets_lock_started_at(): void
	{
		$id = $this->booking('completed', 'paid');

		$this->assertTrue(LegalLock::starts_for($id));
		$this->assertTrue(LegalLock::is_locked($id));
		$started = (int) get_post_meta($id, LegalLock::STARTED_META, true);
		$this->assertGreaterThan(time() - 60, $started);

		// The start is written once: a later check does not move it.
		update_post_meta($id, LegalLock::STARTED_META, $started - 100);
		LegalLock::refresh($id);
		$this->assertSame($started - 100, (int) get_post_meta($id, LegalLock::STARTED_META, true));
	}

	public function test_status_change_to_a_paid_confirmed_booking_starts_the_lock(): void
	{
		$id = $this->booking('pending', 'paid');
		$this->assertSame('', get_post_meta($id, LegalLock::STARTED_META, true));

		update_post_meta($id, '_mhmrentiva_status', 'confirmed');
		do_action('mhmrentiva_booking_status_changed', $id, 'pending', 'confirmed');

		$this->assertNotSame('', get_post_meta($id, LegalLock::STARTED_META, true));
	}

	public function test_a_new_document_moves_the_date_forward_only(): void
	{
		$id = $this->booking('completed', 'paid');
		update_post_meta($id, LegalLock::RETAIN_META, '2099-01-01');

		$this->delivered_doc($id);

		$this->assertSame('2099-01-01', LegalLock::retain_until($id));
	}

	public function test_document_sealed_without_a_period_locks_once_a_period_is_set(): void
	{
		update_option('mhmrentiva_settings', array( 'mhmrentiva_legal_retention_years' => 0 ));
		$id  = $this->booking('cancelled', 'unpaid');
		$doc = $this->delivered_doc($id);
		$this->assertNull($doc['retain_until']);
		$this->assertFalse(LegalLock::is_locked($id));

		update_option('mhmrentiva_settings', array( 'mhmrentiva_legal_retention_years' => 5 ));

		$this->assertTrue(LegalLock::is_locked($id));
		$this->assertSame(LegalRecord::retain_until((int) $doc['created_at']), LegalLock::retain_until($id));
	}

	public function test_a_started_lock_survives_a_status_moved_back(): void
	{
		$id = $this->booking('completed', 'paid');
		$this->assertTrue(LegalLock::is_locked($id));

		update_post_meta($id, '_mhmrentiva_status', 'cancelled');
		update_post_meta($id, '_mhmrentiva_payment_status', 'unpaid');
		do_action('mhmrentiva_booking_status_changed', $id, 'completed', 'cancelled');

		$this->assertFalse(LegalLock::starts_for($id));
		$this->assertTrue(LegalLock::is_locked($id));
	}

	public function test_an_old_booking_starts_from_its_rental_end(): void
	{
		// A booking from before the lock existed: its rental end, status and
		// payment were all written long ago; nothing has read it since.
		$id  = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		$end = strtotime('2020-03-10 12:00:00 UTC');
		update_post_meta($id, '_mhmrentiva_end_ts', $end);
		update_post_meta($id, '_mhmrentiva_status', 'completed');
		update_post_meta($id, '_mhmrentiva_payment_status', 'paid');

		LegalLock::refresh($id);

		$this->assertSame($end, (int) get_post_meta($id, LegalLock::STARTED_META, true));
		$this->assertSame(LegalRecord::retain_until($end), LegalLock::retain_until($id));
		// Five years from a 2020 rental have passed.
		$this->assertFalse(LegalLock::is_locked($id));
	}

	public function test_a_longer_setting_counts_from_the_latest_seal(): void
	{
		$id = $this->booking('completed', 'paid');
		update_post_meta($id, LegalLock::STARTED_META, strtotime('2026-01-10 12:00:00 UTC'));
		$doc = $this->delivered_doc($id);

		update_option('mhmrentiva_settings', array( 'mhmrentiva_legal_retention_years' => 10 ));

		$this->assertSame(LegalRecord::retain_until((int) $doc['created_at']), LegalLock::retain_until($id));
	}

	public function test_payment_recorded_without_a_status_change_starts_the_lock(): void
	{
		$id = $this->booking('confirmed', 'unpaid');
		$this->assertSame('', get_post_meta($id, LegalLock::STARTED_META, true));

		// "Approve payment" on an already-confirmed booking: no status transition.
		update_post_meta($id, '_mhmrentiva_payment_status', 'paid');
		$this->assertNotSame('', get_post_meta($id, LegalLock::STARTED_META, true));

		update_post_meta($id, '_mhmrentiva_status', 'cancelled');
		update_post_meta($id, '_mhmrentiva_payment_status', 'unpaid');
		$this->assertTrue(LegalLock::is_locked($id));
	}

	public function test_developer_filter_releases_the_lock(): void
	{
		$id = $this->booking('completed', 'paid');
		add_filter('mhmrentiva_legal_lock_allows_delete', '__return_true');

		$this->assertFalse(LegalLock::is_locked($id));
	}
}
