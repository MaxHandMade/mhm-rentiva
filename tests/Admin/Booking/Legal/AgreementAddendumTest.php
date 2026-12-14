<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Legal;

use MHMRentiva\Admin\Booking\Legal\AgreementCopy;
use MHMRentiva\Admin\Booking\Legal\AgreementSeal;
use MHMRentiva\Admin\Booking\Legal\LegalDelivery;
use MHMRentiva\Admin\Booking\Legal\LegalPrintEndpoint;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use WP_UnitTestCase;

/**
 * A booking changed after the renter accepted: the copy carries the text
 * they accepted and, beside it, an addendum listing what changed since.
 *
 * @covers \MHMRentiva\Admin\Booking\Legal\AgreementCopy
 */
final class AgreementAddendumTest extends WP_UnitTestCase
{
	private const TEXT = "# Kira sözleşmesi\n\nAraç temiz teslim edilir.";

	private int $booking;

	private int $vehicle;

	public function setUp(): void
	{
		parent::setUp();
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));
		$this->vehicle = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish', 'post_title' => 'Fiat Egea' ));
		$this->booking = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($this->booking, '_mhmrentiva_vehicle_id', $this->vehicle);
		update_post_meta($this->booking, '_mhmrentiva_customer_email', 'ayse@example.com');
		update_post_meta($this->booking, '_mhmrentiva_start_ts', 1798772400);
		update_post_meta($this->booking, '_mhmrentiva_end_ts', 1798945200);
		update_post_meta($this->booking, '_mhmrentiva_total_price', '2000.00');
		update_post_meta($this->booking, '_mhmrentiva_terms_accepted_at', '2026-12-03 09:50:00');
		update_post_meta($this->booking, '_mhmrentiva_terms_version', hash('sha256', self::TEXT));
		update_post_meta($this->booking, '_mhmrentiva_terms_text', self::TEXT);
		AgreementSeal::seal_online($this->booking);
	}

	public function test_no_change_no_addendum(): void
	{
		$this->assertSame(array(), AgreementCopy::diff_since_acceptance($this->booking, LegalRecord::latest($this->booking, 'rental_agreement')));

		$result = AgreementCopy::issue($this->booking, array( 'printed' ), 'copy-1');

		$this->assertIsArray($result);
		$this->assertNull($result['addendum']);
		$this->assertSame(array(), LegalRecord::all($this->booking, 'agreement_addendum'));
		$this->assertTrue(LegalDelivery::was_delivered($this->booking, $result['agreement']['doc_id']));
	}

	public function test_vehicle_change_after_acceptance_adds_addendum(): void
	{
		$other = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish', 'post_title' => 'Renault Clio' ));
		update_post_meta($this->booking, '_mhmrentiva_vehicle_id', $other);
		update_post_meta($this->booking, '_mhmrentiva_total_price', '2400.00');

		$agreement = LegalRecord::latest($this->booking, 'rental_agreement');
		$changes   = AgreementCopy::diff_since_acceptance($this->booking, $agreement);
		$this->assertSame(array( 'vehicle', 'total' ), array_keys($changes));
		$this->assertSame(array( $this->vehicle, $other ), array( $changes['vehicle']['then_raw'], $changes['vehicle']['now_raw'] ));

		// By e-mail: the message carries the addendum, so it is sealed here.
		$result = AgreementCopy::issue($this->booking, array( 'email' ), 'copy-1');

		$this->assertIsArray($result['addendum']);
		$this->assertSame('agreement_addendum', $result['addendum']['doc_type']);
		$this->assertSame($agreement['doc_id'], $result['addendum']['payload']['base_doc_id']);
		$this->assertEqualsCanonicalizing(array( 'vehicle', 'total' ), array_keys($result['addendum']['payload']['changes']));
		$this->assertTrue(LegalDelivery::was_delivered($this->booking, $agreement['doc_id']));
		$this->assertTrue(LegalDelivery::was_delivered($this->booking, $result['addendum']['doc_id']));

		$again = AgreementCopy::issue($this->booking, array( 'email' ), 'copy-1');
		$later = AgreementCopy::issue($this->booking, array( 'email' ), 'copy-2');
		$this->assertSame($result['addendum']['doc_id'], $again['addendum']['doc_id']);
		$this->assertSame($result['addendum']['doc_id'], $later['addendum']['doc_id'], 'The same changes are one addendum.');
		$this->assertCount(1, LegalRecord::all($this->booking, 'agreement_addendum'));
		$this->assertCount(4, get_post_meta($this->booking, LegalDelivery::META, false), 'copy-1 recorded once, copy-2 once more.');
	}

	/**
	 * A printed copy is confirmed only as it was printed: with changes not
	 * sealed yet, the paper lacks them (its print page said not to hand it
	 * over), so nothing is recorded. After "Save and print" the same
	 * confirmation records the agreement and the addendum.
	 */
	public function test_printed_copy_needs_the_changes_saved_first(): void
	{
		$agreement = LegalRecord::latest($this->booking, 'rental_agreement');
		update_post_meta($this->booking, '_mhmrentiva_end_ts', 1799031600);

		$refused = AgreementCopy::issue($this->booking, array( 'printed' ), 'copy-1');

		$this->assertWPError($refused);
		$this->assertSame('mhmrentiva_addendum_unsaved', $refused->get_error_code());
		$this->assertSame(409, $refused->get_error_data()['status']);
		$this->assertSame(array(), LegalRecord::all($this->booking, 'agreement_addendum'), 'Nothing sealed at confirmation.');
		$this->assertSame(array(), get_post_meta($this->booking, LegalDelivery::META, false), 'Nothing recorded as handed over.');

		$this->assertIsString(LegalPrintEndpoint::process_seal_for($this->booking, array( $agreement['doc_id'] )));
		$result = AgreementCopy::issue($this->booking, array( 'printed' ), 'copy-2');

		$this->assertIsArray($result);
		$this->assertTrue(LegalDelivery::was_delivered($this->booking, $agreement['doc_id']));
		$this->assertTrue(LegalDelivery::was_delivered($this->booking, $result['addendum']['doc_id']));
		$this->assertTrue(AgreementCopy::copy_is_with_renter($this->booking, $agreement));
	}

	/**
	 * The same change is one addendum whatever the date format the second
	 * request renders it in: the addendum is found by the values, not their wording.
	 */
	public function test_same_change_in_another_date_format_is_the_same_addendum(): void
	{
		update_option('date_format', 'd.m.Y');
		update_post_meta($this->booking, '_mhmrentiva_end_ts', 1799031600);
		$first = AgreementCopy::issue($this->booking, array( 'email' ), 'copy-1');

		update_option('date_format', 'F j, Y');
		$second = AgreementCopy::issue($this->booking, array( 'email' ), 'copy-2');

		$this->assertSame($first['addendum']['doc_id'], $second['addendum']['doc_id']);
		$this->assertCount(1, LegalRecord::all($this->booking, 'agreement_addendum'));
		$this->assertSame(1799031600, $first['addendum']['payload']['changes']['dropoff']['now_raw']);
	}

	/**
	 * A repeated request finds what the first one did and seals nothing new,
	 * even when the booking changed in between.
	 */
	public function test_repeated_request_seals_no_new_addendum(): void
	{
		AgreementCopy::issue($this->booking, array( 'printed' ), 'copy-1');
		update_post_meta($this->booking, '_mhmrentiva_total_price', '2600.00');

		$again = AgreementCopy::issue($this->booking, array( 'printed' ), 'copy-1');

		$this->assertNull($again['addendum']);
		$this->assertSame(array(), LegalRecord::all($this->booking, 'agreement_addendum'));
	}

	/**
	 * Print before any copy was given: the page seals nothing; "Save and
	 * print" seals the current changes and the paper carries them. A later
	 * change prints the warning again, and its save prints the later
	 * addendum, not the earlier one.
	 */
	public function test_print_prepares_the_current_addendum(): void
	{
		$agreement = LegalRecord::latest($this->booking, 'rental_agreement');
		update_post_meta($this->booking, '_mhmrentiva_end_ts', 1799031600);

		ob_start();
		LegalPrintEndpoint::render_page($this->booking, $agreement);
		$unsaved = (string) ob_get_clean();
		$this->assertSame(array(), LegalRecord::all($this->booking, 'agreement_addendum'), 'The print page seals nothing.');
		$this->assertStringContainsString('Do not hand over this copy', $unsaved);

		$this->assertIsString(LegalPrintEndpoint::process_seal_for($this->booking, array( $agreement['doc_id'] )));
		ob_start();
		LegalPrintEndpoint::render_page($this->booking, $agreement);
		$first = (string) ob_get_clean();

		$addenda = LegalRecord::all($this->booking, 'agreement_addendum');
		$this->assertCount(1, $addenda);
		$this->assertStringContainsString($addenda[0]['hash'], $first);
		$this->assertSame(array(), get_post_meta($this->booking, LegalDelivery::META, false), 'Printing records no delivery.');

		update_post_meta($this->booking, '_mhmrentiva_total_price', '2600.00');
		ob_start();
		LegalPrintEndpoint::render_page($this->booking, $agreement);
		$stale = (string) ob_get_clean();
		$this->assertStringContainsString('Do not hand over this copy', $stale);
		$this->assertStringNotContainsString($addenda[0]['hash'], $stale, 'The earlier addendum does not describe the booking now.');

		LegalPrintEndpoint::process_seal_for($this->booking, array( $agreement['doc_id'] ));
		ob_start();
		LegalPrintEndpoint::render_page($this->booking, $agreement);
		$second = (string) ob_get_clean();

		$latest = LegalRecord::latest($this->booking, 'agreement_addendum');
		$this->assertSame(2, (int) $latest['version']);
		$this->assertStringContainsString($latest['hash'], $second);
		$this->assertStringNotContainsString($addenda[0]['hash'], $second);
	}

	public function test_print_view_carries_the_addendum(): void
	{
		update_post_meta($this->booking, '_mhmrentiva_end_ts', 1799031600);
		$result = AgreementCopy::issue($this->booking, array( 'email' ), 'copy-1');

		ob_start();
		LegalPrintEndpoint::render_page($this->booking, $result['agreement']);
		$html = (string) ob_get_clean();

		$this->assertStringContainsString('Araç temiz teslim edilir.', $html);
		$this->assertStringContainsString('Changes after acceptance', $html);
		$this->assertStringContainsString($result['addendum']['hash'], $html);
	}
}
