<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Pickup;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Handover\HandoverAjax;
use MHMRentiva\Admin\Booking\Handover\HandoverRecord;
use MHMRentiva\Admin\Booking\Helpers\CancellationHandler;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\PickupPayment;
use MHMRentiva\Admin\Payment\Pickup\RequestExpiry;
use MHMRentiva\Admin\Payment\Pickup\RequestOrder;
use MHMRentiva\Tests\Support\HandoverFixtures;
use MHMRentiva\Tests\Support\RequestFixtures;
use WP_UnitTestCase;

/**
 * The order of a request is over when every rental on it is over and paid.
 *
 * @covers \MHMRentiva\Admin\Payment\Pickup\RequestOrder
 */
final class RequestOrderCompletionTest extends WP_UnitTestCase
{
	use HandoverFixtures;
	use RequestFixtures;

	private const WAITS = 'its order is still waiting for payment';

	public function setUp(): void
	{
		parent::setUp();
		$this->set_up_requests();
		RequestOrder::register();
		$this->as_administrator();
	}

	public function tearDown(): void
	{
		RequestOrder::run_deferred();
		$this->tear_down_requests();
		parent::tearDown();
	}

	/** @return list<int> Vehicles handed over, on one order. */
	private function on_the_road(int $vehicles = 1): array
	{
		$rentals = array( $this->rental_data($this->site_vehicle) );
		for ($n = 1; $n < $vehicles; ++$n) {
			$rentals[] = $this->rental_data($this->pickup_vehicle('Vehicle ' . $n));
		}
		$ids = $this->request(...$rentals);
		foreach ($ids as $id) {
			$this->assertTrue(Status::update_status($id, Status::CONFIRMED));
			$this->assertTrue(Status::update_status($id, Status::IN_PROGRESS));
		}

		return $ids;
	}

	private function end(int $id): void
	{
		$this->assertTrue(Status::update_status($id, Status::COMPLETED), 'Fixture: the rental ended.');
	}

	private function pay(int $id): void
	{
		$this->assertTrue(PickupPayment::mark_by_hand($id)['ok'], 'Fixture: paid.');
	}

	private function assert_order(int $order_id, string $status, bool $dated, string $message = ''): void
	{
		$order = $this->stored_order($order_id);
		$this->assertSame($status, $order->get_status(), $message);
		$this->assertSame($dated, null !== $order->get_date_paid(), $message);
	}

	private function history(int $id): string
	{
		wp_cache_delete($id, 'post_meta');

		return (string) wp_json_encode(get_post_meta($id, '_mhmrentiva_booking_history', true));
	}

	public function test_an_unpaid_rental_that_ends_leaves_its_order_waiting(): void
	{
		$id    = $this->on_the_road()[0];
		$order = $this->order_of($id)->get_id();

		$this->end($id);

		$this->assert_order($order, 'on-hold', false);
		$this->assertSame('pending', $this->meta($id, '_mhmrentiva_payment_status'));
		$this->assertStringContainsString(self::WAITS, $this->history($id));
	}

	public function test_the_order_completes_when_the_payment_is_marked_later(): void
	{
		$id    = $this->on_the_road()[0];
		$order = $this->order_of($id)->get_id();
		$this->end($id);

		$this->pay($id);

		$this->assert_order($order, 'completed', true);
		$this->assertSame(PickupPayment::VIA_HAND, $this->meta($id, PickupPayment::VIA_META));
		$this->assertTrue(RequestOrder::complete_if_done($order), 'Asking again is harmless.');
	}

	public function test_the_order_completes_when_the_last_paid_rental_ends(): void
	{
		$id    = $this->on_the_road()[0];
		$order = $this->order_of($id)->get_id();
		$this->pay($id);
		$this->assert_order($order, 'on-hold', false, 'Still on the road.');
		$this->end($id);
		$this->assert_order($order, 'completed', true);
		$this->assertStringNotContainsString(self::WAITS, $this->history($id));

		// The return desk changes the status while it holds the booking's lock.
		$this->make_booking(Status::IN_PROGRESS);
		$id = $this->booking;
		$this->put($id, array( PayAtPickup::META => PayAtPickup::VALUE, '_mhmrentiva_payment_status' => 'pending', '_mhmrentiva_payment_type' => 'full' ));
		$order = $this->pickup_order(array( array( $id, '100' ) ))->get_id();
		$this->pay($id);
		$issued = HandoverAjax::issue($id, HandoverRecord::RETURN, $this->return_fields(), array( 'email' ), 'return-1', true, array( 'no_pickup_doc' => 'Paper.' ));
		$this->assertIsArray($issued, is_wp_error($issued) ? $issued->get_error_message() : '');
		$this->assertSame('completed', $this->meta($id, '_mhmrentiva_status'), 'Fixture.');
		$this->assertNotFalse(has_action('shutdown', array( RequestOrder::class, 'run_deferred' )));

		RequestOrder::run_deferred();

		$this->assert_order($order, 'completed', true);
	}

