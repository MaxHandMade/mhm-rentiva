<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Pickup;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Payment\Core\PaymentDeadline;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\RequestExpiry;
use MHMRentiva\Tests\Support\RequestFixtures;
use WP_UnitTestCase;

/**
 * Until when the business can answer a request: the approval time, or the
 * pickup when that is sooner.
 *
 * @covers \MHMRentiva\Admin\Payment\Pickup\RequestExpiry
 */
final class RequestDeadlineTest extends WP_UnitTestCase
{
	use RequestFixtures;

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

	public function test_the_deadline_is_the_approval_time_or_the_pickup_whichever_is_first(): void
	{
		$now = 1800000000;

		$this->assertSame($now + DAY_IN_SECONDS, RequestExpiry::deadline($now, $now + WEEK_IN_SECONDS));
		$this->assertSame($now + 5 * HOUR_IN_SECONDS, RequestExpiry::deadline($now, $now + 5 * HOUR_IN_SECONDS));
		$this->assertSame($now + DAY_IN_SECONDS, RequestExpiry::deadline($now, $now - HOUR_IN_SECONDS), 'A pickup that has passed is no deadline.');
		$this->pickup_settings[ PayAtPickup::HOURS_OPTION_KEY ] = 2;
		$this->assertSame($now + 2 * HOUR_IN_SECONDS, RequestExpiry::deadline($now, $now + 5 * HOUR_IN_SECONDS));
		$this->pickup_settings[ PayAtPickup::HOURS_OPTION_KEY ] = 9999;
		$this->assertSame($now + 720 * HOUR_IN_SECONDS, RequestExpiry::deadline($now, $now + YEAR_IN_SECONDS));
	}

	public function test_each_vehicle_of_a_request_has_its_own_deadline(): void
	{
		$soon              = time() + 5 * HOUR_IN_SECONDS;
		list( $a, $b )     = $this->request(
			$this->rental_data($this->site_vehicle, array(
				'pickup_date'  => gmdate('Y-m-d', $soon),
				'pickup_time'  => gmdate('H:i', $soon),
				'dropoff_date' => gmdate('Y-m-d', $soon + 2 * DAY_IN_SECONDS),
				'dropoff_time' => gmdate('H:i', $soon),
			)),
			$this->rental_data($this->pickup_vehicle('Second'))
		);

		$this->assertSame( (int) $this->meta($a, '_mhmrentiva_start_ts'), $this->deadline_of($a));
		$this->assert_a_day_from_now($b);
		$this->assertEqualsWithDelta(300, (int) $this->meta($a, PaymentDeadline::WINDOW_META), 2);
		$this->assertEqualsWithDelta(1440, (int) $this->meta($b, PaymentDeadline::WINDOW_META), 1);
	}

	public function test_a_request_sent_through_the_checkout_keeps_the_approval_deadline(): void
	{
		$this->turn_on();
		$this->choose($this->rental_data($this->site_vehicle));
		$order = $this->classic(PayAtPickup::GATEWAY_ID);
		$this->assertSame('on-hold', $order->get_status(), 'Fixture.');
		list( $id ) = $this->all_bookings();

		$this->assert_a_day_from_now($id);
	}

	/** Left unsent until after its deadline, then sent: it holds its dates again, for the approval time. */
	public function test_a_request_sent_again_after_its_time_gets_the_approval_deadline(): void
	{
		$this->turn_on();
		$this->choose($this->rental_data($this->site_vehicle));
		$first      = $this->classic(PayAtPickup::GATEWAY_ID, false);
		list( $id ) = $this->all_bookings();
		$this->let_lapse($id);

		$second = $this->classic(PayAtPickup::GATEWAY_ID);

		$this->assertSame($first->get_id(), $second->get_id(), 'Fixture: the same order.');
		$this->assertSame(array( $id ), $this->all_bookings(), 'Fixture: the same booking.');
		$this->assert_a_day_from_now($id);
		$this->assertEqualsWithDelta(1440, (int) $this->meta($id, PaymentDeadline::WINDOW_META), 1);
	}

	public function test_changing_the_setting_leaves_open_requests_alone(): void
	{
		list( $id ) = $this->request();
		$before     = $this->meta($id, '_mhmrentiva_payment_deadline');

		$this->pickup_settings[ PayAtPickup::HOURS_OPTION_KEY ] = 1;

		$this->assertSame($before, $this->meta($id, '_mhmrentiva_payment_deadline'));
	}

	public function test_a_hand_made_booking_gets_no_deadline_when_sent_back(): void
	{
		$id = $this->hand_made('confirmed');

		$this->assertTrue(Status::update_status($id, Status::PENDING));
		$this->assertFalse(metadata_exists('post', $id, '_mhmrentiva_payment_deadline'));

		list( $request ) = $this->request();
		$this->assertTrue(Status::update_status($request, Status::CONFIRMED));
		$this->assertTrue(Status::update_status($request, Status::PENDING));
		$this->assert_a_day_from_now($request);
	}

	public function test_a_bank_transfer_booking_keeps_its_deadline_rule(): void
	{
		$this->pickup_settings['mhmrentiva_booking_transfer_deadline_minutes'] = 120;
		list( $id ) = $this->transfer();

		$this->assertEqualsWithDelta(time() + 2 * HOUR_IN_SECONDS, $this->deadline_of($id), 5);
		$this->assertSame('120', $this->meta($id, PaymentDeadline::WINDOW_META));
	}

	private function deadline_of(int $id): int
	{
		return (int) strtotime($this->meta($id, '_mhmrentiva_payment_deadline') . ' UTC');
	}

	private function assert_a_day_from_now(int $id): void
	{
		$this->assertEqualsWithDelta(time() + DAY_IN_SECONDS, $this->deadline_of($id), 10);
	}
}
