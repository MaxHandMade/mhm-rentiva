<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Remaining;

use MHMRentiva\Admin\Booking\Core\BookingPricingInputs;
use MHMRentiva\Admin\Booking\Helpers\CancellationWindow;
use MHMRentiva\Admin\Booking\Meta\BookingEditMetaBox;
use MHMRentiva\Admin\Booking\Meta\BookingEditNotice;
use MHMRentiva\Admin\Booking\Meta\BookingEditPriceFloor;
use MHMRentiva\Admin\Booking\Meta\BookingMeta;
use MHMRentiva\Admin\Payment\Core\Money;
use MHMRentiva\Admin\Payment\Remaining\RemainingFreeze;
use MHMRentiva\Admin\Payment\Remaining\RemainingPolicy;
use MHMRentiva\Admin\Payment\Remaining\RemainingSchedule;
use MHMRentiva\Admin\Payment\WooCommerce\RemainingPaymentHandler;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * An admin moving a booking to another vehicle on the edit screen.
 *
 * A booking nothing has been paid for is taken as made on the new vehicle:
 * its remainder terms follow that vehicle. A paid booking keeps the terms it
 * was paid under, so it may only move to a vehicle on the same side (the
 * site's own fleet, or vendors'); there it keeps those terms whichever way
 * the new vehicle's remainder is collected today.
 *
 * @covers \MHMRentiva\Admin\Booking\Meta\BookingEditVehicleMove
 * @covers \MHMRentiva\Admin\Payment\Remaining\RemainingPolicy::owner_side
 */
