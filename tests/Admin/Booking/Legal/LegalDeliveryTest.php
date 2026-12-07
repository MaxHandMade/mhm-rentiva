<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Legal;

use MHMRentiva\Admin\Booking\Legal\LegalDelivery;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use WP_UnitTestCase;

/**
 * Deliveries are rows of their own; an e-mail counts as delivered only when
 * it reached the renter's own address; the e-mail log gets a small context.
 *
 * @covers \MHMRentiva\Admin\Booking\Legal\LegalDelivery
 */
final class LegalDeliveryTest extends WP_UnitTestCase
{
	private const TEMPLATE = 'legal_test_doc';

	private int $booking;

	/** @var array<int, array> */
	private array $logged = array();

	public function setUp(): void
	{
		parent::setUp();
		$this->booking = self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($this->booking, '_mhmrentiva_customer_email', 'kiraci@example.com');
		update_post_meta($this->booking, '_mhmrentiva_customer_first_name', 'Ayşe');
		update_post_meta($this->booking, '_mhmrentiva_customer_last_name', 'Kiracıoğlu');
		update_post_meta($this->booking, '_mhmrentiva_customer_phone', '+90 555 111 22 33');

		add_filter('mhmrentiva_email_registry', static function (array $registry): array {
			$registry[ self::TEMPLATE ] = array(
				'subject' => 'Your document for booking #{{booking.id}}',
				'file'    => 'legal-test-doc',
			);
			return $registry;
		});
		add_filter('mhmrentiva_email_template_dirs', static fn (array $dirs): array => array_merge($dirs, array( dirname(__DIR__, 3) . '/fixtures/legal-emails' )));
		add_action('mhmrentiva_email_sent', function (string $key, string $to, bool $ok, string $subject, array $context): void {
			$this->logged[] = compact('key', 'to', 'ok', 'subject', 'context');
		}, 10, 5);
		reset_phpmailer_instance();
	}

	public function tearDown(): void
	{
		remove_all_filters('mhmrentiva_email_registry');
		remove_all_filters('mhmrentiva_email_template_dirs');
		remove_all_actions('mhmrentiva_email_sent');
		delete_option('mhmrentiva_settings');
		reset_phpmailer_instance();
		parent::tearDown();
	}

	private function seal(): array
	{
		return LegalRecord::seal($this->booking, 'handover_pickup', array( 'renter' => array( 'name' => 'Ayşe Kiracıoğlu' ), 'km' => 1200 ), 'req-' . wp_generate_uuid4());
	}

	public function test_delivery_rows_are_separate_meta(): void
	{
		$doc = $this->seal();
		$row = get_post_meta($this->booking, LegalRecord::META, false);

		$this->assertTrue(LegalDelivery::record($this->booking, $doc['doc_id'], array( 'method' => 'email', 'to' => 'kiraci@example.com', 'delivered_to_renter' => true, 'mail_ok' => true )));
		$this->assertTrue(LegalDelivery::record($this->booking, $doc['doc_id'], array( 'method' => 'printed', 'handed_by' => 7 )));

		$this->assertSame($row, get_post_meta($this->booking, LegalRecord::META, false), 'The sealed row did not change.');
		$this->assertTrue(LegalRecord::verify(LegalRecord::find($this->booking, $doc['doc_id'])));
		$this->assertCount(2, get_post_meta($this->booking, LegalDelivery::META, false));

		$deliveries = LegalDelivery::for_doc($this->booking, $doc['doc_id']);
		$this->assertSame(array( 'email', 'printed' ), array_column($deliveries, 'method'));
		$this->assertSame($doc['doc_id'], $deliveries[0]['doc_id']);
		$this->assertSame(7, $deliveries[1]['handed_by']);
		$this->assertTrue(LegalDelivery::was_delivered($this->booking, $doc['doc_id']));
	}

	public function test_delivery_of_a_foreign_doc_is_refused(): void
	{
		$other   = self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		$foreign = LegalRecord::seal($other, 'handover_pickup', array( 'km' => 1 ), 'req-x');

		$result = LegalDelivery::record($this->booking, $foreign['doc_id'], array( 'method' => 'printed' ));

		$this->assertWPError($result);
		$this->assertSame(404, $result->get_error_data()['status']);
		$this->assertSame(array(), get_post_meta($this->booking, LegalDelivery::META, false));
	}

	public function test_unknown_method_is_refused(): void
	{
		$doc = $this->seal();

		$this->assertWPError(LegalDelivery::record($this->booking, $doc['doc_id'], array( 'method' => 'fax' )));
	}

	public function test_email_to_the_renter_is_delivered(): void
	{
		$doc = $this->seal();

		$row = LegalDelivery::send_email($this->booking, $doc, self::TEMPLATE);

		$this->assertTrue($row['mail_ok']);
		$this->assertFalse($row['test_mode']);
		$this->assertSame('kiraci@example.com', $row['to']);
		$this->assertTrue($row['delivered_to_renter']);

		$mail = tests_retrieve_phpmailer_instance()->get_sent();
		$this->assertSame('kiraci@example.com', $mail->to[0][0]);
		$this->assertStringContainsString(LegalRecord::short_hash($doc), $mail->body);
		$this->assertStringNotContainsString($doc['hash'], $mail->body, 'The e-mail carries the short hash only.');

		$this->assertTrue(LegalDelivery::record($this->booking, $doc['doc_id'], $row));
		$this->assertTrue(LegalDelivery::was_delivered($this->booking, $doc['doc_id']));
	}

	public function test_test_mode_is_not_delivered(): void
	{
		update_option('mhmrentiva_settings', array(
			'mhmrentiva_email_test_mode'    => '1',
			'mhmrentiva_email_test_address' => 'sandbox@example.com',
		));
		$doc = $this->seal();

		$row = LegalDelivery::send_email($this->booking, $doc, self::TEMPLATE);

		$this->assertTrue($row['mail_ok']);
		$this->assertTrue($row['test_mode']);
		$this->assertSame('sandbox@example.com', $row['to']);
		$this->assertFalse($row['delivered_to_renter']);

		LegalDelivery::record($this->booking, $doc['doc_id'], $row);
		$this->assertFalse(LegalDelivery::was_delivered($this->booking, $doc['doc_id']));

		// The e-mail log's context names the document, not the renter.
		$this->assertCount(1, $this->logged);
		$context = $this->logged[0]['context'];
		$this->assertSame(array( 'legal_doc', 'doc_id', 'hash12', 'booking_id' ), array_keys($context));
		$encoded = (string) wp_json_encode($context);
		foreach (array( 'Ayşe', 'Kiracıoğlu', '555 111', 'kiraci@example.com' ) as $personal) {
			$this->assertStringNotContainsString($personal, $encoded);
		}
	}

	public function test_no_email_on_the_booking_sends_nothing(): void
	{
		delete_post_meta($this->booking, '_mhmrentiva_customer_email');
		$doc = $this->seal();

		$row = LegalDelivery::send_email($this->booking, $doc, self::TEMPLATE);

		$this->assertFalse($row['mail_ok']);
		$this->assertNull($row['to']);
		$this->assertFalse($row['delivered_to_renter']);
		$this->assertSame(array(), $this->logged);
	}
}
