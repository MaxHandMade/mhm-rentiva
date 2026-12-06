<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Privacy;

use MHMRentiva\Admin\Booking\Legal\LegalDelivery;
use MHMRentiva\Admin\Booking\Legal\LegalLock;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use MHMRentiva\Admin\Privacy\BookingAnonymizer;
use MHMRentiva\Admin\Privacy\BookingEraser;
use MHMRentiva\Admin\Privacy\BookingMatcher;
use WP_UnitTestCase;

/**
 * A booking's sealed documents name the renter; an erasure removes them
 * before the booking stops matching its person.
 *
 * @covers \MHMRentiva\Admin\Privacy\BookingAnonymizer
 */
final class BookingEraserLegalLockTest extends WP_UnitTestCase
{
	private function booking(): int
	{
		$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($id, '_mhmrentiva_customer_user_id', 0);
		update_post_meta($id, '_mhmrentiva_customer_email', 'guest@example.test');
		update_post_meta($id, '_mhmrentiva_customer_name', 'Ahmet Yılmaz');
		$doc = LegalRecord::seal($id, 'rental_agreement', array( 'renter' => array( 'name' => 'Ahmet Yılmaz', 'email' => 'guest@example.test' ) ), 'agreement:online');
		LegalDelivery::record($id, $doc['doc_id'], array( 'method' => 'email', 'to' => 'guest@example.test', 'delivered_to_renter' => true, 'mail_ok' => true ));

		return $id;
	}

	public function test_unlocked_erasure_removes_legal_rows(): void
	{
		$id = $this->booking();

		$this->assertSame(array(), BookingAnonymizer::anonymize($id, 0, 'guest@example.test'));

		$this->assertSame(array(), get_post_meta($id, LegalRecord::META, false));
		$this->assertSame(array(), get_post_meta($id, LegalDelivery::META, false));
		$this->assertFalse(BookingMatcher::matches($id, 'guest@example.test'));
	}

	public function test_legal_rows_left_keep_the_booking_findable(): void
	{
		$id    = $this->booking();
		$block = static fn ($check, $object_id, $meta_key) => LegalRecord::META === $meta_key ? false : $check;
		add_filter('delete_post_metadata', $block, 10, 3);

		$left = BookingAnonymizer::anonymize($id, 0, 'guest@example.test');

		remove_filter('delete_post_metadata', $block, 10);
		$this->assertSame(array( 'legal_docs' ), $left);
		$this->assertSame('guest@example.test', get_post_meta($id, '_mhmrentiva_customer_email', true));
		$this->assertTrue(BookingMatcher::matches($id, 'guest@example.test'));
	}

	/**
	 * A check that could not read the table is not "nothing left".
	 */
	public function test_a_failed_read_counts_as_rows_left(): void
	{
		global $wpdb;
		$id    = $this->booking();
		$break = static function (string $query): string {
			return str_starts_with($query, 'SELECT meta_id, meta_value FROM') && str_contains($query, LegalRecord::META) ? 'SELECT meta_id FROM no_such_table_x' : $query;
		};
		$suppress = $wpdb->suppress_errors(true);
		add_filter('query', $break);

		$left = BookingAnonymizer::anonymize($id, 0, 'guest@example.test');

		remove_filter('query', $break);
		$wpdb->suppress_errors($suppress);
		$this->assertSame(array( 'legal_docs' ), $left);
		$this->assertTrue(BookingMatcher::matches($id, 'guest@example.test'));
	}

	/**
	 * verify() reads the table, not the meta API (whose cache may say the
	 * rows are gone when the table still holds them).
	 */
	public function test_verify_reads_the_database(): void
	{
		$id     = $this->booking();
		$keys   = array( LegalRecord::META, LegalDelivery::META );
		$skip   = static fn ($check, $object_id, $meta_key) => in_array($meta_key, $keys, true) ? true : $check;
		$hide   = static fn ($value, $object_id, $meta_key, $single) => in_array($meta_key, $keys, true) ? ( $single ? '' : array() ) : $value;
		add_filter('delete_post_metadata', $skip, 10, 3);
		add_filter('get_post_metadata', $hide, 10, 4);

		$left = BookingAnonymizer::anonymize($id, 0, 'guest@example.test');

		remove_filter('delete_post_metadata', $skip, 10);
		remove_filter('get_post_metadata', $hide, 10);
		$this->assertSame(array( 'legal_docs' ), $left);
	}

