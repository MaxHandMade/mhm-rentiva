<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Legal;

use MHMRentiva\Admin\Booking\Handover\HandoverAjax;
use MHMRentiva\Admin\Booking\Handover\HandoverMetaBox;
use MHMRentiva\Admin\Booking\Handover\HandoverRecord;
use MHMRentiva\Admin\Booking\Legal\AgreementSeal;
use MHMRentiva\Admin\Booking\Legal\DocumentsMetaBox;
use MHMRentiva\Admin\Booking\Legal\ErasedBooking;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use MHMRentiva\Admin\Privacy\BookingMatcher;
use MHMRentiva\Tests\Support\HandoverFixtures;
use WP_Ajax_UnitTestCase;

/**
 * An erased booking's document boxes show what was issued and no action,
 * and every document entry point refuses it.
 *
 * @covers \MHMRentiva\Admin\Booking\Legal\DocumentsMetaBox
 * @covers \MHMRentiva\Admin\Booking\Handover\HandoverMetaBox
 * @covers \MHMRentiva\Admin\Booking\Handover\HandoverAjax
 */
final class ErasedBoxesTest extends WP_Ajax_UnitTestCase
{
	use HandoverFixtures;

	/** @var string */
	protected $_last_response;

	public function setUp(): void
	{
		parent::setUp();
		DocumentsMetaBox::register();
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));
		$this->make_booking();
		// The accepted text is kept on the booking, so the box would offer "Seal".
		update_post_meta($this->booking, '_mhmrentiva_terms_accepted_at', '2026-12-03 09:50:00');
		update_post_meta($this->booking, '_mhmrentiva_terms_version', hash('sha256', self::agreement_text()));
		update_post_meta($this->booking, '_mhmrentiva_terms_text', self::agreement_text());
		update_post_meta($this->booking, BookingMatcher::ERASED_KEY, gmdate('c'));
	}

	public function test_boxes_show_no_actions_on_an_erased_booking(): void
	{
		$documents = DocumentsMetaBox::render_html($this->booking);
		$handover  = HandoverMetaBox::render_html($this->booking);

		$this->assertStringNotContainsString('data-mhm-legal-seal', $documents);
		$this->assertStringNotContainsString('data-mhm-legal-copy', $documents);
		$this->assertStringContainsString(esc_html(ErasedBooking::notice()), $documents);
		$this->assertStringNotContainsString('data-mhm-handover-issue', $handover);
		$this->assertStringContainsString(esc_html(ErasedBooking::notice()), $handover);
	}

	public function test_a_booking_that_is_not_erased_keeps_its_actions(): void
	{
		delete_post_meta($this->booking, BookingMatcher::ERASED_KEY);

		$this->assertStringContainsString('data-mhm-legal-seal', DocumentsMetaBox::render_html($this->booking));
		$this->assertStringContainsString('data-mhm-handover-issue', HandoverMetaBox::render_html($this->booking));
	}

	public function test_ajax_seal_refuses_an_erased_booking(): void
	{
		$_POST['booking_id'] = $this->booking;
		$_POST['nonce']      = wp_create_nonce(DocumentsMetaBox::NONCE);
		$_REQUEST['nonce']   = $_POST['nonce'];

		try {
			$this->_handleAjax('mhmrentiva_legal_agreement_seal');
		} catch (\WPAjaxDieContinueException $e) {
			// wp_send_json_*() always dies.
		}

		$response = json_decode($this->_last_response, true);
		$this->assertFalse($response['success']);
		$this->assertSame(ErasedBooking::notice(), $response['data']['message']);
		$this->assertSame(array(), LegalRecord::all($this->booking, AgreementSeal::DOC_TYPE));
		$this->assertSame('', get_post_meta($this->booking, AgreementSeal::FAILED_META, true), 'a refusal is not a sealing failure');
	}

	public function test_handover_issue_and_mark_printed_refuse_an_erased_booking(): void
	{
		$issued = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'printed' ), 'pickup-1', false, array( 'agreement' => 'x' ));
		$this->assertWPError($issued);
		$this->assertSame('mhmrentiva_booking_erased', $issued->get_error_code());

		$printed = HandoverAjax::mark_printed($this->booking, array( 'any' ));
		$this->assertWPError($printed);
		$this->assertSame('mhmrentiva_booking_erased', $printed->get_error_code());
	}
}
