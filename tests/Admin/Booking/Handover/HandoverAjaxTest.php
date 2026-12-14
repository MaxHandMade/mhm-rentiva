<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Handover;

use MHMRentiva\Admin\Booking\Handover\HandoverAjax;
use MHMRentiva\Admin\Booking\Handover\HandoverRecord;
use MHMRentiva\Admin\Booking\Legal\AgreementCopy;
use MHMRentiva\Admin\Booking\Legal\AgreementSeal;
use MHMRentiva\Admin\Booking\Legal\DocumentsMetaBox;
use MHMRentiva\Admin\Booking\Legal\LegalDelivery;
use MHMRentiva\Admin\Booking\Legal\LegalPrintEndpoint;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use MHMRentiva\Tests\Support\HandoverFixtures;
use WP_Ajax_UnitTestCase;
use WP_Error;

/**
 * The two endpoints of the handover box: issuing a record, and confirming
 * that a printed package was handed to the renter.
 *
 * @covers \MHMRentiva\Admin\Booking\Handover\HandoverAjax
 */
final class HandoverAjaxTest extends WP_Ajax_UnitTestCase
{
	use HandoverFixtures;

	/** @var string */
	protected $_last_response;

	private int $admin;

	public function setUp(): void
	{
		parent::setUp();
		HandoverAjax::register();
		$this->admin = (int) self::factory()->user->create(array( 'role' => 'administrator' ));
		wp_set_current_user($this->admin);
		$this->make_booking();
		add_filter('pre_wp_mail', '__return_true');
	}

	public function tearDown(): void
	{
		remove_all_filters('pre_wp_mail');
		delete_option('mhmrentiva_settings');
		parent::tearDown();
	}

