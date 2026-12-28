<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Pickup;

use MHMRentiva\Admin\Booking\Actions\BookingApproveAjax;
use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Handover\HandoverAjax;
use MHMRentiva\Admin\Booking\Handover\HandoverRecord;
use MHMRentiva\Admin\Booking\Helpers\BookingMutex;
use MHMRentiva\Admin\Booking\Helpers\Locker;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use MHMRentiva\Admin\Booking\Meta\BookingEditNotice;
use MHMRentiva\Admin\Payment\Core\PaymentDeadline;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\RequestGate;
use MHMRentiva\Tests\Support\HandoverFixtures;
use MHMRentiva\Tests\Support\RequestFixtures;

/**
 * Every screen moves a request through Status::update_status(); for a marked
 * booking the gate decides there, under the locks, and writes the status and
 * the deadline together.
 *
 * @covers \MHMRentiva\Admin\Payment\Pickup\RequestGate
 * @covers \MHMRentiva\Admin\Booking\Core\Status::update_status
 */
final class RequestGateTest extends \WP_Ajax_UnitTestCase
{
	use HandoverFixtures;
	use RequestFixtures;

	private const TAKEN       = 'The vehicle is booked or closed for these dates now, so the request was not approved. Move the booking to other dates or another vehicle first.';
	private const PAID        = 'The payment of this booking was received. Take the payment mark back first.';
	private const REFUNDED    = 'This booking was refunded. Create a new booking instead.';
	private const APPROVE     = 'Approve the request first.';
	private const NOT_ONLINE  = 'This booking is paid at pickup, so it does not wait for an online payment.';
	private const NOT_CHECKED = 'The availability of this booking could not be checked, so nothing was changed. Please try again in a moment.';

	/** @var string */
	protected $_last_response;

	public function setUp(): void
	{
		parent::setUp();
		$this->set_up_requests();
	}

	public function tearDown(): void
	{
		$this->tear_down_requests();
		parent::tearDown();
	}

	public function test_approving_a_request_clears_its_deadline_and_fires_the_status_hook_once(): void
	{
		list( $id ) = $this->request();
		$this->assertNotSame('', $this->meta($id, '_mhmrentiva_payment_deadline'), 'Fixture.');
		$held = null;
		add_action('mhmrentiva_booking_status_changed', static function () use (&$held, $id): void {
			$held = BookingMutex::isHeld($id) || Locker::isTransactionOpen();
		});

		$changes = $this->changes_during(function () use ($id): void {
			$this->assertTrue(Status::update_status($id, Status::CONFIRMED));
		});

		$this->assertSame(array( array( $id, 'pending', 'confirmed' ) ), $changes);
		$this->assertFalse($held, 'Listeners run after the commit and outside the lock.');
		$this->assertSame('confirmed', $this->meta($id, '_mhmrentiva_status'));
		$this->assertFalse(metadata_exists('post', $id, '_mhmrentiva_payment_deadline'));
		$this->assertFalse(metadata_exists('post', $id, PaymentDeadline::WINDOW_META));
		$this->assertSame('pending', $this->meta($id, '_mhmrentiva_payment_status'));
		$this->assertSame('', RequestGate::refusal($id));
	}

	public function test_a_lapsed_request_is_refused_when_its_dates_were_taken(): void
	{
		list( $id ) = $this->request();
		$this->let_lapse($id);
		$this->take_dates_of($id);

		$this->assert_refused($id, Status::CONFIRMED, self::TAKEN);
	}

	public function test_a_lapsed_request_whose_dates_are_free_is_approved(): void
	{
		list( $id ) = $this->request();
		$this->let_lapse($id);

		$this->assertTrue(Status::update_status($id, Status::CONFIRMED));
		$this->assertSame('confirmed', $this->meta($id, '_mhmrentiva_status'));
	}

	/** It holds its own dates; an operator who put another booking beside it did so knowingly. */
	public function test_a_live_request_is_approved_without_an_overlap_check(): void
	{
		list( $id ) = $this->request();
		$this->take_dates_of($id);

		$this->assertTrue(Status::update_status($id, Status::CONFIRMED));
	}

	public function test_an_unreadable_overlap_count_refuses(): void
	{
		list( $id ) = $this->request();
		$this->let_lapse($id);
		$this->break_the_overlap_count();

		$this->assert_refused($id, Status::CONFIRMED, self::NOT_CHECKED);
	}

