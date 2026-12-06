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
 * A double click, or the same request from two tabs, gives one record.
 *
 * @covers \MHMRentiva\Admin\Booking\Handover\HandoverAjax
 */
final class HandoverIdempotencyTest extends WP_UnitTestCase
{
	use HandoverFixtures;

	/** @var array<int, string> */
	private array $mails = array();

	public function setUp(): void
	{
		parent::setUp();
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));
		$this->make_booking();
		$this->accept_agreement();
		add_filter('pre_wp_mail', function ($short, array $atts) {
			$this->mails[] = (string) $atts['subject'];
			return true;
		}, 10, 2);
	}

	public function tearDown(): void
	{
		remove_all_filters('pre_wp_mail');
		parent::tearDown();
	}

	public function test_double_submit_returns_same_version(): void
	{
		$first  = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'tab-1', false, array());
		$second = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'tab-1', false, array());

		$this->assertIsArray($first);
		$this->assertIsArray($second);
		$this->assertSame($first['doc']['doc_id'], $second['doc']['doc_id']);
		$this->assertCount(1, LegalRecord::all($this->booking, HandoverRecord::PICKUP));
		$this->assertCount(1, LegalDelivery::for_doc($this->booking, $first['doc']['doc_id']));
		// The agreement copy and the handover record: two mails, not four.
		$this->assertCount(2, $this->mails);
	}

	public function test_the_same_key_with_other_details_still_returns_the_sealed_record(): void
	{
		$first  = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'tab-1', false, array());
		$fields = $this->pickup_fields();

		$fields['odometer_km'] = '1';
		$second                = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $fields, array( 'email' ), 'tab-1', false, array());

		$this->assertSame($first['doc']['doc_id'], $second['doc']['doc_id']);
		$this->assertSame(48120, $second['doc']['payload']['odometer_km']);
	}

	public function test_a_new_key_seals_a_correction_only_when_asked(): void
	{
		$first = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'tab-1', false, array());

		$again = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'tab-2', false, array());
		$this->assertInstanceOf(\WP_Error::class, $again);
		$this->assertSame('mhmrentiva_handover_exists', $again->get_error_code());

		$fields                = $this->pickup_fields();
		$fields['supersedes']  = $first['doc']['doc_id'];
		$fields['odometer_km'] = '48121';
		$second                = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $fields, array( 'email' ), 'tab-3', false, array());

		$this->assertIsArray($second);
		$this->assertSame(2, $second['doc']['version']);
		$this->assertSame($first['doc']['doc_id'], $second['doc']['supersedes']);
	}
}
