<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Pickup;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Helpers\CancellationHandler;
use MHMRentiva\Admin\Booking\Helpers\Locker;
use MHMRentiva\Admin\Payment\Core\PaymentDeadline;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\PickupPayment;
use MHMRentiva\Admin\Payment\Pickup\PickupView;
use MHMRentiva\Admin\Payment\Pickup\RequestExpiry;
use MHMRentiva\Admin\Payment\Pickup\RequestLimit;
use MHMRentiva\Admin\PostTypes\Maintenance\AutoCancel;
use MHMRentiva\Admin\Privacy\BookingEraser;
use MHMRentiva\Admin\Privacy\BookingExporter;
use MHMRentiva\Tests\Support\TransferRequestFixtures;
use WP_UnitTestCase;

/**
 * What happens to a transfer after it was sent as a request. Everything here
 * reads the booking's mark, not its kind; these tests say so with a transfer.
 *
 * @covers \MHMRentiva\Admin\Payment\Pickup\RequestExpiry
 * @covers \MHMRentiva\Admin\Payment\Pickup\PickupPayment
 */
final class TransferRequestTest extends WP_UnitTestCase
{
	use TransferRequestFixtures;

	public function setUp(): void
	{
		parent::setUp();
		$this->set_up_transfer_requests();
	}

	public function tearDown(): void
	{
		$this->tear_down_requests();
		parent::tearDown();
	}

	private function deadline(int $booking_id): int
	{
		return (int) strtotime($this->meta($booking_id, '_mhmrentiva_payment_deadline') . ' UTC');
	}

	/** Its add-on moved it: the flight is late, or early after all. */
	private function starts_at(int $booking_id, int $start): void
	{
		$this->put(
			$booking_id,
			array(
				'_mhmrentiva_start_ts'     => $start,
				'_mhmrentiva_end_ts'       => $start + 40 * MINUTE_IN_SECONDS,
				'_mhmrentiva_pickup_date'  => wp_date('Y-m-d', $start),
				'_mhmrentiva_pickup_time'  => wp_date('H:i', $start),
				'_mhmrentiva_dropoff_date' => wp_date('Y-m-d', $start + 40 * MINUTE_IN_SECONDS),
				'_mhmrentiva_dropoff_time' => wp_date('H:i', $start + 40 * MINUTE_IN_SECONDS),
			)
		);
	}

	public function test_it_is_approved_paid_and_counted_once_the_money_is_there(): void
	{
		list( $id ) = $this->transfer_request();
		$this->assertSame(PickupView::WAITING, PickupView::state($id));
		$this->assertSame(5000, PickupPayment::due_minor($id));

		$this->assertTrue(Status::update_status($id, Status::CONFIRMED));
		$this->assertFalse(PayAtPickup::counts_as_revenue($id, Status::CONFIRMED, array( Status::CONFIRMED )));

		$this->assertTrue(PickupPayment::mark_by_hand($id)['ok']);
		$this->assertSame('paid', $this->meta($id, '_mhmrentiva_payment_status'));
		$this->assertTrue(PayAtPickup::counts_as_revenue($id, Status::CONFIRMED, array( Status::CONFIRMED )));

		$this->assertTrue(PickupPayment::withdraw($id)['ok']);
		$this->assertFalse(PayAtPickup::counts_as_revenue($id, Status::CONFIRMED, array( Status::CONFIRMED )));
		$this->assertSame(5000, PickupPayment::due_minor($id));
	}

	public function test_a_payment_can_be_given_back(): void
	{
		list( $id ) = $this->transfer_request();
		Status::update_status($id, Status::CONFIRMED);
		PickupPayment::mark_by_hand($id);

		$this->assertTrue(PickupPayment::add_refund($id, 2000, array( 'hand-1' )));
		$this->assertSame('partially_refunded', $this->meta($id, '_mhmrentiva_payment_status'));
	}

	public function test_a_declined_one_frees_the_vehicle_and_its_order(): void
	{
		list( $id ) = $this->transfer_request();
		$order_id   = $this->order_of($id)->get_id();

		$this->assertIsArray(CancellationHandler::cancel_booking($id, 0, 'Full', true, false, 'admin_deposit'));
		$this->assertSame(Status::CANCELLED, $this->meta($id, '_mhmrentiva_status'));
		$this->assertSame('cancelled', $this->stored_order($order_id)->get_status());
		$this->transfer_request();
	}