	/** @return array<string, array{0: string}> */
	public function reopenings(): array
	{
		return array( 'to pending' => array( 'pending' ), 'to confirmed' => array( 'confirmed' ) );
	}

	/** @dataProvider reopenings */
	public function test_a_cancelled_request_reopens_only_on_free_dates(string $to): void
	{
		list( $taken ) = $this->request();
		list( $free )  = $this->request($this->rental_data($this->pickup_vehicle('Second')));
		$this->put($taken, array( '_mhmrentiva_status' => 'cancelled' ));
		$this->put($free, array( '_mhmrentiva_status' => 'cancelled' ));
		$this->take_dates_of($taken);

		$this->assert_refused($taken, $to, self::TAKEN);
		$this->assertTrue(Status::update_status($free, $to));
		$this->assertSame($to, $this->meta($free, '_mhmrentiva_status'));
		$this->assertSame('pending' === $to, '' !== $this->meta($free, '_mhmrentiva_payment_deadline'));
	}

	/** @dataProvider reopenings */
	public function test_reopening_makes_a_payment_the_expiry_closed_wait_again(string $to): void
	{
		list( $id ) = $this->request();
		$this->put($id, array(
			'_mhmrentiva_status'                => 'cancelled',
			'_mhmrentiva_payment_status'        => 'cancelled',
			'_mhmrentiva_auto_cancelled'        => time(),
			'_mhmrentiva_auto_cancelled_reason' => 'x',
			'_mhmrentiva_cancellation_data'     => array( 'cancelled_by' => 7, 'cancellation_reason' => 'Changed plans' ),
		));

		$this->assertTrue(Status::update_status($id, $to));

		$this->assertSame('pending', $this->meta($id, '_mhmrentiva_payment_status'));
		$this->assertFalse(metadata_exists('post', $id, '_mhmrentiva_auto_cancelled'));
		$this->assertFalse(metadata_exists('post', $id, '_mhmrentiva_auto_cancelled_reason'));
		$this->assertFalse(metadata_exists('post', $id, '_mhmrentiva_cancellation_data'), 'The next refusal is not the customer\'s cancellation.');
		$rows = array_filter( (array) get_post_meta($id, '_mhmrentiva_booking_history', true), static fn ($row): bool => 'cancelled' === ( $row['payment_from'] ?? '' ));
		$this->assertCount(1, $rows, 'The payment history says it once.');
		$this->assertSame('pending', array_values($rows)[0]['payment_to']);
	}

	public function test_a_paid_booking_does_not_go_back_to_pending(): void
	{
		$id = $this->hand_made('confirmed');
		$this->put($id, array( '_mhmrentiva_payment_status' => 'paid' ));
		$this->assertTrue(PayAtPickup::is_collected($id));

		$this->assert_refused($id, Status::PENDING, self::PAID);
		$this->put($id, array( '_mhmrentiva_status' => 'cancelled' ));
		$this->assert_refused($id, Status::PENDING, self::PAID);
		$this->put($id, array( '_mhmrentiva_status' => 'confirmed', '_mhmrentiva_payment_status' => 'partially_refunded' ));
		$this->assert_refused($id, Status::PENDING, self::REFUNDED);
	}

	/** @dataProvider reopenings */
	public function test_a_refunded_booking_is_not_reopened(string $to): void
	{
		$id = $this->hand_made('cancelled');
		foreach (array( 'refunded', 'partially_refunded' ) as $payment) {
			$this->put($id, array( '_mhmrentiva_payment_status' => $payment ));
			$this->assert_refused($id, $to, self::REFUNDED);
		}
	}

	public function test_a_request_cannot_skip_approval(): void
	{
		list( $id ) = $this->request();

		$this->assert_refused($id, Status::COMPLETED, self::APPROVE);
	}

	public function test_no_marked_booking_waits_for_an_online_payment(): void
	{
		$id = $this->hand_made('cancelled');

		$this->assert_refused($id, Status::PENDING_PAYMENT, self::NOT_ONLINE);
	}