final class VehicleChangeTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;

	private const CROSS_SIDE = 'A paid booking cannot be moved between the site\'s vehicles and vendor vehicles. Cancel it and create a new booking.';

	/** @var array<int, string> Vehicle id => policy. */
	private array $policies = array();

	/** @var array<int, string> Vehicle id => owner side. */
	private array $sides = array();

	private int $from;

	private int $booking;

	private int $pickup;

	public function setUp(): void
	{
		parent::setUp();
		BookingPricingInputs::reset();
		BookingEditPriceFloor::reset();
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));

		add_filter('mhmrentiva_vehicle_remaining_policy', array( $this, 'policy_of' ), 10, 2);
		add_filter('mhmrentiva_vehicle_owner_side', array( $this, 'side_of' ), 10, 2);

		$this->from = $this->vehicle(RemainingPolicy::PICKUP, 'site');

		// Pickup 30 hours away, on the minute: the free-cancellation deadline
		// (24 hours) is 6 hours away, so no deposit may be taken online.
		$this->pickup  = (int) ( floor(( time() + 30 * HOUR_IN_SECONDS ) / HOUR_IN_SECONDS) * HOUR_IN_SECONDS );
		$this->booking = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_booking',
			'post_status' => 'publish',
		));
		foreach (array(
			'_mhmrentiva_vehicle_id'       => (string) $this->from,
			'_mhmrentiva_status'           => 'confirmed',
			'_mhmrentiva_payment_status'   => 'pending',
			'_mhmrentiva_payment_type'     => 'deposit',
			'_mhmrentiva_deposit_type'     => 'percentage',
			'_mhmrentiva_total_price'      => '3000',
			'_mhmrentiva_deposit_amount'   => '300',
			'_mhmrentiva_remaining_amount' => '2700',
			'_mhmrentiva_pickup_date'      => wp_date('Y-m-d', $this->pickup),
			'_mhmrentiva_start_time'       => wp_date('H:i', $this->pickup),
			'_mhmrentiva_dropoff_date'     => wp_date('Y-m-d', $this->pickup + 3 * DAY_IN_SECONDS),
			'_mhmrentiva_end_time'         => wp_date('H:i', $this->pickup),
		) as $key => $value) {
			update_post_meta($this->booking, $key, $value);
		}

		add_action('save_post', array( BookingPricingInputs::class, 'open' ), 1, 2);
		add_action('save_post', array( BookingEditMetaBox::class, 'save_booking_details' ), 5);
		add_action('save_post', array( BookingMeta::class, 'save_meta' ), 10, 2);
		add_action('save_post', array( BookingPricingInputs::class, 'close' ), 99, 2);
	}

	public function tearDown(): void
	{
		$_POST = array();
		remove_filter('mhmrentiva_vehicle_remaining_policy', array( $this, 'policy_of' ), 10);
		remove_filter('mhmrentiva_vehicle_owner_side', array( $this, 'side_of' ), 10);
		foreach (array( RemainingSchedule::REMINDER_HOOK, RemainingSchedule::EXPIRE_HOOK ) as $hook) {
			wp_unschedule_hook($hook);
		}
		BookingPricingInputs::reset();
		BookingEditPriceFloor::reset();
		parent::tearDown();
	}

	public function policy_of(string $policy, int $vehicle_id): string
	{
		return $this->policies[ $vehicle_id ] ?? $policy;
	}

	public function side_of(string $side, int $vehicle_id): string
	{
		return $this->sides[ $vehicle_id ] ?? $side;
	}

	/** A vehicle at 1,000 a day: three days cost the stored 3,000. */
	private function vehicle(string $policy, string $side): int
	{
		$vehicle = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_vehicle',
			'post_status' => 'publish',
		));
		update_post_meta($vehicle, '_mhmrentiva_price_per_day', '1000');
		update_post_meta($vehicle, '_mhmrentiva_vehicle_status', 'active');
		$this->policies[ $vehicle ] = $policy;
		$this->sides[ $vehicle ]    = $side;

		return $vehicle;
	}

	private function move_to(int $vehicle): void
	{
		BookingEditPriceFloor::reset();
		$_POST = array(
			'_wpnonce'                      => wp_create_nonce('update-post_' . $this->booking),
			'mhmrentiva_edit_vehicle_id'    => (string) $vehicle,
			'mhmrentiva_edit_pickup_date'   => wp_date('Y-m-d', $this->pickup),
			'mhmrentiva_edit_pickup_time'   => wp_date('H:i', $this->pickup),
			'mhmrentiva_edit_dropoff_date'  => wp_date('Y-m-d', $this->pickup + 3 * DAY_IN_SECONDS),
			'mhmrentiva_edit_dropoff_time'  => wp_date('H:i', $this->pickup),
			'mhmrentiva_edit_status'        => 'confirmed',
			'mhmrentiva_edit_special_notes' => 'Note from this Update',
		);
		wp_update_post(array( 'ID' => $this->booking, 'post_title' => 'Updated' ));
	}

	private function meta(string $key): string
	{
		wp_cache_delete($this->booking, 'post_meta');

		return (string) get_post_meta($this->booking, $key, true);
	}

	private function paid_offline(): void
	{
		update_post_meta($this->booking, '_mhmrentiva_payment_status', 'paid');
		update_post_meta($this->booking, '_mhmrentiva_payment_type', 'full');
		update_post_meta($this->booking, '_mhmrentiva_deposit_amount', '3000');
		update_post_meta($this->booking, '_mhmrentiva_remaining_amount', '0');
	}

	private function freeze_online(): void
	{
		update_post_meta($this->booking, RemainingPolicy::BOOKING_META, RemainingPolicy::ONLINE);
		update_post_meta($this->booking, CancellationWindow::FROZEN_HOURS_META, '24');
		update_post_meta($this->booking, RemainingFreeze::DEADLINE_META, gmdate('Y-m-d H:i:s', $this->pickup - DAY_IN_SECONDS));
	}

	public function test_unpaid_booking_is_re_evaluated_on_new_vehicle(): void
	{
		$online = $this->vehicle(RemainingPolicy::ONLINE, 'vendor');

		$this->move_to($online);

		$this->assertSame((string) $online, $this->meta('_mhmrentiva_vehicle_id'), 'nothing paid: the move is saved');
		$this->assertSame('', BookingEditNotice::peek($this->booking));
		$this->assertSame(RemainingPolicy::ONLINE, $this->meta(RemainingPolicy::BOOKING_META), 'the remainder terms follow the new vehicle');
		$this->assertSame('24', $this->meta(CancellationWindow::FROZEN_HOURS_META));
		$this->assertSame(gmdate('Y-m-d H:i:s', $this->pickup - DAY_IN_SECONDS), $this->meta(RemainingFreeze::DEADLINE_META));
		$this->assertNotFalse(wp_next_scheduled(RemainingSchedule::EXPIRE_HOOK, array( $this->booking )), 'the expiry follows the deadline');
		// Six hours to the deadline: no deposit on this vehicle, the whole amount is due.
		$this->assertSame('full', $this->meta('_mhmrentiva_payment_type'), 'the deposit rule of the new vehicle applies');
		$this->assertSame((float) $this->meta('_mhmrentiva_total_price'), (float) $this->meta('_mhmrentiva_deposit_amount'));
		$this->assertSame(0.0, (float) $this->meta('_mhmrentiva_remaining_amount'));
	}

	/** Pickup ten days away: a deposit is allowed on an online vehicle. */
	private function pickup_far(): void
	{
		$this->pickup = (int) ( floor(( time() + 10 * DAY_IN_SECONDS ) / HOUR_IN_SECONDS) * HOUR_IN_SECONDS );
		update_post_meta($this->booking, '_mhmrentiva_pickup_date', wp_date('Y-m-d', $this->pickup));
		update_post_meta($this->booking, '_mhmrentiva_start_time', wp_date('H:i', $this->pickup));
		update_post_meta($this->booking, '_mhmrentiva_dropoff_date', wp_date('Y-m-d', $this->pickup + 3 * DAY_IN_SECONDS));
		update_post_meta($this->booking, '_mhmrentiva_end_time', wp_date('H:i', $this->pickup));
	}

	public function test_unpaid_deposit_booking_moved_to_an_online_vehicle_can_be_paid_in_full(): void
	{
		$this->require_woocommerce();
		$this->ensure_booking_product();
		$this->pickup_far();
		$online = $this->vehicle(RemainingPolicy::ONLINE, 'site');

		$this->move_to($online);

		$this->assertSame((string) $online, $this->meta('_mhmrentiva_vehicle_id'), 'nothing paid: the move is saved');
		$this->assertSame(RemainingPolicy::ONLINE, $this->meta(RemainingPolicy::BOOKING_META));
		// As the manual screen books an online vehicle: in full, by payment link.
		$this->assertSame('full', $this->meta('_mhmrentiva_payment_type'));
		$this->assertSame(0.0, (float) $this->meta('_mhmrentiva_remaining_amount'));
		$this->assertSame((float) $this->meta('_mhmrentiva_total_price'), (float) $this->meta('_mhmrentiva_deposit_amount'));

		$this->assertNull(RemainingPaymentHandler::online_link_refusal($this->booking), 'a payment link can be made');
		$order = RemainingPaymentHandler::get_or_create_remaining_order($this->booking);
		$this->assertInstanceOf(\WC_Order::class, $order);
		$this->assertSame(Money::toMinor($this->meta('_mhmrentiva_total_price')), Money::toMinor($order->get_total()), 'the link asks for the total');
	}

	public function test_unpaid_booking_moved_to_a_pickup_vehicle_drops_the_online_terms(): void
	{
		$this->policies[ $this->from ] = RemainingPolicy::ONLINE;
		$this->freeze_online();
		RemainingSchedule::reschedule($this->booking);
		$this->assertNotFalse(wp_next_scheduled(RemainingSchedule::EXPIRE_HOOK, array( $this->booking )), 'PREMISE');
		$pickup = $this->vehicle(RemainingPolicy::PICKUP, 'site');

		$this->move_to($pickup);

		$this->assertSame((string) $pickup, $this->meta('_mhmrentiva_vehicle_id'));
		$this->assertSame(RemainingPolicy::PICKUP, RemainingPolicy::of_booking($this->booking));
		$this->assertSame('', $this->meta(RemainingFreeze::DEADLINE_META));
		$this->assertSame('', $this->meta(CancellationWindow::FROZEN_HOURS_META));
		$this->assertFalse(wp_next_scheduled(RemainingSchedule::EXPIRE_HOOK, array( $this->booking )), 'no expiry on a booking collected at pickup');
		$this->assertSame('deposit', $this->meta('_mhmrentiva_payment_type'), 'a pickup vehicle keeps the deposit');
	}

	public function test_paid_booking_refused_across_owner_side_even_with_same_policy(): void
	{
		$this->require_woocommerce();
		$this->policies[ $this->from ] = RemainingPolicy::ONLINE;
		$this->freeze_online();
		update_post_meta($this->booking, '_mhmrentiva_payment_status', 'paid');
		$this->create_paid_order_for_booking($this->booking, '300');
		$vendor = $this->vehicle(RemainingPolicy::ONLINE, 'vendor');

		$this->move_to($vendor);

		$this->assertSame((string) $this->from, $this->meta('_mhmrentiva_vehicle_id'), 'vehicle kept');
		$this->assertSame(RemainingPolicy::ONLINE, $this->meta(RemainingPolicy::BOOKING_META));
		$this->assertSame('Note from this Update', $this->meta('_mhmrentiva_special_notes'), 'the rest of the Update is saved');
		$this->assertStringContainsString(self::CROSS_SIDE, BookingEditNotice::peek($this->booking));
	}

	public function test_paid_booking_refused_across_owner_side_from_a_vendor_vehicle(): void
	{
		$this->sides[ $this->from ] = 'vendor';
		$this->paid_offline();
		$site = $this->vehicle(RemainingPolicy::PICKUP, 'site');

		$this->move_to($site);

		$this->assertSame((string) $this->from, $this->meta('_mhmrentiva_vehicle_id'));
		$this->assertStringContainsString(self::CROSS_SIDE, BookingEditNotice::peek($this->booking));
	}

	public function test_paid_pickup_booking_moves_to_an_online_vehicle_on_the_same_side(): void
	{
		// The site switched to online collection after this booking was paid.
		$this->paid_offline();
		$online = $this->vehicle(RemainingPolicy::ONLINE, 'site');

		$this->move_to($online);

		$this->assertSame((string) $online, $this->meta('_mhmrentiva_vehicle_id'), 'the move is saved');
		$this->assertSame('', BookingEditNotice::peek($this->booking), 'no refusal');
		$this->assertSame(RemainingPolicy::PICKUP, RemainingPolicy::of_booking($this->booking), 'the booking keeps the terms it was paid under');
		$this->assertSame('', $this->meta(RemainingFreeze::DEADLINE_META), 'no deadline is added');
		$this->assertSame('full', $this->meta('_mhmrentiva_payment_type'));
		$this->assertSame('paid', $this->meta('_mhmrentiva_payment_status'));
		$this->assertFalse(wp_next_scheduled(RemainingSchedule::EXPIRE_HOOK, array( $this->booking )), 'no expiry');
	}

	public function test_paid_online_booking_moves_to_a_pickup_vehicle_on_the_same_side(): void
	{
		// The site switched back to collection at pickup after this booking was paid.
		$this->require_woocommerce();
		$this->policies[ $this->from ] = RemainingPolicy::ONLINE;
		$this->freeze_online();
		update_post_meta($this->booking, '_mhmrentiva_payment_status', 'paid');
		$this->create_paid_order_for_booking($this->booking, '300');
		$deadline = $this->meta(RemainingFreeze::DEADLINE_META);
		$pickup   = $this->vehicle(RemainingPolicy::PICKUP, 'site');

		$this->move_to($pickup);

		$this->assertSame((string) $pickup, $this->meta('_mhmrentiva_vehicle_id'), 'the move is saved');
		$this->assertSame('', BookingEditNotice::peek($this->booking), 'no refusal');
		$this->assertSame(RemainingPolicy::ONLINE, $this->meta(RemainingPolicy::BOOKING_META), 'the booking keeps its frozen terms');
		$this->assertSame('24', $this->meta(CancellationWindow::FROZEN_HOURS_META));
		$this->assertSame($deadline, $this->meta(RemainingFreeze::DEADLINE_META), 'the deadline stays');
		$this->assertSame('deposit', $this->meta('_mhmrentiva_payment_type'));

		// And the remainder can still be paid online after the move.
		$this->ensure_booking_product();
		$this->assertNull(RemainingPaymentHandler::online_link_refusal($this->booking));
		$order = RemainingPaymentHandler::get_or_create_remaining_order($this->booking);
		$this->assertInstanceOf(\WC_Order::class, $order);
		$this->assertSame(Money::toMinor('2700'), Money::toMinor($order->get_total()), 'the link asks for the remainder');
	}

	public function test_paid_same_side_same_policy_allowed(): void
	{
		$this->paid_offline();
		$other = $this->vehicle(RemainingPolicy::PICKUP, 'site');

		$this->move_to($other);

		$this->assertSame((string) $other, $this->meta('_mhmrentiva_vehicle_id'), 'the move is saved');
		$this->assertSame('', BookingEditNotice::peek($this->booking));
		$this->assertSame('full', $this->meta('_mhmrentiva_payment_type'), 'paid terms kept');
		$this->assertSame(RemainingPolicy::PICKUP, RemainingPolicy::of_booking($this->booking));
	}

	public function test_paid_online_booking_keeps_its_frozen_terms_on_a_same_side_move(): void
	{
		$this->require_woocommerce();
		$this->policies[ $this->from ] = RemainingPolicy::ONLINE;
		$this->freeze_online();
		update_post_meta($this->booking, CancellationWindow::FROZEN_HOURS_META, '48');
		update_post_meta($this->booking, '_mhmrentiva_payment_status', 'paid');
		$this->create_paid_order_for_booking($this->booking, '300');
		$other = $this->vehicle(RemainingPolicy::ONLINE, 'site');

		$this->move_to($other);

		$this->assertSame((string) $other, $this->meta('_mhmrentiva_vehicle_id'));
		$this->assertSame('48', $this->meta(CancellationWindow::FROZEN_HOURS_META), 'not re-frozen at the live hours');
		$this->assertSame('deposit', $this->meta('_mhmrentiva_payment_type'), 'a paid deposit is not turned into a full payment');
	}

	public function test_owner_side_defaults_to_site(): void
	{
		remove_filter('mhmrentiva_vehicle_owner_side', array( $this, 'side_of' ), 10);
		$this->assertSame(RemainingPolicy::SIDE_SITE, RemainingPolicy::owner_side($this->from));

		add_filter('mhmrentiva_vehicle_owner_side', static fn() => 'elsewhere');
		$this->assertSame(RemainingPolicy::SIDE_SITE, RemainingPolicy::owner_side($this->from), 'an unknown answer is the site');
		remove_all_filters('mhmrentiva_vehicle_owner_side');
		add_filter('mhmrentiva_vehicle_owner_side', static fn() => 'vendor');
		$this->assertSame(RemainingPolicy::SIDE_VENDOR, RemainingPolicy::owner_side($this->from));
		remove_all_filters('mhmrentiva_vehicle_owner_side');
	}
}