	public function test_two_vehicles_complete_the_order_only_together(): void
	{
		list( $a, $b ) = $this->on_the_road(2);
		$order         = $this->order_of($a)->get_id();
		$this->end($a);
		$this->pay($a);
		$this->assert_order($order, 'on-hold', false);
		$this->pay($b);
		$this->assert_order($order, 'on-hold', false);

		$this->end($b);

		$this->assert_order($order, 'completed', true);
	}

	public function test_the_order_completes_with_the_rest_when_a_vehicle_is_cancelled(): void
	{
		foreach (array( 'cancel first', 'complete first' ) as $sequence) {
			$ids = $this->request($this->rental_data($this->pickup_vehicle($sequence . ' A')), $this->rental_data($this->pickup_vehicle($sequence . ' B')));
			list( $a, $b ) = $ids;
			$order         = $this->order_of($a)->get_id();
			$this->assertTrue(Status::update_status($a, Status::CONFIRMED));
			$this->assertTrue(Status::update_status($a, Status::IN_PROGRESS));

			$steps = array(
				fn () => $this->assertTrue(CancellationHandler::cancel_booking($b, get_current_user_id(), '', true)['cancelled'] ?? false),
				function () use ($a): void {
					$this->end($a);
					$this->pay($a);
				},
			);
			foreach ('cancel first' === $sequence ? $steps : array_reverse($steps) as $step) {
				$this->assert_order($order, 'on-hold', false, $sequence);
				$step();
			}

			$this->assert_order($order, 'completed', true, $sequence);
			$this->assertSame('cancelled', $this->meta($b, '_mhmrentiva_status'));
		}
	}

	public function test_the_order_total_is_then_the_remaining_vehicles_share(): void
	{
		list( $a, $b ) = $this->on_the_road(2);
		$order         = $this->order_of($a);
		$share         = $this->share_minor($order, $a);
		$this->put($b, array( '_mhmrentiva_status' => 'confirmed' ));
		$this->assertTrue(CancellationHandler::cancel_booking($b, get_current_user_id(), '', true)['cancelled'] ?? false);
		$this->end($a);
		$this->pay($a);

		$after = $this->stored_order($order->get_id());

		$this->assertSame('completed', $after->get_status());
		$this->assertSame($share, $this->total_minor($after));
		$this->assertSame($share, (int) $this->meta($a, PickupPayment::COLLECTED_META));
	}

	public function test_taking_one_mark_back_reopens_the_order_and_not_the_other_payment(): void
	{
		list( $a, $b ) = $this->on_the_road(2);
		$order         = $this->order_of($a)->get_id();
		foreach (array( $a, $b ) as $id) {
			$this->end($id);
			$this->pay($id);
		}
		$this->assert_order($order, 'completed', true, 'Fixture.');

		$this->assertTrue(PickupPayment::withdraw($a)['ok']);

		$this->assert_order($order, 'on-hold', false);
		$this->assertNull($this->stored_order($order)->get_date_completed());
		$this->assertSame('pending', $this->meta($a, '_mhmrentiva_payment_status'));
		$this->assertSame('paid', $this->meta($b, '_mhmrentiva_payment_status'));
		$this->assertSame('completed', $this->meta($a, '_mhmrentiva_status'));

		$this->pay($a);
		$this->assert_order($order, 'completed', true, 'And again.');
	}

	public function test_an_order_moved_back_by_staff_is_not_completed_again(): void
	{
		$id    = $this->on_the_road()[0];
		$order = $this->order_of($id)->get_id();
		$this->end($id);
		$this->pay($id);

		$this->stored_order($order)->update_status('on-hold');
		RequestOrder::run_deferred();

		$this->assertSame('on-hold', $this->stored_order($order)->get_status());
		$this->assertSame('paid', $this->meta($id, '_mhmrentiva_payment_status'));
	}

	public function test_cancelling_a_request_paid_through_its_order_leaves_the_order(): void
	{
		$id    = $this->request()[0];
		$order = $this->order_of($id)->get_id();
		$this->stored_order($order)->update_status('processing');
		$this->assertSame('paid', $this->meta($id, '_mhmrentiva_payment_status'), 'Fixture.');

		$this->assertTrue(Status::update_status($id, Status::CANCELLED));

		$this->assert_order($order, 'processing', true);
	}

	public function test_the_order_completes_when_the_last_open_request_lapses(): void
	{
		list( $a, $b ) = $this->request($this->rental_data($this->site_vehicle), $this->rental_data($this->pickup_vehicle('Second')));
		$order         = $this->order_of($a)->get_id();
		$this->assertTrue(Status::update_status($a, Status::CONFIRMED));
		$this->assertTrue(Status::update_status($a, Status::IN_PROGRESS));
		$this->end($a);
		$this->pay($a);
		$this->let_lapse($b);

		$this->assertSame(1, RequestExpiry::sweep());

		$this->assert_order($order, 'completed', true);
		$this->assertSame('cancelled', $this->meta($b, '_mhmrentiva_status'));
	}

	public function test_an_unmarked_booking_still_completes_its_order(): void
	{
		$id    = $this->transfer()[0];
		$order = $this->order_of($id)->get_id();
		$this->put($id, array( '_mhmrentiva_status' => 'in_progress', '_mhmrentiva_payment_status' => 'paid' ));

		$this->end($id);

		$this->assert_order($order, 'completed', true);
	}
}