	/** Its answer would be part of somebody else's transaction, and its lock would end it. */
	public function test_a_gated_change_inside_an_open_transaction_is_refused(): void
	{
		list( $id )           = $this->request();
		$this->somebody_elses = true;

		$this->assert_refused($id, Status::CONFIRMED, 'This booking is being changed by another request. Please try again in a moment.');
	}

	public function test_cancelling_never_asks_the_gate(): void
	{
		list( $id )           = $this->request();
		$this->somebody_elses = true;

		$this->assertTrue(Status::update_status($id, Status::CANCELLED));
		$this->assertSame('cancelled', $this->meta($id, '_mhmrentiva_status'));
	}

	/** The new dates count, not the ones the booking had when the form was opened. */
	public function test_the_edit_screen_checks_the_dates_being_saved(): void
	{
		$this->as_administrator();
		list( $id ) = $this->request();
		$this->let_lapse($id);
		$this->take_dates_of($id);

		$this->admin_update($id, array(
			'mhmrentiva_edit_pickup_date'  => '2031-06-02',
			'mhmrentiva_edit_dropoff_date' => '2031-06-04',
			'mhmrentiva_edit_status'       => 'confirmed',
		));

		$this->assertSame('2031-06-02', $this->meta($id, '_mhmrentiva_pickup_date'));
		$this->assertSame('confirmed', $this->meta($id, '_mhmrentiva_status'), BookingEditNotice::peek($id));
	}

	public function test_the_edit_screen_says_why_once(): void
	{
		$this->as_administrator();
		list( $id ) = $this->request();

		$this->admin_update($id, array( 'mhmrentiva_edit_status' => 'completed' ));

		$this->assertSame('pending', $this->meta($id, '_mhmrentiva_status'));
		$this->assertSame(self::APPROVE, BookingEditNotice::peek($id));
	}

	public function test_the_list_answers_with_the_gates_own_message(): void
	{
		$this->as_administrator();
		BookingApproveAjax::register();
		set_current_screen('dashboard');
		list( $id ) = $this->request();
		$this->let_lapse($id);
		$this->take_dates_of($id);
		$_POST = array( 'action' => 'mhmrentiva_approve_booking', 'booking_id' => $id, 'nonce' => wp_create_nonce('mhmrentiva_approve_booking') );

		try {
			$this->_handleAjax('mhmrentiva_approve_booking');
		} catch (\WPAjaxDieContinueException $e) {
			// wp_send_json_*() ends the request.
		}

		$answer = json_decode($this->_last_response, true);
		$this->assertFalse($answer['success']);
		$this->assertSame(self::TAKEN, $answer['data']['message']);
	}

	/** @return array<string, array{0: string}> */
	public function records(): array
	{
		return array( 'handover' => array( HandoverRecord::PICKUP ), 'return' => array( HandoverRecord::RETURN ) );
	}

	/** @dataProvider records */
	public function test_no_handover_record_is_sealed_before_approval(string $type): void
	{
		$this->as_administrator();
		$this->make_booking(Status::PENDING);
		$fields  = HandoverRecord::PICKUP === $type ? $this->pickup_fields() : $this->return_fields();
		$reasons = array( 'agreement' => 'x', 'no_pickup_doc' => 'x', 'missing_fields' => 'x' );

		// The twin without a mark gets its record, as before.
		$twin = $this->booking;
		$this->assertIsArray(HandoverAjax::issue($twin, $type, $fields, array( 'printed' ), 'twin', false, $reasons));

		$this->make_booking(Status::PENDING);
		$this->put($this->booking, array( PayAtPickup::META => PayAtPickup::VALUE ));
		$answer = HandoverAjax::issue($this->booking, $type, $fields, array( 'printed' ), 'request', true, $reasons);

		$this->assertWPError($answer);
		$this->assertSame(self::APPROVE, $answer->get_error_message());
		$this->assertNull(LegalRecord::latest($this->booking, $type));
		$this->assertSame('pending', $this->meta($this->booking, '_mhmrentiva_status'));
	}

	/** Sent back to waiting after the first check, by another request. */
	public function test_the_handover_asks_again_under_the_lock(): void
	{
		$this->as_administrator();
		$this->make_booking(Status::CONFIRMED);
		$this->put($this->booking, array( PayAtPickup::META => PayAtPickup::VALUE ));
		$id   = $this->booking;
		$back = static function ($query) use (&$back, $id) {
			if (str_contains( (string) $query, 'GET_LOCK')) {
				remove_filter('query', $back);
				update_post_meta($id, '_mhmrentiva_status', 'pending');
			}

			return $query;
		};
		add_filter('query', $back);

		$answer = HandoverAjax::issue($id, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'printed' ), 'k', true, array( 'agreement' => 'x' ));

