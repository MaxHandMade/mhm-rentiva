<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Remaining;

use MHMRentiva\Admin\Booking\Helpers\CancellationHandler;
use MHMRentiva\Admin\Booking\Meta\BookingEditMetaBox;
use MHMRentiva\Admin\Booking\Meta\BookingMeta;
use MHMRentiva\Admin\Payment\Remaining\RemainingFreeze;
use MHMRentiva\Admin\Payment\Remaining\RemainingHold;
use MHMRentiva\Admin\Payment\Remaining\RemainingSchedule;
use MHMRentiva\Tests\Support\OnlineRemainderFixtures;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * A change the customer did not ask for -- the site moved the date, re-priced
 * the booking or reopened it -- never costs the customer the deposit: the
 * booking is held out of the automatic cancellation, the customer is told at
 * once and has a day to pay or to cancel free of charge.
 *
 * @covers \MHMRentiva\Admin\Payment\Remaining\RemainingHold
 * @covers \MHMRentiva\Admin\Payment\Remaining\RemainingSchedule::after_admin_edit
 * @covers \MHMRentiva\Admin\Booking\Meta\BookingMeta::recalculate_booking_costs
 */
final class RemainingHoldTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;
	use OnlineRemainderFixtures;

	private array $post_before = array();

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();
		$this->open_committed_fixtures();
		$this->post_before = $_POST;
	}

	public function tearDown(): void
	{
		global $wpdb;

		$_POST = $this->post_before;
		$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'mhmrentiva_refund_lock_%'");
		$this->remove_committed_fixtures();
		parent::tearDown();
	}

	private function admin(): int
	{
		$admin         = (int) self::factory()->user->create(array( 'role' => 'administrator' ));
		$this->users[] = $admin;
		wp_set_current_user($admin);

		return $admin;
	}

	private function since(int $booking_id): int
	{
		return (int) strtotime($this->meta_of($booking_id, RemainingHold::SINCE_META) . ' UTC');
	}

	/** One day at 100 with 10 paid as the deposit: a booking the calculator can re-price. */
	private function priced_booking(string $paid = '10'): int
	{
		$booking_id = $this->online_booking(
			5 * DAY_IN_SECONDS,
			array(
				'_mhmrentiva_deposit_type'     => 'percentage',
				'_mhmrentiva_payment_status'   => 'partially_paid',
				'_mhmrentiva_start_time'       => '10:00',
				'_mhmrentiva_end_time'         => '10:00',
				'_mhmrentiva_total_price'      => 100,
				'_mhmrentiva_deposit_amount'   => 10,
				'_mhmrentiva_remaining_amount' => 100 - (float) $paid,
			),
			$paid
		);
		$vehicle_id = (int) get_post_meta($booking_id, '_mhmrentiva_vehicle_id', true);
		update_post_meta($vehicle_id, '_mhmrentiva_price_per_day', '100');
		update_post_meta($vehicle_id, '_mhmrentiva_deposit', '10');

		return $booking_id;
	}

	// --- placing -----------------------------------------------------------

	public function test_place_writes_the_hold_and_mails_the_customer(): void
	{
		$booking_id = $this->online_booking(3 * HOUR_IN_SECONDS);
		$before     = time();

		RemainingHold::place($booking_id, RemainingHold::CAUSE_REOPEN);

		$this->assertSame('1', $this->meta_of($booking_id, RemainingHold::HOLD_META));
		$this->assertSame(RemainingHold::CAUSE_REOPEN, $this->meta_of($booking_id, RemainingHold::CAUSE_META));
		$this->assertGreaterThanOrEqual($before, $this->since($booking_id));
		$this->assertSame(array( 'remaining_hold_customer' ), $this->mailed());

		$context = $this->mails[0]['context'];
		$this->assertGreaterThanOrEqual($before + DAY_IN_SECONDS, (int) $context['remaining']['deadline_ts'], 'The customer has at least a day to pay.');
		$this->assertGreaterThanOrEqual($before + DAY_IN_SECONDS, (int) $context['remaining']['hold_until_ts'], 'And as long to cancel free of charge.');
		$this->assertNotSame('', (string) $context['payment']['url']);
		$this->orders[] = (int) $this->meta_of($booking_id, '_mhmrentiva_remaining_order_id');
	}

	public function test_a_booking_collected_at_pickup_is_never_held(): void
	{
		$booking_id = $this->online_booking();
		delete_post_meta($booking_id, '_mhmrentiva_remaining_policy');

		RemainingHold::place($booking_id, RemainingHold::CAUSE_ADMIN_DATE);

		$this->assertSame('', $this->meta_of($booking_id, RemainingHold::HOLD_META));
		$this->assertSame(array(), $this->mailed());
	}

	public function test_admin_date_change_under_24h_places_hold_and_mails(): void
	{
		$this->admin();
		$booking_id = $this->online_booking(5 * DAY_IN_SECONDS);
		RemainingSchedule::reschedule($booking_id);
		$before = RemainingSchedule::snapshot($booking_id);

		// The site moves the pickup: the deadline is now six hours away.
		$deadline = $this->set_deadline($booking_id, 6 * HOUR_IN_SECONDS);
		RemainingSchedule::after_admin_edit($booking_id, $before);

		$this->assertSame(gmdate('Y-m-d H:i:s', $deadline), $this->meta_of($booking_id, RemainingFreeze::DEADLINE_META), 'The deadline follows the new pickup, at the hours the booking was made with.');
		$this->assertSame('1', $this->meta_of($booking_id, RemainingHold::HOLD_META));
		$this->assertSame(RemainingHold::CAUSE_ADMIN_DATE, $this->meta_of($booking_id, RemainingHold::CAUSE_META));
		$this->assertSame(array( 'remaining_hold_customer' ), $this->mailed());
		$this->orders[] = (int) $this->meta_of($booking_id, '_mhmrentiva_remaining_order_id');

		// Held: the deadline passing cancels nothing.
		update_post_meta($booking_id, RemainingFreeze::DEADLINE_META, gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS));
		RemainingSchedule::expire($booking_id);
		$this->assertSame('confirmed', $this->status_of($booking_id));
	}

	public function test_edit_screen_date_change_goes_through_the_hold(): void
	{
		$this->admin();
		$booking_id = $this->online_booking(5 * DAY_IN_SECONDS);
		$vehicle_id = (int) get_post_meta($booking_id, '_mhmrentiva_vehicle_id', true);
		update_post_meta($vehicle_id, '_mhmrentiva_price_per_day', '750');

		$pickup = (int) ( floor(( time() + 30 * HOUR_IN_SECONDS ) / MINUTE_IN_SECONDS) * MINUTE_IN_SECONDS );
		$_POST  = array(
			'_wpnonce'                      => wp_create_nonce('update-post_' . $booking_id),
			'mhmrentiva_edit_vehicle_id'    => (string) $vehicle_id,
			'mhmrentiva_edit_pickup_date'   => wp_date('Y-m-d', $pickup),
			'mhmrentiva_edit_pickup_time'   => wp_date('H:i', $pickup),
			'mhmrentiva_edit_dropoff_date'  => wp_date('Y-m-d', $pickup + 2 * DAY_IN_SECONDS),
			'mhmrentiva_edit_dropoff_time'  => wp_date('H:i', $pickup),
			'mhmrentiva_edit_status'        => 'confirmed',
			'mhmrentiva_edit_special_notes' => '',
		);
		BookingEditMetaBox::save_booking_details($booking_id);

		$this->assertSame(wp_date('Y-m-d', $pickup), $this->meta_of($booking_id, '_mhmrentiva_pickup_date'), 'PREMISE: the edit was written.');
		$this->assertSame(gmdate('Y-m-d H:i:s', $pickup - DAY_IN_SECONDS), $this->meta_of($booking_id, RemainingFreeze::DEADLINE_META));
		$this->assertSame('1', $this->meta_of($booking_id, RemainingHold::HOLD_META));
		$this->assertContains('remaining_hold_customer', $this->mailed());
		$this->orders[] = (int) $this->meta_of($booking_id, '_mhmrentiva_remaining_order_id');
	}

	public function test_deadline_moved_earlier_by_more_than_24h_still_mails(): void
	{
		$this->admin();
		$booking_id = $this->online_booking(10 * DAY_IN_SECONDS);
		$before     = RemainingSchedule::snapshot($booking_id);

		$deadline = $this->set_deadline($booking_id, 30 * HOUR_IN_SECONDS);
		RemainingSchedule::after_admin_edit($booking_id, $before);

		$this->assertSame('', $this->meta_of($booking_id, RemainingHold::HOLD_META), 'More than a day is left: no hold.');
		$this->assertSame(array( 'remaining_hold_customer' ), $this->mailed(), 'The customer is still told the date moved.');
		$this->assertSame($deadline, (int) $this->mails[0]['context']['remaining']['deadline_ts']);
		$this->assertSame($deadline, wp_next_scheduled(RemainingSchedule::EXPIRE_HOOK, array( $booking_id )), 'The events follow the new deadline.');
		$this->orders[] = (int) $this->meta_of($booking_id, '_mhmrentiva_remaining_order_id');
	}

	public function test_deadline_moved_later_mails_nothing(): void
	{
		$this->admin();
		$booking_id = $this->online_booking(3 * DAY_IN_SECONDS);
		$before     = RemainingSchedule::snapshot($booking_id);

		$deadline = $this->set_deadline($booking_id, 8 * DAY_IN_SECONDS);
		RemainingSchedule::after_admin_edit($booking_id, $before);

		$this->assertSame(array(), $this->mailed());
		$this->assertSame($deadline, wp_next_scheduled(RemainingSchedule::EXPIRE_HOOK, array( $booking_id )));
	}

	public function test_system_repricing_debt_places_hold(): void
	{
		$booking_id = $this->priced_booking();
		wp_set_current_user(0);

		// One day -> two days: 200, of which 10 is paid.
		BookingMeta::recalculate_booking_costs($booking_id, '2026-11-02', '2026-11-04');

		$this->assertSame(200.0, (float) $this->meta_of($booking_id, '_mhmrentiva_total_price'), 'PREMISE: re-priced.');
		$this->assertSame(190.0, (float) $this->meta_of($booking_id, '_mhmrentiva_remaining_amount'), 'What the orders leave due.');
		$this->assertSame('1', $this->meta_of($booking_id, RemainingHold::HOLD_META));
		$this->assertSame(RemainingHold::CAUSE_SYSTEM_PRICE, $this->meta_of($booking_id, RemainingHold::CAUSE_META));
		$this->assertSame(array( 'remaining_hold_customer' ), $this->mailed());
		$this->assertSame(190.0, (float) $this->mails[0]['context']['remaining']['amount']);
		$this->orders[] = (int) $this->meta_of($booking_id, '_mhmrentiva_remaining_order_id');
	}

	public function test_admin_repricing_debt_places_hold(): void
	{
		$booking_id = $this->priced_booking();
		$this->admin();

		BookingMeta::recalculate_booking_costs($booking_id, '2026-11-02', '2026-11-04');

		$this->assertSame(RemainingHold::CAUSE_ADMIN_PRICE, $this->meta_of($booking_id, RemainingHold::CAUSE_META));
		$this->orders[] = (int) $this->meta_of($booking_id, '_mhmrentiva_remaining_order_id');
	}

	public function test_repricing_that_adds_no_debt_places_no_hold(): void
	{
		$booking_id = $this->priced_booking();

		// The same single day: the total stands.
		BookingMeta::recalculate_booking_costs($booking_id, '2026-11-02', '2026-11-03');

		$this->assertSame(100.0, (float) $this->meta_of($booking_id, '_mhmrentiva_total_price'), 'PREMISE');
		$this->assertSame(90.0, (float) $this->meta_of($booking_id, '_mhmrentiva_remaining_amount'));
		$this->assertSame('', $this->meta_of($booking_id, RemainingHold::HOLD_META));
		$this->assertSame(array(), $this->mailed());
	}

	public function test_repricing_stores_the_remainder_at_the_stores_own_precision(): void
	{
		$booking_id = $this->priced_booking('10.25');
		// A visitor whose currency shows no decimals is on the page.
		$this->hook('wc_get_price_decimals', static fn() => 0);

		BookingMeta::recalculate_booking_costs($booking_id, '2026-11-02', '2026-11-04');

		$this->assertSame(200.0, (float) $this->meta_of($booking_id, '_mhmrentiva_total_price'), 'PREMISE');
		$this->assertSame(189.75, (float) $this->meta_of($booking_id, '_mhmrentiva_remaining_amount'), 'Total less the 10.25 the order holds, at two decimals: not 190.');
		$this->orders[] = (int) $this->meta_of($booking_id, '_mhmrentiva_remaining_order_id');
	}

	public function test_a_pickup_booking_is_repriced_as_before(): void
	{
		$booking_id = $this->priced_booking();
		delete_post_meta($booking_id, '_mhmrentiva_remaining_policy');

		BookingMeta::recalculate_booking_costs($booking_id, '2026-11-02', '2026-11-04');

		$this->assertSame(190.0, (float) $this->meta_of($booking_id, '_mhmrentiva_remaining_amount'));
		$this->assertSame('', $this->meta_of($booking_id, RemainingHold::HOLD_META));
		$this->assertSame(array(), $this->mailed());
	}

	public function test_one_update_that_moves_the_date_and_the_price_mails_once(): void
	{
		$this->admin();
		$booking_id = $this->priced_booking();

		// The Update's writers, one after the other: the dates first, then the price.
		$this->hook(
			'save_post',
			function ($post_id) use ($booking_id): void {
				if ((int) $post_id !== $booking_id || ! doing_action('save_post')) {
					return;
				}
				$before = RemainingSchedule::snapshot($booking_id);
				$this->set_deadline($booking_id, 6 * HOUR_IN_SECONDS);
				RemainingSchedule::after_admin_edit($booking_id, $before);
				BookingMeta::recalculate_booking_costs($booking_id, '2026-11-02', '2026-11-04');
			}
		);
		do_action('save_post', $booking_id, get_post($booking_id), true);

		$this->assertSame('1', $this->meta_of($booking_id, RemainingHold::HOLD_META), 'PREMISE: held.');
		$this->assertSame(190.0, (float) $this->meta_of($booking_id, '_mhmrentiva_remaining_amount'), 'PREMISE: re-priced.');
		$this->assertSame(array(), $this->mailed(), 'Nothing goes out while the Update is still writing.');

		RemainingHold::flush_announcements();

		$this->assertSame(array( 'remaining_hold_customer' ), $this->mailed(), 'One e-mail for one Update.');
		$this->assertSame(190.0, (float) $this->mails[0]['context']['remaining']['amount'], 'With what the booking owes at the end.');
		$this->assertSame(RemainingHold::CAUSE_ADMIN_PRICE, $this->meta_of($booking_id, RemainingHold::CAUSE_META), 'The debt the change created is the reason kept.');
		$this->orders[] = (int) $this->meta_of($booking_id, '_mhmrentiva_remaining_order_id');

		RemainingHold::flush_announcements();
		$this->assertCount(1, $this->mails, 'Sent once.');
	}

	public function test_a_records_hold_is_not_replaced_by_a_later_change(): void
	{
		$booking_id = $this->online_booking();
		RemainingHold::place($booking_id, RemainingHold::CAUSE_RECORDS);

		RemainingHold::place($booking_id, RemainingHold::CAUSE_ADMIN_DATE);

		$this->assertSame(RemainingHold::CAUSE_RECORDS, $this->meta_of($booking_id, RemainingHold::CAUSE_META));
		$this->assertSame(array(), $this->mailed(), 'The customer is not told to pay a booking the site has to settle.');
		$this->assertTrue(RemainingHold::cancel_allowed_without_refund($booking_id));
	}

	public function test_no_deadline_moved_mail_once_a_records_hold_landed(): void
	{
		// The date moved by more than a day (a plain notice is queued), and
		// in the same Update the payments turned out not to be checkable.
		$booking_id = $this->online_booking(10 * DAY_IN_SECONDS);
		$this->set_deadline($booking_id, 30 * HOUR_IN_SECONDS);
		RemainingHold::place($booking_id, RemainingHold::CAUSE_RECORDS);

		RemainingHold::announce_deadline_change($booking_id);

		$this->assertSame(array(), $this->mailed(), 'No mail without a payment button for a booking the site has to settle.');
	}

	// --- what the hold gives the customer ----------------------------------

	public function test_hold_refunds_debt_created_by_the_change_on_cancel(): void
	{
		// Past the deadline: without a hold the customer cannot cancel any more.
		$control  = $this->online_booking();
		$customer = (int) get_post_meta($control, '_mhmrentiva_customer_user_id', true);
		wp_set_current_user($customer);
		$refused = CancellationHandler::cancel_booking($control, $customer, '', false, false, 'customer_account');
		$this->assertWPError($refused);
		$this->assertSame('deadline_passed', $refused->get_error_code(), 'PREMISE');

		$booking_id = $this->online_booking();
		$customer   = (int) get_post_meta($booking_id, '_mhmrentiva_customer_user_id', true);
		RemainingHold::place($booking_id, RemainingHold::CAUSE_ADMIN_PRICE);
		$this->orders[] = (int) $this->meta_of($booking_id, '_mhmrentiva_remaining_order_id');
		// Long after the day the e-mail gave: the debt came from the change,
		// so the customer still gets everything back.
		update_post_meta($booking_id, RemainingHold::SINCE_META, gmdate('Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS));

		wp_set_current_user($customer);
		$result = CancellationHandler::cancel_booking($booking_id, $customer, '', false, false, 'customer_account');

		$this->assertIsArray($result, is_wp_error($result) ? $result->get_error_message() : '');
		$this->assertSame('cancelled', $this->status_of($booking_id));
		$this->assertSame(500.0, (float) wc_get_order($this->orders[1])->get_total_refunded(), 'What was paid is refunded.');
	}

	public function test_a_date_hold_lets_the_customer_cancel_free_for_a_day(): void
	{
		$booking_id = $this->online_booking();
		$customer   = (int) get_post_meta($booking_id, '_mhmrentiva_customer_user_id', true);
		RemainingHold::place($booking_id, RemainingHold::CAUSE_ADMIN_DATE);
		$this->orders[] = (int) $this->meta_of($booking_id, '_mhmrentiva_remaining_order_id');

		$this->assertTrue(CancellationHandler::check_cancellation_deadline($booking_id));
		$this->assertTrue(CancellationHandler::get_cancellation_info($booking_id)['can_cancel']);

		// The day is over: the booking's own deadline counts again.
		update_post_meta($booking_id, RemainingHold::SINCE_META, gmdate('Y-m-d H:i:s', time() - 25 * HOUR_IN_SECONDS));
		$this->assertWPError(CancellationHandler::check_cancellation_deadline($booking_id));
		$this->assertFalse(CancellationHandler::get_cancellation_info($booking_id)['can_cancel']);

		// Within it, the cancellation refunds in full.
		update_post_meta($booking_id, RemainingHold::SINCE_META, gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS));
		wp_set_current_user($customer);
		$result = CancellationHandler::cancel_booking($booking_id, $customer, '', false, false, 'customer_account');
		$this->assertIsArray($result);
		$this->assertSame(500.0, (float) wc_get_order($this->orders[0])->get_total_refunded());
	}

	public function test_no_refundless_cancel_before_24h_after_hold(): void
	{
		$booking_id = $this->online_booking();
		$this->assertTrue(RemainingHold::cancel_allowed_without_refund($booking_id), 'PREMISE: no hold, nothing in the way.');

		RemainingHold::place($booking_id, RemainingHold::CAUSE_ADMIN_DATE);
		$this->orders[] = (int) $this->meta_of($booking_id, '_mhmrentiva_remaining_order_id');
		$this->assertFalse(RemainingHold::cancel_allowed_without_refund($booking_id));

		update_post_meta($booking_id, RemainingHold::SINCE_META, gmdate('Y-m-d H:i:s', time() - 23 * HOUR_IN_SECONDS));
		$this->assertFalse(RemainingHold::cancel_allowed_without_refund($booking_id));

		update_post_meta($booking_id, RemainingHold::SINCE_META, gmdate('Y-m-d H:i:s', time() - 25 * HOUR_IN_SECONDS));
		$this->assertTrue(RemainingHold::cancel_allowed_without_refund($booking_id), 'After the day the decision is the site\'s.');

		// The system never takes that decision: a held booking is not expired.
		RemainingSchedule::expire($booking_id);
		$this->assertSame('confirmed', $this->status_of($booking_id));
	}

	public function test_a_debt_the_change_created_is_never_cancelled_without_refund(): void
	{
		$booking_id = $this->online_booking();
		RemainingHold::place($booking_id, RemainingHold::CAUSE_SYSTEM_PRICE);
		$this->orders[] = (int) $this->meta_of($booking_id, '_mhmrentiva_remaining_order_id');
		update_post_meta($booking_id, RemainingHold::SINCE_META, gmdate('Y-m-d H:i:s', time() - 9 * DAY_IN_SECONDS));

		$this->assertFalse(RemainingHold::cancel_allowed_without_refund($booking_id));
	}

	public function test_payment_clears_hold(): void
	{
		$booking_id = $this->online_booking(3 * HOUR_IN_SECONDS);
		RemainingHold::place($booking_id, RemainingHold::CAUSE_ADMIN_DATE);
		$link_id        = (int) $this->meta_of($booking_id, '_mhmrentiva_remaining_order_id');
		$this->orders[] = $link_id;
		$this->assertSame('1', $this->meta_of($booking_id, RemainingHold::HOLD_META), 'PREMISE');

		wc_get_order($link_id)->update_status('processing');

		$this->assertSame(0.0, (float) $this->meta_of($booking_id, '_mhmrentiva_remaining_amount'), 'PREMISE: the payment settled the booking.');
		$this->assertSame('', $this->meta_of($booking_id, RemainingHold::HOLD_META));
		$this->assertSame('', $this->meta_of($booking_id, RemainingHold::SINCE_META));
		$this->assertSame('', $this->meta_of($booking_id, RemainingHold::CAUSE_META));
	}

	public function test_a_payment_that_leaves_a_debt_keeps_the_hold(): void
	{
		$booking_id = $this->online_booking(3 * HOUR_IN_SECONDS);
		RemainingHold::place($booking_id, RemainingHold::CAUSE_ADMIN_DATE);
		$this->orders[] = (int) $this->meta_of($booking_id, '_mhmrentiva_remaining_order_id');

		// Another order of the booking is paid, for less than what is owed.
		$this->orders[] = (int) $this->create_paid_order_for_booking($booking_id, '100')->get_id();

		$this->assertSame('1', $this->meta_of($booking_id, RemainingHold::HOLD_META));
	}
}
