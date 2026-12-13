<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Maintenance;

use MHMRentiva\Admin\Booking\Legal\LegalLock;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use MHMRentiva\Admin\PostTypes\Maintenance\EmailLogRetention;
use WP_UnitTestCase;

/**
 * The daily e-mail log age purge runs with no one deciding: it keeps the
 * entries of a booking kept for its legal retention period, as the privacy
 * eraser does (user decision 2026-12-13), and never stalls behind them.
 *
 * @covers \MHMRentiva\Admin\PostTypes\Maintenance\EmailLogRetention
 * @covers \MHMRentiva\Admin\Privacy\EmailLogPersonalData::retained_ids
 */
final class EmailLogPurgeLegalLockTest extends WP_UnitTestCase
{
	private const EMAIL = 'guest@example.test';

	public function setUp(): void
	{
		parent::setUp();
		update_option('mhmrentiva_settings', array( 'mhmrentiva_legal_retention_years' => 5 ));
	}

	public function tearDown(): void
	{
		remove_all_filters('query');
		delete_option('mhmrentiva_settings');
		parent::tearDown();
	}

	private function booking(bool $locked): int
	{
		$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($id, '_mhmrentiva_customer_email', self::EMAIL);
		update_post_meta($id, '_mhmrentiva_status', $locked ? 'confirmed' : 'pending');
		update_post_meta($id, '_mhmrentiva_payment_status', $locked ? 'paid' : 'unpaid');
		$this->assertSame($locked, LegalLock::is_locked($id));

		return $id;
	}

	/** An e-mail log entry written 100 days ago. */
	private function old_log(array $context): int
	{
		$date = gmdate('Y-m-d H:i:s', time() - 100 * DAY_IN_SECONDS);
		$id   = (int) self::factory()->post->create(
			array(
				'post_type'     => 'mhmrentiva_email_log',
				'post_status'   => 'publish',
				'post_title'    => 'Your document',
				'post_date'     => $date,
				'post_date_gmt' => $date,
			)
		);
		update_post_meta($id, '_mhmrentiva_email_to', self::EMAIL);
		update_post_meta($id, '_mhmrentiva_email_context', wp_slash((string) wp_json_encode($context)));

		return $id;
	}

	private function doc_log(int $booking, bool $with_booking_id = true): int
	{
		$doc     = LegalRecord::seal($booking, 'rental_agreement', array( 'a' => wp_generate_uuid4() ), 'k-' . wp_generate_uuid4());
		$context = array( 'legal_doc' => 'rental_agreement', 'doc_id' => $doc['doc_id'] );
		if ($with_booking_id) {
			$context['booking_id'] = $booking;
		}

		return $this->old_log($context);
	}

	public function test_a_locked_bookings_entry_is_kept_and_others_are_purged(): void
	{
		$kept  = $this->doc_log($this->booking(true));
		$gone  = $this->old_log(array( 'booking_id' => $this->booking(false) ));
		$plain = $this->old_log(array());

		$deleted = EmailLogRetention::purge(30, 50);

		$this->assertNotNull(get_post($kept));
		$this->assertNull(get_post($gone));
		$this->assertNull(get_post($plain));
		$this->assertSame(2, $deleted);
	}

	public function test_an_ordinary_booking_email_of_a_locked_booking_is_kept(): void
	{
		// Mailer::getBookingContext() stores the ID under booking.id (confirmations, status changes).
		$kept = $this->old_log(array( 'booking' => array( 'id' => $this->booking(true), 'status' => 'confirmed' ) ));
		$gone = $this->old_log(array( 'booking' => array( 'id' => $this->booking(false) ) ));

		EmailLogRetention::purge(30, 50);

		$this->assertNotNull(get_post($kept));
		$this->assertNull(get_post($gone));
	}

	public function test_an_entry_found_by_its_document_only_is_kept(): void
	{
		$kept = $this->doc_log($this->booking(true), false);

		EmailLogRetention::purge(30, 50);

		$this->assertNotNull(get_post($kept));
	}

	public function test_kept_entries_do_not_stall_the_purge(): void
	{
		$locked = $this->booking(true);
		$kept   = array( $this->doc_log($locked), $this->doc_log($locked), $this->doc_log($locked) );
		$gone   = $this->old_log(array());

		// The oldest three are kept; the limit is two. The purge still reaches the fourth.
		$deleted = EmailLogRetention::purge(30, 2);

		$this->assertNull(get_post($gone));
		$this->assertSame(1, $deleted);
		foreach ($kept as $id) {
			$this->assertNotNull(get_post($id));
		}
	}

	public function test_an_entry_whose_document_cannot_be_mapped_is_kept(): void
	{
		$kept = $this->doc_log($this->booking(true), false);
		$fail = static fn( $query ) => str_contains($query, '"doc_id":') ? 'SELECT ID FROM mhmrentiva_no_such_table_purge' : $query;
		global $wpdb;
		$quiet = $wpdb->suppress_errors(true);
		add_filter('query', $fail);

		EmailLogRetention::purge(30, 50);

		remove_filter('query', $fail);
		$wpdb->suppress_errors($quiet);
		$this->assertNotNull(get_post($kept));
	}

	public function test_an_entry_whose_context_cannot_be_read_is_kept(): void
	{
		$kept = $this->doc_log($this->booking(true));
		wp_cache_delete($kept, 'post_meta');
		$fail = static fn( $query ) => preg_match('/meta_key, meta_value FROM .* IN \(\s*' . $kept . '\s*\)/', $query) ? 'SELECT ID FROM mhmrentiva_no_such_table_purge' : $query;
		global $wpdb;
		$quiet = $wpdb->suppress_errors(true);
		add_filter('query', $fail);

		EmailLogRetention::purge(30, 50);

		remove_filter('query', $fail);
		$wpdb->suppress_errors($quiet);
		wp_cache_delete($kept, 'post_meta');
		$this->assertNotNull(get_post($kept));
	}

