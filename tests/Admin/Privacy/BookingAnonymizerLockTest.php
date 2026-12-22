<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Privacy;

use MHMRentiva\Admin\Booking\Helpers\BookingMutex;
use MHMRentiva\Admin\Booking\Legal\ErasedBooking;
use MHMRentiva\Admin\Booking\Legal\LegalClaim;
use MHMRentiva\Admin\Booking\Legal\LegalLock;
use MHMRentiva\Admin\Privacy\BookingAnonymizer;
use MHMRentiva\Admin\Privacy\BookingEraser;
use MHMRentiva\Admin\Privacy\BookingMatcher;
use MHMRentiva\Admin\Privacy\ErasureMarker;
use MHMRentiva\Tests\Support\SecondConnection;
use WP_UnitTestCase;

/**
 * The erasure runs under the booking's lock: it waits while a document is
 * being sent, reads the retention lock fresh, and marks the booking as
 * being erased before it touches anything.
 *
 * @covers \MHMRentiva\Admin\Privacy\BookingAnonymizer
 * @covers \MHMRentiva\Admin\Privacy\BookingEraser
 * @covers \MHMRentiva\Admin\Privacy\ErasureMarker
 */
final class BookingAnonymizerLockTest extends WP_UnitTestCase
{
	private const EMAIL = 'guest@example.test';

	private ?SecondConnection $second = null;

	public function setUp(): void
	{
		parent::setUp();
		update_option('mhmrentiva_settings', array( 'mhmrentiva_legal_retention_years' => 5 ));
	}

	public function tearDown(): void
	{
		if (null !== $this->second) {
			$this->second = null;
		}
		remove_all_filters('mhmrentiva_booking_lock_wait');
		delete_option('mhmrentiva_settings');
		parent::tearDown();
	}

	private function booking(): int
	{
		$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($id, '_mhmrentiva_status', 'cancelled');
		update_post_meta($id, '_mhmrentiva_customer_user_id', 0);
		update_post_meta($id, '_mhmrentiva_customer_email', self::EMAIL);
		update_post_meta($id, '_mhmrentiva_customer_name', 'Ahmet Yılmaz');

		return $id;
	}

	private function live_claim(int $id, int $age = 0): void
	{
		add_post_meta($id, LegalClaim::META, wp_json_encode(array( 'key' => 'copy:k1', 'at' => time() - $age )));
	}

	public function test_erasure_waits_for_a_live_claim(): void
	{
		$id = $this->booking();
		$this->live_claim($id);

		$this->assertSame(array( 'busy' ), BookingAnonymizer::anonymize($id, 0, self::EMAIL));

		$this->assertSame(self::EMAIL, get_post_meta($id, '_mhmrentiva_customer_email', true));
		$this->assertSame('Ahmet Yılmaz', get_post_meta($id, '_mhmrentiva_customer_name', true));
		$this->assertFalse(metadata_exists('post', $id, ErasedBooking::ERASING_KEY));
	}

	public function test_busy_booking_is_retried_after_the_window(): void
	{
		$id = $this->booking();
		$this->live_claim($id);

		$first = BookingEraser::erase(self::EMAIL, 1);

		$this->assertTrue($first['items_retained']);
		$this->assertContains(
			sprintf('Booking #%d is being worked on (a document is being sent, or the booking is busy); run the erasure again in two minutes.', $id),
			$first['messages']
		);
		$this->assertNotSame('', get_post_meta($id, ErasureMarker::KEY, true));

		// The claim ends (the copy was sent and recorded).
		delete_post_meta($id, LegalClaim::META);

		// A minute before the window ends: still left out. The margin is wide
		// because the query reads the clock again, a second or more later.
		update_post_meta($id, ErasureMarker::KEY, time() - ErasureMarker::WINDOW + MINUTE_IN_SECONDS);
		$this->assertNotContains($id, BookingMatcher::ids(self::EMAIL, 'queue', 50));

		// A second after it: found, and finished.
		update_post_meta($id, ErasureMarker::KEY, time() - ErasureMarker::WINDOW - 1);
		BookingEraser::erase(self::EMAIL, 1);
		$this->assertTrue(metadata_exists('post', $id, BookingMatcher::ERASED_KEY));
		$this->assertFalse(metadata_exists('post', $id, ErasureMarker::BUSY_KEY));
	}

	public function test_busy_does_not_loop_within_one_run(): void
	{
		$id = $this->booking();
		$this->live_claim($id);

		BookingEraser::erase(self::EMAIL, 1);

		$this->assertNotContains($id, BookingMatcher::ids(self::EMAIL, 'queue_next', 50));
	}

