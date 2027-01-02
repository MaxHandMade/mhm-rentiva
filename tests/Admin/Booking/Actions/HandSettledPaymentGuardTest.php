<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Actions;

use MHMRentiva\Admin\Booking\Actions\DepositManagementAjax;
use WP_Ajax_UnitTestCase;

/**
 * Settling money by hand ("Process Remaining Amount", "Mark Payment Received")
 * must not bring a booking back to life.
 *
 * Both handlers wrote the payment meta first and then asked for the booking
 * status without reading it: Status::can_transition() lets cancelled go to
 * confirmed (it is the re-booking edge), so a cancelled booking that still
 * carried a balance came back as confirmed and paid -- no lock, no check that
 * the vehicle was still free, and a success reply even when the status move
 * itself was refused. Measured on the dev site 2026-12-14: four cancelled
 * deposit bookings still showed the "Process Remaining Amount" button.
 *
 * What stays: settling the balance of a booking that is still live (pending,
 * confirmed, handed over, returned) and approving a transfer on a pending or
 * confirmed booking. A booking whose status already says what it is keeps it.
 *
 * @covers \MHMRentiva\Admin\Booking\Actions\DepositManagementAjax::process_remaining_payment
 * @covers \MHMRentiva\Admin\Booking\Actions\DepositManagementAjax::approve_payment
 */
final class HandSettledPaymentGuardTest extends WP_Ajax_UnitTestCase
{
	private int $admin_id;

	private int $vehicle_id;

