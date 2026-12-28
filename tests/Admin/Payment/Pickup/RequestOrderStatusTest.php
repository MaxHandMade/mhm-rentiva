<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Pickup;

use MHMRentiva\Admin\Payment\WooCommerce\SharedUnpaidOrder;
use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Helpers\BookingMutex;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\PickupPayment;
use MHMRentiva\Admin\Payment\Pickup\RequestExpiry;
use MHMRentiva\Admin\Payment\Pickup\RequestOrder;
use MHMRentiva\Admin\PostTypes\Maintenance\AutoCancel;
use MHMRentiva\Tests\Support\RequestFixtures;
use WP_UnitTestCase;

/**
 * Staff changes the status of a request's order: what it means for its rentals.
 *
 * @covers \MHMRentiva\Admin\Payment\Pickup\RequestOrder
 */
final class RequestOrderStatusTest extends WP_UnitTestCase
{
	use RequestFixtures;

	private const TRACE = '_mhmrentiva_order_catch_up';

	private string $address = '';

	public function setUp(): void
	{
		parent::setUp();
		$this->address = (string) ( $_SERVER['REQUEST_URI'] ?? '' );
		$this->set_up_requests();
		RequestOrder::register();
	}

	public function tearDown(): void
	{
		$_SERVER['REQUEST_URI'] = $this->address;
		$this->tear_down_requests();
		parent::tearDown();
	}

	/** @return list<int> Two vehicles sent in one request. */
	private function pair(): array
	{
		return $this->request($this->rental_data($this->site_vehicle), $this->rental_data($this->pickup_vehicle('Second')));
	}

	private function move(int $booking_id, string ...$statuses): \WC_Order
	{
		$order_id = $this->order_of($booking_id)->get_id();
		foreach ($statuses as $status) {
			$this->stored_order($order_id)->update_status($status);
		}

		return $this->stored_order($order_id);
	}

	private function assert_booking(int $id, string $status, string $payment, string $message = ''): void
	{
		$this->assertSame($status, $this->meta($id, '_mhmrentiva_status'), $message);
		$this->assertSame($payment, $this->meta($id, '_mhmrentiva_payment_status'), $message);
	}

	private function notes(\WC_Order $order): string
	{
		return implode("\n", array_map(static fn ($note): string => (string) $note->content, wc_get_order_notes(array( 'order_id' => $order->get_id() ))));
	}

	private function history(int $id): string
	{
		wp_cache_delete($id, 'post_meta');

		return implode("\n", array_column( (array) get_post_meta($id, '_mhmrentiva_booking_history', true), 'note'));
	}

	private function logged(): string
	{
		$logs = get_posts(array( 'post_type' => 'mhmrentiva_app_log', 'post_status' => 'any', 'numberposts' => -1 ));

		return implode("\n", array_map(static fn (\WP_Post $log): string => $log->post_title . ' ' . $log->post_content, $logs));
	}

	/** The amount collected for this booking can not be stored while $do runs. */
	private function while_the_payment_fails(int $id, callable $do): void
	{
		$refuse = static fn ($check, $object_id, $key) => $id === (int) $object_id && PickupPayment::COLLECTED_META === $key ? false : $check;
		add_filter('update_post_metadata', $refuse, 10, 3);
		try {
			$do();
		} finally {
			remove_filter('update_post_metadata', $refuse, 10);
		}
	}

	/** The request ends the first time this action fires. WooCommerce catches exceptions, not errors. */
	private function cut_short_at(string $action, callable $do): void
	{
		$cut = static function (): void {
			throw new \Error('cut short');
		};
		add_action($action, $cut, 1);
		try {
			$do();
			$this->fail('Fixture: the request was to end early.');
		} catch (\Error $e) {
			$this->assertSame('cut short', $e->getMessage());
		} finally {
			remove_action($action, $cut, 1);
		}
	}

	// ----------------------------------------------------------- the order is paid

	public function test_a_paid_order_confirms_every_living_request_and_records_each_share(): void
	{
		$a     = $this->hand_made('pending', '100');
		$b     = $this->hand_made('pending', '200');
		$order = $this->pickup_order(array( array( $a, '100', '18' ), array( $b, '200', '36' ) ), array( 'fee' => '-30' ));

		$after = $this->move($a, 'processing');

		foreach (array( $a, $b ) as $id) {
			$this->assert_booking($id, 'confirmed', 'paid');
			$this->assertSame($this->share_minor($order, $id), (int) $this->meta($id, PickupPayment::COLLECTED_META));
			$this->assertSame(PickupPayment::VIA_ORDER, $this->meta($id, PickupPayment::VIA_META));
			$this->assertSame('', $this->meta($id, self::TRACE), 'Nothing is left to catch up.');
		}
		$this->assertSame(
			$this->total_minor($after),
			(int) $this->meta($a, PickupPayment::COLLECTED_META) + (int) $this->meta($b, PickupPayment::COLLECTED_META)
		);
		$this->assertNotNull($after->get_date_paid());
	}