	public function test_an_unanswered_one_lapses_and_frees_the_vehicle(): void
	{
		list( $id ) = $this->transfer_request();
		$this->let_lapse($id);
		AutoCancel::run();

		$this->assertSame(Status::CANCELLED, $this->meta($id, '_mhmrentiva_status'));
		$this->assertSame(RequestExpiry::LAPSED_REASON, $this->meta($id, '_mhmrentiva_auto_cancelled_reason'));
		$this->transfer_request();
	}

	public function test_the_two_kinds_of_one_order_are_answered_apart(): void
	{
		list( $rental, $transfer ) = $this->transfer_request($this->rental_data($this->site_vehicle), $this->transfer_data($this->pickup_vehicle('Vito')));

		$this->assertTrue(Status::update_status($transfer, Status::CONFIRMED));
		$this->assertSame(Status::PENDING, $this->meta($rental, '_mhmrentiva_status'));
		$this->assertIsArray(CancellationHandler::cancel_booking($rental, 0, 'Full', true, false, 'admin_deposit'));
		$this->assertSame(Status::CONFIRMED, $this->meta($transfer, '_mhmrentiva_status'));
		$this->assertTrue(PickupPayment::mark_by_hand($transfer)['ok']);
	}

	public function test_transfers_count_with_the_other_requests_of_a_customer(): void
	{
		add_filter('mhmrentiva_pickup_request_limits', static fn (array $limits): array => array_map(static fn (): int => 2, $limits));
		$this->transfer_request($this->transfer_data($this->site_vehicle));
		$this->assertSame('', RequestLimit::refusal(array( $this->customer_email ), 0, '', 1, array()));
		$this->transfer_request($this->transfer_data($this->pickup_vehicle('Vito')));

		$this->assertNotSame('', RequestLimit::refusal(array( $this->customer_email ), 0, '', 1, array()));
	}

	public function test_the_time_to_answer_ends_at_the_pickup(): void
	{
		$start = time() + 3 * HOUR_IN_SECONDS;
		$start = $start - $start % MINUTE_IN_SECONDS;
		$end   = $start + 40 * MINUTE_IN_SECONDS;
		list( $id ) = $this->transfer_request($this->transfer_data(
			$this->site_vehicle,
			array( 'pickup_date' => wp_date('Y-m-d', $start), 'pickup_time' => wp_date('H:i', $start), 'dropoff_date' => wp_date('Y-m-d', $end), 'dropoff_time' => wp_date('H:i', $end) )
		));

		$this->assertSame($start, $this->deadline($id));
	}

	// ----------------------------------------------- the flight is late

	/** In a transaction, as the code that moves the booking calls it. */
	private function reschedule(int $id): bool
	{
		return Locker::withBookingLock($id, static fn (): bool => RequestExpiry::reschedule($id));
	}

	public function test_a_late_flight_leaves_the_time_to_answer_it(): void
	{
		list( $id ) = $this->transfer_request();
		$sent       = $this->deadline($id) - (int) $this->meta($id, PaymentDeadline::WINDOW_META) * MINUTE_IN_SECONDS;
		$planned    = time() + 3 * HOUR_IN_SECONDS;
		$this->starts_at($id, $planned);
		$this->assertTrue($this->reschedule($id));
		$this->assertEqualsWithDelta($planned, $this->deadline($id), 60.0, 'Cut at the pickup.');

		$this->starts_at($id, $planned + 5 * HOUR_IN_SECONDS);
		$this->assertTrue($this->reschedule($id));
		$this->assertEqualsWithDelta($planned + 5 * HOUR_IN_SECONDS, $this->deadline($id), 120.0);

		// Far away: the site's own time to answer, from the moment it came in.
		$this->starts_at($id, $planned + 5 * DAY_IN_SECONDS);
		$this->assertTrue($this->reschedule($id));
		$this->assertEqualsWithDelta($sent + RequestExpiry::hours() * HOUR_IN_SECONDS, $this->deadline($id), 180.0);

		$this->starts_at($id, $planned);
		$this->assertTrue($this->reschedule($id));
		$this->assertEqualsWithDelta($planned, $this->deadline($id), 180.0, 'The delay was taken back.');
	}

