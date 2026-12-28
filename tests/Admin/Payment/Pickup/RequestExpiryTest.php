<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Pickup;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Helpers\BookingMutex;
use MHMRentiva\Admin\Emails\Notifications\BookingNotifications;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\RequestExpiry;
use MHMRentiva\Admin\Payment\Pickup\RequestGate;
use MHMRentiva\Admin\Payment\Pickup\RequestOrder;
use MHMRentiva\Admin\Payment\WooCommerce\SharedUnpaidOrder;
use MHMRentiva\Admin\PostTypes\Maintenance\AutoCancel;
use MHMRentiva\Tests\Support\RequestFixtures;
use WP_UnitTestCase;

/**
 * A request nobody answered in time: the booking and its order close, whatever
 * the site chose for unpaid bookings.
 *
 * @covers \MHMRentiva\Admin\Payment\Pickup\RequestExpiry
 * @covers \MHMRentiva\Admin\Payment\Pickup\RequestGate
 */
final class RequestExpiryTest extends WP_UnitTestCase
{
	use RequestFixtures;

	/** @var list<string> Subjects of the e-mails to the customer. */
	private array $mails = array();

	public function setUp(): void
	{
		parent::setUp();
		$this->set_up_requests();
		BookingNotifications::register();
		add_filter(
			'pre_wp_mail',
			function ($sent, array $mail): bool {
				if (in_array($this->customer_email, (array) $mail['to'], true)) {
					$this->mails[] = (string) $mail['subject'];
				}

				return true;
			},
			10,
			2
		);
	}

	public function tearDown(): void
	{
		$this->tear_down_requests();
		parent::tearDown();
	}

	private function auto_cancel(bool $on): void
	{
		$this->pickup_settings['mhmrentiva_booking_auto_cancel_enabled'] = $on ? '1' : '0';
	}

	/** @return list<int> Two vehicles sent in one request. */
	private function pair(bool $with_product = false): array
	{
		$ids = $this->request($this->rental_data($this->site_vehicle), $this->rental_data($this->pickup_vehicle('Second')));
		if ($with_product) {
			$order = $this->order_of($ids[0]);
			$order->add_product(wc_get_product($this->shop_product()), 1);
			$order->calculate_totals();
			$order->save();
		}
		$this->mails = array();

		return $ids;
	}

	/** Run $do once, right before anybody takes this lock. */
	private function before_lock(string $scope, int $id, callable $do): void
	{
		$name = BookingMutex::name($id, $scope);
		$done = false;
		add_filter('query', static function ($query) use ($name, $do, &$done) {
			if (! $done && str_contains( (string) $query, "GET_LOCK('" . $name . "'")) {
				$done = true;
				$do();
			}

			return $query;
		});
	}

	private function assert_lapsed(int $id): void
	{
		$this->assertSame(Status::CANCELLED, $this->meta($id, '_mhmrentiva_status'));
		$this->assertSame('cancelled', $this->meta($id, '_mhmrentiva_payment_status'));
		$this->assertNotSame('', $this->meta($id, '_mhmrentiva_auto_cancelled'));
		$this->assertNotSame('', $this->meta($id, '_mhmrentiva_auto_cancelled_reason'));
		$this->assert_settled($id);
	}

	/** Nothing waits for the scheduled task any more. */
	private function assert_settled(int $id): void
	{
		$this->assertSame('', $this->meta($id, SharedUnpaidOrder::PENDING_META));
	}

	/** @return list<int> The bookings the order's lines name; 0 for a product. */
	private function lines(\WC_Order $order): array
	{
		return array_values(array_map(static fn (\WC_Order_Item $item): int => (int) $item->get_meta('_mhmrentiva_booking_id'), $order->get_items()));
	}

	/** @return list<string> */
	private function notes(\WC_Order $order): array
	{
		return array_map(static fn ($note): string => (string) $note->content, wc_get_order_notes(array( 'order_id' => $order->get_id() )));
	}

