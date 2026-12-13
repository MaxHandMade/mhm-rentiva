<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Legal;

use MHMRentiva\Admin\Booking\Legal\AgreementSeal;
use MHMRentiva\Admin\Booking\Legal\DocumentsMetaBox;
use MHMRentiva\Admin\Booking\Legal\LegalLock;
use WP_UnitTestCase;

/**
 * A document line says "kept until" only while the booking really is kept:
 * a sealed document carries the date the retention period would end, but an
 * unpaid or cancelled booking is not locked, can be deleted and its documents
 * erased, so promising the date there would mislead staff.
 *
 * @covers \MHMRentiva\Admin\Booking\Legal\DocumentsMetaBox
 */
final class DocumentsBoxKeptUntilTest extends WP_UnitTestCase
{
	private int $booking;

	public function setUp(): void
	{
		parent::setUp();
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));
		update_option('mhmrentiva_settings', array( 'mhmrentiva_legal_retention_years' => 5 ));
		$this->booking = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($this->booking, '_mhmrentiva_customer_email', 'ayse@example.com');
		update_post_meta($this->booking, '_mhmrentiva_terms_accepted_at', '2026-12-03 09:50:00');
		update_post_meta($this->booking, '_mhmrentiva_terms_version', hash('sha256', 'Metin'));
		update_post_meta($this->booking, '_mhmrentiva_terms_text', 'Metin');
		$doc = AgreementSeal::seal_online($this->booking);
		$this->assertNotEmpty($doc['retain_until'] ?? '', 'the sealed document carries a retention date');
	}

	public function tearDown(): void
	{
		delete_option('mhmrentiva_settings');
		parent::tearDown();
	}

	public function test_unlocked_booking_does_not_promise_a_date(): void
	{
		update_post_meta($this->booking, '_mhmrentiva_status', 'cancelled');
		update_post_meta($this->booking, '_mhmrentiva_payment_status', 'pending');
		$this->assertFalse(LegalLock::is_locked($this->booking));

		$this->assertStringNotContainsString('kept until', DocumentsMetaBox::render_html($this->booking));
	}

	public function test_locked_booking_shows_the_date(): void
	{
		update_post_meta($this->booking, '_mhmrentiva_status', 'confirmed');
		update_post_meta($this->booking, '_mhmrentiva_payment_status', 'paid');
		$this->assertTrue(LegalLock::is_locked($this->booking));

		$this->assertStringContainsString('kept until', DocumentsMetaBox::render_html($this->booking));
	}
}
