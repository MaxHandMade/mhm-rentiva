<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Legal;

use MHMRentiva\Admin\Booking\Handover\HandoverAjax;
use MHMRentiva\Admin\Booking\Handover\HandoverRecord;
use MHMRentiva\Admin\Booking\Helpers\BookingMutex;
use MHMRentiva\Admin\Booking\Legal\LegalClaim;
use MHMRentiva\Admin\Booking\Legal\LegalDelivery;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use MHMRentiva\Admin\Privacy\BookingMatcher;
use MHMRentiva\Tests\Support\HandoverFixtures;
use MHMRentiva\Tests\Support\SecondConnection;
use WP_UnitTestCase;

/**
 * Every delivery row is written at one gate: under the booking's lock,
 * against a fresh read, never on an erased booking.
 *
 * @covers \MHMRentiva\Admin\Booking\Legal\LegalDelivery::record
 * @covers \MHMRentiva\Admin\Booking\Handover\HandoverAjax
 */
final class LegalDeliveryGateTest extends WP_UnitTestCase
{
	use HandoverFixtures;

	/** @var callable|null */
	private $on_mail = null;

	private bool $mail_works = true;

	private ?SecondConnection $second = null;

	public function setUp(): void
	{
		parent::setUp();
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));
		$this->make_booking();
		add_filter('pre_wp_mail', function () {
			if (null !== $this->on_mail) {
				( $this->on_mail )();
			}
			return $this->mail_works;
		}, 10, 0);
	}

	public function tearDown(): void
	{
		if (null !== $this->second) {
			$this->second->unlock(BookingMutex::name($this->booking));
			$this->second = null;
		}
		remove_all_filters('pre_wp_mail');
		remove_all_filters('mhmrentiva_booking_lock_wait');
		remove_all_actions('added_post_meta');
		parent::tearDown();
	}

	private function doc(): array
	{
		return LegalRecord::seal($this->booking, 'handover_pickup', array( 'note' => 'x' ), 'req-1');
	}

	private function printed(): array
	{
		return array( 'method' => 'printed', 'handed_by' => 1, 'delivered_to_renter' => true );
	}

	public function test_record_refuses_an_erased_booking(): void
	{
		$doc = $this->doc();
		update_post_meta($this->booking, BookingMatcher::ERASED_KEY, gmdate('c'));

		$result = LegalDelivery::record($this->booking, $doc['doc_id'], $this->printed());

		$this->assertWPError($result);
		$this->assertSame('mhmrentiva_booking_erased', $result->get_error_code());
		$this->assertSame(409, $result->get_error_data()['status']);
		$this->assertSame(array(), LegalDelivery::all($this->booking));
	}

	public function test_record_reads_the_document_fresh(): void
	{
		global $wpdb;
		$doc = $this->doc();
		$raw = get_post_meta($this->booking, LegalRecord::META, true);
		delete_post_meta($this->booking, LegalRecord::META);
		// The cache now says the booking has no document; the row comes back
		// behind its back, as another request's write would.
		get_post_meta($this->booking);
		$wpdb->insert($wpdb->postmeta, array( 'post_id' => $this->booking, 'meta_key' => LegalRecord::META, 'meta_value' => $raw ));

		$this->assertTrue(LegalDelivery::record($this->booking, $doc['doc_id'], $this->printed()));
	}

	public function test_record_runs_under_the_booking_lock(): void
	{
		$doc  = $this->doc();
		$held = null;
		add_action('added_post_meta', function ($mid, $object_id, $key) use (&$held): void {
			if (LegalDelivery::META === $key) {
				$held = BookingMutex::isHeld((int) $object_id);
			}
		}, 10, 3);

		LegalDelivery::record($this->booking, $doc['doc_id'], $this->printed());

		$this->assertTrue($held);
	}

	public function test_handover_mail_claim_uses_the_persistent_row(): void
	{
		$live          = null;
		$this->on_mail = function () use (&$live): void {
			$live = LegalClaim::has_live($this->booking);
		};

		$issued = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', false, array( 'agreement' => 'x' ));

		$this->assertIsArray($issued);
		$this->assertTrue($live, 'the claim row is live while the mail goes');
		$this->assertFalse(LegalClaim::has_live($this->booking));
		$this->assertSame(array(), get_post_meta($this->booking, LegalClaim::META, false));
	}

	public function test_failed_handover_mail_releases_the_claim(): void
	{
		$this->mail_works = false;

		HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', false, array( 'agreement' => 'x' ));

		$this->assertFalse(LegalClaim::has_live($this->booking));
	}

	public function test_live_claim_of_another_request_holds_the_mail_back(): void
	{
		$first = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'printed' ), 'pickup-1', false, array( 'agreement' => 'x' ));
		add_post_meta($this->booking, LegalClaim::META, wp_json_encode(array( 'key' => 'mail:' . $first['doc']['doc_id'], 'at' => time() )));
		$sent          = 0;
		$this->on_mail = static function () use (&$sent): void {
			++$sent;
		};

		$waiting = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, array(), array( 'email' ), 'pickup-1', false, array());

		$this->assertSame(0, $sent);
		$this->assertTrue($waiting['email_waiting']);
	}

	public function test_erasure_after_the_seal_stops_the_record_mail(): void
	{
		// The erasure lands after the request's first check, before the
		// mail is claimed: the claim (under the lock) refuses it.
		add_action('mhmrentiva_handover_sealed', function (): void {
			update_post_meta($this->booking, BookingMatcher::ERASED_KEY, gmdate('c'));
		});
		$sent          = 0;
		$this->on_mail = static function () use (&$sent): void {
			++$sent;
		};

		$result = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', false, array( 'agreement' => 'x' ));

		remove_all_actions('mhmrentiva_handover_sealed');
		$this->assertSame(0, $sent);
		$this->assertWPError($result);
		$this->assertSame('mhmrentiva_booking_erased', $result->get_error_code());
	}

	public function test_erasure_during_the_send_says_the_mail_went(): void
	{
		$this->on_mail = function (): void {
			update_post_meta($this->booking, BookingMatcher::ERASED_KEY, gmdate('c'));
		};

		$result = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', false, array( 'agreement' => 'x' ));

		$this->assertWPError($result);
		$this->assertSame('mhmrentiva_booking_erased', $result->get_error_code());
		$this->assertSame("The e-mail was sent; the booking's personal data was erased meanwhile, so no delivery was recorded.", $result->get_error_message());
		$this->assertSame(array(), LegalDelivery::all($this->booking));
	}

	public function test_record_busy_after_send_says_so(): void
	{
		add_filter('mhmrentiva_booking_lock_wait', static fn () => 1);
		$this->second  = new SecondConnection();
		$name          = BookingMutex::name($this->booking);
		$this->on_mail = function () use ($name): void {
			// Another request takes the booking while the mail is on its way.
			$this->second->lock($name);
		};

		$result = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'email' ), 'pickup-1', false, array( 'agreement' => 'x' ));

		$this->assertWPError($result);
		$this->assertSame('mhmrentiva_booking_busy', $result->get_error_code());
		$this->assertSame(
			"The e-mail was sent, but its delivery could not be recorded because the booking is busy. Check the booking's documents before sending again.",
			$result->get_error_message()
		);
		$this->second->unlock($name);
		$this->assertFalse(LegalClaim::has_live($this->booking), 'the claim was released');
	}
}