	/**
	 * @param array<string, mixed> $post
	 * @return array<string, mixed>
	 */
	private function call(string $action, array $post): array
	{
		$this->_last_response = '';
		$_POST                = array_merge(array( 'action' => $action, 'nonce' => wp_create_nonce(DocumentsMetaBox::NONCE) ), $post);
		try {
			$this->_handleAjax($action);
		} catch (\WPAjaxDieContinueException $e) {
			// wp_send_json_*() ends the request.
		}

		return (array) json_decode($this->_last_response, true);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function issue_request(string $key, array $methods, array $reasons = array( 'agreement' => 'Paper copy.' )): array
	{
		return $this->call(
			'mhmrentiva_handover_issue',
			array(
				'booking_id'  => $this->booking,
				'type'        => HandoverRecord::PICKUP,
				'fields'      => wp_json_encode($this->pickup_fields()),
				'request_key' => $key,
				'methods'     => $methods,
				'set_status'  => '0',
				'reasons'     => $reasons,
			)
		);
	}

	public function test_guard_requires_edit_post(): void
	{
		wp_set_current_user((int) self::factory()->user->create(array( 'role' => 'subscriber' )));

		$response = $this->issue_request('pickup-1', array( 'email' ));

		$this->assertFalse($response['success']);
		$this->assertSame(array(), LegalRecord::all($this->booking));
	}

	/**
	 * The "Add new" screen holds an auto-draft: a record sealed there would
	 * lock a draft WordPress could then never clean up. The boxes ask to save
	 * first and the endpoints refuse.
	 */
	public function test_unsaved_booking_is_refused_and_the_boxes_ask_to_save_first(): void
	{
		wp_update_post(array( 'ID' => $this->booking, 'post_status' => 'auto-draft' ));

		$response = $this->issue_request('pickup-1', array( 'email' ));

		$this->assertFalse($response['success']);
		$this->assertStringContainsString('Save the booking first', (string) ( $response['data']['message'] ?? '' ));
		$this->assertSame(array(), LegalRecord::all($this->booking));

		$ho = \MHMRentiva\Admin\Booking\Handover\HandoverMetaBox::render_html($this->booking);
		$this->assertStringContainsString('Save the booking first', $ho);
		$this->assertStringNotContainsString('data-mhm-handover-form', $ho);
		$this->assertStringContainsString('Save the booking first', DocumentsMetaBox::render_html($this->booking));
	}

	public function test_issue_over_ajax_seals_and_sends(): void
	{
		$response = $this->issue_request('pickup-1', array( 'email' ));

		$this->assertTrue($response['success'], (string) wp_json_encode($response));
		$doc = LegalRecord::latest($this->booking, HandoverRecord::PICKUP);
		$this->assertSame($doc['doc_id'], $response['data']['doc_id']);
		$this->assertTrue(LegalDelivery::was_delivered($this->booking, $doc['doc_id']));
		$this->assertStringContainsString('mhm-handover', $response['data']['html']);
	}

	public function test_missing_fields_answer_lists_them(): void
	{
		add_filter('mhmrentiva_handover_validate', static function (WP_Error $errors): WP_Error {
			$errors->add('tax_id', 'Business tax number');
			return $errors;
		});

		$response = $this->issue_request('pickup-1', array( 'email' ));

		remove_all_filters('mhmrentiva_handover_validate');
		$this->assertFalse($response['success']);
		$this->assertSame('mhmrentiva_handover_fields_missing', $response['data']['code']);
		$this->assertSame(array( 'Business tax number' ), $response['data']['missing']);
	}

	public function test_email_absent_offers_print_only(): void
	{
		delete_post_meta($this->booking, '_mhmrentiva_customer_email');

		$by_email = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', false, array( 'agreement' => 'x' ));
		$this->assertInstanceOf(WP_Error::class, $by_email);
		$this->assertSame('mhmrentiva_handover_no_email', $by_email->get_error_code());

		$printed = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'printed' ), 'pickup-2', false, array( 'agreement' => 'x' ));
		$this->assertIsArray($printed);
		$this->assertSame(array( $printed['doc']['doc_id'] ), $printed['print_doc_ids']);
		$this->assertStringContainsString('mhmrentiva_legal_print', $printed['print_url']);
		// Printing is not handing over: nothing is delivered until staff confirm it.
		$this->assertFalse(LegalDelivery::was_delivered($this->booking, $printed['doc']['doc_id']));
	}

	public function test_printed_package_carries_the_agreement_and_one_confirmation_marks_all(): void
	{
		$agreement = $this->accept_agreement();
		update_post_meta($this->booking, '_mhmrentiva_total_price', '4800.00');

		$printed = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'printed' ), 'pickup-1', false, array());
		$this->assertIsArray($printed, $printed instanceof WP_Error ? $printed->get_error_message() : '');
		$addendum = LegalRecord::latest($this->booking, AgreementCopy::ADDENDUM_TYPE);
		$this->assertNotNull($addendum);
		$this->assertSame(array( $agreement['doc_id'], $addendum['doc_id'], $printed['doc']['doc_id'] ), $printed['print_doc_ids']);
		$this->assertFalse(LegalDelivery::was_delivered($this->booking, $agreement['doc_id']));

		$response = $this->call(
			'mhmrentiva_handover_mark_printed',
			array(
				'booking_id' => $this->booking,
				'doc_ids'    => $printed['print_doc_ids'],
			)
		);

		$this->assertTrue($response['success'], (string) wp_json_encode($response));
		foreach ($printed['print_doc_ids'] as $doc_id) {
			$this->assertTrue(LegalDelivery::was_delivered($this->booking, $doc_id));
			$rows = LegalDelivery::for_doc($this->booking, $doc_id);
			$this->assertSame($this->admin, end($rows)['handed_by']);
		}
		$this->assertTrue(AgreementCopy::copy_is_with_renter($this->booking, $agreement));
		$this->assertNotSame('', get_post_meta($this->booking, '_mhmrentiva_handover_pickup_delivered_at', true));
	}

	/**
	 * The booking changed after the package was printed: the paper does not
	 * hold the current changes, so the confirmation records nothing and asks
	 * for the copy with the changes ("Save and print"), which it then marks.
	 */
	public function test_confirming_after_the_booking_changed_asks_for_the_current_copy(): void
	{
		$agreement = $this->accept_agreement();
		$printed   = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'printed' ), 'pickup-1', false, array());
		$this->assertSame(array( $agreement['doc_id'], $printed['doc']['doc_id'] ), $printed['print_doc_ids']);

		// The booking changes after the package was printed.
		update_post_meta($this->booking, '_mhmrentiva_total_price', '4800.00');
		$refused = HandoverAjax::mark_printed($this->booking, $printed['print_doc_ids']);

		$this->assertInstanceOf(WP_Error::class, $refused);
		$this->assertSame('mhmrentiva_addendum_unsaved', $refused->get_error_code());
		$this->assertSame(409, $refused->get_error_data()['status']);
		$this->assertNull(LegalRecord::latest($this->booking, AgreementCopy::ADDENDUM_TYPE), 'nothing sealed at confirmation');
		$this->assertSame(array(), LegalDelivery::all($this->booking), 'nothing recorded as handed over');

		// "Save and print" on the print page, then the same confirmation.
		$this->assertIsString(LegalPrintEndpoint::process_seal_for($this->booking, array( $agreement['doc_id'], $printed['doc']['doc_id'] )));
		$this->assertTrue(HandoverAjax::mark_printed($this->booking, $printed['print_doc_ids']));
		$this->assertTrue(AgreementCopy::copy_is_with_renter($this->booking, $agreement), 'the agreement and the current changes are with the renter');
		$this->assertTrue(LegalDelivery::was_delivered($this->booking, $printed['doc']['doc_id']));
	}

	/**
	 * The handover box draws its package without sealing (its Print link
	 * opens a page that only warns): confirming that package before "Save
	 * and print" records nothing.
	 */
	public function test_box_package_with_unsaved_changes_is_not_marked(): void
	{
		$agreement = $this->accept_agreement();
		update_post_meta($this->booking, '_mhmrentiva_end_ts', 1796551200);
		$sealed = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-2', false, array());
		$this->assertIsArray($sealed);
		// A change after the issue: the box draws its package without
		// sealing the new list of changes.
		update_post_meta($this->booking, '_mhmrentiva_total_price', '5100.00');
		$package = HandoverAjax::print_package($this->booking, $sealed['doc'], false);
		$this->assertContains($agreement['doc_id'], $package);

		$result = HandoverAjax::mark_printed($this->booking, $package);

		$this->assertInstanceOf(WP_Error::class, $result);
		$this->assertSame('mhmrentiva_addendum_unsaved', $result->get_error_code());
		$printed_rows = array_filter(LegalDelivery::all($this->booking), static fn (array $row): bool => 'printed' === $row['method']);
		$this->assertSame(array(), $printed_rows, 'No printed copy is recorded as handed over.');
	}

	public function test_mark_printed_on_foreign_doc_is_404(): void
	{
		$own   = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'printed' ), 'pickup-1', false, array( 'agreement' => 'x' ));
		$mine  = $this->booking;
		$this->make_booking();
		$other = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'printed' ), 'pickup-1', false, array( 'agreement' => 'x' ));

		$result = HandoverAjax::mark_printed($mine, array( $own['doc']['doc_id'], $other['doc']['doc_id'] ));

		$this->assertInstanceOf(WP_Error::class, $result);
		$this->assertSame(404, $result->get_error_data()['status']);
		$this->assertSame(array(), LegalDelivery::all($mine));
		$this->assertSame(array(), LegalDelivery::all($this->booking));
	}

	public function test_pickup_refused_when_agreement_step_errors(): void
	{
		$this->accept_agreement();
		add_filter('pre_wp_mail', '__return_false', 20);

		$result = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', false, array());

		$this->assertInstanceOf(WP_Error::class, $result);
		$this->assertSame('mhmrentiva_agreement_not_delivered', $result->get_error_code());
		$this->assertSame(array(), LegalRecord::all($this->booking, HandoverRecord::PICKUP));
	}

	public function test_test_mode_badge_says_not_delivered(): void
	{
		update_option('mhmrentiva_settings', array(
			'mhmrentiva_email_test_mode'    => '1',
			'mhmrentiva_email_test_address' => 'sandbox@example.com',
		));

		$issued = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', false, array( 'agreement' => 'x' ));

		$this->assertIsArray($issued);
		$this->assertFalse(LegalDelivery::was_delivered($this->booking, $issued['doc']['doc_id']));
		$this->assertSame('', get_post_meta($this->booking, '_mhmrentiva_handover_pickup_delivered_at', true));
		$this->assertSame('Sent in test mode — it did not reach the renter', $issued['badge']);
	}

	public function test_the_agreement_is_not_given_again_when_the_renter_has_it(): void
	{
		$agreement = $this->accept_agreement();
		AgreementCopy::issue($this->booking, array( 'email' ), 'box:copy-1');
		$before = count(LegalDelivery::for_doc($this->booking, $agreement['doc_id']));

		HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', false, array());

		$this->assertCount($before, LegalDelivery::for_doc($this->booking, $agreement['doc_id']));
		$this->assertSame(AgreementSeal::DOC_TYPE, $agreement['doc_type']);
	}
}
