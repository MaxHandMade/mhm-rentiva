<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Handover;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Handover\HandoverAjax;
use MHMRentiva\Admin\Booking\Handover\HandoverRecord;
use MHMRentiva\Admin\Booking\Helpers\BookingMutex;
use MHMRentiva\Tests\Support\HandoverFixtures;
use WP_UnitTestCase;

/**
 * The record is sealed under the booking's lock; the e-mail goes after the
 * lock is released, so a listener on the sent mail that takes the lock
 * itself (closing a remaining payment, say) is not refused.
 *
 * @covers \MHMRentiva\Admin\Booking\Handover\HandoverAjax
 */
final class HandoverLockBoundaryTest extends WP_UnitTestCase
{
	use HandoverFixtures;

	/** @var array<int, array{subject:string,held:bool}> */
	private array $mails = array();

	public function setUp(): void
	{
		parent::setUp();
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));
		$this->make_booking();
		$this->accept_agreement();
		add_filter('pre_wp_mail', function ($short, array $atts) {
			// What a listener that closes a remaining payment does: take the lock.
			BookingMutex::run($this->booking, static fn () => null, 0);
			$this->mails[] = array(
				'subject' => (string) $atts['subject'],
				'held'    => BookingMutex::isHeld($this->booking),
			);
			return true;
		}, 10, 2);
	}

	public function tearDown(): void
	{
		remove_all_filters('pre_wp_mail');
		parent::tearDown();
	}

	public function test_mail_runs_after_lock_release(): void
	{
		$issued = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', false, array());

		$this->assertIsArray($issued);
		$this->assertNotEmpty($this->mails);
		foreach ($this->mails as $mail) {
			$this->assertFalse($mail['held'], 'sent under the lock: ' . $mail['subject']);
		}
		$this->assertTrue($issued['deliveries'][0]['mail_ok']);
	}

	public function test_record_sends_no_mail_under_the_lock(): void
	{
		$held = array();
		add_action('added_post_meta', function ($mid, $object_id, $key) use (&$held): void {
			if (\MHMRentiva\Admin\Booking\Legal\LegalDelivery::META === $key) {
				$held[] = BookingMutex::isHeld((int) $object_id);
			}
		}, 10, 3);

		$issued = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', false, array());
		remove_all_actions('added_post_meta');

		$this->assertIsArray($issued);
		$this->assertNotEmpty($held);
		$this->assertSame(array_fill(0, count($held), true), $held, 'every delivery row is written under the lock');
		foreach ($this->mails as $mail) {
			$this->assertFalse($mail['held'], 'sent under the lock: ' . $mail['subject']);
		}
	}

	public function test_set_status_listeners_do_not_deadlock(): void
	{
		$statuses = array();
		add_action('mhmrentiva_booking_status_changed', function (int $id, string $from, string $to) use (&$statuses): void {
			$statuses[] = array( $from, $to, BookingMutex::isHeld($id) );
		}, 10, 3);

		$issued = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', true, array());

		$this->assertIsArray($issued);
		$this->assertSame(Status::IN_PROGRESS, Status::get($this->booking));
		// The status changes under the lock; its listeners run there and the
		// lock is re-entrant for them.
		$this->assertSame(array( array( Status::CONFIRMED, Status::IN_PROGRESS, true ) ), $statuses);
		$this->assertFalse(BookingMutex::isHeld($this->booking));
		$this->assertTrue($issued['deliveries'][0]['mail_ok']);
	}

	public function test_pending_booking_does_not_change_status(): void
	{
		update_post_meta($this->booking, '_mhmrentiva_status', Status::PENDING);

		$issued = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', true, array());

		$this->assertIsArray($issued);
		$this->assertSame(Status::PENDING, Status::get($this->booking));
	}

	public function test_return_can_complete_the_booking(): void
	{
		HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', true, array());

		$issued = HandoverAjax::issue($this->booking, HandoverRecord::RETURN, $this->return_fields(), array( 'email' ), 'return-1', true, array());

		$this->assertIsArray($issued);
		$this->assertSame(Status::COMPLETED, Status::get($this->booking));
	}
}
