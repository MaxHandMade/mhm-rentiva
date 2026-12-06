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
 * A request repeated after the record was sealed finishes what is missing:
 * a delivery that did not happen is made, one that did is not made again.
 *
 * @covers \MHMRentiva\Admin\Booking\Handover\HandoverAjax
 */
final class HandoverRetryTest extends WP_UnitTestCase
{
	use HandoverFixtures;

	/** @var array<int, string> */
	private array $mails = array();

	private bool $mail_works = true;

	public function setUp(): void
	{
		parent::setUp();
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));
		$this->make_booking();
		add_filter('pre_wp_mail', function ($short, array $atts) {
			$this->mails[] = (string) $atts['subject'];
			return $this->mail_works;
		}, 10, 2);
	}

	public function tearDown(): void
	{
		remove_all_filters('pre_wp_mail');
		remove_all_actions('mhmrentiva_handover_sealed');
		parent::tearDown();
	}

	public function test_retry_after_crash_completes_only_missing_delivery(): void
	{
		add_action('mhmrentiva_handover_sealed', static function (): void {
			throw new \RuntimeException('the request died after the seal');
		});
		try {
			HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', false, array( 'agreement' => 'Paper copy.' ));
			$this->fail('the crash did not happen');
		} catch (\RuntimeException $e) {
			remove_all_actions('mhmrentiva_handover_sealed');
		}

		$doc = LegalRecord::latest($this->booking, HandoverRecord::PICKUP);
		$this->assertNotNull($doc);
		$this->assertSame(array(), LegalDelivery::for_doc($this->booking, $doc['doc_id']));
		$this->assertSame(array(), $this->mails);

		$retry = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, array(), array( 'email' ), 'pickup-1', false, array());

		$this->assertIsArray($retry);
		$this->assertSame($doc['doc_id'], $retry['doc']['doc_id']);
		$this->assertCount(1, LegalRecord::all($this->booking, HandoverRecord::PICKUP));
		$this->assertCount(1, $this->mails);
		$this->assertTrue(LegalDelivery::was_delivered($this->booking, $doc['doc_id']));
		$this->assertNotSame('', get_post_meta($this->booking, '_mhmrentiva_handover_pickup_delivered_at', true));
	}

	public function test_retry_does_not_resend_successful_mail(): void
	{
		$this->mail_works = false;
		$first            = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', false, array( 'agreement' => 'Paper copy.' ));
		$this->assertIsArray($first);
		$this->assertFalse($first['deliveries'][0]['mail_ok']);
		$this->assertSame('', get_post_meta($this->booking, '_mhmrentiva_handover_pickup_delivered_at', true));

		$this->mail_works = true;
		$second           = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', false, array( 'agreement' => 'Paper copy.' ));
		$third            = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', false, array( 'agreement' => 'Paper copy.' ));

		$this->assertTrue($second['deliveries'][0]['mail_ok']);
		$this->assertCount(2, $this->mails, 'one failed send, one good send, nothing after it');
		$this->assertCount(2, LegalDelivery::for_doc($this->booking, $first['doc']['doc_id']));
		$this->assertTrue($third['deliveries'][0]['mail_ok']);
	}
}