	public function test_a_completed_order_never_completes_a_rental(): void
	{
		$id = $this->request()[0];
		$this->put($id, array(
			'_mhmrentiva_start_ts'     => strtotime('-5 days'),
			'_mhmrentiva_end_ts'       => strtotime('-3 days'),
			'_mhmrentiva_pickup_date'  => gmdate('Y-m-d', strtotime('-5 days')),
			'_mhmrentiva_dropoff_date' => gmdate('Y-m-d', strtotime('-3 days')),
		));

		$this->move($id, 'completed');

		$this->assert_booking($id, 'confirmed', 'paid');
	}

	public function test_a_booking_in_progress_keeps_its_status_when_the_order_is_paid(): void
	{
		$id = $this->request()[0];
		$this->put($id, array( '_mhmrentiva_status' => 'in_progress' ));

		$changes = $this->changes_during(fn () => $this->move($id, 'processing', 'completed'));

		$this->assert_booking($id, 'in_progress', 'paid');
		$this->assertSame(array(), $changes);
	}

	public function test_the_payment_stays_when_the_dates_are_gone(): void
	{
		$id = $this->request()[0];
		$this->let_lapse($id);
		$this->take_dates_of($id);

		$order = $this->move($id, 'processing');

		$this->assert_booking($id, 'pending', 'paid');
		$this->assertStringContainsString('is not approved yet', $this->logged());
		foreach (array( $this->notes($order), $this->history($id) ) as $said) {
			$this->assertSame(1, substr_count($said, 'is not approved yet'), $said);
			$this->assertStringNotContainsString('in WooCommerce', $said, 'The money was not taken by WooCommerce.');
		}
		$this->assertSame(0, RequestExpiry::sweep(), 'Paid: nothing lapses.');
		$this->assert_booking($id, 'pending', 'paid');
	}

	public function test_such_a_booking_is_approved_after_moving_to_free_dates_at_the_same_price(): void
	{
		$id = $this->request()[0];
		$this->let_lapse($id);
		$this->take_dates_of($id);
		$this->move($id, 'processing');
		$collected = $this->meta($id, PickupPayment::COLLECTED_META);

		$later = static fn (string $date): string => gmdate('Y-m-d', strtotime($date . ' +30 days'));
		$this->as_administrator();
		$this->admin_update($id, array(
			'mhmrentiva_edit_pickup_date'  => $later($this->meta($id, '_mhmrentiva_pickup_date')),
			'mhmrentiva_edit_dropoff_date' => $later($this->meta($id, '_mhmrentiva_dropoff_date')),
		));
		$this->assertTrue(Status::update_status($id, Status::CONFIRMED));

		$this->assert_booking($id, 'confirmed', 'paid');
		$this->assertSame($collected, $this->meta($id, PickupPayment::COLLECTED_META));
	}

	public function test_a_paid_order_does_not_revive_a_cancelled_request(): void
	{
		list( $a, $b ) = $this->pair();
		// Closed behind the order's back: its line is still there.
		$this->put($a, array( '_mhmrentiva_status' => 'cancelled' ));

		$order = $this->move($a, 'processing', 'completed');

		$this->assert_booking($a, 'cancelled', 'pending');
		$this->assertSame('', $this->meta($a, PickupPayment::COLLECTED_META));
		$this->assertSame(1, substr_count($this->notes($order), 'booking #' . $a . ' is closed'));
		$this->assert_booking($b, 'confirmed', 'paid');
	}

	// ----------------------------------------------------------- the order is moved back

	public function test_moving_the_order_back_changes_no_booking_status(): void
	{
		foreach (array( 'confirmed', 'in_progress', 'completed' ) as $status) {
			foreach (array( 'on-hold', 'failed', 'pending' ) as $back) {
				$id = $this->hand_made($status);
				$this->pickup_order(array( array( $id, '200' ) ), array( 'status' => 'on-hold' === $back ? 'pending' : 'on-hold' ));

				$changes = $this->changes_during(fn () => $this->move($id, $back));

				$this->assert_booking($id, $status, 'pending', $status . ' / ' . $back);
				$this->assertSame(array(), $changes);
			}
		}
	}

