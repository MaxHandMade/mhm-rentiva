<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Actions;

use MHMRentiva\Admin\Booking\Actions\BookingApproveAjax;
use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Helpers\BookingMutex;
use MHMRentiva\Admin\Booking\Helpers\Locker;
use MHMRentiva\Tests\Support\RequestFixtures;

/**
 * "Approve" on a booking that is not paid at pickup. Once its payment deadline
 * has passed it no longer holds its vehicle, so the vehicle may have gone to
 * somebody else: approving it must not make two bookings of the same dates.
 *
 * @covers \MHMRentiva\Admin\Booking\Actions\BookingApproveAjax::approve
 */
final class BookingApproveLapsedTest extends \WP_Ajax_UnitTestCase
{
	use RequestFixtures;

	private const TAKEN       = 'The vehicle is booked or closed for these dates now, so the booking was not approved. Move the booking to other dates or another vehicle first.';
	private const NOT_CHECKED = 'The availability of this booking could not be checked, so nothing was changed. Please try again in a moment.';
	private const NOT_WRITTEN = 'The booking could not be updated, so nothing was changed. Please try again in a moment.';
	private const NO_DATES    = 'This booking has no vehicle or dates that can be checked. Complete its vehicle and dates first.';

	/** @var string */
	protected $_last_response;

	public function setUp(): void
	{
		parent::setUp();
		$this->set_up_requests();
		$this->as_administrator();
		BookingApproveAjax::register();
	}

	public function tearDown(): void
	{
		$this->tear_down_requests();
		parent::tearDown();
	}

	public function test_a_lapsed_booking_is_refused_when_its_dates_were_taken(): void
	{
		list( $id ) = $this->transfer();
		$this->let_lapse($id);
		$this->take_dates_of($id);

		$this->assert_refused($id, self::TAKEN);
	}

	public function test_a_lapsed_booking_is_refused_when_a_day_of_it_was_closed(): void
	{
		list( $id ) = $this->transfer();
		$this->let_lapse($id);
		update_post_meta($this->site_vehicle, '_mhmrentiva_blocked_dates', wp_json_encode(array( $this->meta($id, '_mhmrentiva_pickup_date') )));

		$this->assert_refused($id, self::TAKEN);
	}

	public function test_a_lapsed_booking_whose_dates_are_free_is_approved(): void
	{
		list( $id ) = $this->transfer();
		$this->let_lapse($id);

		$this->assert_approved($id);
	}

	/** It holds its own dates; an operator who put another booking beside it did so knowingly. */
	public function test_a_live_booking_is_approved_as_before(): void
	{
		list( $id ) = $this->transfer();
		$this->take_dates_of($id);

		$this->assert_approved($id);
	}

	public function test_a_booking_without_a_deadline_holds_its_dates_and_is_approved(): void
	{
		list( $id ) = $this->transfer();
		$this->take_dates_of($id);
		delete_post_meta($id, '_mhmrentiva_payment_deadline');

		$this->assert_approved($id);
	}

	public function test_the_money_of_the_booking_is_not_touched(): void
	{
		list( $id ) = $this->transfer();
		$this->let_lapse($id);
		$paid     = $this->meta($id, '_mhmrentiva_payment_status');
		$deadline = $this->meta($id, '_mhmrentiva_payment_deadline');

		$this->assert_approved($id);

		$this->assertSame($paid, $this->meta($id, '_mhmrentiva_payment_status'));
		$this->assertSame($deadline, $this->meta($id, '_mhmrentiva_payment_deadline'));
	}

	public function test_listeners_run_after_the_commit_and_outside_the_lock(): void
	{
		list( $id ) = $this->transfer();
		$held = null;
		add_action('mhmrentiva_booking_status_changed', static function () use (&$held, $id): void {
			$held = BookingMutex::isHeld($id) || Locker::isTransactionOpen();
		});

		$this->assert_approved($id);

		$this->assertFalse($held);
	}

	public function test_an_unreadable_overlap_count_refuses(): void
	{
		list( $id ) = $this->transfer();
		$this->let_lapse($id);
		$GLOBALS['wpdb']->suppress_errors(true);
		add_filter('query', static fn ($query) => str_contains( (string) $query, 'pm_deadline') ? 'SELECT nothing FROM nowhere_at_all' : $query);

		$this->assert_refused($id, self::NOT_CHECKED);
	}

	public function test_a_write_that_does_not_hold_is_not_an_approval(): void
	{
		list( $id ) = $this->transfer();
		add_filter('update_post_metadata', static fn ($check, $object, $key, $value) => '_mhmrentiva_status' === $key && 'confirmed' === $value ? true : $check, 10, 4);

		$this->assert_refused($id, self::NOT_WRITTEN);
	}

