<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Legal;

use MHMRentiva\Admin\Booking\Handover\HandoverAjax;
use MHMRentiva\Admin\Booking\Handover\HandoverRecord;
use MHMRentiva\Admin\Booking\Legal\AgreementCopy;
use MHMRentiva\Admin\Booking\Legal\AgreementSeal;
use MHMRentiva\Admin\Booking\Legal\LegalDelivery;
use MHMRentiva\Admin\Booking\Legal\LegalLock;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use MHMRentiva\Tests\Support\HandoverFixtures;
use WP_UnitTestCase;

/**
 * A booking in the trash gets no document and no delivery: a record sealed
 * or a copy recorded there would put the trashed booking under the retention
 * lock, and it could no longer be deleted. Each gate reads the post status
 * fresh under the booking's lock.
 *
 * @covers \MHMRentiva\Admin\Booking\Legal\LiveBooking
 * @covers \MHMRentiva\Admin\Booking\Legal\LegalRecord
 * @covers \MHMRentiva\Admin\Booking\Legal\LegalDelivery
 * @covers \MHMRentiva\Admin\Booking\Handover\HandoverAjax
 * @covers \MHMRentiva\Admin\Booking\Legal\AgreementCopy
 */
final class LiveBookingDocumentsTest extends WP_UnitTestCase
{
	use HandoverFixtures;

	public function setUp(): void
	{
		parent::setUp();
		update_option('mhmrentiva_settings', array( 'mhmrentiva_legal_retention_years' => 5 ));
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));
		add_filter('pre_wp_mail', '__return_true');
		$this->make_booking();
	}

	public function tearDown(): void
	{
		remove_all_filters('pre_wp_mail');
		delete_option('mhmrentiva_settings');
		parent::tearDown();
	}

	private function trash(): void
	{
		wp_trash_post($this->booking);
		$this->assertSame('trash', get_post_status($this->booking));
	}

	private function assert_trashed_error(mixed $result): void
	{
		$this->assertWPError($result);
		$this->assertSame('mhmrentiva_booking_trashed', $result->get_error_code());
		$this->assertSame(409, $result->get_error_data()['status']);
	}

	public function test_handover_record_on_a_trashed_booking_is_refused(): void
	{
		$this->trash();

		$result = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'printed' ), 'req-1', false, array( 'agreement' => 'Paper copy.' ));

		$this->assert_trashed_error($result);
		$this->assertSame(array(), LegalRecord::all($this->booking));
		$this->assertFalse(LegalLock::is_locked($this->booking));
	}

	public function test_handover_email_is_not_sent_for_a_trashed_booking(): void
	{
		$this->accept_agreement();
		$sent = 0;
		add_filter(
			'pre_wp_mail',
			static function () use (&$sent) {
				++$sent;
				return true;
			},
			5
		);
		$this->trash();

		$result = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'req-2', false, array());

		$this->assert_trashed_error($result);
		$this->assertSame(0, $sent, 'Nothing goes to the renter of a trashed booking.');
		$this->assertSame(array(), get_post_meta($this->booking, LegalDelivery::META, false));
	}

	public function test_seal_reads_the_status_fresh(): void
	{
		global $wpdb;
		// The post is in the request's cache as published; another request
		// trashed it since.
		$this->assertSame('publish', get_post_status($this->booking));
		$wpdb->update($wpdb->posts, array( 'post_status' => 'trash' ), array( 'ID' => $this->booking ));

		$result = LegalRecord::seal($this->booking, 'handover_return', array( 'note' => 'x' ), 'req-3');

		$this->assert_trashed_error($result);
		$this->assertSame(array(), LegalRecord::all($this->booking));
	}

	public function test_delivery_on_a_trashed_booking_is_not_recorded(): void
	{
		$doc = LegalRecord::seal($this->booking, 'handover_return', array( 'note' => 'x' ), 'req-4');
		$this->trash();

		$this->assert_trashed_error(LegalDelivery::record($this->booking, $doc['doc_id'], array( 'method' => 'printed', 'handed_by' => 1 )));
		$this->assert_trashed_error(HandoverAjax::mark_printed($this->booking, array( $doc['doc_id'] )));
		$this->assertSame(array(), get_post_meta($this->booking, LegalDelivery::META, false));
		$this->assertFalse(LegalLock::is_locked($this->booking), 'The trashed booking can still be deleted.');
	}

	public function test_agreement_copy_on_a_trashed_booking_is_refused(): void
	{
		$this->accept_agreement();
		$this->trash();

		$this->assert_trashed_error(AgreementCopy::issue($this->booking, array( 'printed' ), 'copy-1'));
		$this->assertSame(array(), get_post_meta($this->booking, LegalDelivery::META, false));
	}

	/**
	 * Sealing the accepted agreement on a trashed booking is a refusal, not
	 * a failure: no "could not be sealed" mark is left on the booking.
	 */
	public function test_agreement_seal_on_a_trashed_booking_leaves_no_failure_mark(): void
	{
		update_post_meta($this->booking, '_mhmrentiva_terms_accepted_at', '2026-12-03 09:50:00');
		update_post_meta($this->booking, '_mhmrentiva_terms_version', hash('sha256', self::agreement_text()));
		update_post_meta($this->booking, '_mhmrentiva_terms_text', self::agreement_text());
		$this->trash();

		$this->assertNull(AgreementSeal::seal_online($this->booking));
		$this->assertSame(array(), LegalRecord::all($this->booking));
		$this->assertSame('', get_post_meta($this->booking, AgreementSeal::FAILED_META, true));
	}

	/**
	 * A booking not saved yet (auto-draft) takes no document and no delivery
	 * at the gates themselves, not only at the screens' endpoints.
	 */
	public function test_auto_draft_takes_no_document_at_the_gates(): void
	{
		global $wpdb;
		$doc = LegalRecord::seal($this->booking, 'handover_return', array( 'note' => 'x' ), 'req-6');
		$this->assertIsArray($doc);
		$wpdb->update($wpdb->posts, array( 'post_status' => 'auto-draft' ), array( 'ID' => $this->booking ));

		$sealed   = LegalRecord::seal($this->booking, 'handover_return', array( 'note' => 'y' ), 'req-7', $doc['doc_id']);
		$recorded = LegalDelivery::record($this->booking, $doc['doc_id'], array( 'method' => 'printed', 'handed_by' => 1 ));

		foreach (array( $sealed, $recorded ) as $result) {
			$this->assertWPError($result);
			$this->assertSame('mhmrentiva_booking_unsaved', $result->get_error_code());
		}
		$this->assertCount(1, LegalRecord::all($this->booking));
		$this->assertSame(array(), get_post_meta($this->booking, LegalDelivery::META, false));
	}

	public function test_restored_booking_takes_documents_again(): void
	{
		$this->trash();
		wp_untrash_post($this->booking);

		$doc = LegalRecord::seal($this->booking, 'handover_return', array( 'note' => 'x' ), 'req-5');

		$this->assertIsArray($doc);
	}
}