		$this->assertWPError($answer);
		$this->assertSame(self::APPROVE, $answer->get_error_message());
		$this->assertNull(LegalRecord::latest($id, HandoverRecord::PICKUP));
	}

	public function test_a_reopened_booking_without_a_vehicle_is_refused(): void
	{
		$id = $this->hand_made('cancelled');
		wp_delete_post( (int) $this->meta($id, '_mhmrentiva_vehicle_id'), true);

		$this->assert_refused($id, Status::CONFIRMED, 'This booking has no vehicle or dates that can be checked. Complete its vehicle and dates first.');
	}

	public function test_a_write_that_does_not_hold_keeps_everything(): void
	{
		list( $id ) = $this->request();
		$deadline   = $this->meta($id, '_mhmrentiva_payment_deadline');
		add_filter('delete_post_metadata', static fn ($check, $object, $key) => '_mhmrentiva_payment_deadline' === $key ? false : $check, 10, 3);

		$this->assert_refused($id, Status::CONFIRMED, 'The booking could not be updated, so nothing was changed. Please try again in a moment.');
		$this->assertSame($deadline, $this->meta($id, '_mhmrentiva_payment_deadline'));
	}

	public function test_an_unmarked_booking_changes_status_as_before(): void
	{
		list( $id ) = $this->transfer();
		$deadline   = $this->meta($id, '_mhmrentiva_payment_deadline');
		$this->take_dates_of($id);
		$this->let_lapse($id);
		$lapsed = $this->meta($id, '_mhmrentiva_payment_deadline');
		$this->assertNotSame($deadline, $lapsed);

		$this->somebody_elses = true;
		$this->assertTrue(Status::update_status($id, Status::CONFIRMED));
		$this->assertTrue(Status::update_status($id, Status::PENDING));
		$this->assertSame($lapsed, $this->meta($id, '_mhmrentiva_payment_deadline'), 'No deadline is written.');
		$this->assertTrue(Status::update_status($id, Status::COMPLETED));
		$this->assertSame('', RequestGate::refusal($id));
	}

	private function assert_refused(int $id, string $to, string $message): void
	{
		$before  = $this->meta($id, '_mhmrentiva_status');
		$changes = $this->changes_during(function () use ($id, $to): void {
			$this->assertFalse(Status::update_status($id, $to));
		});
		$this->assertSame(array(), $changes);
		$this->assertSame($before, $this->meta($id, '_mhmrentiva_status'));
		$this->assertSame($message, RequestGate::refusal($id));
	}

	private function break_the_overlap_count(): void
	{
		$GLOBALS['wpdb']->suppress_errors(true);
		add_filter('query', static fn ($query) => str_contains( (string) $query, 'pm_deadline') ? 'SELECT nothing FROM nowhere_at_all' : $query);
	}

	/** The gate refuses "completed", so the booking would have been left waiting on somebody else's dates. */
	public function test_a_refused_completion_does_not_move_a_request_onto_taken_dates(): void
	{
		$this->as_administrator();
		list( $id ) = $this->request();
		$before     = $this->meta($id, '_mhmrentiva_pickup_date');
		$other      = $this->take_dates_of($id);
		$this->put($other, array(
			'_mhmrentiva_pickup_date'  => '2031-06-02',
			'_mhmrentiva_dropoff_date' => '2031-06-04',
			'_mhmrentiva_start_ts'     => (string) strtotime('2031-06-02 10:00:00 UTC'),
			'_mhmrentiva_end_ts'       => (string) strtotime('2031-06-04 10:00:00 UTC'),
		));

		$this->admin_update($id, array(
			'mhmrentiva_edit_pickup_date'  => '2031-06-02',
			'mhmrentiva_edit_dropoff_date' => '2031-06-04',
			'mhmrentiva_edit_status'       => 'completed',
		));

		$this->assertSame('pending', $this->meta($id, '_mhmrentiva_status'));
		$this->assertSame($before, $this->meta($id, '_mhmrentiva_pickup_date'));
	}
}
