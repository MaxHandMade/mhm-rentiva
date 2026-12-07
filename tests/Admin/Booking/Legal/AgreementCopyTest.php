<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Legal;

use MHMRentiva\Admin\Booking\Legal\AgreementCopy;
use MHMRentiva\Admin\Booking\Legal\AgreementSeal;
use MHMRentiva\Admin\Booking\Legal\DocumentsMetaBox;
use MHMRentiva\Admin\Booking\Legal\LegalDelivery;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use WP_Error;
use WP_UnitTestCase;

/**
 * Giving the renter their copy of the agreement: by e-mail or on paper,
 * once per request, and only when there is an accepted text to give.
 *
 * @covers \MHMRentiva\Admin\Booking\Legal\AgreementCopy
 * @covers \MHMRentiva\Admin\Booking\Legal\DocumentsMetaBox
 */
final class AgreementCopyTest extends WP_UnitTestCase
{
	private const TEXT = "# Kira sözleşmesi\n\nAraç **temiz** teslim edilir.";

	private int $booking;

	/** @var array<int, array> */
	private array $logged = array();

	public function setUp(): void
	{
		parent::setUp();
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));
		$this->booking = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($this->booking, '_mhmrentiva_customer_email', 'ayse@example.com');
		update_post_meta($this->booking, '_mhmrentiva_customer_name', 'Ayşe Kiracıoğlu');
		add_action('mhmrentiva_email_sent', function (string $key, string $to, bool $ok, string $subject, array $context): void {
			$this->logged[] = compact('key', 'to', 'ok', 'subject', 'context');
		}, 10, 5);
		reset_phpmailer_instance();
	}

	public function tearDown(): void
	{
		remove_all_actions('mhmrentiva_email_sent');
		delete_option('mhmrentiva_settings');
		reset_phpmailer_instance();
		parent::tearDown();
	}

	private function accept(): array
	{
		update_post_meta($this->booking, '_mhmrentiva_terms_accepted_at', '2026-12-03 09:50:00');
		update_post_meta($this->booking, '_mhmrentiva_terms_version', hash('sha256', self::TEXT));
		update_post_meta($this->booking, '_mhmrentiva_terms_text', self::TEXT);

		return AgreementSeal::seal_online($this->booking);
	}

	public function test_copy_button_disabled_without_acceptance(): void
	{
		$reason = AgreementCopy::unavailable_reason($this->booking);
		$this->assertStringContainsString('no agreement acceptance', $reason);

		$result = AgreementCopy::issue($this->booking, array( 'email' ), 'copy-1');
		$this->assertInstanceOf(WP_Error::class, $result);

		$html = DocumentsMetaBox::render_html($this->booking);
		$this->assertStringContainsString($reason, $html);
		$this->assertMatchesRegularExpression('/<button[^>]*data-mhm-legal-copy[^>]*disabled/', $html);
	}

	public function test_email_copy_carries_the_text_and_is_recorded_once(): void
	{
		$doc = $this->accept();

		$result = AgreementCopy::issue($this->booking, array( 'email' ), 'copy-1');
		AgreementCopy::issue($this->booking, array( 'email' ), 'copy-1');

		$this->assertIsArray($result);
		$this->assertCount(1, $this->logged, 'A repeated request sends nothing.');
		$this->assertSame(AgreementCopy::TEMPLATE, $this->logged[0]['key']);
		$this->assertSame(array( 'legal_doc', 'doc_id', 'hash12', 'booking_id' ), array_keys($this->logged[0]['context']));
		$body = (string) tests_retrieve_phpmailer_instance()->get_sent()->body;
		$this->assertStringContainsString('<strong>temiz</strong>', $body, 'The accepted text, formatted.');
		$this->assertStringContainsString(LegalRecord::short_hash($doc), $body);

		$rows = LegalDelivery::for_doc($this->booking, $doc['doc_id']);
		$this->assertCount(1, $rows);
		$this->assertSame('email', $rows[0]['method']);
		$this->assertTrue($rows[0]['mail_ok']);
		$this->assertTrue(LegalDelivery::was_delivered($this->booking, $doc['doc_id']));
	}

	public function test_booking_without_an_address_cannot_be_emailed(): void
	{
		$this->accept();
		delete_post_meta($this->booking, '_mhmrentiva_customer_email');

		$result = AgreementCopy::issue($this->booking, array( 'email' ), 'copy-1');

		$this->assertInstanceOf(WP_Error::class, $result);
		$this->assertSame('mhmrentiva_agreement_no_email', $result->get_error_code());
		$this->assertTrue(AgreementCopy::issue($this->booking, array( 'printed' ), 'copy-2')['agreement']['doc_id'] !== '');
	}

	public function test_ensure_delivered_or_reason(): void
	{
		$missing = AgreementCopy::ensure_delivered_or_reason($this->booking, '  ', array( 'printed' ), 'h-1');
		$this->assertInstanceOf(WP_Error::class, $missing);
		$this->assertSame('mhmrentiva_agreement_reason_required', $missing->get_error_code());
		$this->assertTrue(AgreementCopy::ensure_delivered_or_reason($this->booking, 'Signed on paper at the office.', array( 'printed' ), 'h-1'));

		$doc = $this->accept();
		$this->assertTrue(AgreementCopy::ensure_delivered_or_reason($this->booking, null, array( 'printed' ), 'h-2'));
		$this->assertTrue(LegalDelivery::was_delivered($this->booking, $doc['doc_id']));

		$before = count(get_post_meta($this->booking, LegalDelivery::META, false));
		$this->assertTrue(AgreementCopy::ensure_delivered_or_reason($this->booking, null, array( 'printed' ), 'h-3'));
		$this->assertCount($before, get_post_meta($this->booking, LegalDelivery::META, false), 'Already with the renter: nothing new.');
	}

	public function test_box_lists_the_agreement_and_its_delivery(): void
	{
		$doc  = $this->accept();
		$html = DocumentsMetaBox::render_html($this->booking);
		$this->assertStringContainsString('Rental agreement', $html);
		$this->assertStringContainsString(LegalRecord::short_hash($doc), $html);
		$this->assertStringContainsString('Copy not given', $html);
		$this->assertStringContainsString('Vehicle handover record', $html);

		AgreementCopy::issue($this->booking, array( 'printed' ), 'copy-1');
		$this->assertStringContainsString('Handed over on paper', DocumentsMetaBox::render_html($this->booking));
	}

	public function test_box_offers_to_seal_an_accepted_text_left_unsealed(): void
	{
		update_post_meta($this->booking, '_mhmrentiva_terms_accepted_at', '2026-12-03 09:50:00');
		update_post_meta($this->booking, '_mhmrentiva_terms_version', hash('sha256', self::TEXT));
		update_post_meta($this->booking, '_mhmrentiva_terms_text', self::TEXT);
		update_post_meta($this->booking, AgreementSeal::FAILED_META, array( 'at' => time(), 'code' => 'mhmrentiva_booking_busy' ));

		$html = DocumentsMetaBox::render_html($this->booking);

		$this->assertStringContainsString('could not be sealed', $html);
		$this->assertStringContainsString('data-mhm-legal-seal', $html);
	}
}
