<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Handover;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Handover\HandoverAjax;
use MHMRentiva\Admin\Booking\Handover\HandoverRecord;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use MHMRentiva\Tests\Support\HandoverFixtures;
use WP_Error;
use WP_UnitTestCase;

/**
 * A return record follows a handover record the renter received; without
 * one it is opened only with a written reason. Cancelled and refunded
 * bookings get neither.
 *
 * @covers \MHMRentiva\Admin\Booking\Handover\HandoverAjax
 */
final class HandoverReturnPreconditionTest extends WP_UnitTestCase
{
	use HandoverFixtures;

	public function setUp(): void
	{
		parent::setUp();
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));
		$this->make_booking(Status::IN_PROGRESS);
		add_filter('pre_wp_mail', '__return_true');
	}

	public function tearDown(): void
	{
		remove_all_filters('pre_wp_mail');
		parent::tearDown();
	}

	public function test_return_needs_delivered_pickup_or_reason(): void
	{
		$refused = HandoverAjax::issue($this->booking, HandoverRecord::RETURN, $this->return_fields(), array( 'email' ), 'return-1', false, array());
		$this->assertInstanceOf(WP_Error::class, $refused);
		$this->assertSame('mhmrentiva_handover_no_pickup', $refused->get_error_code());

		// A handover record that was printed but not confirmed as handed over
		// is not one the renter received.
		$printed = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'printed' ), 'pickup-1', false, array( 'agreement' => 'x' ));
		$this->assertIsArray($printed);
		$still = HandoverAjax::issue($this->booking, HandoverRecord::RETURN, $this->return_fields(), array( 'email' ), 'return-2', false, array());
		$this->assertSame('mhmrentiva_handover_no_pickup', $still->get_error_code());

		$reasoned = HandoverAjax::issue($this->booking, HandoverRecord::RETURN, $this->return_fields(), array( 'email' ), 'return-3', false, array( 'no_pickup_doc' => 'Handed over before this version.' ));
		$this->assertIsArray($reasoned);
		$this->assertSame('Handed over before this version.', $reasoned['doc']['payload']['flags']['no_pickup_doc_reason']);
		$this->assertNull($reasoned['doc']['payload']['pickup_ref']);
	}

	public function test_return_after_a_delivered_pickup_needs_no_reason(): void
	{
		HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', false, array( 'agreement' => 'x' ));

		$issued = HandoverAjax::issue($this->booking, HandoverRecord::RETURN, $this->return_fields(), array( 'email' ), 'return-1', false, array());

		$this->assertIsArray($issued);
		$this->assertNull($issued['doc']['payload']['flags']['no_pickup_doc_reason']);
	}

	public function test_pickup_without_agreement_needs_a_reason(): void
	{
		$refused = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', false, array());

		$this->assertInstanceOf(WP_Error::class, $refused);
		$this->assertSame('mhmrentiva_agreement_reason_required', $refused->get_error_code());
		$this->assertSame(array(), LegalRecord::all($this->booking));
	}

	public function test_cancelled_booking_refuses(): void
	{
		foreach (array( Status::CANCELLED, Status::REFUNDED ) as $status) {
			update_post_meta($this->booking, '_mhmrentiva_status', $status);

			$pickup = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-' . $status, false, array( 'agreement' => 'x' ));
			$return = HandoverAjax::issue($this->booking, HandoverRecord::RETURN, $this->return_fields(), array( 'email' ), 'return-' . $status, false, array( 'no_pickup_doc' => 'x' ));

			$this->assertSame('mhmrentiva_handover_booking_closed', $pickup->get_error_code());
			$this->assertSame('mhmrentiva_handover_booking_closed', $return->get_error_code());
		}
		$this->assertSame(array(), LegalRecord::all($this->booking));
	}

	public function test_status_change_under_the_lock_is_seen(): void
	{
		// The booking is cancelled by another request after this one read it,
		// before it took the lock.
		add_filter('mhmrentiva_booking_lock_wait', function (int $seconds) {
			update_post_meta($this->booking, '_mhmrentiva_status', Status::CANCELLED);
			return $seconds;
		});

		$refused = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', false, array( 'agreement' => 'x' ));

		remove_all_filters('mhmrentiva_booking_lock_wait');
		$this->assertInstanceOf(WP_Error::class, $refused);
		$this->assertSame('mhmrentiva_handover_booking_closed', $refused->get_error_code());
		$this->assertSame(array(), LegalRecord::all($this->booking, HandoverRecord::PICKUP));
	}
}
