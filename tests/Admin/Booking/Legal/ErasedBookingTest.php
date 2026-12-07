<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Legal;

use MHMRentiva\Admin\Booking\Legal\ErasedBooking;
use MHMRentiva\Admin\Booking\Legal\LegalLock;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use MHMRentiva\Admin\Privacy\BookingMatcher;
use WP_UnitTestCase;

/**
 * A booking whose personal data was erased, or is being erased, gets no new
 * document and no lock.
 *
 * @covers \MHMRentiva\Admin\Booking\Legal\ErasedBooking
 */
final class ErasedBookingTest extends WP_UnitTestCase
{
	public function setUp(): void
	{
		parent::setUp();
		update_option('mhmrentiva_settings', array( 'mhmrentiva_legal_retention_years' => 5 ));
	}

	public function tearDown(): void
	{
		delete_option('mhmrentiva_settings');
		parent::tearDown();
	}

	private function booking(string $status = 'pending', string $payment = ''): int
	{
		$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($id, '_mhmrentiva_status', $status);
		if ('' !== $payment) {
			update_post_meta($id, '_mhmrentiva_payment_status', $payment);
		}

		return $id;
	}

	public function test_erased_mark_counts(): void
	{
		$id = $this->booking();
		$this->assertFalse(ErasedBooking::is_erased($id));

		update_post_meta($id, BookingMatcher::ERASED_KEY, gmdate('c'));

		$this->assertTrue(ErasedBooking::is_erased($id));
	}

	public function test_erasing_mark_counts(): void
	{
		$id = $this->booking();
		update_post_meta($id, ErasedBooking::ERASING_KEY, gmdate('c'));

		$this->assertTrue(ErasedBooking::is_erased($id));
	}

	public function test_reads_past_the_object_cache(): void
	{
		global $wpdb;
		$id = $this->booking();
		// Fill the meta cache before the mark exists.
		get_post_meta($id);

		$wpdb->insert($wpdb->postmeta, array( 'post_id' => $id, 'meta_key' => ErasedBooking::ERASING_KEY, 'meta_value' => gmdate('c') ));

		$this->assertTrue(ErasedBooking::is_erased($id));
	}

	public function test_half_erased_booking_seals_nothing(): void
	{
		$id = $this->booking();
		update_post_meta($id, ErasedBooking::ERASING_KEY, gmdate('c'));

		$result = LegalRecord::seal($id, 'rental_agreement', array( 'a' => 1 ), 'k1');

		$this->assertWPError($result);
		$this->assertSame('mhmrentiva_booking_erased', $result->get_error_code());
		$this->assertSame(409, $result->get_error_data()['status']);
		$this->assertSame(array(), LegalRecord::all($id));
	}

	public function test_erased_booking_seals_nothing_even_on_replay(): void
	{
		$id    = $this->booking();
		$first = LegalRecord::seal($id, 'rental_agreement', array( 'a' => 1 ), 'k1');
		$this->assertIsArray($first);

		update_post_meta($id, BookingMatcher::ERASED_KEY, gmdate('c'));
		$again = LegalRecord::seal($id, 'rental_agreement', array( 'a' => 1 ), 'k1');

		$this->assertWPError($again);
		$this->assertSame('mhmrentiva_booking_erased', $again->get_error_code());
	}

	public function test_lock_does_not_start_on_an_erased_booking(): void
	{
		$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($id, BookingMatcher::ERASED_KEY, gmdate('c'));
		// Payment and status written after the erasure: their hooks refresh the lock.
		update_post_meta($id, '_mhmrentiva_status', 'confirmed');
		update_post_meta($id, '_mhmrentiva_payment_status', 'paid');

		LegalLock::refresh($id);

		$this->assertSame('', get_post_meta($id, LegalLock::STARTED_META, true));
		$this->assertSame('', get_post_meta($id, LegalLock::RETAIN_META, true));
		$this->assertFalse(LegalLock::is_locked($id));
	}

	public function test_error_and_notice_say_the_same(): void
	{
		$error = ErasedBooking::error();

		$this->assertSame('mhmrentiva_booking_erased', $error->get_error_code());
		$this->assertSame(ErasedBooking::notice(), $error->get_error_message());
	}
}
