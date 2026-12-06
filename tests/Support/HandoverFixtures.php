<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Support;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Legal\AgreementSeal;

/**
 * A confirmed booking of a vehicle with equipment, for the handover tests.
 */
trait HandoverFixtures
{
	// Not a constant: a trait may hold constants only from PHP 8.2, and the
	// plugin runs on 8.1.
	private static function agreement_text(): string
	{
		return "# Kira sözleşmesi\n\nAraç temiz teslim edilir.";
	}

	private int $booking;

	private int $vehicle;

	private function make_booking(string $status = Status::CONFIRMED, bool $with_email = true): void
	{
		$this->vehicle = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish', 'post_title' => 'Volkswagen Golf' ));
		update_post_meta($this->vehicle, '_mhmrentiva_license_plate', '34 MNO 345');
		update_post_meta($this->vehicle, '_mhmrentiva_brand', 'Volkswagen');
		update_post_meta($this->vehicle, '_mhmrentiva_model', 'Golf');
		update_post_meta($this->vehicle, '_mhmrentiva_year', '2024');
		update_post_meta($this->vehicle, '_mhmrentiva_transmission', 'auto');
		update_post_meta($this->vehicle, '_mhmrentiva_fuel_type', 'petrol');
		update_post_meta($this->vehicle, '_mhmrentiva_equipment', array( 'spare_tire', 'first_aid_kit' ));

		$this->booking = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($this->booking, '_mhmrentiva_status', $status);
		update_post_meta($this->booking, '_mhmrentiva_vehicle_id', $this->vehicle);
		update_post_meta($this->booking, '_mhmrentiva_customer_name', 'Sophie Şahin');
		update_post_meta($this->booking, '_mhmrentiva_customer_phone', '+90 555 000 00 00');
		if ($with_email) {
			update_post_meta($this->booking, '_mhmrentiva_customer_email', 'sophie@example.com');
		}
		update_post_meta($this->booking, '_mhmrentiva_start_ts', 1796292000);
		update_post_meta($this->booking, '_mhmrentiva_end_ts', 1796464800);
		update_post_meta($this->booking, '_mhmrentiva_total_price', '4500.00');
	}

	private function accept_agreement(): array
	{
		update_post_meta($this->booking, '_mhmrentiva_terms_accepted_at', '2026-12-03 09:50:00');
		update_post_meta($this->booking, '_mhmrentiva_terms_version', hash('sha256', self::agreement_text()));
		update_post_meta($this->booking, '_mhmrentiva_terms_text', self::agreement_text());

		return AgreementSeal::seal_online($this->booking);
	}

	/**
	 * What the box sends for a handover.
	 */
	private function pickup_fields(): array
	{
		return array(
			'at'          => '2026-12-04T10:05',
			'place'       => 'İstanbul Havalimanı',
			'odometer_km' => '48120',
			'energy_pct'  => '75',
			'damages'     => array(
				array( 'area' => 'Sağ arka çamurluk', 'note' => '5 cm çizik' ),
				array( 'area' => 'Ön tampon alt', 'note' => 'boya atığı' ),
			),
			'faults'      => array(),
			'equipment'   => array( 'spare_tire' => '1', 'first_aid_kit' => '0', 'jack' => '1' ),
			'drivers'     => array(
				array( 'name' => 'Sophie Şahin', 'role' => 'renter', 'licence_seen' => '1', 'licence_class_ok' => '1', 'licence_number' => 'B-123456' ),
			),
			'staff_name'  => 'Ayşe Yılmaz',
			'notes'       => '',
		);
	}

	/**
	 * What the box sends for a return.
	 */
	private function return_fields(): array
	{
		return array(
			'received_at' => '2026-12-05T09:40',
			'contactless' => '0',
			'odometer_km' => '48410',
			'energy_pct'  => '50',
			'damages'     => array(
				array( 'area' => 'Sol ayna kapağı', 'note' => 'çatlak' ),
			),
			'found_items' => 'Güneş gözlüğü (torpidoda)',
			'staff_name'  => 'Ayşe Yılmaz',
			'notes'       => '',
		);
	}
}