	public function test_a_lapsed_request_is_cancelled_with_automatic_cancellation_off(): void
	{
		foreach (array( '0', '1' ) as $own_email) {
			$this->auto_cancel(false);
			$this->pickup_settings['mhmrentiva_send_auto_cancel_email'] = $own_email;
			list( $id )  = $this->request($this->rental_data($this->pickup_vehicle()));
			$this->mails = array();
			$order       = $this->order_of($id);
			$this->let_lapse($id);

			$changes = $this->changes_during(static fn () => AutoCancel::run());

			$this->assertSame(array( array( $id, 'pending', 'cancelled' ) ), $changes);
			$this->assert_lapsed($id);
			$this->assertSame('cancelled', $this->stored_order($order->get_id())->get_status());
			$this->assertCount(1, $this->mails, 'The customer is told once.');
			$rows = array_filter( (array) get_post_meta($id, '_mhmrentiva_booking_history', true), static fn ($row): bool => 'cancelled' === ( $row['payment_to'] ?? '' ));
			$this->assertCount(1, $rows, 'The payment history says it once.');
		}
	}

	public function test_the_automatic_cancellation_is_announced_with_the_dates_free_again(): void
	{
		list( $id ) = $this->request();
		$this->let_lapse($id);
		$heard = array();
		add_action('mhmrentiva_booking_auto_cancelled', static function ($booking_id, $status) use (&$heard): void {
			$heard[] = array( $booking_id, $status );
		}, 10, 2);

		$this->assertSame(1, RequestExpiry::sweep());
		$this->assertSame(0, RequestExpiry::sweep());

		$this->assertSame(array( array( $id, 'cancelled' ) ), $heard);
	}

	public function test_the_other_sweeps_never_select_a_marked_booking(): void
	{
		$this->auto_cancel(true);
		list( $approved ) = $this->request();
		$this->assertTrue(Status::update_status($approved, Status::CONFIRMED, 0));
		$this->put($approved, array( '_mhmrentiva_pickup_date' => gmdate('Y-m-d', time() - 3 * DAY_IN_SECONDS) ));
		$old = $this->hand_made();
		$this->put($old, array( '_mhmrentiva_payment_method' => 'bacs' ));
		$this->age($old);

		AutoCancel::run();

		$this->assertSame('confirmed', $this->meta($approved, '_mhmrentiva_status'));
		$this->assertSame('pending', $this->meta($old, '_mhmrentiva_status'));
	}

	private function age(int $id): void
	{
		$long_ago = time() - WEEK_IN_SECONDS;
		wp_update_post(array( 'ID' => $id, 'edit_date' => true, 'post_date' => gmdate('Y-m-d H:i:s', $long_ago), 'post_date_gmt' => gmdate('Y-m-d H:i:s', $long_ago) ));
	}

	public function test_a_request_without_a_deadline_is_left_alone(): void
	{
		$id = $this->hand_made();
		$this->age($id);

		$this->assertFalse(RequestExpiry::is_due($id));
		$this->assertSame(0, RequestExpiry::sweep());
		$this->assertSame('pending', $this->meta($id, '_mhmrentiva_status'));
	}

	public function test_a_paid_request_waiting_for_dates_does_not_lapse(): void
	{
		list( $id ) = $this->request();
		$this->let_lapse($id);
		$this->put($id, array( '_mhmrentiva_payment_status' => 'paid' ));

		$this->assertSame(0, RequestExpiry::sweep());
		$this->assertFalse(RequestGate::lapse($id, 'Test'));
		$this->assertSame('pending', $this->meta($id, '_mhmrentiva_status'));
	}

	public function test_a_request_approved_between_the_query_and_the_lock_stands(): void
	{
		list( $id ) = $this->request();
		$this->let_lapse($id);
		$this->before_lock('booking', $id, function () use ($id): void {
			$this->assertTrue(Status::update_status($id, Status::CONFIRMED, 0), RequestGate::refusal($id));
		});

		$this->assertSame(0, RequestExpiry::sweep());

		$this->assertSame('confirmed', $this->meta($id, '_mhmrentiva_status'));
		$this->assertSame('on-hold', $this->order_of($id)->get_status());
	}