	public function test_moving_a_paid_order_back_withdraws_only_what_the_order_wrote(): void
	{
		foreach (array( 'on-hold', 'failed', 'pending' ) as $back) {
			list( $a, $b ) = $this->pair();
			$this->assertTrue(Status::update_status($a, Status::CONFIRMED));
			$this->assertTrue(PickupPayment::mark_by_hand($a)['ok']);
			$this->move($a, 'processing');
			$this->assert_booking($b, 'confirmed', 'paid', 'Fixture.');

			$order = $this->move($a, $back);

			$this->assert_booking($a, 'confirmed', 'paid', $back);
			$this->assertSame(PickupPayment::VIA_HAND, $this->meta($a, PickupPayment::VIA_META));
			$this->assert_booking($b, 'confirmed', 'pending', $back);
			$this->assertSame('', $this->meta($b, PickupPayment::COLLECTED_META));
			$this->assertNull($order->get_date_paid(), $back);
			$this->assertSame($back, $order->get_status(), 'The status staff chose stands.');
			$this->assertStringContainsString('booking #' . $b, $this->notes($order));
			$this->put($a, array( '_mhmrentiva_status' => 'cancelled' ));
			$this->put($b, array( '_mhmrentiva_status' => 'cancelled' ));
		}
	}

	public function test_a_hand_payment_survives_a_paid_and_withdrawn_order(): void
	{
		$id = $this->request()[0];
		$this->assertTrue(Status::update_status($id, Status::CONFIRMED));
		$this->assertTrue(PickupPayment::mark_by_hand($id)['ok']);
		$collected = $this->meta($id, PickupPayment::COLLECTED_META);

		$order = $this->move($id, 'processing', 'on-hold');

		$this->assert_booking($id, 'confirmed', 'paid');
		$this->assertSame($collected, $this->meta($id, PickupPayment::COLLECTED_META));
		$this->assertNotNull($order->get_date_paid(), 'Everybody on it has paid.');
	}

	public function test_an_order_with_a_refund_is_not_withdrawn(): void
	{
		$id = $this->request()[0];
		$this->move($id, 'processing');
		$this->assertTrue(PickupPayment::add_refund($id, 100, array( 'cash-1' )));
		$collected = $this->meta($id, PickupPayment::COLLECTED_META);

		$this->move($id, 'on-hold');

		$this->assert_booking($id, 'confirmed', 'partially_refunded');
		$this->assertSame($collected, $this->meta($id, PickupPayment::COLLECTED_META));
	}

	public function test_the_plugins_own_order_moves_write_nothing(): void
	{
		list( $a, $b ) = $this->pair();
		$order         = $this->move($a, 'processing');
		$own           = array();
		add_action('woocommerce_order_status_changed', static function ($order_id) use (&$own): void {
			$own[] = RequestOrder::is_own_move( (int) $order_id);
		}, 1);

		$this->assertTrue(PickupPayment::withdraw($a)['ok']);
		RequestOrder::match_paid_date($order->get_id());

		$after = $this->stored_order($order->get_id());
		$this->assertSame('on-hold', $after->get_status());
		$this->assertNull($after->get_date_paid());
		$this->assertNull($after->get_date_completed());
		$this->assertSame(array( true ), $own);
		$this->assertFalse(RequestOrder::is_own_move($order->get_id()), 'Only while it lasts.');
		$this->assert_booking($a, 'confirmed', 'pending');
		$this->assert_booking($b, 'confirmed', 'paid', 'The other vehicle was paid for.');
	}

	// ----------------------------------------------------------- broken off

	public function test_a_payment_that_could_not_be_stored_approves_nothing(): void
	{
		$id    = $this->request()[0];
		$order = null;
		$this->while_the_payment_fails($id, function () use ($id, &$order): void {
			$order = $this->move($id, 'processing');
		});

		$this->assert_booking($id, 'pending', 'pending');
		$this->assertStringContainsString('could not be recorded on booking #' . $id, $this->notes($order));
		$this->assertStringContainsString('could not be recorded', $this->logged());
		$this->assertNotSame('', $this->meta($id, self::TRACE));
	}

