<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Handover;

use MHMRentiva\Admin\Booking\Handover\HandoverAjax;
use MHMRentiva\Admin\Booking\Handover\HandoverRecord;
use MHMRentiva\Admin\Booking\Legal\LegalDelivery;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use MHMRentiva\Tests\Support\HandoverFixtures;
use WP_Error;
use WP_UnitTestCase;

/**
 * Corrections, repeated sends and the order of the steps: what a second
 * version keeps from the first, when an e-mail may go again, and that
 * nothing reaches the renter before the record's details are complete.
 *
 * @covers \MHMRentiva\Admin\Booking\Handover\HandoverAjax
 */
final class HandoverCorrectionTest extends WP_UnitTestCase
{
	use HandoverFixtures;

	/** @var array<int, string> */
	private array $mails = array();

	public function setUp(): void
	{
		parent::setUp();
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));
		$this->make_booking();
		add_filter('pre_wp_mail', function ($short, array $atts) {
			$this->mails[] = (string) $atts['subject'];
			return true;
		}, 10, 2);
	}

	public function tearDown(): void
	{
		remove_all_filters('pre_wp_mail');
		remove_all_filters('mhmrentiva_handover_validate');
		delete_option('mhmrentiva_settings');
		parent::tearDown();
	}

	public function test_return_correction_without_a_delivered_pickup_keeps_its_reason(): void
	{
		$first = HandoverAjax::issue($this->booking, HandoverRecord::RETURN, $this->return_fields(), array( 'email' ), 'return-1', false, array( 'no_pickup_doc' => 'Handed over before this version.' ));
		$this->assertIsArray($first);

		$fields               = $this->return_fields();
		$fields['supersedes'] = $first['doc']['doc_id'];
		$second               = HandoverAjax::issue($this->booking, HandoverRecord::RETURN, $fields, array( 'email' ), 'return-2', false, array());

		$this->assertIsArray($second, $second instanceof WP_Error ? $second->get_error_code() : '');
		$this->assertSame(2, $second['doc']['version']);
		$this->assertSame('Handed over before this version.', $second['doc']['payload']['flags']['no_pickup_doc_reason']);
	}

	public function test_pickup_correction_keeps_the_agreement_reason(): void
	{
		$first = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', false, array( 'agreement' => 'Signed on paper at the desk.' ));

		$fields               = $this->pickup_fields();
		$fields['supersedes'] = $first['doc']['doc_id'];
		$second               = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $fields, array( 'email' ), 'pickup-2', false, array());

		$this->assertIsArray($second, $second instanceof WP_Error ? $second->get_error_code() : '');
		$this->assertSame('Signed on paper at the desk.', $second['doc']['payload']['flags']['missing_agreement_reason']);
	}

	public function test_pickup_correction_gives_the_agreement_the_renter_does_not_have(): void
	{
		$agreement = $this->accept_agreement();
		$first     = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'printed' ), 'pickup-1', false, array());
		$this->assertFalse(LegalDelivery::was_delivered($this->booking, $agreement['doc_id']), 'printed, never confirmed');

		$fields               = $this->pickup_fields();
		$fields['supersedes'] = $first['doc']['doc_id'];
		$second               = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $fields, array( 'email' ), 'pickup-2', false, array());

		$this->assertIsArray($second);
		$this->assertTrue(LegalDelivery::was_delivered($this->booking, $agreement['doc_id']));
	}

	public function test_a_test_mode_send_can_go_to_the_renter_once_test_mode_is_off(): void
	{
		update_option('mhmrentiva_settings', array(
			'mhmrentiva_email_test_mode'    => '1',
			'mhmrentiva_email_test_address' => 'sandbox@example.com',
		));
		$first = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', false, array( 'agreement' => 'x' ));
		HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, array(), array( 'email' ), 'pickup-1', false, array());
		$this->assertCount(1, $this->mails, 'not again while test mode is on');

		delete_option('mhmrentiva_settings');
		$again = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, array(), array( 'email' ), 'pickup-1', false, array());

		$this->assertCount(2, $this->mails);
		$this->assertTrue(LegalDelivery::was_delivered($this->booking, $first['doc']['doc_id']));
		$this->assertTrue($again['deliveries'][0]['delivered_to_renter']);
	}

	public function test_an_email_another_request_is_sending_is_not_sent_twice(): void
	{
		$first = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'printed' ), 'pickup-1', false, array( 'agreement' => 'x' ));
		// Another request's live claim on this record's e-mail.
		add_post_meta($this->booking, \MHMRentiva\Admin\Booking\Legal\LegalClaim::META, wp_json_encode(array( 'key' => 'mail:' . $first['doc']['doc_id'], 'at' => time() )));

		$waiting = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, array(), array( 'email' ), 'pickup-1', false, array());

		$this->assertSame(array(), $this->mails);
		$this->assertTrue($waiting['email_waiting'], 'the screen does not say it was sent');
	}

	public function test_confirming_a_corrected_version_is_refused(): void
	{
		$first                = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'printed' ), 'pickup-1', false, array( 'agreement' => 'x' ));
		$fields               = $this->pickup_fields();
		$fields['supersedes'] = $first['doc']['doc_id'];
		HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $fields, array( 'printed' ), 'pickup-2', false, array());

		$stale = HandoverAjax::mark_printed($this->booking, array( $first['doc']['doc_id'] ));

		$this->assertInstanceOf(WP_Error::class, $stale);
		$this->assertSame('mhmrentiva_handover_stale', $stale->get_error_code());
		$this->assertSame(array(), LegalDelivery::all($this->booking));
	}

	public function test_nothing_reaches_the_renter_before_the_details_are_complete(): void
	{
		$this->accept_agreement();
		add_filter('mhmrentiva_handover_validate', static function (WP_Error $errors): WP_Error {
			$errors->add('odometer', 'Odometer reading');
			return $errors;
		});

		$refused = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', false, array());

		$this->assertSame('mhmrentiva_handover_fields_missing', $refused->get_error_code());
		$this->assertSame(array(), $this->mails, 'the agreement copy did not go out');
		$this->assertSame(array(), LegalDelivery::all($this->booking));
	}

	public function test_a_failed_agreement_email_is_tried_again_on_retry(): void
	{
		$agreement = $this->accept_agreement();
		add_filter('pre_wp_mail', '__return_false', 20);
		$failed = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', false, array());
		$this->assertSame('mhmrentiva_agreement_not_delivered', $failed->get_error_code());

		remove_filter('pre_wp_mail', '__return_false', 20);
		$issued = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', false, array());

		$this->assertIsArray($issued, $issued instanceof WP_Error ? $issued->get_error_code() : '');
		$this->assertTrue(LegalDelivery::was_delivered($this->booking, $agreement['doc_id']));
		$this->assertTrue(LegalDelivery::was_delivered($this->booking, $issued['doc']['doc_id']));
	}

	public function test_sending_a_printed_record_by_email_sends_the_agreement_first(): void
	{
		$agreement = $this->accept_agreement();
		$printed   = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'printed' ), 'pickup-1', false, array());
		$this->assertFalse(LegalDelivery::was_delivered($this->booking, $agreement['doc_id']));

		// The box's "Send by e-mail" on the sealed record: its own key, no fields.
		$sent = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, array(), array( 'email' ), $printed['doc']['request_key'], false, array());

		$this->assertIsArray($sent);
		$this->assertTrue(LegalDelivery::was_delivered($this->booking, $agreement['doc_id']));
		$this->assertTrue(LegalDelivery::was_delivered($this->booking, $printed['doc']['doc_id']));
		$this->assertCount(2, $this->mails, 'agreement, then record');
	}

	public function test_lists_are_capped(): void
	{
		$fields            = $this->pickup_fields();
		$fields['damages'] = array_fill(0, 80, array( 'area' => 'Kapı', 'note' => 'çizik' ));

		$payload = HandoverRecord::build_payload($this->booking, HandoverRecord::PICKUP, $fields);

		$this->assertCount(50, $payload['damages']);
		$this->assertSame(array(), LegalRecord::all($this->booking));
	}
}