	public function test_a_deadline_moved_forward_between_the_query_and_the_lock_stands(): void
	{
		list( $id ) = $this->request();
		$this->let_lapse($id);
		$this->before_lock('booking', $id, function () use ($id): void {
			$this->assertTrue(Status::update_status($id, Status::CONFIRMED, 0));
			$this->assertTrue(Status::update_status($id, Status::PENDING, 0));
		});

		$this->assertSame(0, RequestExpiry::sweep());

		$this->assertSame('pending', $this->meta($id, '_mhmrentiva_status'));
	}

	public function test_two_vehicles_that_lapse_together_close_the_same_way(): void
	{
		list( $a, $b ) = $this->pair();
		$order         = $this->order_of($a);
		$this->let_lapse($a, $b);
		$cancelled = 0;
		add_action('woocommerce_order_status_cancelled', static function () use (&$cancelled): void {
			++$cancelled;
		});

		$this->assertSame(2, RequestExpiry::sweep());

		$this->assert_lapsed($a);
		$this->assert_lapsed($b);
		$this->assertCount(2, $this->mails, 'One for each vehicle.');
		$this->assertSame(1, $cancelled);
		$after = $this->stored_order($order->get_id());
		$this->assertSame('cancelled', $after->get_status());
		$this->assertSame(array( $a, $b ), $this->lines($after), 'The order went as a whole.');
	}

	/** The batch ends between two vehicles of one order: the order is not taken apart for that. */
	public function test_a_full_batch_does_not_split_an_order(): void
	{
		list( $a, $b ) = $this->pair();
		$order         = $this->order_of($a);
		$this->let_lapse($a, $b);

		RequestExpiry::sweep(1);

		$this->assert_lapsed($a);
		$this->assert_lapsed($b);
		$this->assertSame(array( $a, $b ), $this->lines($this->stored_order($order->get_id())));
	}

	public function test_a_whole_order_with_a_shop_product_is_cancelled_too(): void
	{
		list( $a, $b ) = $this->pair(true);
		$order         = $this->order_of($a);
		$this->let_lapse($a, $b);

		RequestExpiry::sweep();

		$after = $this->stored_order($order->get_id());
		$this->assertSame('cancelled', $after->get_status());
		$this->assertSame(array( $a, $b, 0 ), $this->lines($after));
		$this->assert_lapsed($a);
	}

	/**
	 * @return array<string, array{0: bool, 1: bool, 2: bool}>
	 */
	public static function cuts(): array
	{
		$cases = array();
		foreach (array( 'after one', 'after both' ) as $both => $when) {
			foreach (array( '', ' with a product' ) as $product => $name) {
				foreach (array( ' sweep first', ' clean-up first' ) as $clean_up => $first) {
					$cases[ $when . $name . $first ] = array( (bool) $both, (bool) $product, (bool) $clean_up );
				}
			}
		}

		return $cases;
	}

	/** @dataProvider cuts */
	public function test_a_sweep_cut_short_closes_the_order_whole_on_the_next_run(bool $both, bool $product, bool $clean_up_first): void
	{
		list( $a, $b ) = $this->pair($product);
		$order         = $this->order_of($a);
		$this->let_lapse($a, $b);
		foreach ($both ? array( $a, $b ) : array( $a ) as $id) {
			$this->assertTrue(RequestGate::lapse($id, 'Test'));
			$this->assertNotSame('', $this->meta($id, SharedUnpaidOrder::PENDING_META), 'The order is still to be settled.');
		}
		$this->assertSame('on-hold', $this->stored_order($order->get_id())->get_status());

		if ($clean_up_first) {
			SharedUnpaidOrder::finish_interrupted();
		}
		RequestExpiry::sweep();
		SharedUnpaidOrder::finish_interrupted();

		$after = $this->stored_order($order->get_id());
		$this->assertSame('cancelled', $after->get_status());
		$this->assertSame($product ? array( $a, $b, 0 ) : array( $a, $b ), $this->lines($after));
		$this->assert_lapsed($a);
		$this->assert_lapsed($b);
	}