	public function test_a_stale_empty_meta_cache_of_the_booking_does_not_hide_the_lock(): void
	{
		$booking = $this->booking(true);
		$kept    = $this->doc_log($booking);
		wp_cache_set($booking, array(), 'post_meta');

		EmailLogRetention::purge(30, 50);

		$this->assertNotNull(get_post($kept));
	}

	public function test_a_failed_read_of_the_bookings_documents_keeps_the_entry(): void
	{
		$booking = $this->booking(true);
		$kept    = $this->doc_log($booking, false);
		// The booking is found by its document; reading its document list then fails.
		wp_cache_delete($booking, 'post_meta');
		$fail = static fn( $query ) => preg_match('/meta_key, meta_value FROM .* IN \(\s*' . $booking . '\s*\)/', $query) ? 'SELECT ID FROM mhmrentiva_no_such_table_purge' : $query;
		global $wpdb;
		$quiet = $wpdb->suppress_errors(true);
		add_filter('query', $fail);

		EmailLogRetention::purge(30, 50);

		remove_filter('query', $fail);
		$wpdb->suppress_errors($quiet);
		wp_cache_delete($booking, 'post_meta');
		$this->assertNotNull(get_post($kept));
	}

	public function test_a_document_of_no_existing_booking_is_purged(): void
	{
		// The booking was deleted (after its lock ended): nothing to keep.
		$entry = $this->old_log(array( 'legal_doc' => 'rental_agreement', 'doc_id' => 'gone-' . wp_generate_uuid4() ));

		EmailLogRetention::purge(30, 50);

		$this->assertNull(get_post($entry));
	}

	public function test_many_kept_entries_do_not_stall_later_runs(): void
	{
		$locked = $this->booking(true);
		$kept   = array();
		for ($i = 0; $i < 25; $i++) {
			$kept[] = $this->doc_log($locked);
		}
		$gone = $this->old_log(array());

		// limit 1: one run reads at most 20 batches of one; 25 kept entries
		// sit in front. Runs must make progress across days, not start over.
		EmailLogRetention::purge(30, 1);
		EmailLogRetention::purge(30, 1);

		$this->assertNull(get_post($gone));
		foreach ($kept as $id) {
			$this->assertNotNull(get_post($id));
			$this->assertGreaterThan(time(), (int) get_post_meta($id, EmailLogRetention::RECHECK_META, true));
		}
	}

	public function test_rechecking_kept_entries_never_holds_back_a_deletable_one(): void
	{
		$locked = $this->booking(true);
		$kept   = array();
		for ($i = 0; $i < 25; $i++) {
			$kept[] = $this->doc_log($locked);
		}
		// Every kept entry was marked long ago and is due again today.
		foreach ($kept as $id) {
			update_post_meta($id, EmailLogRetention::RECHECK_META, time() - 1);
		}
		$gone = $this->old_log(array());

		// limit 1: the 25 due rechecks sit in front of the deletable entry.
		$deleted = EmailLogRetention::purge(30, 1);

		$this->assertNull(get_post($gone));
		$this->assertSame(1, $deleted);
		foreach ($kept as $id) {
			$this->assertNotNull(get_post($id));
		}
	}

	public function test_due_rechecks_go_oldest_mark_first(): void
	{
		$locked = $this->booking(true);
		$kept   = array();
		for ($i = 0; $i < 3; $i++) {
			$kept[] = $this->doc_log($locked);
			update_post_meta(end($kept), EmailLogRetention::RECHECK_META, time() - 10);
		}
		// Its lock has ended since it was marked, longest ago of all.
		$freed = $this->doc_log($this->booking(false));
		update_post_meta($freed, EmailLogRetention::RECHECK_META, time() - 100);

		// limit 1: pass two looks at one due entry; by ID it would be a kept one.
		EmailLogRetention::purge(30, 1);

		$this->assertNull(get_post($freed));
	}

	public function test_an_entry_that_cannot_be_deleted_moves_to_the_back_of_the_queue(): void
	{
		$stuck = $this->old_log(array());
		update_post_meta($stuck, EmailLogRetention::RECHECK_META, time() - 100);
		$next = $this->old_log(array());
		update_post_meta($next, EmailLogRetention::RECHECK_META, time() - 50);
		$block = static fn( $check, $post ) => $post instanceof \WP_Post && $post->ID === $stuck ? false : $check;
		add_filter('pre_delete_post', $block, 10, 2);

		EmailLogRetention::purge(30, 1);
		EmailLogRetention::purge(30, 1);

		remove_filter('pre_delete_post', $block, 10);
		$this->assertNotNull(get_post($stuck));
		$this->assertNull(get_post($next), 'the stuck entry does not hold the head of the queue');
	}

	public function test_only_deleted_entries_are_counted(): void
	{
		$entry = $this->old_log(array());
		$block = static fn( $check, $post ) => $post instanceof \WP_Post && $post->ID === $entry ? false : $check;
		add_filter('pre_delete_post', $block, 10, 2);

		$deleted = EmailLogRetention::purge(30, 50);

		remove_filter('pre_delete_post', $block, 10);
		$this->assertSame(0, $deleted);
	}

	public function test_the_entry_is_purged_once_the_lock_is_lifted(): void
	{
		$booking = $this->booking(true);
		$entry   = $this->doc_log($booking);
		add_post_meta($booking, LegalLock::UNLOCK_META, wp_json_encode(array( 'at' => time() + 1, 'docs' => 1 )));
		$this->assertFalse(LegalLock::is_locked($booking));

		EmailLogRetention::purge(30, 50);

		$this->assertNull(get_post($entry));
	}
}
