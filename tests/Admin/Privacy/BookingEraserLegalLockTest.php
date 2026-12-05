<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Privacy;

use MHMRentiva\Admin\Booking\Legal\LegalDelivery;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use MHMRentiva\Admin\Privacy\BookingAnonymizer;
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
}