	public function test_an_order_step_cut_short_is_caught_up_and_not_cancelled(): void
	{
		// After the first vehicle, and between its payment and its approval.
		foreach (array( 'mhmrentiva_booking_status_changed', 'mhmrentiva_pickup_payment_changed' ) as $at) {
			list( $a, $b ) = $this->pair();
			$this->cut_short_at($at, fn () => $this->move($a, 'processing'));
			$this->assert_booking($b, 'pending', 'pending', 'Fixture: not reached. ' . $at);
			$this->let_lapse($b);

			AutoCancel::run();

			foreach (array( $a, $b ) as $id) {
				$this->assert_booking($id, 'confirmed', 'paid', $at);
				$this->assertSame('', $this->meta($id, self::TRACE));
				$this->put($id, array( '_mhmrentiva_status' => 'cancelled' ));
			}
		}

		// Approved before: only its payment is missing.
		$id = $this->request()[0];
		$this->assertTrue(Status::update_status($id, Status::CONFIRMED));
		$this->while_the_payment_fails($id, fn () => $this->move($id, 'processing'));
		$this->assert_booking($id, 'confirmed', 'pending', 'Fixture.');

		AutoCancel::run();

		$this->assert_booking($id, 'confirmed', 'paid');
	}

	/** An order nobody can read must not be tried for ever, and staff has to hear of it. */
	public function test_catching_up_ends_when_the_order_cannot_be_read(): void
	{
		$id = $this->request()[0];
		$this->while_the_payment_fails($id, fn () => $this->move($id, 'processing'));
		$order_id = $this->order_of($id)->get_id();
		add_filter('woocommerce_order_class', static function ($class_name, $type, $asked) use ($order_id) {
			if ($order_id === (int) $asked) {
				throw new \LogicException('Broken add-on');
			}

			return $class_name;
		}, 10, 3);

		for ($try = 1; $try <= 4; ++$try) {
			RequestOrder::catch_up();
			$this->assertNotSame('', $this->meta($id, self::TRACE), 'Try ' . $try);
		}
		$this->assertStringNotContainsString('after several tries', $this->history($id));
		RequestOrder::catch_up();

		$this->assertSame('', $this->meta($id, self::TRACE));
		$this->assertStringContainsString('after several tries', $this->history($id));
		$this->assertStringContainsString('Broken add-on', $this->logged(), 'What broke is in the log.');
	}

	public function test_catching_up_ends_after_five_tries_or_when_the_order_was_moved_back(): void
	{
		$id = $this->request()[0];
		$this->while_the_payment_fails($id, function () use ($id): void {
			$order = $this->move($id, 'processing');
			$said  = substr_count($this->notes($order), 'booking #' . $id);
			for ($try = 1; $try <= 4; ++$try) {
				RequestOrder::catch_up();
				$this->assertNotSame('', $this->meta($id, self::TRACE), 'Try ' . $try);
			}
			$this->assertSame($said, substr_count($this->notes($order), 'booking #' . $id), 'Not said again at every try.');

			RequestOrder::catch_up();

			$this->assertSame('', $this->meta($id, self::TRACE));
			$this->assertSame($said + 1, substr_count($this->notes($order), 'booking #' . $id));
			$this->assertStringContainsString('after several tries', $this->notes($order));
			$this->assertStringContainsString('after several tries', $this->history($id));
		});

		$other = $this->request($this->rental_data($this->pickup_vehicle('Third')))[0];
		$this->while_the_payment_fails($other, fn () => $this->move($other, 'processing'));
		$trace = $this->meta($other, self::TRACE);
		$this->move($other, 'on-hold');
		$this->assertSame('', $this->meta($other, self::TRACE));
		$this->put($other, array( self::TRACE => $trace ));

		RequestOrder::catch_up();

		$this->assert_booking($other, 'pending', 'pending');
		$this->assertSame('', $this->meta($other, self::TRACE));
	}

	public function test_a_refusal_for_taken_dates_is_not_tried_again(): void
	{
		$id = $this->request()[0];
		$this->let_lapse($id);
		$this->take_dates_of($id);

		$this->move($id, 'processing');

		$this->assertSame('', $this->meta($id, self::TRACE), 'A refusal is an outcome.');
	}