	public function test_waiting_for_the_whole_order_has_an_end(): void
	{
		list( $a, $b ) = $this->pair();
		$order         = $this->order_of($a);
		$this->let_lapse($a, $b);
		RequestGate::lapse($a, 'Test');

		for ($run = 1; $run < 5; ++$run) {
			SharedUnpaidOrder::finish_interrupted();
			$this->assertSame(array( $a, $b ), $this->lines($this->stored_order($order->get_id())), 'Run ' . $run);
		}
		SharedUnpaidOrder::finish_interrupted();

		$this->assertSame(array( $b ), $this->lines($this->stored_order($order->get_id())));
		$this->assert_settled($a);
	}

	public function test_a_sweep_cut_short_and_then_approved_takes_the_closed_line_off(): void
	{
		list( $a, $b ) = $this->pair();
		$order         = $this->order_of($a);
		$this->let_lapse($a, $b);
		RequestGate::lapse($a, 'Test');
		$this->assertTrue(Status::update_status($b, Status::CONFIRMED, 0), RequestGate::refusal($b));

		SharedUnpaidOrder::finish_interrupted();

		$after = $this->stored_order($order->get_id());
		$this->assertSame('on-hold', $after->get_status());
		$this->assertSame(array( $b ), $this->lines($after));
		$this->assert_settled($a);
	}

	public function test_an_empty_mark_reads_as_unmarked_in_every_sweep(): void
	{
		$this->auto_cancel(true);
		list( $by_deadline ) = $this->transfer();
		list( $by_creation ) = $this->transfer($this->rental_data($this->pickup_vehicle()));
		list( $by_pickup )   = $this->transfer($this->rental_data($this->pickup_vehicle()));
		foreach (array( $by_deadline, $by_creation, $by_pickup ) as $id) {
			$this->put($id, array( PayAtPickup::META => '' ));
		}
		$this->let_lapse($by_deadline);
		$this->put($by_creation, array( '_mhmrentiva_payment_deadline' => '' ));
		$this->age($by_creation);
		$this->put($by_pickup, array( '_mhmrentiva_status' => 'confirmed', '_mhmrentiva_pickup_date' => gmdate('Y-m-d', time() - 3 * DAY_IN_SECONDS) ));

		AutoCancel::run();

		foreach (array( $by_deadline, $by_creation, $by_pickup ) as $id) {
			$this->assertSame('cancelled', $this->meta($id, '_mhmrentiva_status'));
		}
	}

	public function test_a_vehicle_whose_time_is_not_up_keeps_the_order(): void
	{
		list( $a, $b ) = $this->pair();
		$order         = $this->order_of($a);
		$this->let_lapse($a);

		$this->assertSame(1, RequestExpiry::sweep());

		$this->assert_lapsed($a);
		$this->assertSame('pending', $this->meta($b, '_mhmrentiva_status'));
		$after = $this->stored_order($order->get_id());
		$this->assertSame('on-hold', $after->get_status());
		$this->assertSame(array( $b ), $this->lines($after));
		$this->assertSame( (string) $order->get_id(), $this->meta($a, SharedUnpaidOrder::DETACHED_ORDER_META));
	}

	public function test_a_request_approved_midway_through_a_whole_order_keeps_the_order(): void
	{
		list( $a, $b ) = $this->pair();
		$order         = $this->order_of($a);
		$this->let_lapse($a, $b);
		$this->before_lock('booking', $b, static function () use ($b): void {
			Status::update_status($b, Status::CONFIRMED, 0);
		});

		$this->assertSame(1, RequestExpiry::sweep());

		$this->assert_lapsed($a);
		$this->assertSame('confirmed', $this->meta($b, '_mhmrentiva_status'));
		$after = $this->stored_order($order->get_id());
		$this->assertSame('on-hold', $after->get_status());
		$this->assertSame(array( $b ), $this->lines($after));
	}

