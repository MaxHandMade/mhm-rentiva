<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Privacy;

use MHMRentiva\Admin\Booking\Legal\LegalLock;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use MHMRentiva\Admin\Privacy\BookingExporter;
use WP_UnitTestCase;

/**
 * The booking's sealed legal documents in the personal data export, without
 * the staff and the additional drivers they name.
 *
 * @covers \MHMRentiva\Admin\Privacy\BookingExporter
 */
final class BookingExporterLegalTest extends WP_UnitTestCase
{
	private int $booking;

	public function setUp(): void
	{
		parent::setUp();
		$this->booking = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($this->booking, '_mhmrentiva_customer_email', 'renter@example.test');
		update_post_meta($this->booking, '_mhmrentiva_customer_name', 'Ayşe Kiracı');
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator', 'display_name' => 'Personel Yönetici' )));
	}

	/**
	 * @return array<string, string>
	 */
	private function exported(): array
	{
		$out = array();
		foreach (BookingExporter::export('renter@example.test')['data'][0]['data'] as $pair) {
			$out[ $pair['name'] ] = $pair['value'];
		}

		return $out;
	}

	private function pickup_payload(): array
	{
		return array(
			'odometer_km'   => 1200,
			'place'         => 'Antalya Havalimanı',
			'renter'        => array( 'name' => 'Ayşe Kiracı', 'email' => 'renter@example.test' ),
			'vehicle'       => array( 'plate' => '07 ABC 123' ),
			'business'      => array( 'legal_name' => 'Örnek Oto Kiralama Ltd. Şti.' ),
			'driver_checks' => array(
				array( 'name' => 'Ayşe Kiracı', 'role' => 'renter', 'licence_seen' => true, 'staff_name' => 'Kontrol Eden Veli', 'handed_by' => 9 ),
				array( 'name' => 'Mehmet Eksürücü', 'role' => 'additional', 'licence_seen' => true ),
			),
			'staff_name'    => 'Personel Ali',
			'notes'         => 'Çizik yok',
		);
	}

	public function test_export_lists_legal_documents(): void
	{
		$first  = LegalRecord::seal($this->booking, 'handover_pickup', $this->pickup_payload(), 'req-1');
		$second = LegalRecord::seal($this->booking, 'handover_pickup', array( 'odometer_km' => 1210 ) + $this->pickup_payload(), 'req-2', $first['doc_id']);

		$fields = $this->exported();

		$this->assertArrayHasKey('Booking document: Vehicle handover record (version 1)', $fields);
		$this->assertArrayHasKey('Booking document: Vehicle handover record (version 2)', $fields);
		$value = $fields['Booking document: Vehicle handover record (version 2)'];
		$this->assertStringContainsString($second['hash'], $value);
		$this->assertStringContainsString('odometer_km: 1210', $value);
		$this->assertStringContainsString('vehicle.plate: 07 ABC 123', $value);
		$this->assertStringContainsString('business.legal_name: Örnek Oto Kiralama Ltd. Şti.', $value);
		$this->assertStringContainsString('renter.name: Ayşe Kiracı', $value);
		$this->assertStringContainsString('Sealed: ', $value);
	}

	public function test_export_omits_staff_and_additional_drivers(): void
	{
		LegalRecord::seal($this->booking, 'handover_pickup', $this->pickup_payload(), 'req-1');

		$value = $this->exported()['Booking document: Vehicle handover record (version 1)'];

		$this->assertStringNotContainsString('Personel Ali', $value);
		$this->assertStringNotContainsString('staff_name', $value);
		$this->assertStringNotContainsString('Mehmet Eksürücü', $value);
		$this->assertStringNotContainsString('created_by', $value);
		$this->assertStringNotContainsString('Personel Yönetici', $value);
		$this->assertStringNotContainsString('Kontrol Eden Veli', $value, 'Staff keys go at any depth, inside the renter\'s own check too.');
		$this->assertStringNotContainsString('handed_by', $value);
		$this->assertStringContainsString('driver_checks.0.name: Ayşe Kiracı', $value, 'The renter\'s own check stays.');
	}

	public function test_export_omits_the_staff_member_of_a_wet_signature(): void
	{
		LegalRecord::seal($this->booking, 'rental_agreement', array(
			'acceptance' => array( 'method' => 'wet_signature', 'at' => 1798772400, 'terms_version' => 'abc', 'staff_user_id' => 9 ),
			'renter'     => array( 'name' => 'Ayşe Kiracı' ),
		), 'req-2');

		$value = $this->exported()['Booking document: Rental agreement (version 1)'];

		$this->assertStringNotContainsString('staff_user_id', $value);
		$this->assertStringContainsString('acceptance.method: wet_signature', $value);
	}

	/**
	 * A document sealed with a retention period carries the date that period
	 * would end. The export states it only while the booking is kept: an
	 * unpaid or cancelled booking is not locked and can be deleted with its
	 * documents, so "kept until" would be a promise nobody keeps.
	 */
	public function test_export_states_the_keep_date_only_while_the_booking_is_kept(): void
	{
		update_option('mhmrentiva_settings', array( 'mhmrentiva_legal_retention_years' => 5 ));
		update_post_meta($this->booking, '_mhmrentiva_status', 'pending');
		update_post_meta($this->booking, '_mhmrentiva_payment_status', 'unpaid');
		$doc = LegalRecord::seal($this->booking, 'handover_pickup', $this->pickup_payload(), 'req-1');
		$this->assertNotEmpty($doc['retain_until'], 'The document carries a keep date.');
		$this->assertFalse(LegalLock::is_locked($this->booking));

		$this->assertStringNotContainsString('Kept until', $this->exported()['Booking document: Vehicle handover record (version 1)']);

		update_post_meta($this->booking, '_mhmrentiva_status', 'confirmed');
		update_post_meta($this->booking, '_mhmrentiva_payment_status', 'paid');
		$this->assertTrue(LegalLock::is_locked($this->booking));

		$this->assertStringContainsString('Kept until: ' . $doc['retain_until'], $this->exported()['Booking document: Vehicle handover record (version 1)']);

		delete_option('mhmrentiva_settings');
	}

	public function test_booking_without_documents_exports_none(): void
	{
		foreach (array_keys($this->exported()) as $name) {
			$this->assertStringStartsNotWith('Booking document', $name);
		}
	}
}