	public function test_busy_is_not_reported_as_failed_on_page_one(): void
	{
		$id = $this->booking();
		$this->live_claim($id);
		BookingEraser::erase(self::EMAIL, 1);

		$again = BookingEraser::erase(self::EMAIL, 1);

		$joined = implode(' | ', $again['messages']);
		$this->assertStringNotContainsString('could not be fully anonymised', $joined);
		$this->assertStringContainsString('1 booking is being worked on; run the erasure again in two minutes.', $joined);
		$this->assertTrue($again['items_retained']);
	}

	public function test_lock_is_read_fresh_inside_the_mutex(): void
	{
		global $wpdb;
		$id = $this->booking();
		// The cache says unlocked; the table says locked (another request
		// started the lock since).
		get_post_meta($id);
		$this->assertFalse(LegalLock::is_locked($id));
		$wpdb->insert($wpdb->postmeta, array( 'post_id' => $id, 'meta_key' => LegalLock::STARTED_META, 'meta_value' => (string) time() ));
		$wpdb->insert($wpdb->postmeta, array( 'post_id' => $id, 'meta_key' => LegalLock::RETAIN_META, 'meta_value' => '2099-01-01' ));

		$this->assertSame(array( LegalLock::RETENTION ), BookingAnonymizer::anonymize($id, 0, self::EMAIL));
		$this->assertSame(self::EMAIL, get_post_meta($id, '_mhmrentiva_customer_email', true));
	}

	public function test_erasing_mark_written_first_and_removed_last(): void
	{
		$id    = $this->booking();
		$first = null;
		$track = function ($mid, $object_id, $key) use ($id, &$first): void {
			if ((int) $object_id === $id && null === $first) {
				$first = $key;
			}
		};
		add_action('added_post_meta', $track, 10, 3);
		add_action('updated_post_meta', $track, 10, 3);
		add_action('deleted_post_meta', $track, 10, 3);

		$this->assertSame(array(), BookingAnonymizer::anonymize($id, 0, self::EMAIL));

		remove_all_actions('added_post_meta');
		remove_all_actions('updated_post_meta');
		remove_all_actions('deleted_post_meta');
		$this->assertSame(ErasedBooking::ERASING_KEY, $first);
		$this->assertFalse(metadata_exists('post', $id, ErasedBooking::ERASING_KEY));
		$this->assertTrue(metadata_exists('post', $id, BookingMatcher::ERASED_KEY));
	}

	public function test_erasing_mark_stays_when_the_erasure_stops_half_way(): void
	{
		$id    = $this->booking();
		$block = static fn ($check, $object_id, $meta_key) => '_mhmrentiva_customer_phone' === $meta_key ? false : $check;
		update_post_meta($id, '_mhmrentiva_customer_phone', '+90 555');
		add_filter('delete_post_metadata', $block, 10, 3);

		$left = BookingAnonymizer::anonymize($id, 0, self::EMAIL);

		remove_filter('delete_post_metadata', $block, 10);
		$this->assertNotSame(array(), $left);
		$this->assertTrue(metadata_exists('post', $id, ErasedBooking::ERASING_KEY));
		$this->assertTrue(ErasedBooking::is_erased($id));
	}

	public function test_claim_rows_are_cleared(): void
	{
		$id = $this->booking();
		$this->live_claim($id, LegalClaim::LIVE_SECONDS + 5);

		$this->assertSame(array(), BookingAnonymizer::anonymize($id, 0, self::EMAIL));

		$this->assertSame(array(), get_post_meta($id, LegalClaim::META, false));
	}

	public function test_mutex_busy_returns_busy(): void
	{
		$id = $this->booking();
		add_filter('mhmrentiva_booking_lock_wait', static fn () => 1);
		$this->second = new SecondConnection();
		$this->assertTrue($this->second->lock(BookingMutex::name($id)));

		$left = BookingAnonymizer::anonymize($id, 0, self::EMAIL);

		$this->second->unlock(BookingMutex::name($id));
		$this->assertSame(array( 'busy' ), $left);
		$this->assertSame(self::EMAIL, get_post_meta($id, '_mhmrentiva_customer_email', true));
	}

	public function test_anonymiser_runs_under_the_lock_and_sends_no_mail(): void
	{
		$id   = $this->booking();
		$held = array();
		add_action('deleted_post_meta', function ($mids, $object_id) use ($id, &$held): void {
			if ((int) $object_id === $id) {
				$held[] = BookingMutex::isHeld($id);
			}
		}, 10, 2);
		$mail_held = array();
		add_filter('pre_wp_mail', function ($short) use ($id, &$mail_held) {
			$mail_held[] = BookingMutex::isHeld($id);
			return $short;
		});

		BookingAnonymizer::anonymize($id, 0, self::EMAIL);

		remove_all_actions('deleted_post_meta');
		remove_all_filters('pre_wp_mail');
		$this->assertNotEmpty($held);
		$this->assertNotContains(false, $held, 'every write runs under the lock');
		$this->assertNotContains(true, $mail_held, 'no mail under the lock');
	}
}
