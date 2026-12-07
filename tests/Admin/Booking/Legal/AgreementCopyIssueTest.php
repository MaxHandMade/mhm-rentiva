<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Legal;

use MHMRentiva\Admin\Booking\Legal\AgreementCopy;
use MHMRentiva\Admin\Booking\Legal\AgreementSeal;
use MHMRentiva\Admin\Booking\Legal\LegalClaim;
use MHMRentiva\Admin\Booking\Legal\LegalDelivery;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use MHMRentiva\Admin\Privacy\BookingMatcher;
use WP_UnitTestCase;

/**
 * The agreement copy is claimed under the booking's lock, sent outside it
 * and recorded at the one gate: a repeated request sends once, and an
 * erasure that lands while the e-mail is on its way leaves no address.
 *
 * @covers \MHMRentiva\Admin\Booking\Legal\AgreementCopy::issue
 */
final class AgreementCopyIssueTest extends WP_UnitTestCase
{
	private const TEXT = "# Kira sözleşmesi\n\nAraç temiz teslim edilir.";

	private int $booking;

	private int $sent = 0;

	/** @var callable|null */
	private $on_mail = null;

	public function setUp(): void
	{
		parent::setUp();
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));
		$this->booking = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($this->booking, '_mhmrentiva_customer_email', 'ayse@example.com');
		update_post_meta($this->booking, '_mhmrentiva_customer_name', 'Ayşe Kiracıoğlu');
		update_post_meta($this->booking, '_mhmrentiva_total_price', '4500.00');
		add_filter('pre_wp_mail', function () {
			++$this->sent;
			if (null !== $this->on_mail) {
				( $this->on_mail )();
			}
			return true;
		}, 10, 0);
	}

	public function tearDown(): void
	{
		remove_all_filters('pre_wp_mail');
		parent::tearDown();
	}

	private function accept(): array
	{
		update_post_meta($this->booking, '_mhmrentiva_terms_accepted_at', '2026-12-03 09:50:00');
		update_post_meta($this->booking, '_mhmrentiva_terms_version', hash('sha256', self::TEXT));
		update_post_meta($this->booking, '_mhmrentiva_terms_text', self::TEXT);

		return AgreementSeal::seal_online($this->booking);
	}

	public function test_replay_sends_once(): void
	{
		$this->accept();
		$second        = null;
		$this->on_mail = function () use (&$second): void {
			$this->on_mail = null;
			// The same request again while the first is still sending.
			$second = AgreementCopy::issue($this->booking, array( 'email' ), 'copy-1');
		};

		$first = AgreementCopy::issue($this->booking, array( 'email' ), 'copy-1');
		$third = AgreementCopy::issue($this->booking, array( 'email' ), 'copy-1');

		$this->assertWPError($second);
		$this->assertSame('mhmrentiva_request_in_progress', $second->get_error_code());
		$this->assertSame(409, $second->get_error_data()['status']);
		$this->assertIsArray($first);
		$this->assertIsArray($third);
		$this->assertSame($first['deliveries'][0]['at'], $third['deliveries'][0]['at'], 'the third call returns what the first did');
		$this->assertSame(1, $this->sent);
		$this->assertFalse(LegalClaim::has_live($this->booking));
	}

	public function test_stale_claim_sends_again(): void
	{
		$this->accept();
		add_post_meta($this->booking, LegalClaim::META, wp_json_encode(array( 'key' => 'copy:copy-1', 'at' => time() - LegalClaim::LIVE_SECONDS - 1 )));

		$result = AgreementCopy::issue($this->booking, array( 'email' ), 'copy-1');

		$this->assertIsArray($result);
		$this->assertSame(1, $this->sent);
		$this->assertTrue($result['recorded']);
	}

	public function test_addendum_sealed_in_the_claim_phase_and_found_on_replay(): void
	{
		$this->accept();
		update_post_meta($this->booking, '_mhmrentiva_total_price', '5100.00');
		$sealed_before_send = null;
		$this->on_mail      = function () use (&$sealed_before_send): void {
			$sealed_before_send = count(LegalRecord::all($this->booking, AgreementCopy::ADDENDUM_TYPE));
		};

		$first = AgreementCopy::issue($this->booking, array( 'email' ), 'copy-1');
		$again = AgreementCopy::issue($this->booking, array( 'email' ), 'copy-1');

		$this->assertSame(1, $sealed_before_send);
		$this->assertNotNull($first['addendum']);
		$this->assertSame($first['addendum']['doc_id'], $again['addendum']['doc_id']);
		$this->assertCount(1, LegalRecord::all($this->booking, AgreementCopy::ADDENDUM_TYPE));
		$this->assertSame(1, $this->sent);
	}

	public function test_erasure_between_send_and_record_keeps_no_address(): void
	{
		$this->accept();
		$this->on_mail = function (): void {
			// What the erasure leaves: the mark, and no contact details.
			update_post_meta($this->booking, BookingMatcher::ERASED_KEY, gmdate('c'));
			update_post_meta($this->booking, '_mhmrentiva_customer_email', 'deleted@site.invalid');
			update_post_meta($this->booking, '_mhmrentiva_customer_name', '[deleted]');
		};

		$result = AgreementCopy::issue($this->booking, array( 'email' ), 'copy-1');

		$this->assertIsArray($result);
		$this->assertFalse($result['recorded']);
		$this->assertSame(array(), LegalDelivery::all($this->booking));
		// The sealed agreement itself names its renter (what the erasure does
		// with sealed documents is its own rule); no delivery row does.
		$meta = get_post_meta($this->booking);
		unset($meta[ LegalRecord::META ]);
		$this->assertStringNotContainsString('ayse@example.com', (string) wp_json_encode($meta));
		$this->assertFalse(LegalClaim::has_live($this->booking));
	}

	public function test_erased_booking_issues_nothing(): void
	{
		$this->accept();
		update_post_meta($this->booking, BookingMatcher::ERASED_KEY, gmdate('c'));

		$result = AgreementCopy::issue($this->booking, array( 'email' ), 'copy-1');

		$this->assertWPError($result);
		$this->assertSame('mhmrentiva_booking_erased', $result->get_error_code());
		$this->assertSame(0, $this->sent);
	}
}