	public function test_a_lapsed_booking_without_a_vehicle_is_refused(): void
	{
		list( $id ) = $this->transfer();
		$this->let_lapse($id);
		delete_post_meta($id, '_mhmrentiva_vehicle_id');

		$this->assert_refused($id, self::NO_DATES);
	}

	/** Cancelled between the first reading and the lock: the approval does not bring it back. */
	public function test_a_booking_cancelled_while_the_lock_was_awaited_stays_cancelled(): void
	{
		list( $id ) = $this->transfer();
		$cancel = static function ($query) use (&$cancel, $id) {
			if (str_contains( (string) $query, 'GET_LOCK')) {
				remove_filter('query', $cancel);
				update_post_meta($id, '_mhmrentiva_status', Status::CANCELLED);
			}

			return $query;
		};
		add_filter('query', $cancel);

		$answer = $this->approve($id);

		$this->assertFalse($answer['success']);
		$this->assertStringContainsString('may have changed', $answer['data']['message']);
		$this->assertSame(Status::CANCELLED, $this->meta($id, '_mhmrentiva_status'));
	}

	/** It reads as pending everywhere, but the conflict rule never counted it: its dates may be gone. */
	public function test_a_booking_without_a_known_status_is_checked_too(): void
	{
		foreach (array( '', 'onaylandi' ) as $unknown) {
			list( $id ) = $this->transfer();
			$other = $this->take_dates_of($id);
			delete_post_meta($id, '_mhmrentiva_payment_deadline');
			delete_post_meta($id, '_mhmrentiva_status');
			if ('' !== $unknown) {
				update_post_meta($id, '_mhmrentiva_status', $unknown);
			}

			$answer = $this->approve($id);

			$this->assertFalse($answer['success'], 'Status: ' . $unknown);
			$this->assertSame(self::TAKEN, $answer['data']['message']);
			$this->assertSame($unknown, $this->meta($id, '_mhmrentiva_status'));

			$this->put($other, array( '_mhmrentiva_status' => Status::CANCELLED ));
			$this->assert_approved($id);
			$this->put($id, array( '_mhmrentiva_status' => Status::CANCELLED ));
		}
	}

	public function test_a_booking_trashed_while_the_lock_was_awaited_is_not_approved(): void
	{
		list( $id ) = $this->transfer();
		$trash = static function ($query) use (&$trash, $id) {
			if (str_contains( (string) $query, 'GET_LOCK')) {
				remove_filter('query', $trash);
				// Another request does it: this one's cache does not hear of it.
				$GLOBALS['wpdb']->update($GLOBALS['wpdb']->posts, array( 'post_status' => 'trash' ), array( 'ID' => $id ));
			}

			return $query;
		};
		add_filter('query', $trash);

		$answer = array();
		$this->assertSame(array(), $this->changes_during(function () use ($id, &$answer): void {
			$answer = $this->approve($id);
		}));

		$this->assertFalse($answer['success']);
		$this->assertSame(Status::PENDING, $this->meta($id, '_mhmrentiva_status'));
	}

	/** @return array<string, mixed> */
	private function approve(int $id): array
	{
		set_current_screen('dashboard');
		$this->_last_response = '';
		$_POST = array( 'action' => 'mhmrentiva_approve_booking', 'booking_id' => $id, 'nonce' => wp_create_nonce('mhmrentiva_approve_booking') );

		try {
			$this->_handleAjax('mhmrentiva_approve_booking');
		} catch (\WPAjaxDieContinueException $e) {
			// wp_send_json_*() ends the request.
		}

		return json_decode($this->_last_response, true);
	}

	private function assert_refused(int $id, string $message): void
	{
		$answer  = array();
		$changes = $this->changes_during(function () use ($id, &$answer): void {
			$answer = $this->approve($id);
		});

		$this->assertFalse($answer['success']);
		$this->assertSame($message, $answer['data']['message']);
		$this->assertSame(Status::PENDING, $this->meta($id, '_mhmrentiva_status'));
		$this->assertSame(array(), $changes, 'Nobody is told of an approval.');
	}

	private function assert_approved(int $id): void
	{
		$answer  = array();
		$changes = $this->changes_during(function () use ($id, &$answer): void {
			$answer = $this->approve($id);
		});

		$this->assertTrue($answer['success'], (string) ( $answer['data']['message'] ?? '' ));
		$this->assertSame(Status::CONFIRMED, $this->meta($id, '_mhmrentiva_status'));
		$this->assertSame(array( array( $id, 'pending', 'confirmed' ) ), $changes);
	}
}