	public function test_an_order_paid_after_its_requests_lapsed_is_not_cancelled(): void
	{
		list( $a, $b ) = $this->pair();
		$order         = $this->order_of($a);
		$this->let_lapse($a, $b);
		$this->before_lock('order', $order->get_id(), static function () use ($order): void {
			wc_get_order($order->get_id())->update_status('processing');
		});

		$this->assertSame(2, RequestExpiry::sweep());

		$after = $this->stored_order($order->get_id());
		$this->assertSame('processing', $after->get_status());
		$this->assertNotNull($after->get_date_paid());
		$this->assertSame(array( $a, $b ), $this->lines($after));
		$this->assertStringContainsString('payment date', implode("\n", $this->notes($after)));
		$this->assert_lapsed($a);
		$this->assert_lapsed($b);
	}

	public function test_a_request_on_a_paid_order_does_not_lapse(): void
	{
		list( $id ) = $this->request();
		$this->let_lapse($id);
		$order = $this->order_of($id);
		$order->set_date_paid(time());
		$order->save();

		$this->assertSame(0, RequestExpiry::sweep());
		$this->assertSame('pending', $this->meta($id, '_mhmrentiva_status'));
	}

	/** Staff can remove the date of a payment; the status still says the money is here. */
	public function test_a_request_whose_order_has_a_paid_status_without_a_date_does_not_lapse(): void
	{
		foreach (array( 'processing', 'completed' ) as $status) {
			list( $id ) = $this->request($this->rental_data($this->pickup_vehicle($status)));
			$order      = $this->order_of($id);
			$order->update_status($status);
			$order->set_date_paid(null);
			$order->save();
			$this->put($id, array( '_mhmrentiva_status' => 'pending', '_mhmrentiva_payment_status' => 'pending' ));
			delete_post_meta($id, RequestOrder::CATCH_UP_META);
			$this->let_lapse($id);
			$this->assertNull($this->order_of($id)->get_date_paid(), 'Fixture.');

			$this->assertFalse(RequestExpiry::is_due($id), $status);
			$this->assertSame(0, RequestExpiry::sweep());
			$this->assertSame('pending', $this->meta($id, '_mhmrentiva_status'));
		}
	}

	public function test_a_no_show_line_keeps_the_order_open(): void
	{
		foreach (array( false, true ) as $with_product) {
			$this->site_vehicle = $this->pickup_vehicle();
			list( $a, $b )      = $this->pair($with_product);
			$order              = $this->order_of($a);
			$this->put($b, array( '_mhmrentiva_status' => 'no_show' ));
			$this->let_lapse($a);

			$this->assertSame(1, RequestExpiry::sweep());

			$this->assert_lapsed($a);
			$this->assertSame('no_show', $this->meta($b, '_mhmrentiva_status'));
			$after = $this->stored_order($order->get_id());
			$this->assertSame('on-hold', $after->get_status());
			$this->assertSame($with_product ? array( $b, 0 ) : array( $a, $b ), $this->lines($after), 'Without anything living the staff decides about all of it.');
		}
	}

	/** A listener that breaks must not leave the rest of the sweep undone. */
	public function test_a_broken_listener_does_not_stop_the_sweep(): void
	{
		list( $a, $b ) = $this->pair();
		$order         = $this->order_of($a);
		$this->let_lapse($a, $b);
		add_action('mhmrentiva_booking_status_changed', static function (): void {
			throw new \RuntimeException('Broken add-on');
		}, 1);

		$this->assertSame(2, RequestExpiry::sweep());

		$this->assert_lapsed($a);
		$this->assertSame('cancelled', $this->stored_order($order->get_id())->get_status());
	}

	/** Reading this order breaks in somebody else's code, with an error nobody expects. */
	private function break_reading(int $order_id): void
	{
		add_filter('woocommerce_order_class', static function ($class_name, $type, $id) use ($order_id) {
			if ($order_id === (int) $id) {
				throw new \LogicException('Broken add-on');
			}

			return $class_name;
		}, 10, 3);
	}