	public function test_an_order_paid_in_the_minute_it_lapses_keeps_its_request(): void
	{
		$id = $this->request()[0];
		$this->let_lapse($id);
		$order_id = $this->order_of($id)->get_id();
		$name     = BookingMutex::name($id);
		$done     = false;
		add_filter('query', static function ($query) use ($name, $id, $order_id, &$done) {
			if (! $done && str_contains( (string) $query, "GET_LOCK('" . $name . "'")) {
				$done = true;
				// The other request stands right before its first booking.
				RequestOrder::expect(wc_get_order($order_id));
			}

			return $query;
		});

		$this->assertSame(0, RequestExpiry::sweep());

		$this->assertTrue($done, 'Fixture.');
		$this->assert_booking($id, 'pending', 'pending');
		$this->assertNotSame('', $this->meta($id, self::TRACE));
	}

	// ----------------------------------------------------------- closing and paying it elsewhere

	public function test_the_customer_cannot_cancel_the_order_around_the_rental_rules(): void
	{
		$marked   = $this->request()[0];
		$unmarked = $this->transfer($this->rental_data($this->pickup_vehicle('Transfer')))[0];
		foreach (array( 'pending', 'failed' ) as $status) {
			$this->assertArrayNotHasKey('cancel', wc_get_account_orders_actions($this->move($marked, $status)), $status);
			$this->assertArrayHasKey('cancel', wc_get_account_orders_actions($this->move($unmarked, $status)), $status);
		}
	}

	public function test_cancelling_the_order_keeps_a_completed_rental(): void
	{
		list( $a, $b ) = $this->pair();
		$this->put($a, array( '_mhmrentiva_status' => 'completed' ));

		$order = $this->move($a, 'cancelled');

		$this->assertSame('completed', $this->meta($a, '_mhmrentiva_status'));
		$this->assertStringContainsString('booking #' . $a . ' stays', $this->notes($order));
		$this->assertSame('cancelled', $this->meta($b, '_mhmrentiva_status'));
	}

	public function test_woocommerce_does_not_cancel_a_pending_order_that_holds_a_request(): void
	{
		$id = $this->request()[0];
		$this->assertTrue(Status::update_status($id, Status::CONFIRMED));
		$this->age($this->move($id, 'pending'));

		wc_cancel_unpaid_orders();

		$this->assertSame('pending', $this->order_of($id)->get_status());
		$this->assert_booking($id, 'confirmed', 'pending');
	}