	/**
	 * A closed booking whose renter has a document, with a retention period set.
	 */
	private function locked_booking(): int
	{
		update_option('mhmrentiva_settings', array( 'mhmrentiva_legal_retention_years' => 5 ));
		$id = $this->booking();
		update_post_meta($id, '_mhmrentiva_status', 'completed');
		update_post_meta($id, '_mhmrentiva_customer_phone', '+90 555 000 00 00');

		return $id;
	}

	/**
	 * Move every document's dates into the past, as if the period had run out.
	 */
	private function expire(int $id): void
	{
		$rows = get_post_meta($id, LegalRecord::META, false);
		delete_post_meta($id, LegalRecord::META);
		foreach ($rows as $row) {
			$doc                 = json_decode((string) $row, true);
			$doc['created_at']   = strtotime('2010-01-01 UTC');
			$doc['retain_until'] = '2015-01-02';
			add_post_meta($id, LegalRecord::META, wp_slash((string) wp_json_encode($doc)));
		}
		delete_post_meta($id, LegalLock::RETAIN_META);
		update_post_meta($id, LegalLock::STARTED_META, strtotime('2010-01-01 UTC'));
	}

	public function test_locked_booking_keeps_every_field_and_still_matches(): void
	{
		$id = $this->locked_booking();
		$this->assertTrue(LegalLock::is_locked($id));
		$until  = (string) LegalLock::retain_until($id);
		$before = get_post_meta($id);

		$this->assertSame(array( LegalLock::RETENTION ), BookingAnonymizer::anonymize($id, 0, 'guest@example.test'));
		wp_cache_delete($id, 'post_meta');
		$this->assertSame($before, get_post_meta($id));

		$result = BookingEraser::erase('guest@example.test', 1);
		$this->assertTrue($result['items_retained']);
		$this->assertFalse($result['items_removed']);
		$this->assertTrue($result['done']);
		$date = wp_date((string) get_option('date_format'), (int) strtotime($until . ' 00:00:00 UTC'), new \DateTimeZone('UTC'));
		$this->assertStringContainsString($date, implode(' ', $result['messages']));
		$this->assertStringContainsString('#' . $id, implode(' ', $result['messages']));
		$this->assertStringNotContainsString('could not be fully anonymised', implode(' ', $result['messages']));
		$this->assertTrue(BookingMatcher::matches($id, 'guest@example.test'));
		$this->assertSame('Ahmet Yılmaz', get_post_meta($id, '_mhmrentiva_customer_name', true));

		// A later page of the same run does not get the booking back; a new
		// request (page one) finds it again and says so again.
		$this->assertSame(array(), BookingMatcher::ids('guest@example.test', 'queue_next', 50));
		$this->assertSame(array( $id ), BookingMatcher::ids('guest@example.test', 'queue', 50));

		// After the period, a new request anonymises it and verify() is clean.
		$this->expire($id);
		$this->assertFalse(LegalLock::is_locked($id));
		$this->assertSame(array(), BookingAnonymizer::anonymize($id, 0, 'guest@example.test'));
		$this->assertSame(array(), get_post_meta($id, LegalRecord::META, false));
		$this->assertFalse(BookingMatcher::matches($id, 'guest@example.test'));
	}

	public function test_fifty_locked_bookings_do_not_stall_the_run(): void
	{
		$ids = array();
		for ($i = 0; $i < 51; $i++) {
			$ids[] = $this->locked_booking();
		}

		$first = BookingEraser::erase('guest@example.test', 1);
		$this->assertFalse($first['done']);
		$second = BookingEraser::erase('guest@example.test', 2);
		$this->assertTrue($second['done']);
		$this->assertStringContainsString('#' . end($ids), implode(' ', $second['messages']));
	}

