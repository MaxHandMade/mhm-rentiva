<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Legal;

use MHMRentiva\Admin\Booking\Legal\AgreementCopy;
use MHMRentiva\Admin\Booking\Legal\AgreementSeal;
use MHMRentiva\Admin\Booking\Legal\LegalDelivery;
use MHMRentiva\Admin\Booking\Legal\LegalLock;
use MHMRentiva\Admin\Booking\Legal\LegalPrintEndpoint;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use WP_UnitTestCase;

/**
 * The print page reads; it never seals. Changes after acceptance that are
 * not sealed yet print as a warning, with a nonce-checked POST that seals
 * them and comes back to the print page.
 *
 * @covers \MHMRentiva\Admin\Booking\Legal\LegalPrintEndpoint
 * @covers \MHMRentiva\Admin\Booking\Legal\LegalLock
 */
final class LegalPrintSealTest extends WP_UnitTestCase
{
	private const TEXT = "# Kira sözleşmesi\n\nAraç temiz teslim edilir.";

	private int $booking;

	private array $agreement;

	public function setUp(): void
	{
		parent::setUp();
		update_option('mhmrentiva_settings', array( 'mhmrentiva_legal_retention_years' => 5 ));
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));
		$vehicle       = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish', 'post_title' => 'Fiat Egea' ));
		$this->booking = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($this->booking, '_mhmrentiva_vehicle_id', $vehicle);
		update_post_meta($this->booking, '_mhmrentiva_customer_email', 'ayse@example.com');
		update_post_meta($this->booking, '_mhmrentiva_start_ts', 1798772400);
		update_post_meta($this->booking, '_mhmrentiva_end_ts', 1798945200);
		update_post_meta($this->booking, '_mhmrentiva_total_price', '2000.00');
		update_post_meta($this->booking, '_mhmrentiva_status', 'completed');
		update_post_meta($this->booking, '_mhmrentiva_payment_status', 'paid');
		update_post_meta($this->booking, '_mhmrentiva_terms_accepted_at', '2026-12-03 09:50:00');
		update_post_meta($this->booking, '_mhmrentiva_terms_version', hash('sha256', self::TEXT));
		update_post_meta($this->booking, '_mhmrentiva_terms_text', self::TEXT);
		AgreementSeal::seal_online($this->booking);
		$this->agreement = LegalRecord::latest($this->booking, AgreementSeal::DOC_TYPE);
	}

	public function tearDown(): void
	{
		$_POST    = array();
		$_REQUEST = array();
		unset($_SERVER['REQUEST_METHOD']);
		parent::tearDown();
	}

	private function page(array $docs): string
	{
		ob_start();
		LegalPrintEndpoint::render_package($this->booking, $docs);

		return (string) ob_get_clean();
	}

	/**
	 * Run the POST handler; the status it stopped with (302 for the redirect).
	 */
	private function submit(string $doc_ids, ?string $nonce = null, string $method = 'POST'): int
	{
		$_POST    = array(
			'booking'  => (string) $this->booking,
			'doc'      => $doc_ids,
			'_wpnonce' => $nonce ?? wp_create_nonce(LegalPrintEndpoint::seal_nonce_action($this->booking)),
		);
		$_REQUEST = $_POST;
		$_SERVER['REQUEST_METHOD'] = $method;

		try {
			LegalPrintEndpoint::process_seal();
		} catch (\WPDieException $e) {
			return (int) $e->getCode();
		}

		return 302;
	}

	/**
	 * The lock's stored state: what a GET must leave as it was.
	 *
	 * @return array<string, mixed>
	 */
	private function lock_state(): array
	{
		wp_cache_delete($this->booking, 'post_meta');

		return array(
			'docs'    => count(LegalRecord::all($this->booking)),
			'retain'  => get_post_meta($this->booking, LegalLock::RETAIN_META, true),
			'started' => get_post_meta($this->booking, LegalLock::STARTED_META, true),
			'unlock'  => get_post_meta($this->booking, LegalLock::UNLOCK_META, false),
		);
	}

	public function test_get_seals_nothing_and_keeps_a_lifted_lock_lifted(): void
	{
		LegalLock::lift($this->booking, get_current_user_id(), 'Court order');
		update_post_meta($this->booking, '_mhmrentiva_end_ts', 1799031600);
		$before = $this->lock_state();

		$first  = $this->page(array( $this->agreement ));
		$second = $this->page(array( $this->agreement ));

		$this->assertSame($before, $this->lock_state(), 'Two GETs write nothing: no addendum, no lock date.');
		$this->assertSame(array(), LegalRecord::all($this->booking, AgreementCopy::ADDENDUM_TYPE));
		$this->assertFalse(LegalLock::is_locked($this->booking), 'The lifted lock stays lifted.');
		$this->assertSame($first, $second);
		$this->assertStringContainsString('Do not hand over this copy', $first);
		$this->assertStringNotContainsString('Changes after acceptance', $first, 'An unsealed addendum does not print as a document.');
		$this->assertStringContainsString('name="action" value="' . LegalPrintEndpoint::SEAL_ACTION . '"', $first);
		$this->assertStringContainsString('method="post"', $first);
		$this->assertStringContainsString('brings back the retention lock', $first, 'The button says what saving does to a lifted lock.');
	}

	/**
	 * A booking not under the lock yet: opening the page starts nothing (no
	 * start date, no retention date), even though it reads the lock.
	 */
	public function test_get_starts_no_lock_on_a_booking_not_yet_under_it(): void
	{
		update_post_meta($this->booking, '_mhmrentiva_status', 'pending');
		update_post_meta($this->booking, '_mhmrentiva_payment_status', 'pending');
		delete_post_meta($this->booking, LegalLock::STARTED_META);
		delete_post_meta($this->booking, LegalLock::RETAIN_META);
		update_post_meta($this->booking, '_mhmrentiva_end_ts', 1799031600);
		$before = $this->lock_state();
		$this->assertSame('', $before['started']);

		$this->page(array( $this->agreement ));
		$this->page(array( $this->agreement ));

		$this->assertSame($before, $this->lock_state());
	}

	public function test_no_lock_warning_once_the_lock_is_back(): void
	{
		LegalLock::lift($this->booking, get_current_user_id(), 'Court order');
		// A document sealed after the lift brings the lock back.
		LegalRecord::seal($this->booking, 'handover_return', array( 'note' => 'x' ), 'req-relock');
		$this->assertTrue(LegalLock::is_locked($this->booking));
		update_post_meta($this->booking, '_mhmrentiva_end_ts', 1799031600);

		$page = $this->page(array( $this->agreement ));

		$this->assertStringContainsString('Do not hand over this copy', $page);
		$this->assertStringNotContainsString('brings back the retention lock', $page, 'No stale warning on a booking locked again.');
	}

	public function test_no_changes_prints_the_agreement_alone(): void
	{
		$page = $this->page(array( $this->agreement ));

		$this->assertStringContainsString('Araç temiz teslim edilir.', $page);
		$this->assertStringNotContainsString('Do not hand over this copy', $page);
		$this->assertStringNotContainsString(LegalPrintEndpoint::SEAL_ACTION, $page);
	}

	public function test_sealed_addendum_prints_without_a_new_seal(): void
	{
		update_post_meta($this->booking, '_mhmrentiva_end_ts', 1799031600);
		$addendum = AgreementCopy::addendum($this->booking, $this->agreement);
		$before   = $this->lock_state();

		$page = $this->page(array( $this->agreement ));

		$this->assertSame($before, $this->lock_state());
		$this->assertStringContainsString($addendum['hash'], $page);
		$this->assertStringNotContainsString('Do not hand over this copy', $page);

		$listed = $this->page(array( $this->agreement, $addendum ));
		$this->assertSame(1, substr_count($listed, $addendum['hash']), 'A package that lists the addendum prints it once, in its place.');
	}

	/**
	 * A package that lists an earlier addendum still warns when the booking
	 * changed again: that addendum does not describe the booking now.
	 */
	public function test_an_earlier_addendum_in_the_package_does_not_hide_new_changes(): void
	{
		update_post_meta($this->booking, '_mhmrentiva_end_ts', 1799031600);
		$earlier = AgreementCopy::addendum($this->booking, $this->agreement);
		update_post_meta($this->booking, '_mhmrentiva_total_price', '2600.00');

		$page = $this->page(array( $this->agreement, $earlier ));

		$this->assertStringContainsString('Do not hand over this copy', $page);
		$this->assertSame(1, substr_count($page, $earlier['hash']), 'The earlier addendum prints once, in its place.');
		$this->assertCount(1, LegalRecord::all($this->booking, AgreementCopy::ADDENDUM_TYPE), 'Nothing sealed.');
	}

	public function test_post_without_a_valid_nonce_is_refused(): void
	{
		update_post_meta($this->booking, '_mhmrentiva_end_ts', 1799031600);
		$before = $this->lock_state();

		$this->assertSame(405, $this->submit($this->agreement['doc_id'], null, 'GET'), 'Opening the link seals nothing.');
		$this->assertSame(403, $this->submit($this->agreement['doc_id'], 'wrong'));
		$print_nonce = wp_create_nonce(LegalPrintEndpoint::nonce_action($this->booking));
		$this->assertSame(403, $this->submit($this->agreement['doc_id'], $print_nonce), 'The print link\'s nonce does not seal.');

		wp_set_current_user(self::factory()->user->create(array( 'role' => 'subscriber' )));
		$this->assertSame(403, $this->submit($this->agreement['doc_id']), 'A subscriber with a valid nonce is refused.');

		$this->assertSame($before, $this->lock_state());
	}

	public function test_post_seals_once_and_returns_to_the_print_page(): void
	{
		update_post_meta($this->booking, '_mhmrentiva_end_ts', 1799031600);

		$url = LegalPrintEndpoint::process_seal_for($this->booking, array( $this->agreement['doc_id'] ));
		$this->assertIsString($url);
		$this->assertStringContainsString('action=' . LegalPrintEndpoint::ACTION, $url);
		$this->assertStringContainsString('doc=' . $this->agreement['doc_id'], $url);
		$this->assertStringNotContainsString('&amp;', $url, 'A redirect target, not HTML.');

		$addenda = LegalRecord::all($this->booking, AgreementCopy::ADDENDUM_TYPE);
		$this->assertCount(1, $addenda);
		$this->assertSame(array(), get_post_meta($this->booking, LegalDelivery::META, false), 'Sealing for print records no delivery.');

		LegalPrintEndpoint::process_seal_for($this->booking, array( $this->agreement['doc_id'] ));
		$this->assertCount(1, LegalRecord::all($this->booking, AgreementCopy::ADDENDUM_TYPE), 'The same changes are one addendum.');

		$page = $this->page(array( $this->agreement ));
		$this->assertStringContainsString($addenda[0]['hash'], $page);
		$this->assertStringContainsString('Changes after acceptance', $page);
	}

	public function test_post_refuses_a_document_of_another_booking(): void
	{
		$other   = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		$foreign = LegalRecord::seal($other, 'handover_pickup', array( 'note' => 'başka' ), 'req-o');

		$result = LegalPrintEndpoint::process_seal_for($this->booking, array( $foreign['doc_id'] ));

		$this->assertWPError($result);
		$this->assertSame(404, $result->get_error_data()['status']);
	}

	public function test_post_on_a_trashed_booking_seals_nothing(): void
	{
		update_post_meta($this->booking, '_mhmrentiva_end_ts', 1799031600);
		LegalLock::lift($this->booking, get_current_user_id(), 'Clean-up');
		wp_trash_post($this->booking);
		$this->assertSame('trash', get_post_status($this->booking));

		$result = LegalPrintEndpoint::process_seal_for($this->booking, array( $this->agreement['doc_id'] ));

		$this->assertWPError($result);
		$this->assertSame('mhmrentiva_booking_trashed', $result->get_error_code());
		$this->assertSame(array(), LegalRecord::all($this->booking, AgreementCopy::ADDENDUM_TYPE));
	}
}
