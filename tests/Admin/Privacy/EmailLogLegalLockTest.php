<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Privacy;

use MHMRentiva\Admin\Booking\Legal\LegalDelivery;
use MHMRentiva\Admin\Booking\Legal\LegalLock;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use MHMRentiva\Admin\Privacy\EmailLogPersonalData;
use WP_UnitTestCase;

/**
 * The e-mail log entry of a document sent for a locked booking is its
 * delivery proof: kept while the lock lasts, reported as kept, erased by
 * the first request after the lock ends.
 *
 * @covers \MHMRentiva\Admin\Privacy\EmailLogPersonalData
 * @covers \MHMRentiva\Admin\Privacy\PostQueue
 */
final class EmailLogLegalLockTest extends WP_UnitTestCase
{
	private const EMAIL = 'guest@example.test';

	public function setUp(): void
	{
		parent::setUp();
		update_option('mhmrentiva_settings', array( 'mhmrentiva_legal_retention_years' => 5 ));
	}

	public function tearDown(): void
	{
		remove_all_filters('mhmrentiva_legal_lock_allows_delete');
		remove_all_filters('query');
		remove_all_filters('update_post_metadata');
		delete_option('mhmrentiva_settings');
		parent::tearDown();
	}

	private function booking(bool $locked): int
	{
		$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($id, '_mhmrentiva_customer_email', self::EMAIL);
		update_post_meta($id, '_mhmrentiva_customer_name', 'Ahmet Yılmaz');
		update_post_meta($id, '_mhmrentiva_status', $locked ? 'confirmed' : 'pending');
		update_post_meta($id, '_mhmrentiva_payment_status', $locked ? 'paid' : 'unpaid');
		$this->assertSame($locked, LegalLock::is_locked($id));

		return $id;
	}

	private function log(array $context, string $to = self::EMAIL): int
	{
		$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_email_log', 'post_status' => 'publish', 'post_title' => 'Your document' ));
		update_post_meta($id, '_mhmrentiva_email_to', $to);
		update_post_meta($id, '_mhmrentiva_email_context', wp_slash((string) wp_json_encode($context)));

		return $id;
	}

	private function doc_log(int $booking, bool $with_booking_id = true): int
	{
		$doc     = LegalRecord::seal($booking, 'rental_agreement', array( 'a' => wp_generate_uuid4() ), 'k-' . wp_generate_uuid4());
		$context = array( 'legal_doc' => 'rental_agreement', 'doc_id' => $doc['doc_id'], 'hash12' => 'abc' );
		if ($with_booking_id) {
			$context['booking_id'] = $booking;
		}

		return $this->log($context);
	}

	private function has_message(array $result, string $needle): bool
	{
		foreach ($result['messages'] as $message) {
			if (str_contains($message, $needle)) {
				return true;
			}
		}

		return false;
	}

	public function test_new_log_rows_carry_the_booking_id(): void
	{
		$booking = $this->booking(false);
		$doc     = LegalRecord::seal($booking, 'rental_agreement', array( 'a' => 1 ), 'agreement:online');
		add_filter('pre_wp_mail', '__return_true');

		LegalDelivery::send_email($booking, $doc, 'rental_agreement_copy_customer');

		remove_filter('pre_wp_mail', '__return_true');
		$logs    = get_posts(array( 'post_type' => 'mhmrentiva_email_log', 'post_status' => 'any', 'numberposts' => 1, 'orderby' => 'ID', 'order' => 'DESC' ));
		$context = json_decode((string) get_post_meta($logs[0]->ID, '_mhmrentiva_email_context', true), true);
		$this->assertSame($booking, $context['booking_id']);
		$this->assertSame($doc['doc_id'], $context['doc_id']);
	}

	public function test_locked_booking_log_row_is_kept_by_booking_id(): void
	{
		$log = $this->doc_log($this->booking(true));

		$result = EmailLogPersonalData::erase(self::EMAIL, 1);

		$this->assertNotNull(get_post($log));
		$this->assertTrue($result['items_retained']);
	}

	public function test_an_ordinary_booking_email_is_kept_by_its_nested_booking_id(): void
	{
		// Decision A covers every e-mail log row of a locked booking, not only document e-mails.
		$kept = $this->log(array( 'booking' => array( 'id' => $this->booking(true) ) ));
		$gone = $this->log(array( 'booking' => array( 'id' => $this->booking(false) ) ));

		EmailLogPersonalData::erase(self::EMAIL, 1);

		$this->assertNotNull(get_post($kept));
		$this->assertNull(get_post($gone));
	}