	public function test_a_shorter_setting_does_not_take_back_the_time_a_customer_was_given(): void
	{
		$this->pickup_settings[ PayAtPickup::HOURS_OPTION_KEY ] = 48;
		list( $id ) = $this->transfer_request();
		$promised   = $this->deadline($id);

		$this->pickup_settings[ PayAtPickup::HOURS_OPTION_KEY ] = 1;
		$this->assertSame(1, RequestExpiry::hours(), 'Fixture.');
		$this->assertTrue($this->reschedule($id));
		$this->assertSame($promised, $this->deadline($id));

		// The pickup still ends it.
		$start = time() + 3 * HOUR_IN_SECONDS;
		$this->starts_at($id, $start);
		$this->assertTrue($this->reschedule($id));
		$this->assertEqualsWithDelta($start, $this->deadline($id), 60.0);
	}

	public function test_only_a_request_that_still_waits_gets_a_new_time(): void
	{
		list( $approved, $lapsed ) = $this->transfer_request($this->transfer_data($this->site_vehicle), $this->transfer_data($this->pickup_vehicle('Vito')));
		$this->assertTrue(Status::update_status($approved, Status::CONFIRMED));
		$this->let_lapse($lapsed);
		$until = $this->meta($lapsed, '_mhmrentiva_payment_deadline');

		foreach (array( $approved, $lapsed, $this->hand_made(), $this->transfer($this->rental_data($this->pickup_vehicle('Clio')))[0] ) as $id) {
			$had = $this->meta($id, '_mhmrentiva_payment_deadline');
			$this->assertFalse($this->reschedule($id), (string) $id);
			$this->assertSame($had, $this->meta($id, '_mhmrentiva_payment_deadline'), (string) $id);
		}
		$this->assertSame($until, $this->meta($lapsed, '_mhmrentiva_payment_deadline'));
	}

	/** Another request can fill a shared cache from before the move while the move is still being written. */
	public function test_the_new_start_is_read_from_the_database(): void
	{
		list( $id ) = $this->transfer_request();
		$old        = time() + 2 * HOUR_IN_SECONDS;
		$this->starts_at($id, $old + 3 * HOUR_IN_SECONDS);
		$stale = static fn ($value, $object_id, $key) => (int) $object_id === $id && '_mhmrentiva_start_ts' === $key ? array( (string) $old ) : $value;
		add_filter('get_post_metadata', $stale, 10, 3);
		$this->assertTrue($this->reschedule($id));
		remove_filter('get_post_metadata', $stale, 10);

		$this->assertEqualsWithDelta($old + 3 * HOUR_IN_SECONDS, $this->deadline($id), 60.0);
	}

	public function test_a_time_that_cannot_be_stored_leaves_the_old_one(): void
	{
		list( $id ) = $this->transfer_request();
		$until      = $this->meta($id, '_mhmrentiva_payment_deadline');
		$this->starts_at($id, time() + 2 * HOUR_IN_SECONDS);
		$refuse = static fn ($check, $object_id, $key) => '_mhmrentiva_payment_deadline' === $key ? false : $check;
		add_filter('update_post_metadata', $refuse, 10, 3);
		try {
			$this->reschedule($id);
			$this->fail('The caller has to know.');
		} catch (\RuntimeException $e) {
			$this->assertSame('mhmrentiva_booking_write_failed', $e->getMessage());
		} finally {
			remove_filter('update_post_metadata', $refuse, 10);
		}

		$this->assertSame($until, $this->meta($id, '_mhmrentiva_payment_deadline'));
	}

	// ----------------------------------------------- personal data

	public function test_the_copy_of_a_persons_data_says_how_it_is_paid(): void
	{
		$this->transfer_request();
		$export = (string) wp_json_encode(BookingExporter::export($this->customer_email, 1), JSON_UNESCAPED_UNICODE);

		$this->assertStringContainsString('Pay in the vehicle', $export);
		$this->assertStringNotContainsString('Pay at pickup', $export);
	}

	public function test_an_answered_one_can_be_erased(): void
	{
		list( $id ) = $this->transfer_request();
		$this->let_lapse($id);
		AutoCancel::run();
		BookingEraser::erase($this->customer_email, 1);

		$this->assertNotSame($this->customer_email, $this->meta($id, '_mhmrentiva_customer_email'));
		$this->assertTrue(PayAtPickup::is_marked($id), 'What was booked stays readable.');
	}
}