	public function test_an_order_that_cannot_be_read_does_not_stop_the_other_requests(): void
	{
		list( $broken ) = $this->request();
		list( $fine )   = $this->request($this->rental_data($this->pickup_vehicle('Second')));
		$this->let_lapse($broken, $fine);
		$this->break_reading($this->order_of($broken)->get_id());

		$this->assertSame(1, RequestExpiry::sweep());

		$this->assertSame('pending', $this->meta($broken, '_mhmrentiva_status'));
		$this->assert_lapsed($fine);
	}

	/** Neither the requests nor the orders that wait to be recorded may hold up the sweeps of every other booking. */
	public function test_a_request_that_breaks_does_not_stop_the_ordinary_sweeps(): void
	{
		$this->auto_cancel(true);
		list( $broken ) = $this->request();
		list( $late )   = $this->transfer($this->rental_data($this->pickup_vehicle('Second')));
		$this->let_lapse($broken, $late);
		$order_id = $this->order_of($broken)->get_id();
		$this->put($broken, array( RequestOrder::CATCH_UP_META => $order_id . '|0' ));
		$this->break_reading($order_id);

		AutoCancel::run();

		$this->assertSame('pending', $this->meta($broken, '_mhmrentiva_status'));
		$this->assertSame('cancelled', $this->meta($late, '_mhmrentiva_status'));
	}

	/**
	 * A "not equal" clause of WP_Meta_Query joins every meta row of a booking;
	 * the sweeps run every five minutes on every site.
	 */
	public function test_leaving_requests_out_adds_no_join_to_the_sweeps(): void
	{
		$this->auto_cancel(true);
		$sweeps = array();
		add_filter('posts_request', static function ($sql) use (&$sweeps) {
			if (str_contains( (string) $sql, "'admin_manual'")) {
				$sweeps[] = (string) $sql;
			}

			return $sql;
		});

		AutoCancel::run();

		$this->assertCount(3, $sweeps);
		foreach ($sweeps as $sql) {
			list( $joins, $where ) = explode('WHERE', $sql, 2);
			$this->assertStringNotContainsString(PayAtPickup::META, $joins);
			$this->assertStringContainsString('NOT ' . PayAtPickup::marked_sql($GLOBALS['wpdb']->posts . '.ID'), $where);
		}
	}

	/** What a sweep selects can be changed by another plugin; what it cancels must not follow. */
	public function test_a_request_is_not_swept_when_another_plugin_switches_the_query_filters_off(): void
	{
		$this->auto_cancel(true);
		list( $approved ) = $this->request();
		$this->assertTrue(Status::update_status($approved, Status::CONFIRMED, 0));
		$this->put($approved, array( '_mhmrentiva_pickup_date' => gmdate('Y-m-d', time() - 3 * DAY_IN_SECONDS) ));
		add_action('pre_get_posts', static function (\WP_Query $query): void {
			$query->set('suppress_filters', true);
		});

		AutoCancel::run();

		$this->assertSame('confirmed', $this->meta($approved, '_mhmrentiva_status'));
		$this->assertSame('pending', $this->meta($approved, '_mhmrentiva_payment_status'));
	}

	public function test_a_vehicle_that_breaks_does_not_keep_the_others_of_its_order(): void
	{
		list( $a, $b ) = $this->pair();
		$this->let_lapse($a, $b);
		$lock = BookingMutex::name($a, 'booking');
		add_filter('query', static function ($query) use ($lock) {
			if (str_contains( (string) $query, "GET_LOCK('" . $lock . "'")) {
				throw new \LogicException('Broken add-on');
			}

			return $query;
		});

		$this->assertSame(1, RequestExpiry::sweep());

		$this->assertSame('pending', $this->meta($a, '_mhmrentiva_status'));
		$this->assertSame('cancelled', $this->meta($b, '_mhmrentiva_status'));
	}

	public function test_nothing_lapses_inside_somebody_elses_transaction(): void
	{
		list( $id ) = $this->request();
		$this->let_lapse($id);
		$this->somebody_elses = true;

		$this->assertFalse(RequestGate::lapse($id, 'Test'));
		$this->assertSame('pending', $this->meta($id, '_mhmrentiva_status'));
	}