	public function test_old_row_is_mapped_by_doc_id(): void
	{
		$log = $this->doc_log($this->booking(true), false);

		EmailLogPersonalData::erase(self::EMAIL, 1);

		$this->assertNotNull(get_post($log));
	}

	public function test_unlocked_and_unrelated_rows_are_erased(): void
	{
		$unlocked  = $this->doc_log($this->booking(false));
		$unrelated = $this->log(array( 'customer' => array( 'email' => self::EMAIL ) ));

		$result = EmailLogPersonalData::erase(self::EMAIL, 1);

		$this->assertNull(get_post($unlocked));
		$this->assertNull(get_post($unrelated));
		$this->assertTrue($result['items_removed']);
		$this->assertFalse($result['items_retained']);
	}

	public function test_result_reports_retained_with_message(): void
	{
		$booking = $this->booking(true);
		$this->doc_log($booking);
		$this->doc_log($booking, false);

		$result = EmailLogPersonalData::erase(self::EMAIL, 1);

		$this->assertTrue($result['items_retained']);
		$this->assertContains('2 e-mail log entries are kept until the retention period of their booking ends.', $result['messages']);
		$this->assertFalse($this->has_message($result, 'could not be erased'));
		$this->assertTrue($result['done']);
	}

	public function test_doc_map_is_one_query_per_page(): void
	{
		$booking = $this->booking(true);
		$this->doc_log($booking, false);
		$this->doc_log($booking, false);
		$this->doc_log($this->booking(false), false);
		$maps = 0;
		add_filter('query', static function (string $sql) use (&$maps): string {
			// The map query: bookings whose document rows hold a page's doc_id.
			if (str_contains($sql, "'_mhmrentiva_legal_doc'") && str_contains($sql, 'LIKE')) {
				++$maps;
			}
			return $sql;
		});

		EmailLogPersonalData::erase(self::EMAIL, 1);

		$this->assertSame(1, $maps);
	}

	public function test_a_failed_document_lookup_keeps_the_rows_it_could_not_map(): void
	{
		global $wpdb;
		$locked   = $this->doc_log($this->booking(true), false);
		$unlocked = $this->doc_log($this->booking(false), false);
		$break    = static fn (string $sql): string => str_contains($sql, "'_mhmrentiva_legal_doc'") && str_contains($sql, 'LIKE') ? 'SELECT broken FROM no_such_table_x' : $sql;
		$suppress = $wpdb->suppress_errors(true);
		add_filter('query', $break);

		$result = EmailLogPersonalData::erase(self::EMAIL, 1);

		remove_filter('query', $break);
		$wpdb->suppress_errors($suppress);
		// Not knowing whose document it is, the eraser keeps the row; the
		// next run judges it again.
		$this->assertNotNull(get_post($locked));
		$this->assertNotNull(get_post($unlocked));
		$this->assertTrue($result['items_retained']);

		EmailLogPersonalData::erase(self::EMAIL, 1);
		$this->assertNotNull(get_post($locked));
		$this->assertNull(get_post($unlocked), 'the next run maps it and erases it');
	}

	public function test_a_repeated_request_says_kept_not_could_not_be_erased(): void
	{
		$log = $this->doc_log($this->booking(true));
		EmailLogPersonalData::erase(self::EMAIL, 1);

		$again = EmailLogPersonalData::erase(self::EMAIL, 1);

		$this->assertNotNull(get_post($log));
		$this->assertFalse($this->has_message($again, 'could not be erased'));
		$this->assertContains('1 e-mail log entry is kept until the retention period of its booking ends.', $again['messages']);
	}

	public function test_kept_row_is_erased_once_the_lock_ends(): void
	{
		$log = $this->doc_log($this->booking(true));
		EmailLogPersonalData::erase(self::EMAIL, 1);

		add_filter('mhmrentiva_legal_lock_allows_delete', '__return_true');
		EmailLogPersonalData::erase(self::EMAIL, 1);

		$this->assertNull(get_post($log));
	}

	public function test_kept_mark_that_cannot_be_written_stops_the_page(): void
	{
		$this->doc_log($this->booking(true));
		add_filter('update_post_metadata', static fn ($check, $object_id, $key) => LegalLock::RETAINED_MARK === $key ? false : $check, 10, 3);

		$result = EmailLogPersonalData::erase(self::EMAIL, 1);

		$this->assertTrue($result['done']);
		$this->assertTrue($this->has_message($result, 'The erasure stopped: an item could not be marked as kept.'));
	}
}
