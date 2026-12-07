<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Privacy;

use MHMRentiva\Admin\Booking\Legal\LegalDelivery;
use MHMRentiva\Admin\Booking\Legal\LegalLock;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use MHMRentiva\Admin\Privacy\BookingExporter;
use WP_UnitTestCase;

/**
 * The export says how each document reached the renter and when the
 * retention lock was lifted, and leaves out the IDs documents use to point
 * at each other.
 *
 * @covers \MHMRentiva\Admin\Privacy\BookingExporter
 */
final class BookingExporterDeliveryTest extends WP_UnitTestCase
{
	private int $booking;

	private string $format;

	public function setUp(): void
	{
		parent::setUp();
		$this->booking = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($this->booking, '_mhmrentiva_customer_email', 'renter@example.test');
		update_post_meta($this->booking, '_mhmrentiva_customer_name', 'Ayşe Kiracı');
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));
		$this->format = get_option('date_format') . ' ' . get_option('time_format');
	}

	private function export_text(): string
	{
		$text = '';
		foreach (BookingExporter::export('renter@example.test')['data'][0]['data'] as $pair) {
			$text .= $pair['name'] . "\n" . $pair['value'] . "\n";
		}

		return $text;
	}

	private function when(int $ts): string
	{
		return (string) wp_date($this->format, $ts);
	}

	public function test_delivery_lines_per_document(): void
	{
		$doc = LegalRecord::seal($this->booking, 'rental_agreement', array( 'a' => 1 ), 'agreement:online');
		$t   = 1796000000;
		LegalDelivery::record($this->booking, $doc['doc_id'], array( 'method' => 'email', 'at' => $t, 'to' => 'renter@example.test', 'delivered_to_renter' => true, 'mail_ok' => true ));
		LegalDelivery::record($this->booking, $doc['doc_id'], array( 'method' => 'printed', 'at' => $t + 60, 'handed_by' => 3, 'delivered_to_renter' => true ));
		LegalDelivery::record($this->booking, $doc['doc_id'], array( 'method' => 'email', 'at' => $t + 120, 'to' => 'renter@example.test', 'mail_ok' => false ));
		LegalDelivery::record($this->booking, $doc['doc_id'], array( 'method' => 'email', 'at' => $t + 180, 'to' => 'sandbox@example.test', 'mail_ok' => true, 'test_mode' => true ));

		$text = $this->export_text();

		$this->assertStringContainsString('E-mail, ' . $this->when($t) . ', renter@example.test', $text);
		$this->assertStringContainsString('Printed copy handed over, ' . $this->when($t + 60), $text);
		$this->assertStringContainsString('E-mail could not be sent, ' . $this->when($t + 120), $text);
		$this->assertStringContainsString('Test mode — did not reach the renter, ' . $this->when($t + 180), $text);
		$this->assertStringNotContainsString('sandbox@example.test', $text, 'the test address is not the renter\'s');
	}

	public function test_lock_lift_date_and_reason_no_staff_id(): void
	{
		LegalRecord::seal($this->booking, 'rental_agreement', array( 'a' => 1 ), 'agreement:online');
		$staff = (int) self::factory()->user->create(array( 'role' => 'administrator', 'display_name' => 'Kaldıran Personel' ));
		LegalLock::lift($this->booking, $staff, 'Mahkeme kararı ile');

		$text = $this->export_text();
		$lift = LegalLock::last_unlock($this->booking);

		$this->assertStringContainsString('Retention lock lifted', $text);
		$this->assertStringContainsString($this->when($lift['at']) . ' — Mahkeme kararı ile', $text);
		$this->assertStringNotContainsString('Kaldıran Personel', $text);
		$this->assertDoesNotMatchRegularExpression('/\bby\b.*' . $staff . '/', $text);
	}

	public function test_internal_refs_are_not_exported(): void
	{
		$pickup = LegalRecord::seal($this->booking, 'handover_pickup', array( 'place' => 'Antalya' ), 'pickup-1');
		LegalRecord::seal(
			$this->booking,
			'handover_return',
			array(
				'place'         => 'Antalya',
				'pickup_ref'    => array( 'doc_id' => $pickup['doc_id'], 'hash12' => 'abcdef123456', 'version' => 1 ),
				'agreement_ref' => array( 'doc_id' => 'agreement-doc-xyz' ),
				'base_doc_id'   => 'base-doc-xyz',
			),
			'return-1'
		);

		$text = $this->export_text();

		$this->assertStringNotContainsString('pickup_ref', $text);
		$this->assertStringNotContainsString('agreement_ref', $text);
		$this->assertStringNotContainsString('base_doc_id', $text);
		$this->assertStringNotContainsString($pickup['doc_id'], $text);
		$this->assertStringNotContainsString('agreement-doc-xyz', $text);
		$this->assertStringNotContainsString('base-doc-xyz', $text);
		$this->assertStringContainsString('place: Antalya', $text);
	}
}
