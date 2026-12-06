<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Handover;

use MHMRentiva\Admin\Booking\Handover\HandoverAjax;
use MHMRentiva\Admin\Booking\Handover\HandoverRecord;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use MHMRentiva\Tests\Support\HandoverFixtures;
use WP_Error;
use WP_UnitTestCase;

/**
 * What a handover and a return record say: the vehicle as it was handed over
 * and taken back, with the business's and the renter's details as they were
 * at that moment.
 *
 * @covers \MHMRentiva\Admin\Booking\Handover\HandoverRecord
 */
final class HandoverRecordTest extends WP_UnitTestCase
{
	use HandoverFixtures;

	public function setUp(): void
	{
		parent::setUp();
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));
		$this->make_booking();
	}

	public function tearDown(): void
	{
		remove_all_filters('mhmrentiva_handover_validate');
		delete_option('mhmrentiva_settings');
		parent::tearDown();
	}

	public function test_pickup_payload_has_no_driver_number(): void
	{
		$payload = HandoverRecord::build_payload($this->booking, HandoverRecord::PICKUP, $this->pickup_fields());

		$this->assertSame(array( array( 'name' => 'Sophie Şahin', 'role' => 'renter', 'licence_seen' => true, 'licence_class_ok' => true ) ), $payload['driver_checks']);
		$this->assertStringNotContainsString('B-123456', (string) LegalRecord::canonical_json($payload));
	}

	public function test_pickup_payload_snapshots_the_booking(): void
	{
		$payload = HandoverRecord::build_payload($this->booking, HandoverRecord::PICKUP, $this->pickup_fields());

		$this->assertSame((new \DateTimeImmutable('2026-12-04 10:05', wp_timezone()))->getTimestamp(), $payload['at']);
		$this->assertSame(48120, $payload['odometer_km']);
		$this->assertSame(array( 'type' => 'petrol', 'level_pct' => 75 ), $payload['energy']);
		$this->assertSame('h1', $payload['damages'][0]['ref']);
		$this->assertSame('h2', $payload['damages'][1]['ref']);
		$this->assertSame('34 MNO 345', $payload['vehicle']['plate']);
		$this->assertSame('Sophie Şahin', $payload['renter']['name']);
		$this->assertSame('site', $payload['business']['source']);
		// Only the vehicle's own equipment is checked; a key it does not have is dropped.
		$this->assertSame(array( 'spare_tire', 'first_aid_kit' ), array_column($payload['equipment_check'], 'key'));
		$this->assertSame(array( true, false ), array_column($payload['equipment_check'], 'ok'));
		$this->assertNull($payload['agreement_ref']);
		$this->assertSame(array(), $payload['photos']);
	}

	public function test_pickup_payload_refers_to_the_sealed_agreement(): void
	{
		$agreement = $this->accept_agreement();

		$payload = HandoverRecord::build_payload($this->booking, HandoverRecord::PICKUP, $this->pickup_fields());

		$this->assertSame(
			array( 'doc_id' => $agreement['doc_id'], 'hash12' => LegalRecord::short_hash($agreement), 'version' => 1 ),
			$payload['agreement_ref']
		);
	}

	public function test_return_marks_pickup_damages_preexisting(): void
	{
		$issued = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', false, array( 'agreement' => 'Signed on paper at the desk.' ));
		$this->assertIsArray($issued);

		$payload = HandoverRecord::build_payload($this->booking, HandoverRecord::RETURN, $this->return_fields());

		$this->assertSame(
			array( 'doc_id' => $issued['doc']['doc_id'], 'hash12' => LegalRecord::short_hash($issued['doc']), 'version' => 1 ),
			$payload['pickup_ref']
		);
		$this->assertCount(3, $payload['damages']);
		$this->assertSame(array( true, true, false ), array_column($payload['damages'], 'preexisting'));
		$this->assertSame(array( 'h1', 'h2', null ), array_column($payload['damages'], 'preexisting_ref'));
		$this->assertSame('h3', $payload['damages'][2]['ref']);
		$this->assertSame('Güneş gözlüğü (torpidoda)', $payload['found_items']);
		$this->assertSame(48410, $payload['odometer_km']);
	}

	public function test_validate_filter_errors_need_reason(): void
	{
		add_filter('mhmrentiva_handover_validate', static function (WP_Error $errors): WP_Error {
			$errors->add('odometer', 'Odometer reading');
			return $errors;
		});

		$payload = HandoverRecord::build_payload($this->booking, HandoverRecord::PICKUP, $this->pickup_fields());
		$this->assertSame(array( 'odometer' ), HandoverRecord::validate(HandoverRecord::PICKUP, $payload, $this->booking)->get_error_codes());

		$refused = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', false, array( 'agreement' => 'Paper copy.' ));
		$this->assertInstanceOf(WP_Error::class, $refused);
		$this->assertSame('mhmrentiva_handover_fields_missing', $refused->get_error_code());
		$this->assertSame(array( 'Odometer reading' ), $refused->get_error_data()['missing']);
		$this->assertSame(array(), LegalRecord::all($this->booking, HandoverRecord::PICKUP));

		$issued = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-2', false, array( 'agreement' => 'Paper copy.', 'missing_fields' => 'The gauge is broken.' ));
		$this->assertIsArray($issued);
		$this->assertSame('The gauge is broken.', $issued['doc']['payload']['flags']['missing_fields_reason']);
		$this->assertSame('Paper copy.', $issued['doc']['payload']['flags']['missing_agreement_reason']);
	}

	public function test_a_pickup_without_a_time_is_refused(): void
	{
		$fields       = $this->pickup_fields();
		$fields['at'] = '';

		$refused = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $fields, array( 'email' ), 'pickup-1', false, array( 'agreement' => 'x' ));

		$this->assertInstanceOf(WP_Error::class, $refused);
		$this->assertSame('mhmrentiva_handover_bad_time', $refused->get_error_code());
	}

	public function test_contactless_return_without_email_is_flagged(): void
	{
		HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', false, array( 'agreement' => 'x' ));
		$fields                = $this->return_fields();
		$fields['contactless'] = '1';
		$fields['dropped_at']  = '2026-12-05T07:30';

		$issued = HandoverAjax::issue($this->booking, HandoverRecord::RETURN, $fields, array( 'printed' ), 'return-1', false, array());

		$this->assertIsArray($issued);
		$payload = $issued['doc']['payload'];
		$this->assertTrue($payload['contactless']);
		$this->assertSame((new \DateTimeImmutable('2026-12-05 07:30', wp_timezone()))->getTimestamp(), $payload['dropped_at']);
		$this->assertTrue($payload['flags']['contactless_not_electronic']);

		$fields['supersedes'] = $issued['doc']['doc_id'];
		$by_email             = HandoverAjax::issue($this->booking, HandoverRecord::RETURN, $fields, array( 'email' ), 'return-2', false, array());
		$this->assertFalse($by_email['doc']['payload']['flags']['contactless_not_electronic']);
	}
}