	public function test_the_deadline_shown_for_a_request_does_not_depend_on_automatic_cancellation(): void
	{
		$this->auto_cancel(false);
		list( $id ) = $this->request();

		$this->assertSame(strtotime($this->meta($id, '_mhmrentiva_payment_deadline') . ' UTC'), AutoCancel::payment_deadline($id));
		$this->assertNull(AutoCancel::payment_deadline($this->hand_made()));
		Status::update_status($id, Status::CONFIRMED, 0);
		$this->assertNull(AutoCancel::payment_deadline($id));
	}

	public function test_unmarked_sweeps_give_the_same_result_as_before(): void
	{
		foreach (array( false, true ) as $on) {
			$this->auto_cancel($on);
			$ids = $this->transfer($this->rental_data($this->pickup_vehicle()), $this->rental_data($this->pickup_vehicle()));
			$this->let_lapse(...$ids);
			$order = $this->order_of($ids[0]);

			AutoCancel::run();

			$this->assertSame($on ? 'cancelled' : 'on-hold', $this->stored_order($order->get_id())->get_status());
			foreach ($ids as $id) {
				$this->assertSame($on ? 'cancelled' : 'pending', $this->meta($id, '_mhmrentiva_status'));
			}
			$this->assertSame($on, '' !== $this->meta($ids[0], '_mhmrentiva_auto_cancelled'));
			$this->assertSame('', $this->meta($ids[1], '_mhmrentiva_auto_cancelled'), 'The second one went with the order.');
		}
	}

	public function test_a_request_without_a_payment_status_lapses_too(): void
	{
		$id = $this->request()[0];
		$this->let_lapse($id);
		delete_post_meta($id, '_mhmrentiva_payment_status');

		$this->assertSame(1, RequestExpiry::sweep());

		$this->assert_lapsed($id);
	}

	public function test_a_vehicle_that_is_busy_for_a_moment_does_not_split_the_order(): void
	{
		list( $a, $b ) = $this->pair();
		$order_id      = $this->order_of($a)->get_id();
		$this->let_lapse($a, $b);
		$this->before_lock('booking', $b, static function (): void {
			throw new \MHMRentiva\Admin\Booking\Helpers\BookingMutexBusy('mhmrentiva_booking_busy');
		});

		$this->assertSame(1, RequestExpiry::sweep(), 'Fixture: the second was busy.');
		$this->assertSame(array( $a, $b ), $this->lines($this->stored_order($order_id)));

		$this->assertSame(1, RequestExpiry::sweep());

		$order = $this->stored_order($order_id);
		$this->assertSame('cancelled', $order->get_status());
		$this->assertSame(array( $a, $b ), $this->lines($order));
		$this->assert_lapsed($a);
		$this->assert_lapsed($b);
	}

	/** Two lapsed requests are paid for again together, and the second has lost its dates. */
	public function test_a_revival_that_is_taken_back_leaves_the_request_as_it_lapsed(): void
	{
		list( $a, $b ) = $this->pair();
		$order         = $this->order_of($a);
		$this->let_lapse($a, $b);
		RequestExpiry::sweep();
		$this->take_dates_of($b);
		$cancellation = array( 'cancelled_by' => 7, 'cancellation_reason' => 'Changed "plans"' );
		update_post_meta($a, '_mhmrentiva_cancellation_data', wp_slash($cancellation));
		$keys   = array( '_mhmrentiva_status', '_mhmrentiva_payment_status', '_mhmrentiva_auto_cancelled', '_mhmrentiva_auto_cancelled_reason', '_mhmrentiva_payment_deadline' );
		$read   = fn (): array => array_map(fn (string $key): string => $this->meta($a, $key), array_combine($keys, $keys));
		$before = $read();
		$claim  = new \ReflectionMethod(\MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge::class, 'claim_order_bookings');
		$claim->setAccessible(true);

		$this->assertNotSame('', $claim->invoke(null, $order, array( $a, $b )), 'Fixture: refused.');

		$this->assertSame($before, $read());
		$this->assertSame($cancellation, get_post_meta($a, '_mhmrentiva_cancellation_data', true));
	}
}
