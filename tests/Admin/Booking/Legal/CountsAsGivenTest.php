<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Legal;

use MHMRentiva\Admin\Booking\Handover\HandoverAjax;
use MHMRentiva\Admin\Booking\Handover\HandoverRecord;
use MHMRentiva\Admin\Booking\Legal\LegalDelivery;
use MHMRentiva\Admin\Booking\Meta\BookingMeta;
use MHMRentiva\Tests\Support\HandoverFixtures;
use WP_UnitTestCase;

/**
 * A copy sent only to the test address counts as given while test mode is
 * on, and stops counting once it is off: the renter then gets the real one.
 *
 * @covers \MHMRentiva\Admin\Booking\Legal\LegalDelivery::counts_as_given
 */
final class CountsAsGivenTest extends WP_UnitTestCase
{
	use HandoverFixtures;

	/** @var array<int, array{to:string,subject:string}> */
	private array $mails = array();

	public function setUp(): void
	{
		parent::setUp();
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));
		$this->make_booking();
		add_filter('pre_wp_mail', function ($short, array $atts) {
			$this->mails[] = array(
				'to'      => is_array($atts['to']) ? implode(',', $atts['to']) : (string) $atts['to'],
				'subject' => (string) $atts['subject'],
			);
			return true;
		}, 10, 2);
	}

	public function tearDown(): void
	{
		remove_all_filters('pre_wp_mail');
		delete_option('mhmrentiva_settings');
		parent::tearDown();
	}

	private function test_mode(bool $on): void
	{
		if ($on) {
			update_option('mhmrentiva_settings', array(
				'mhmrentiva_email_test_mode'    => '1',
				'mhmrentiva_email_test_address' => 'sandbox@example.com',
			));
		} else {
			delete_option('mhmrentiva_settings');
		}
	}

	private function to_renter(): int
	{
		return count(array_filter($this->mails, static fn (array $m): bool => 'sophie@example.com' === $m['to']));
	}

	public function test_printed_counts(): void
	{
		$this->assertTrue(LegalDelivery::counts_as_given(array( 'method' => 'printed' )));
	}

	public function test_delivered_to_renter_counts(): void
	{
		$this->assertTrue(LegalDelivery::counts_as_given(array( 'method' => 'email', 'mail_ok' => true, 'delivered_to_renter' => true )));
	}

	public function test_test_mode_row_counts_only_while_test_mode_is_on(): void
	{
		$row = array( 'method' => 'email', 'mail_ok' => true, 'test_mode' => true, 'delivered_to_renter' => false );

		$this->test_mode(true);
		$this->assertTrue(LegalDelivery::counts_as_given($row));

		$this->test_mode(false);
		$this->assertFalse(LegalDelivery::counts_as_given($row));
	}

	public function test_failed_mail_never_counts(): void
	{
		$this->test_mode(true);

		$this->assertFalse(LegalDelivery::counts_as_given(array( 'method' => 'email', 'mail_ok' => false, 'test_mode' => true )));
		$this->assertFalse(LegalDelivery::counts_as_given(array( 'method' => 'email', 'mail_ok' => null, 'test_mode' => true )));
	}

	public function test_test_mode_copy_stops_counting_when_test_mode_is_off(): void
	{
		$agreement = $this->accept_agreement();
		$this->test_mode(true);
		$first = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', false, array());
		$this->assertIsArray($first);
		$this->assertSame(0, $this->to_renter(), 'test mode: nothing reached the renter');

		$this->test_mode(false);
		$fields               = $this->pickup_fields();
		$fields['supersedes'] = $first['doc']['doc_id'];
		$fields['notes']      = 'Kilometre düzeltildi.';
		$fixed                = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $fields, array( 'email' ), 'pickup-2', false, array());

		$this->assertIsArray($fixed);
		$this->assertSame(2, $this->to_renter(), 'the agreement copy and the corrected record reach the renter');
		$this->assertTrue(LegalDelivery::was_delivered($this->booking, $agreement['doc_id']));
	}

	public function test_a_repeated_request_sends_the_real_copy_once_test_mode_is_off(): void
	{
		$agreement = $this->accept_agreement();
		$this->test_mode(true);
		HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', false, array());

		$this->test_mode(false);
		$again = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, array(), array( 'email' ), 'pickup-1', false, array());

		$this->assertIsArray($again);
		$this->assertTrue(LegalDelivery::was_delivered($this->booking, $agreement['doc_id']), 'the agreement copy reached the renter');
		$this->assertSame(2, $this->to_renter());
	}

	public function test_a_copy_that_reached_the_renter_is_not_sent_again(): void
	{
		$this->accept_agreement();
		$first = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', false, array());
		$this->assertSame(2, $this->to_renter());

		$fields               = $this->pickup_fields();
		$fields['supersedes'] = $first['doc']['doc_id'];
		$fields['notes']      = 'Kilometre düzeltildi.';
		HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $fields, array( 'email' ), 'pickup-2', false, array());

		$this->assertSame(3, $this->to_renter(), 'only the corrected record, no second agreement copy');
	}

	public function test_a_handover_in_test_mode_leaves_a_history_note(): void
	{
		$this->accept_agreement();
		$this->test_mode(true);
		HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', false, array());

		$notes = wp_json_encode(BookingMeta::history_sorted($this->booking));
		$this->assertStringContainsString('The handover was made in test mode; the agreement copy did not reach the renter.', (string) $notes);
	}

	public function test_a_handover_with_the_copy_delivered_leaves_no_test_mode_note(): void
	{
		$this->accept_agreement();
		HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', false, array());

		$notes = wp_json_encode(BookingMeta::history_sorted($this->booking));
		$this->assertStringNotContainsString('made in test mode', (string) $notes);
	}
}