	public function setUp(): void
	{
		parent::setUp();

		$this->admin_id   = (int) self::factory()->user->create(array( 'role' => 'administrator' ));
		$this->vehicle_id = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_vehicle',
			'post_status' => 'publish',
		));
		DepositManagementAjax::register();
	}

	public function tearDown(): void
	{
		$_POST = array();
		parent::tearDown();
	}

	/**
	 * @param int $days_ahead Start of the rental, in days from now (negative: in the past).
	 */
	private function booking(string $status, string $payment_status, float $remaining, int $days_ahead = 10, int $length_days = 2): int
	{
		$booking_id = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_booking',
			'post_status' => 'publish',
		));

		$start = time() + $days_ahead * DAY_IN_SECONDS;
		$end   = $start + $length_days * DAY_IN_SECONDS;
		$zone  = wp_timezone();

		update_post_meta($booking_id, '_mhmrentiva_status', $status);
		update_post_meta($booking_id, '_mhmrentiva_payment_type', 'deposit');
		update_post_meta($booking_id, '_mhmrentiva_payment_status', $payment_status);
		update_post_meta($booking_id, '_mhmrentiva_remaining_amount', $remaining);
		update_post_meta($booking_id, '_mhmrentiva_total_price', 1000);
		update_post_meta($booking_id, '_mhmrentiva_vehicle_id', $this->vehicle_id);
		update_post_meta($booking_id, '_mhmrentiva_start_ts', $start);
		update_post_meta($booking_id, '_mhmrentiva_end_ts', $end);
		update_post_meta($booking_id, '_mhmrentiva_pickup_date', wp_date('Y-m-d', $start, $zone));
		update_post_meta($booking_id, '_mhmrentiva_pickup_time', wp_date('H:i', $start, $zone));
		update_post_meta($booking_id, '_mhmrentiva_dropoff_date', wp_date('Y-m-d', $end, $zone));
		update_post_meta($booking_id, '_mhmrentiva_dropoff_time', wp_date('H:i', $end, $zone));

		return $booking_id;
	}

	/** @return array<string, mixed> */
	private function ajax(string $action, int $booking_id): array
	{
		wp_set_current_user($this->admin_id);
		$_POST                = array(
			'nonce'      => wp_create_nonce('mhmrentiva_deposit_management_action'),
			'booking_id' => $booking_id,
		);
		$this->_last_response = '';

		try {
			$this->_handleAjax($action);
		} catch (\WPAjaxDieContinueException | \WPAjaxDieStopException $e) {
			unset($e);
		}

		$reply = json_decode((string) $this->_last_response, true);

		return is_array($reply) ? $reply : array();
	}

	private function meta(int $booking_id, string $key): string
	{
		wp_cache_delete($booking_id, 'post_meta');

		return (string) get_post_meta($booking_id, $key, true);
	}

	/** @return array<int, mixed> */
	private function logs(int $booking_id): array
	{
		wp_cache_delete($booking_id, 'post_meta');
		$logs = get_post_meta($booking_id, '_mhmrentiva_booking_logs', true);

		return is_array($logs) ? $logs : array();
	}

	private function status_changes(): int
	{
		return did_action('mhmrentiva_booking_status_changed');
	}

	// -- Process Remaining Amount ------------------------------------------

	public function test_cancelled_booking_balance_is_refused_and_left_as_it_was(): void
	{
		$booking_id = $this->booking('cancelled', 'paid', 500.0);
		$before     = $this->status_changes();

		$reply = $this->ajax('mhmrentiva_process_remaining_payment', $booking_id);

		$this->assertFalse($reply['success'] ?? null, 'A cancelled booking is not settled: reopen it first.');
		$this->assertSame('cancelled', $this->meta($booking_id, '_mhmrentiva_status'));
		$this->assertSame(500.0, (float) $this->meta($booking_id, '_mhmrentiva_remaining_amount'));
		$this->assertSame('paid', $this->meta($booking_id, '_mhmrentiva_payment_status'));
		$this->assertSame($before, $this->status_changes(), 'No status event for a refused settlement.');
		$this->assertSame(array(), $this->logs($booking_id));
	}

	public function test_refunded_and_no_show_bookings_are_refused(): void
	{
		foreach (array( 'refunded', 'no_show' ) as $status) {
			$booking_id = $this->booking($status, 'paid', 500.0);

			$reply = $this->ajax('mhmrentiva_process_remaining_payment', $booking_id);

			$this->assertFalse($reply['success'] ?? null, $status);
			$this->assertSame(500.0, (float) $this->meta($booking_id, '_mhmrentiva_remaining_amount'), $status);
		}
	}

	public function test_trashed_booking_is_refused(): void
	{
		$booking_id = $this->booking('confirmed', 'paid', 500.0);
		wp_trash_post($booking_id);
		// Trashing does not touch Rentiva's own status meta.
		update_post_meta($booking_id, '_mhmrentiva_status', 'confirmed');

		$reply = $this->ajax('mhmrentiva_process_remaining_payment', $booking_id);

		$this->assertFalse($reply['success'] ?? null);
		$this->assertSame(500.0, (float) $this->meta($booking_id, '_mhmrentiva_remaining_amount'));
	}

	public function test_confirmed_booking_balance_is_settled_and_stays_confirmed(): void
	{
		$booking_id = $this->booking('confirmed', 'paid', 500.0);
		$before     = $this->status_changes();

		$reply = $this->ajax('mhmrentiva_process_remaining_payment', $booking_id);

		$this->assertTrue($reply['success'] ?? null, (string) ( $reply['data']['message'] ?? '' ));
		$this->assertSame('confirmed', $this->meta($booking_id, '_mhmrentiva_status'));
		$this->assertSame(0.0, (float) $this->meta($booking_id, '_mhmrentiva_remaining_amount'));
		$this->assertSame('paid', $this->meta($booking_id, '_mhmrentiva_payment_status'));
		$this->assertSame($before, $this->status_changes(), 'The status did not change, so no status event.');
		$this->assertCount(1, $this->logs($booking_id));
	}

	public function test_handed_over_booking_balance_is_settled_and_stays_in_progress(): void
	{
		$booking_id = $this->booking('in_progress', 'paid', 500.0, -1, 3);

		$reply = $this->ajax('mhmrentiva_process_remaining_payment', $booking_id);

		$this->assertTrue($reply['success'] ?? null, (string) ( $reply['data']['message'] ?? '' ));
		$this->assertSame('in_progress', $this->meta($booking_id, '_mhmrentiva_status'), 'A car still out is not completed by a payment.');
		$this->assertSame(0.0, (float) $this->meta($booking_id, '_mhmrentiva_remaining_amount'));
	}

	public function test_returned_booking_balance_is_settled_and_stays_completed(): void
	{
		// Measured on dev 2026-12-14: three completed bookings still owe a balance.
		$booking_id = $this->booking('completed', 'paid', 500.0, -5, 2);

		$reply = $this->ajax('mhmrentiva_process_remaining_payment', $booking_id);

		$this->assertTrue($reply['success'] ?? null, (string) ( $reply['data']['message'] ?? '' ));
		$this->assertSame('completed', $this->meta($booking_id, '_mhmrentiva_status'));
		$this->assertSame(0.0, (float) $this->meta($booking_id, '_mhmrentiva_remaining_amount'));
	}

	public function test_pending_booking_is_confirmed_when_the_vehicle_is_free(): void
	{
		$booking_id = $this->booking('pending', 'paid', 500.0);
		$before     = $this->status_changes();

		$reply = $this->ajax('mhmrentiva_process_remaining_payment', $booking_id);

		$this->assertTrue($reply['success'] ?? null, (string) ( $reply['data']['message'] ?? '' ));
		$this->assertSame('confirmed', $this->meta($booking_id, '_mhmrentiva_status'));
		$this->assertSame($before + 1, $this->status_changes());
	}

	public function test_pending_booking_whose_dates_were_given_away_is_refused(): void
	{
		// A pending booking past its payment deadline holds nothing, so its
		// dates can go to somebody else (BookingConflicts PAYMENT_SQL).
		$booking_id = $this->booking('pending', 'paid', 500.0);
		$taker      = $this->booking('confirmed', 'paid', 0.0);
		update_post_meta($taker, '_mhmrentiva_start_ts', (int) $this->meta($booking_id, '_mhmrentiva_start_ts') + DAY_IN_SECONDS);
		update_post_meta($taker, '_mhmrentiva_end_ts', (int) $this->meta($booking_id, '_mhmrentiva_end_ts') + DAY_IN_SECONDS);

		$reply = $this->ajax('mhmrentiva_process_remaining_payment', $booking_id);

		$this->assertFalse($reply['success'] ?? null);
		$this->assertSame('pending', $this->meta($booking_id, '_mhmrentiva_status'));
		$this->assertSame(500.0, (float) $this->meta($booking_id, '_mhmrentiva_remaining_amount'));
	}

	public function test_second_settlement_finds_nothing_and_logs_once(): void
	{
		$booking_id = $this->booking('confirmed', 'paid', 500.0);

		$this->ajax('mhmrentiva_process_remaining_payment', $booking_id);
		$reply = $this->ajax('mhmrentiva_process_remaining_payment', $booking_id);

		$this->assertFalse($reply['success'] ?? null);
		$this->assertCount(1, $this->logs($booking_id));
	}

	/** Makes the database refuse one meta key's write, as a failed query would. */
	private function refuse_write_of(string $key): void
	{
		add_filter(
			'update_post_metadata',
			static function ($check, $object_id, $meta_key) use ($key) {
				return $key === $meta_key ? false : $check;
			},
			10,
			3
		);
	}

	public function test_a_balance_that_could_not_be_cleared_is_not_reported_settled(): void
	{
		$booking_id = $this->booking('confirmed', 'paid', 500.0);
		$this->refuse_write_of('_mhmrentiva_remaining_amount');

		$reply = $this->ajax('mhmrentiva_process_remaining_payment', $booking_id);

		$this->assertFalse($reply['success'] ?? null, 'The balance is still owed: not a success.');
		$this->assertSame(500.0, (float) $this->meta($booking_id, '_mhmrentiva_remaining_amount'));
		$this->assertSame(array(), $this->logs($booking_id), 'No "remaining payment processed" record for money not recorded.');
	}

	public function test_a_balance_that_could_not_be_cleared_on_a_booking_without_a_vehicle_is_not_reported_settled(): void
	{
		$booking_id = $this->booking('confirmed', 'paid', 500.0);
		delete_post_meta($booking_id, '_mhmrentiva_vehicle_id');
		$this->refuse_write_of('_mhmrentiva_remaining_amount');

		$reply = $this->ajax('mhmrentiva_process_remaining_payment', $booking_id);

		$this->assertFalse($reply['success'] ?? null);
		$this->assertSame(array(), $this->logs($booking_id));
	}

	public function test_a_completion_that_could_not_be_written_rolls_the_payment_back(): void
	{
		// Returned yesterday: settling completes it. The status write fails.
		$booking_id = $this->booking('confirmed', 'paid', 500.0, -3, 2);
		$this->refuse_write_of('_mhmrentiva_status');

		$reply = $this->ajax('mhmrentiva_process_remaining_payment', $booking_id);

		$this->assertFalse($reply['success'] ?? null);
		$this->assertSame('confirmed', $this->meta($booking_id, '_mhmrentiva_status'));
		$this->assertSame(500.0, (float) $this->meta($booking_id, '_mhmrentiva_remaining_amount'), 'Rolled back with the status: one decision, written whole or not at all.');
		$this->assertSame(array(), $this->logs($booking_id));
	}

	public function test_a_completion_that_could_not_be_written_without_a_vehicle_restores_the_balance(): void
	{
		$booking_id = $this->booking('confirmed', 'paid', 500.0, -3, 2);
		delete_post_meta($booking_id, '_mhmrentiva_vehicle_id');
		$this->refuse_write_of('_mhmrentiva_status');

		$reply = $this->ajax('mhmrentiva_process_remaining_payment', $booking_id);

		$this->assertFalse($reply['success'] ?? null);
		$this->assertSame(500.0, (float) $this->meta($booking_id, '_mhmrentiva_remaining_amount'), 'Rolled back with the status.');
		$this->assertSame('paid', $this->meta($booking_id, '_mhmrentiva_payment_status'));
		$this->assertSame('confirmed', $this->meta($booking_id, '_mhmrentiva_status'));
		$this->assertSame(array(), $this->logs($booking_id));
	}

	public function test_a_read_back_that_fails_without_a_vehicle_rolls_everything_back(): void
	{
		// The status write leaves a second, different payment-status row
		// behind, so reading it back throws (BookingMetaReader refuses two
		// values) after every write has been made.
		$booking_id = $this->booking('confirmed', 'paid', 500.0, -3, 2);
		delete_post_meta($booking_id, '_mhmrentiva_vehicle_id');
		add_filter(
			'update_post_metadata',
			static function ($check, $object_id, $meta_key) use ($booking_id) {
				if ('_mhmrentiva_status' === $meta_key && (int) $object_id === $booking_id) {
					add_post_meta($booking_id, '_mhmrentiva_payment_status', 'pending');
				}
				return $check;
			},
			10,
			3
		);

		$reply = $this->ajax('mhmrentiva_process_remaining_payment', $booking_id);

		$this->assertFalse($reply['success'] ?? null);
		$this->assertSame('confirmed', $this->meta($booking_id, '_mhmrentiva_status'));
		$this->assertSame(500.0, (float) $this->meta($booking_id, '_mhmrentiva_remaining_amount'));
		$this->assertSame(array( 'paid' ), get_post_meta($booking_id, '_mhmrentiva_payment_status', false), 'The stray row went with the rollback.');
		$this->assertSame(array(), $this->logs($booking_id));
	}

	public function test_a_pending_booking_whose_vehicle_was_deleted_is_refused(): void
	{
		$booking_id = $this->booking('pending', 'paid', 500.0);
		wp_delete_post($this->vehicle_id, true);

		$reply = $this->ajax('mhmrentiva_process_remaining_payment', $booking_id);

		$this->assertFalse($reply['success'] ?? null, 'Its dates cannot be checked against a vehicle that is gone.');
		$this->assertSame('pending', $this->meta($booking_id, '_mhmrentiva_status'));
		$this->assertSame(500.0, (float) $this->meta($booking_id, '_mhmrentiva_remaining_amount'));
	}

	public function test_a_booking_whose_vehicle_was_deleted_can_still_have_its_balance_settled(): void
	{
		// It keeps its status, so no availability check is needed -- but the
		// vehicle lock cannot be taken on a vehicle that no longer exists.
		$booking_id = $this->booking('confirmed', 'paid', 500.0);
		wp_delete_post($this->vehicle_id, true);

		$reply = $this->ajax('mhmrentiva_process_remaining_payment', $booking_id);

		$this->assertTrue($reply['success'] ?? null, (string) ( $reply['data']['message'] ?? '' ));
		$this->assertSame(0.0, (float) $this->meta($booking_id, '_mhmrentiva_remaining_amount'));
	}

	public function test_a_listener_that_throws_after_the_settlement_does_not_turn_it_into_nothing(): void
	{
		$booking_id = $this->booking('confirmed', 'paid', 500.0, -3, 2);
		add_action(
			'mhmrentiva_booking_status_changed',
			static function (): void {
				throw new \RuntimeException('listener failed on purpose');
			}
		);

		$reply = $this->ajax('mhmrentiva_process_remaining_payment', $booking_id);

		$this->assertTrue($reply['success'] ?? null, 'The money was recorded; saying "nothing was changed" would be false.');
		$this->assertSame('completed', $this->meta($booking_id, '_mhmrentiva_status'));
		$this->assertSame(0.0, (float) $this->meta($booking_id, '_mhmrentiva_remaining_amount'));
	}

	// -- Mark Payment Received --------------------------------------------

	public function test_cancelled_unpaid_booking_is_not_approved(): void
	{
		// Measured on dev 2026-12-14: four cancelled bookings with a pending payment.
		$booking_id = $this->booking('cancelled', 'pending', 500.0);
		$before     = $this->status_changes();

		$reply = $this->ajax('mhmrentiva_approve_payment', $booking_id);

		$this->assertFalse($reply['success'] ?? null);
		$this->assertSame('cancelled', $this->meta($booking_id, '_mhmrentiva_status'));
		$this->assertSame('pending', $this->meta($booking_id, '_mhmrentiva_payment_status'));
		$this->assertSame($before, $this->status_changes());
	}

	public function test_confirmed_booking_waiting_for_a_transfer_is_approved(): void
	{
		$booking_id = $this->booking('confirmed', 'pending', 500.0);
		$before     = $this->status_changes();

		$reply = $this->ajax('mhmrentiva_approve_payment', $booking_id);

		$this->assertTrue($reply['success'] ?? null, (string) ( $reply['data']['message'] ?? '' ));
		$this->assertSame('confirmed', $this->meta($booking_id, '_mhmrentiva_status'));
		$this->assertSame('paid', $this->meta($booking_id, '_mhmrentiva_payment_status'));
		$this->assertSame($before, $this->status_changes());
	}

	public function test_pending_booking_is_approved_and_confirmed(): void
	{
		$booking_id = $this->booking('pending', 'pending_verification', 500.0);

		$reply = $this->ajax('mhmrentiva_approve_payment', $booking_id);

		$this->assertTrue($reply['success'] ?? null, (string) ( $reply['data']['message'] ?? '' ));
		$this->assertSame('confirmed', $this->meta($booking_id, '_mhmrentiva_status'));
		$this->assertSame('paid', $this->meta($booking_id, '_mhmrentiva_payment_status'));
	}

	public function test_handed_over_unpaid_booking_is_not_approved(): void
	{
		$booking_id = $this->booking('in_progress', 'pending', 500.0, -1, 3);

		$reply = $this->ajax('mhmrentiva_approve_payment', $booking_id);

		$this->assertFalse($reply['success'] ?? null);
		$this->assertSame('pending', $this->meta($booking_id, '_mhmrentiva_payment_status'));
	}

	// -- The buttons follow the handlers' rule ----------------------------

	private function screen(int $booking_id): string
	{
		wp_set_current_user($this->admin_id);
		ob_start();
		\MHMRentiva\Admin\Booking\Meta\BookingDepositMetaBox::render_deposit_management(get_post($booking_id));

		return (string) ob_get_clean();
	}

	public function test_cancelled_booking_shows_neither_money_button(): void
	{
		$owing   = $this->screen($this->booking('cancelled', 'paid', 500.0));
		$waiting = $this->screen($this->booking('cancelled', 'pending', 500.0));

		$this->assertStringNotContainsString('id="process-remaining-payment"', $owing);
		$this->assertStringNotContainsString('id="approve-payment"', $waiting);
	}

	public function test_live_bookings_keep_their_money_buttons(): void
	{
		$this->assertStringContainsString('id="process-remaining-payment"', $this->screen($this->booking('confirmed', 'paid', 500.0)));
		$this->assertStringContainsString('id="process-remaining-payment"', $this->screen($this->booking('completed', 'paid', 500.0, -5, 2)));
		$this->assertStringContainsString('id="approve-payment"', $this->screen($this->booking('confirmed', 'pending', 500.0)));
		$this->assertStringContainsString('id="approve-payment"', $this->screen($this->booking('pending', 'pending_verification', 500.0)));
	}

	public function test_pending_booking_whose_dates_were_given_away_is_not_approved(): void
	{
		$booking_id = $this->booking('pending', 'pending', 500.0);
		$taker      = $this->booking('confirmed', 'paid', 0.0);
		update_post_meta($taker, '_mhmrentiva_start_ts', (int) $this->meta($booking_id, '_mhmrentiva_start_ts') + DAY_IN_SECONDS);
		update_post_meta($taker, '_mhmrentiva_end_ts', (int) $this->meta($booking_id, '_mhmrentiva_end_ts') + DAY_IN_SECONDS);

		$reply = $this->ajax('mhmrentiva_approve_payment', $booking_id);

		$this->assertFalse($reply['success'] ?? null);
		$this->assertSame('pending', $this->meta($booking_id, '_mhmrentiva_status'));
		$this->assertSame('pending', $this->meta($booking_id, '_mhmrentiva_payment_status'));
	}

	/**
	 * Staff save other dates for the booking while the approval waits for the
	 * vehicle: the change lands right before the first locking read.
	 */
	private function moved_while_waiting(int $booking_id, int $shift): void
	{
		$done   = false;
		$filter = static function (string $query) use (&$filter, &$done, $booking_id, $shift): string {
			if ($done || ! preg_match('/FOR UPDATE/i', $query)) {
				return $query;
			}
			$done = true;
			remove_filter('query', $filter);
			global $wpdb;
			foreach (array( '_mhmrentiva_start_ts', '_mhmrentiva_end_ts' ) as $key) {
				$wpdb->query($wpdb->prepare("UPDATE {$wpdb->postmeta} SET meta_value = meta_value + %d WHERE post_id = %d AND meta_key = %s", $shift, $booking_id, $key));
			}

			return $query;
		};
		add_filter('query', $filter);
	}

	public function test_an_approval_asks_about_the_dates_the_booking_has_under_the_lock(): void
	{
		$booking_id = $this->booking('pending', 'pending', 500.0);
		$this->booking('confirmed', 'paid', 0.0, 20);
		$this->moved_while_waiting($booking_id, 10 * DAY_IN_SECONDS);

		$reply = $this->ajax('mhmrentiva_approve_payment', $booking_id);

		$this->assertFalse($reply['success'] ?? null);
		$this->assertSame('pending', $this->meta($booking_id, '_mhmrentiva_status'));
		$this->assertSame('pending', $this->meta($booking_id, '_mhmrentiva_payment_status'));
	}

	public function test_an_approval_goes_through_when_the_booking_was_moved_to_free_dates(): void
	{
		$booking_id = $this->booking('pending', 'pending', 500.0);
		$this->booking('confirmed', 'paid', 0.0);
		$this->moved_while_waiting($booking_id, 10 * DAY_IN_SECONDS);

		$reply = $this->ajax('mhmrentiva_approve_payment', $booking_id);

		$this->assertTrue($reply['success'] ?? null, (string) ( $reply['data']['message'] ?? '' ));
		$this->assertSame('confirmed', $this->meta($booking_id, '_mhmrentiva_status'));
	}
}