	/**
	 * A mark left by an earlier run does not hide a booking whose lock was
	 * lifted since: a run starts by clearing the address's marks.
	 */
	public function test_an_earlier_runs_mark_does_not_hide_a_lifted_booking(): void
	{
		$ids = array();
		for ($i = 0; $i < 51; $i++) {
			$ids[] = $this->locked_booking();
		}
		BookingEraser::erase('guest@example.test', 1);
		BookingEraser::erase('guest@example.test', 2);
		$last = end($ids);
		$this->assertNotSame('', get_post_meta($last, LegalLock::RETAINED_MARK, true));

		LegalLock::lift($last, 1, 'Court order');
		$this->assertFalse(LegalLock::is_locked($last));

		$first = BookingEraser::erase('guest@example.test', 1);
		$this->assertFalse($first['done']);
		$second = BookingEraser::erase('guest@example.test', 2);

		$this->assertTrue($second['items_removed']);
		$this->assertFalse(BookingMatcher::matches($last, 'guest@example.test'));
	}

	/**
	 * Clearing the marks fails (the delete, or the check after it): the run
	 * stops before anything is anonymised and says data was retained.
	 *
	 * @dataProvider failing_mark_queries
	 */
	public function test_a_failed_mark_clean_up_stops_the_run_and_retains(string $starts, string $needle, bool $emptied): void
	{
		global $wpdb;
		$id = $this->locked_booking();
		BookingEraser::erase('guest@example.test', 1);
		$this->assertNotSame('', get_post_meta($id, LegalLock::RETAINED_MARK, true));
		LegalLock::lift($id, 1, 'Court order');

		$break    = static function (string $query) use ($starts, $needle, $emptied): string {
			if (! str_starts_with(ltrim($query), $starts) || ! str_contains($query, $needle)) {
				return $query;
			}

			return $emptied ? '' : 'SELECT broken FROM no_such_table_y';
		};
		$suppress = $wpdb->suppress_errors(true);
		add_filter('query', $break);
		$result = BookingEraser::erase('guest@example.test', 1);
		remove_filter('query', $break);
		$wpdb->suppress_errors($suppress);

		$this->assertTrue($result['done']);
		$this->assertTrue($result['items_retained']);
		$this->assertFalse($result['items_removed']);
		$this->assertStringContainsString('earlier marks could not be cleared', implode(' ', $result['messages']));
		$this->assertTrue(BookingMatcher::matches($id, 'guest@example.test'));
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: bool}>
	 */
	public static function failing_mark_queries(): array
	{
		return array(
			'delete fails'            => array( 'DELETE', LegalLock::RETAINED_MARK, false ),
			'check fails'             => array( 'SELECT COUNT(*)', LegalLock::RETAINED_MARK, false ),
			'check emptied by filter' => array( 'SELECT COUNT(*)', LegalLock::RETAINED_MARK, true ),
			// The read of the address's bookings (500 a page) returns nothing.
			'read emptied by filter'  => array( 'SELECT p.ID', 'LIMIT 500', true ),
		);
	}

	public function test_locked_booking_attachments_untouched(): void
	{
		$id         = $this->locked_booking();
		$attachment = (int) self::factory()->attachment->create(array( 'post_parent' => $id, 'post_mime_type' => 'image/png' ));
		update_post_meta($id, '_mhmrentiva_receipt_attachment_id', $attachment);
		update_post_meta($id, '_mhmrentiva_receipt_note', 'Dekont — Ahmet');

		BookingEraser::erase('guest@example.test', 1);

		$this->assertInstanceOf(\WP_Post::class, get_post($attachment));
		$this->assertSame((string) $attachment, (string) get_post_meta($id, '_mhmrentiva_receipt_attachment_id', true));
		$this->assertSame('Dekont — Ahmet', get_post_meta($id, '_mhmrentiva_receipt_note', true));
	}
}
