<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Handover;

use MHMRentiva\Admin\Booking\Handover\HandoverAjax;
use MHMRentiva\Admin\Booking\Handover\HandoverRecord;
use MHMRentiva\Admin\Booking\Legal\LegalDelivery;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use MHMRentiva\Tests\Support\HandoverFixtures;
use WP_UnitTestCase;

/**
 * What another request sealed between this request's first read and its
 * lock is seen inside the lock: the same request gets its first record back,
 * a different one is refused.
 *
 * The validation filter runs after the first read and before the lock, the
 * place where a second request would land.
 *
 * @covers \MHMRentiva\Admin\Booking\Handover\HandoverAjax
 */
final class HandoverSealRaceTest extends WP_UnitTestCase
{
	use HandoverFixtures;

	private int $sent = 0;

	public function setUp(): void
	{
		parent::setUp();
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));
		$this->make_booking();
		add_filter('pre_wp_mail', function () {
			++$this->sent;
			return true;
		}, 10, 0);
	}

	public function tearDown(): void
	{
		remove_all_filters('pre_wp_mail');
		remove_all_filters('mhmrentiva_handover_validate');
		parent::tearDown();
	}

	/**
	 * Once, on the first validation: run $meanwhile as another request.
	 */
	private function meanwhile(callable $meanwhile): void
	{
		$done = false;
		add_filter('mhmrentiva_handover_validate', static function ($errors) use (&$done, $meanwhile) {
			if (! $done) {
				$done = true;
				$meanwhile();
			}
			return $errors;
		});
	}

	public function test_same_key_twice_returns_the_first_record(): void
	{
		$inner = null;
		$this->meanwhile(function () use (&$inner): void {
			// A double click: the same request key, seconds apart.
			$inner = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', false, array( 'agreement' => 'x' ));
		});
		$fields          = $this->pickup_fields();
		$fields['notes'] = 'Bir dakika sonra yazıldı.';

		$outer = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $fields, array( 'email' ), 'pickup-1', false, array( 'agreement' => 'x' ));

		$this->assertIsArray($inner);
		$this->assertIsArray($outer, 'the second click is not an error');
		$this->assertSame($inner['doc']['doc_id'], $outer['doc']['doc_id']);
		$this->assertCount(1, LegalRecord::all($this->booking, HandoverRecord::PICKUP));
		$this->assertSame(1, $this->sent);
	}

	public function test_record_sealed_meanwhile_is_refused_inside_the_lock(): void
	{
		$this->meanwhile(function (): void {
			LegalRecord::seal($this->booking, HandoverRecord::PICKUP, array( 'other' => 'window' ), 'pickup-other');
		});

		$result = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', false, array( 'agreement' => 'x' ));

		$this->assertWPError($result);
		$this->assertSame('mhmrentiva_handover_exists', $result->get_error_code());
		$this->assertSame(409, $result->get_error_data()['status']);
		$this->assertCount(1, LegalRecord::all($this->booking, HandoverRecord::PICKUP));
		$this->assertSame(0, $this->sent);
	}

	public function test_correction_of_a_version_corrected_meanwhile_is_refused(): void
	{
		$first = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'printed' ), 'pickup-1', false, array( 'agreement' => 'x' ));
		$this->meanwhile(function () use ($first): void {
			LegalRecord::seal($this->booking, HandoverRecord::PICKUP, array( 'other' => 'window' ), 'pickup-other', $first['doc']['doc_id']);
		});
		$fields               = $this->pickup_fields();
		$fields['supersedes'] = $first['doc']['doc_id'];

		$result = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $fields, array( 'printed' ), 'pickup-2', false, array());

		$this->assertWPError($result);
		$this->assertSame('mhmrentiva_handover_stale', $result->get_error_code());
		$this->assertCount(2, LegalRecord::all($this->booking, HandoverRecord::PICKUP));
	}

	public function test_stale_pickup_ref_on_return_is_refused(): void
	{
		$first = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'printed' ), 'pickup-1', false, array( 'agreement' => 'x' ));
		HandoverAjax::mark_printed($this->booking, array( $first['doc']['doc_id'] ));
		$this->meanwhile(function () use ($first): void {
			// The handover record is corrected and the correction handed over.
			$fixed = LegalRecord::seal($this->booking, HandoverRecord::PICKUP, array( 'other' => 'window' ), 'pickup-other', $first['doc']['doc_id']);
			LegalDelivery::record($this->booking, $fixed['doc_id'], array( 'method' => 'printed', 'handed_by' => 1, 'delivered_to_renter' => true ));
		});

		$result = HandoverAjax::issue($this->booking, HandoverRecord::RETURN, $this->return_fields(), array( 'printed' ), 'return-1', false, array());

		$this->assertWPError($result);
		$this->assertSame('mhmrentiva_handover_pickup_changed', $result->get_error_code());
		$this->assertSame('The handover record changed. Reload the page.', $result->get_error_message());
		$this->assertSame(array(), LegalRecord::all($this->booking, HandoverRecord::RETURN));
	}
}
