<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Remaining;

use MHMRentiva\Admin\Booking\Helpers\BookingMutex;
use MHMRentiva\Admin\Booking\Helpers\CancellationHandler;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\Remaining\RemainingFreeze;
use MHMRentiva\Admin\Payment\Remaining\RemainingHold;
use MHMRentiva\Admin\Payment\Remaining\RemainingSchedule;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\OnlineRemainderFixtures;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use MHMRentiva\Tests\Support\WooCommerceOptionSandbox;
use WP_UnitTestCase;

/**
 * The remainder of an online booking is due by its deadline: a reminder goes
 * out a day before, and a booking still owing at the deadline is cancelled by
 * the system, the deposit kept.
 *
 * @covers \MHMRentiva\Admin\Payment\Remaining\RemainingSchedule
 */
final class RemainingScheduleTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;
	use WooCommerceOptionSandbox;
	use OnlineRemainderFixtures;

	private int $tax_rate_id = 0;

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();
		$this->open_committed_fixtures();
	}

	public function tearDown(): void
	{
		if ($this->tax_rate_id > 0) {
			\WC_Tax::_delete_tax_rate($this->tax_rate_id);
			$this->tax_rate_id = 0;
		}
		$this->restore_sandboxed_options();
		remove_all_filters('mhmrentiva_vehicle_remaining_policy');
		$this->remove_committed_fixtures();
		parent::tearDown();
	}

	// --- the two events ----------------------------------------------------

	public function test_reschedule_sets_reminder_and_expiry(): void
	{
		$booking_id = $this->online_booking(3 * DAY_IN_SECONDS);
		$deadline   = (int) strtotime($this->meta_of($booking_id, RemainingFreeze::DEADLINE_META) . ' UTC');

		RemainingSchedule::reschedule($booking_id);

		$this->assertSame($deadline - DAY_IN_SECONDS, wp_next_scheduled(RemainingSchedule::REMINDER_HOOK, array( $booking_id )));
		$this->assertSame($deadline, wp_next_scheduled(RemainingSchedule::EXPIRE_HOOK, array( $booking_id )));

		// Asked again after the deadline moved: the old events go, the new ones stand alone.
		$moved = $this->set_deadline($booking_id, 5 * DAY_IN_SECONDS);
		update_post_meta($booking_id, RemainingFreeze::DEADLINE_META, gmdate('Y-m-d H:i:s', $moved));
		RemainingSchedule::reschedule($booking_id);

		$this->assertSame($moved, wp_next_scheduled(RemainingSchedule::EXPIRE_HOOK, array( $booking_id )));
		$this->assertSame($moved - DAY_IN_SECONDS, wp_next_scheduled(RemainingSchedule::REMINDER_HOOK, array( $booking_id )));
	}

	public function test_no_events_when_deadline_already_passed(): void
	{
		// A last-minute booking: pickup in 20 hours, paid in full at checkout.
		$booking_id = $this->online_booking(
			-4 * HOUR_IN_SECONDS,
			array(
				'_mhmrentiva_payment_type'     => 'full',
				'_mhmrentiva_payment_status'   => 'pending',
				'_mhmrentiva_remaining_amount' => '0',
			),
			null
		);

		RemainingSchedule::reschedule($booking_id);

		$this->assertFalse(wp_next_scheduled(RemainingSchedule::REMINDER_HOOK, array( $booking_id )));
		$this->assertFalse(wp_next_scheduled(RemainingSchedule::EXPIRE_HOOK, array( $booking_id )));

		// And the checkout is not cancelled under the customer.
		RemainingSchedule::expire($booking_id);
		$this->assertSame('confirmed', $this->status_of($booking_id));
	}

	public function test_freezing_a_new_booking_schedules_its_events(): void
	{
		add_filter('mhmrentiva_vehicle_remaining_policy', static fn() => 'online');

		$booking_id = $this->online_booking(4 * DAY_IN_SECONDS);
		delete_post_meta($booking_id, RemainingFreeze::DEADLINE_META);
		$last_minute = $this->online_booking(-4 * HOUR_IN_SECONDS);
		delete_post_meta($last_minute, RemainingFreeze::DEADLINE_META);

		RemainingFreeze::apply($booking_id, (int) get_post_meta($booking_id, '_mhmrentiva_vehicle_id', true));
		RemainingFreeze::apply($last_minute, (int) get_post_meta($last_minute, '_mhmrentiva_vehicle_id', true));
		$this->assertFalse(wp_next_scheduled(RemainingSchedule::EXPIRE_HOOK, array( $booking_id )), 'Nothing is scheduled while the booking is being created.');
		RemainingSchedule::flush_after_commit();

		$deadline = (int) strtotime($this->meta_of($booking_id, RemainingFreeze::DEADLINE_META) . ' UTC');
		$this->assertSame($deadline, wp_next_scheduled(RemainingSchedule::EXPIRE_HOOK, array( $booking_id )));
		$this->assertFalse(wp_next_scheduled(RemainingSchedule::EXPIRE_HOOK, array( $last_minute )));
	}

	public function test_rolled_back_creation_leaves_no_event(): void
	{
		global $wpdb;

		add_filter('mhmrentiva_vehicle_remaining_policy', static fn() => 'online');
		$cron_writes = 0;
		$this->hook(
			'pre_update_option_cron',
			static function ($value) use (&$cron_writes) {
				++$cron_writes;

				return $value;
			}
		);

		$wpdb->query('START TRANSACTION');
		$booking_id = $this->online_booking(4 * DAY_IN_SECONDS, array(), null);
		delete_post_meta($booking_id, RemainingFreeze::DEADLINE_META);
		RemainingFreeze::apply($booking_id, (int) get_post_meta($booking_id, '_mhmrentiva_vehicle_id', true));
		$this->assertNotSame('', (string) get_post_meta($booking_id, RemainingFreeze::DEADLINE_META, true), 'PREMISE: frozen, with a deadline ahead.');
		$this->assertSame(0, $cron_writes, 'The cron row is not written inside the transaction that creates the booking.');
		$wpdb->query('ROLLBACK');

		RemainingSchedule::flush_after_commit();

		$this->assertSame(0, $cron_writes, 'A booking that was rolled back gets no event.');
		$this->assertFalse(wp_next_scheduled(RemainingSchedule::EXPIRE_HOOK, array( $booking_id )));
		$this->assertFalse(wp_next_scheduled(RemainingSchedule::REMINDER_HOOK, array( $booking_id )));
		wp_cache_flush();
	}

	public function test_committed_creation_gets_its_events_after_the_commit(): void
	{
		global $wpdb;

		add_filter('mhmrentiva_vehicle_remaining_policy', static fn() => 'online');
		$cron_writes = 0;
		$this->hook(
			'pre_update_option_cron',
			static function ($value) use (&$cron_writes) {
				++$cron_writes;

				return $value;
			}
		);

		$wpdb->query('START TRANSACTION');
		$booking_id = $this->online_booking(4 * DAY_IN_SECONDS, array(), null);
		delete_post_meta($booking_id, RemainingFreeze::DEADLINE_META);
		RemainingFreeze::apply($booking_id, (int) get_post_meta($booking_id, '_mhmrentiva_vehicle_id', true));
		$this->assertSame(0, $cron_writes);
		$wpdb->query('COMMIT');

		RemainingSchedule::flush_after_commit();

		$this->assertGreaterThan(0, $cron_writes);
		$this->assertIsInt(wp_next_scheduled(RemainingSchedule::EXPIRE_HOOK, array( $booking_id )));
	}

	public function test_the_events_are_handled(): void
	{
		$this->assertSame(10, has_action(RemainingSchedule::REMINDER_HOOK, array( RemainingSchedule::class, 'send_reminder' )));
		$this->assertSame(10, has_action(RemainingSchedule::EXPIRE_HOOK, array( RemainingSchedule::class, 'expire' )));
		$this->assertSame(10, has_action(RemainingSchedule::SWEEP_HOOK, array( RemainingSchedule::class, 'sweep' )));
	}

	// --- the reminder ------------------------------------------------------

	public function test_reminder_mails_the_amount_the_deadline_and_the_link(): void
	{
		$booking_id = $this->online_booking(20 * HOUR_IN_SECONDS);

		RemainingSchedule::send_reminder($booking_id);

		$this->assertSame(array( 'remaining_reminder_customer' ), $this->mailed());
		$context = $this->mails[0]['context'];
		$link    = (int) $this->meta_of($booking_id, '_mhmrentiva_remaining_order_id');
		$this->assertGreaterThan(0, $link, 'The reminder carries a payment link, so the order is built.');
		$this->orders[] = $link;
		$this->assertSame(wc_get_order($link)->get_checkout_payment_url(), $context['payment']['url']);
		$this->assertSame(1000.0, (float) $context['remaining']['amount']);
		$this->assertNotSame('', (string) $context['remaining']['deadline']);
		$this->assertStringContainsString((string) $context['remaining']['deadline'], $this->mails[0]['subject']);
	}

	public function test_no_reminder_for_a_paid_or_cancelled_booking(): void
	{
		$paid = $this->online_booking(20 * HOUR_IN_SECONDS, array( '_mhmrentiva_total_price' => '500', '_mhmrentiva_remaining_amount' => '0' ));
		$gone = $this->online_booking(20 * HOUR_IN_SECONDS, array( '_mhmrentiva_status' => 'cancelled' ));

		RemainingSchedule::send_reminder($paid);
		RemainingSchedule::send_reminder($gone);

		$this->assertSame(array(), $this->mailed());
	}

	/** A booking whose deposit waits for its bank transfer. */
	private function awaiting_transfer(int $deadline_in): array
	{
		$booking_id = $this->online_booking($deadline_in, array( '_mhmrentiva_payment_status' => 'pending', '_mhmrentiva_status' => 'pending' ));
		$order      = wc_get_order(end($this->orders));
		$order->set_status('on-hold');
		$order->set_date_paid(null);
		$order->save();
		RemainingSchedule::reschedule($booking_id);

		return array( $booking_id, $order );
	}

	/** A guest's bank transfer for the deposit, approved on the last day. */
	public function test_a_deposit_approved_on_the_last_day_brings_the_link(): void
	{
		list( $booking_id, $order ) = $this->awaiting_transfer(20 * HOUR_IN_SECONDS);
		RemainingSchedule::send_reminder($booking_id);
		$this->assertNotContains('remaining_reminder_customer', $this->mailed(), 'PREMISE: nothing is owed yet at the reminder\'s own moment.');

		$before = time();
		$order->update_status('processing');

		$next = wp_next_scheduled(RemainingSchedule::REMINDER_HOOK, array( $booking_id ));
		$this->assertIsInt($next, 'The reminder is due as soon as the deposit is approved.');
		$this->assertGreaterThanOrEqual($before, $next);
		$this->assertLessThanOrEqual(time(), $next);

		wp_unschedule_event($next, RemainingSchedule::REMINDER_HOOK, array( $booking_id ));
		do_action(RemainingSchedule::REMINDER_HOOK, $booking_id);
		$reminders = array_values(array_filter($this->mails, static fn(array $mail): bool => 'remaining_reminder_customer' === $mail['key']));
		$this->assertCount(1, $reminders);
		$this->assertNotSame('', (string) $reminders[0]['context']['payment']['url']);
		$this->orders[] = (int) $this->meta_of($booking_id, '_mhmrentiva_remaining_order_id');

		// The order moves on; the customer has been told.
		$order->update_status('completed');
		$this->assertFalse(wp_next_scheduled(RemainingSchedule::REMINDER_HOOK, array( $booking_id )));
		do_action(RemainingSchedule::REMINDER_HOOK, $booking_id);
		$this->assertCount(1, array_keys($this->mailed(), 'remaining_reminder_customer', true), 'Once for a deadline.');
	}

	/** The remainder's own order is paid on the last day too: nothing is owed then. */
	public function test_the_remainder_paid_on_the_last_day_brings_no_reminder(): void
	{
		list( $booking_id, $order ) = $this->awaiting_transfer(20 * HOUR_IN_SECONDS);
		$order->update_status('processing');
		RemainingSchedule::send_reminder($booking_id);
		$remainder      = (int) $this->meta_of($booking_id, '_mhmrentiva_remaining_order_id');
		$this->orders[] = $remainder;
		$this->assertGreaterThan(0, $remainder, 'PREMISE');
		delete_post_meta($booking_id, RemainingSchedule::REMINDED_META);

		wc_get_order($remainder)->update_status('processing');
		RemainingSchedule::send_reminder($booking_id);

		$this->assertCount(1, array_keys($this->mailed(), 'remaining_reminder_customer', true));
	}

	/** Earlier than the last day the reminder keeps its own moment; after the deadline there is none. */
	public function test_a_deposit_approved_at_another_time_moves_no_reminder(): void
	{
		foreach (array( 3 * DAY_IN_SECONDS, -HOUR_IN_SECONDS ) as $deadline_in) {
			list( $booking_id, $order ) = $this->awaiting_transfer($deadline_in);
			$own                        = wp_next_scheduled(RemainingSchedule::REMINDER_HOOK, array( $booking_id ));

			$order->update_status('processing');

			$this->assertSame($own, wp_next_scheduled(RemainingSchedule::REMINDER_HOOK, array( $booking_id )));
		}
	}

	/** A booking moved to another date is reminded of its new deadline. */
	public function test_a_new_deadline_is_reminded_of_again(): void
	{
		$booking_id = $this->online_booking(20 * HOUR_IN_SECONDS);
		RemainingSchedule::send_reminder($booking_id);
		RemainingSchedule::send_reminder($booking_id);
		$this->orders[] = (int) $this->meta_of($booking_id, '_mhmrentiva_remaining_order_id');
		$this->assertSame(array( 'remaining_reminder_customer' ), $this->mailed());

		$moved = $this->set_deadline($booking_id, 10 * HOUR_IN_SECONDS);
		update_post_meta($booking_id, RemainingFreeze::DEADLINE_META, gmdate('Y-m-d H:i:s', $moved));
		RemainingSchedule::send_reminder($booking_id);

		$this->assertCount(2, $this->mailed());
	}

	// --- the expiry --------------------------------------------------------

	public function test_expiry_cancels_without_refund(): void
	{
		$booking_id = $this->online_booking();

		RemainingSchedule::expire($booking_id);

		$this->assertSame('cancelled', $this->status_of($booking_id));
		$this->assertSame(0.0, (float) wc_get_order($this->orders[0])->get_total_refunded(), 'The deposit is kept.');
		wp_cache_delete($booking_id, 'post_meta');
		$data = get_post_meta($booking_id, '_mhmrentiva_cancellation_data', true);
		$this->assertSame('remaining_deadline', $data['cancelled_via'] ?? '');
		// One e-mail to the customer, and it says why.
		$customer_mails = array_values(array_intersect($this->mailed(), array( 'remaining_expired_customer', 'booking_cancelled' )));
		$this->assertSame(array( 'remaining_expired_customer' ), $customer_mails);
	}

	public function test_expiry_waits_for_the_deadline(): void
	{
		$booking_id = $this->online_booking(2 * HOUR_IN_SECONDS);

		RemainingSchedule::expire($booking_id);

		$this->assertSame('confirmed', $this->status_of($booking_id));
	}

	public function test_expiry_skips_first_payment_stage(): void
	{
		$booking_id = $this->online_booking(-2 * HOUR_IN_SECONDS, array( '_mhmrentiva_payment_status' => 'pending', '_mhmrentiva_status' => 'pending' ), null);
		$this->assertSame(0, PaymentState::forBooking($booking_id)->paidThroughOrders(), 'PREMISE: nothing paid through an order yet.');

		RemainingSchedule::expire($booking_id);

		$this->assertSame('pending', $this->status_of($booking_id), 'The first payment is governed by its own deadline.');
	}

	public function test_expiry_skips_a_fully_paid_booking(): void
	{
		$booking_id = $this->online_booking(-2 * HOUR_IN_SECONDS, array( '_mhmrentiva_remaining_amount' => '0' ), '1500');

		RemainingSchedule::expire($booking_id);

		$this->assertSame('confirmed', $this->status_of($booking_id));
	}

	public function test_expiry_runs_on_tax_exclusive_store(): void
	{
		$this->sandbox_option('woocommerce_calc_taxes', 'yes');
		$this->sandbox_option('woocommerce_tax_based_on', 'base');
		$this->sandbox_option('woocommerce_default_customer_address', 'base');
		$this->sandbox_option('woocommerce_tax_round_at_subtotal', 'no');
		$this->sandbox_option('woocommerce_prices_include_tax', 'no');
		$this->tax_rate_id = (int) \WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate_state'    => '',
				'tax_rate'          => '20.0000',
				'tax_rate_name'     => 'VAT',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 1,
				'tax_rate_class'    => '',
			)
		);

		// 100 before tax; the deposit of 90 was charged as 108.
		$booking_id = $this->online_booking(
			-2 * HOUR_IN_SECONDS,
			array(
				'_mhmrentiva_total_price'      => '100',
				'_mhmrentiva_deposit_amount'   => '90',
				'_mhmrentiva_remaining_amount' => '10',
			),
			'90'
		);
		$this->assertSame(108.0, (float) wc_get_order($this->orders[0])->get_total(), 'PREMISE: more than the booking total arrived, tax included.');

		RemainingSchedule::expire($booking_id);

		$this->assertSame('cancelled', $this->status_of($booking_id), '10 is still owed on the price basis.');
	}

	public function test_expiry_never_cancels_an_unattributable_booking(): void
	{
		$booking_id = $this->online_booking();
		// The paid order also carries another product.
		$order = wc_get_order($this->orders[0]);
		$item  = new \WC_Order_Item_Product();
		$item->set_product($this->ensure_booking_product('500'));
		$item->set_quantity(1);
		$item->set_total(25.0);
		$order->add_item($item);
		$order->save();
		$this->assertTrue(PaymentState::forBooking($booking_id, true)->isUnattributable(), 'PREMISE');

		RemainingSchedule::expire($booking_id);

		$this->assertSame('confirmed', $this->status_of($booking_id));
		$this->assertSame('1', $this->meta_of($booking_id, RemainingHold::HOLD_META));
		$this->assertSame(RemainingHold::CAUSE_RECORDS, $this->meta_of($booking_id, RemainingHold::CAUSE_META));
		$this->assertSame(array(), $this->mailed(), 'Nothing changed for the customer; the site decides.');
		$this->assertStringContainsString('could not be', wp_json_encode(get_post_meta($booking_id, '_mhmrentiva_booking_history', true)), 'The operator is told on the booking.');
	}

	public function test_expiry_never_cancels_a_booking_paid_in_two_currencies(): void
	{
		$booking_id = $this->online_booking();
		$second     = $this->create_paid_order_for_booking($booking_id, '100');
		$second->set_currency('USD' === $second->get_currency() ? 'EUR' : 'USD');
		$second->save();
		$this->orders[] = (int) $second->get_id();
		$this->assertTrue(PaymentState::forBooking($booking_id, true)->isMixedCurrency(), 'PREMISE');

		RemainingSchedule::expire($booking_id);

		$this->assertSame('confirmed', $this->status_of($booking_id));
		$this->assertSame(RemainingHold::CAUSE_RECORDS, $this->meta_of($booking_id, RemainingHold::CAUSE_META));
	}

	public function test_on_hold_order_defers(): void
	{
		$booking_id = $this->online_booking();
		$link       = $this->link_for($booking_id);
		$link->update_status('on-hold');

		RemainingSchedule::expire($booking_id);

		$this->assertSame('confirmed', $this->status_of($booking_id), 'A bank transfer the customer has placed waits for the site.');
		$this->assertSame('', $this->meta_of($booking_id, RemainingHold::HOLD_META));
	}

	public function test_pending_order_does_not_defer(): void
	{
		$booking_id = $this->online_booking();
		$this->link_for($booking_id);

		RemainingSchedule::expire($booking_id);

		$this->assertSame('cancelled', $this->status_of($booking_id));
	}

	public function test_processing_order_reconciles(): void
	{
		$booking_id = $this->online_booking();
		$link       = $this->link_for($booking_id);
		// The payment arrived, and the handler that settles it never ran.
		remove_action('woocommerce_order_status_changed', array( WooCommerceBridge::class, 'handle_order_status_change' ), 10);
		try {
			$link->update_status('processing');
		} finally {
			add_action('woocommerce_order_status_changed', array( WooCommerceBridge::class, 'handle_order_status_change' ), 10, 4);
		}
		$this->assertSame(1000.0, (float) $this->meta_of($booking_id, '_mhmrentiva_remaining_amount'), 'PREMISE: not settled yet.');

		RemainingSchedule::expire($booking_id);

		$this->assertSame('confirmed', $this->status_of($booking_id), 'A paid booking is never cancelled.');
		$this->assertSame(0.0, (float) $this->meta_of($booking_id, '_mhmrentiva_remaining_amount'), 'The payment is settled instead.');
	}

	public function test_in_progress_never_cancelled(): void
	{
		$booking_id = $this->online_booking(-2 * HOUR_IN_SECONDS, array( '_mhmrentiva_status' => 'in_progress' ));

		RemainingSchedule::expire($booking_id);

		$this->assertSame('in_progress', $this->status_of($booking_id));
	}

	public function test_a_pickup_booking_is_never_expired(): void
	{
		$booking_id = $this->online_booking();
		delete_post_meta($booking_id, '_mhmrentiva_remaining_policy');

		RemainingSchedule::expire($booking_id);

		$this->assertSame('confirmed', $this->status_of($booking_id));
	}

	public function test_works_with_auto_cancel_setting_off(): void
	{
		$settings = get_option('mhmrentiva_settings', array());
		$settings = is_array($settings) ? $settings : array();
		$settings['mhmrentiva_booking_auto_cancel_enabled'] = '0';
		$this->sandbox_option('mhmrentiva_settings', $settings);
		$booking_id = $this->online_booking();

		RemainingSchedule::expire($booking_id);

		$this->assertSame('cancelled', $this->status_of($booking_id));
	}

	public function test_busy_expiry_reschedules(): void
	{
		$booking_id = $this->online_booking();
		$this->wait_one_second();
		$this->assertTrue($this->other->lock(BookingMutex::name($booking_id)), 'PREMISE: another request holds the booking.');

		$before = time();
		RemainingSchedule::expire($booking_id);
		$this->other->unlock(BookingMutex::name($booking_id));

		$this->assertSame('confirmed', $this->status_of($booking_id));
		$next = wp_next_scheduled(RemainingSchedule::EXPIRE_HOOK, array( $booking_id ));
		$this->assertIsInt($next);
		$this->assertGreaterThanOrEqual($before + 5 * MINUTE_IN_SECONDS, $next);
		$this->assertLessThanOrEqual(time() + 5 * MINUTE_IN_SECONDS, $next);

		// The lock is free again: the next run cancels.
		RemainingSchedule::expire($booking_id);
		$this->assertSame('cancelled', $this->status_of($booking_id));
	}

	// --- the cancellation decides again under the lock ---------------------

	public function test_deadline_cancellation_refuses_a_booking_that_no_longer_owes(): void
	{
		// What the expiry saw is gone by the time the cancellation looks: the
		// whole amount has been paid through orders.
		$booking_id = $this->online_booking(-2 * HOUR_IN_SECONDS, array( '_mhmrentiva_remaining_amount' => '0' ), '1500');

		$result = CancellationHandler::cancel_booking($booking_id, 0, 'remainder unpaid', true, true, RemainingSchedule::SURFACE);

		$this->assertWPError($result);
		$this->assertSame('mhmrentiva_booking_changed', $result->get_error_code());
		$this->assertSame('confirmed', $this->status_of($booking_id));
	}

	public function test_deadline_cancellation_refuses_a_held_booking(): void
	{
		$booking_id = $this->online_booking(-2 * HOUR_IN_SECONDS, array( RemainingHold::HOLD_META => '1' ));

		$result = CancellationHandler::cancel_booking($booking_id, 0, 'remainder unpaid', true, true, RemainingSchedule::SURFACE);

		$this->assertWPError($result);
		$this->assertSame('confirmed', $this->status_of($booking_id));
	}

	public function test_expiry_does_not_cancel_a_booking_paid_between_its_look_and_the_lock(): void
	{
		if (! \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()) {
			$this->markTestSkipped('Pays an order with raw SQL on the HPOS orders tables.');
		}
		global $wpdb;

		$booking_id = $this->online_booking();
		$link       = $this->link_for($booking_id);
		$link_id    = (int) $link->get_id();
		$name       = BookingMutex::name($booking_id);
		$done       = false;
		// Another request pays the link and settles it at the moment the
		// cancellation asks for the booking's lock.
		$this->hook(
			'query',
			function ($query) use (&$done, $name, $wpdb, $booking_id, $link_id) {
				if (! $done && false !== strpos( (string) $query, 'GET_LOCK') && false !== strpos( (string) $query, $name)) {
					$done = true;
					$this->other->run($wpdb->prepare("UPDATE {$wpdb->prefix}wc_orders SET status = 'wc-processing' WHERE id = %d", $link_id));
					$this->other->run($wpdb->prepare("UPDATE {$wpdb->prefix}wc_order_operational_data SET date_paid_gmt = UTC_TIMESTAMP() WHERE order_id = %d", $link_id));
					$this->other->run($wpdb->prepare("UPDATE {$wpdb->postmeta} SET meta_value = '0' WHERE post_id = %d AND meta_key = '_mhmrentiva_remaining_amount'", $booking_id));
				}

				return $query;
			}
		);

		RemainingSchedule::expire($booking_id);

		$this->assertTrue($done, 'PREMISE: the payment landed inside the window.');
		$this->assertSame('confirmed', $this->status_of($booking_id), 'Paid in the deadline minute: the booking stays.');
	}
}