	/** Placed at checkout, and older than WooCommerce keeps stock for it. */
	private function age(\WC_Order $order): void
	{
		add_filter('pre_option_woocommerce_manage_stock', static fn (): string => 'yes');
		add_filter('pre_option_woocommerce_hold_stock_minutes', static fn (): string => '60');
		$order->set_created_via('checkout');
		$order->set_date_modified(time() - DAY_IN_SECONDS);
		$order->save();
		global $wpdb;
		$old = gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS);
		$wpdb->update($wpdb->posts, array( 'post_modified' => $old, 'post_modified_gmt' => $old ), array( 'ID' => $order->get_id() ));
		$wpdb->update($wpdb->prefix . 'wc_orders', array( 'date_updated_gmt' => $old ), array( 'id' => $order->get_id() ));
		$this->assertContains(
			(string) $order->get_id(),
			array_map('strval', \WC_Data_Store::load('order')->get_unpaid_orders(time() - HOUR_IN_SECONDS)),
			'Fixture: WooCommerce would take it.'
		);
	}

	public function test_the_order_cannot_be_paid_online(): void
	{
		$id = $this->request()[0];
		foreach (array( 'pending', 'failed' ) as $status) {
			$order = $this->move($id, $status);
			$this->assertFalse($order->needs_payment(), $status);
			$this->assertArrayNotHasKey('pay', wc_get_account_orders_actions($order), $status);
		}

		// A broken-off request is sent again through the Store API.
		$_SERVER['REQUEST_URI'] = '/' . rest_get_url_prefix() . '/wc/store/v1/checkout';
		$this->assertTrue($order->needs_payment());
	}

	// ----------------------------------------------------------- without a mark

	public function test_orders_without_a_mark_follow_the_old_mapping(): void
	{
		$id = $this->transfer()[0];
		$this->put($id, array( '_mhmrentiva_status' => 'confirmed' ));
		$this->move($id, 'pending');
		$this->assertSame('confirmed', $this->meta($id, '_mhmrentiva_status'), 'Waiting for payment says nothing.');
		$this->move($id, 'on-hold');
		$this->assert_booking($id, 'pending', 'pending');
		$this->put($id, array( '_mhmrentiva_status' => 'confirmed' ));
		$order = $this->move($id, 'failed');
		$this->assert_booking($id, 'pending', 'pending');
		$this->assertStringContainsString('The booking waits for payment', $this->notes($order));
		$this->assertTrue($order->needs_payment());

		$order = $this->move($id, 'processing');
		$this->assert_booking($id, 'confirmed', 'paid');
		$this->assertSame('', $this->meta($id, self::TRACE));
		$this->assertSame('', $this->meta($id, PickupPayment::COLLECTED_META));
		$this->assertNotNull($order->get_date_paid());

		$other = $this->transfer($this->rental_data($this->pickup_vehicle('Held')))[0];
		$this->age($this->move($other, 'pending'));
		wc_cancel_unpaid_orders();
		$this->assertSame('cancelled', $this->order_of($other)->get_status());
		$this->assertSame('cancelled', $this->meta($other, '_mhmrentiva_status'));
		$this->assertFalse(PayAtPickup::is_marked($other));
	}

	// ------------------------------------------------- the order says otherwise

	public function test_a_paid_status_that_was_not_saved_records_no_payment(): void
	{
		$id       = $this->request()[0];
		$order_id = $this->order_of($id)->get_id();
		$fail     = static function ($order) use ($order_id): void {
			if ($order_id === $order->get_id() && 'processing' === $order->get_status('edit')) {
				throw new \Exception('not saved');
			}
		};
		add_action('woocommerce_before_order_object_save', $fail);
		$this->stored_order($order_id)->update_status('processing');
		// WooCommerce up to 11.2.1 announces the change all the same.
		$order = $this->stored_order($order_id);
		do_action('woocommerce_order_status_changed', $order_id, 'on-hold', 'processing', $order);
		remove_action('woocommerce_before_order_object_save', $fail);

		$this->assertSame('on-hold', $this->stored_order($order_id)->get_status(), 'Fixture: not saved.');
		$this->assert_booking($id, 'pending', 'pending');
		$this->assertSame('', $this->meta($id, self::TRACE));
	}

	public function test_an_order_moved_back_while_the_task_was_waiting_is_not_paid(): void
	{
		$id    = $this->request()[0];
		$order = null;
		$this->while_the_payment_fails($id, function () use ($id, &$order): void {
			$order = $this->move($id, 'processing');
		});
		$this->assertNotSame('', $this->meta($id, self::TRACE), 'Fixture: left for the task.');
		$name = BookingMutex::name($id, 'booking');
		$done = false;
		add_filter('query', function ($query) use ($name, $order, &$done) {
			if (! $done && str_contains( (string) $query, "GET_LOCK('" . $name . "'")) {
				$done = true;
				$this->stored_order($order->get_id())->update_status('on-hold');
			}

			return $query;
		});

		RequestOrder::catch_up();

		$this->assertTrue($done, 'Fixture.');
		$this->assert_booking($id, 'pending', 'pending');
	}

	public function test_a_payment_stays_when_the_order_still_says_paid(): void
	{
		$id    = $this->request()[0];
		$order = $this->move($id, 'processing');

		$this->assertFalse(PickupPayment::withdraw($id, PickupPayment::VIA_ORDER)['ok']);

		$this->assert_booking($id, 'confirmed', 'paid');
		$this->assertSame('processing', $this->stored_order($order->get_id())->get_status());
	}

	public function test_a_payment_stays_when_the_order_cannot_be_read(): void
	{
		$id = $this->request()[0];
		$this->move($id, 'processing');
		add_filter('woocommerce_order_class', '__return_false');

		$this->assertFalse(PickupPayment::withdraw($id, PickupPayment::VIA_ORDER)['ok']);

		remove_filter('woocommerce_order_class', '__return_false');
		$this->assert_booking($id, 'confirmed', 'paid');
	}

	public function test_an_unmarked_order_is_not_asked_whether_its_rentals_are_done(): void
	{
		list( $a )  = $this->transfer($this->rental_data($this->site_vehicle), $this->rental_data($this->pickup_vehicle('Second')));
		$order_id   = $this->order_of($a)->get_id();
		$asked      = 0;
		add_filter('mhmrentiva_booking_lock_wait', static function ($seconds, $booking_id) use (&$asked) {
			$asked += 0 === $booking_id ? 1 : 0;

			return $seconds;
		}, 10, 2);
		$this->put($a, array( '_mhmrentiva_status' => 'cancelled', SharedUnpaidOrder::PENDING_META => SharedUnpaidOrder::mark_value($order_id) ));

		$this->assertSame(SharedUnpaidOrder::DETACHED, SharedUnpaidOrder::finish($a, $order_id));

		$this->assertSame(0, $asked);
	}
}
