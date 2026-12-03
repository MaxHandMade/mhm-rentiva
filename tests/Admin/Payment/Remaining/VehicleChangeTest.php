<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Remaining;

use MHMRentiva\Admin\Booking\Core\BookingPricingInputs;
use MHMRentiva\Admin\Booking\Helpers\CancellationWindow;
use MHMRentiva\Admin\Booking\Meta\BookingEditMetaBox;
use MHMRentiva\Admin\Booking\Meta\BookingEditNotice;
use MHMRentiva\Admin\Booking\Meta\BookingEditPriceFloor;
use MHMRentiva\Admin\Booking\Meta\BookingEditVehicleMove;
use MHMRentiva\Admin\Booking\Meta\BookingMeta;
use MHMRentiva\Admin\Payment\Core\Money;
use MHMRentiva\Admin\Payment\Core\PaymentState;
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

	private const CROSS_SIDE_IN_PROGRESS = 'This booking has a payment in progress, so it cannot be moved between the site\'s vehicles and vendor vehicles. Wait for the payment or cancel its order, then try again.';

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

		// Three days at 1,000 cost the stored 3,000 only without the weekend
		// surcharge; with it the total follows the weekday the pickup falls on,
		// so these tests pin it off. The weekend pricing itself is covered by
		// test_a_move_prices_the_days_in_the_site_zone() and WeekendPricingBreakdownTest.
		$this->weekend_multiplier('1.0');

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

	private function weekend_multiplier(string $value): void
	{
		$settings = get_option(\MHMRentiva\Admin\Settings\Core\SettingsCore::OPTION_NAME, array());
		$settings = is_array($settings) ? $settings : array();
		$settings['mhmrentiva_vehicle_weekend_multiplier'] = $value;
		update_option(\MHMRentiva\Admin\Settings\Core\SettingsCore::OPTION_NAME, $settings);
	}

	/**
	 * A fixed instant, no clock: Friday 04 Dec 2026 01:00 in Istanbul is still
	 * Thursday 22:00 UTC. Three days from it are Friday, Saturday and Sunday on
	 * the site's calendar (1,000 + 1,200 + 1,200), not Thursday to Saturday as
	 * the UTC calendar would count them (1,000 + 1,000 + 1,200).
	 */
	public function test_a_move_prices_the_days_in_the_site_zone(): void
	{
		update_option('timezone_string', 'Europe/Istanbul');
		$this->weekend_multiplier('1.2');
		$this->pickup = (int) ( new \DateTimeImmutable('2026-12-04 01:00:00', new \DateTimeZone('Europe/Istanbul')) )->getTimestamp();
		foreach (array(
			'_mhmrentiva_pickup_date'  => '2026-12-04',
			'_mhmrentiva_start_time'   => '01:00',
			'_mhmrentiva_dropoff_date' => '2026-12-07',
			'_mhmrentiva_end_time'     => '01:00',
		) as $key => $value) {
			update_post_meta($this->booking, $key, $value);
		}
		update_post_meta($this->booking, '_mhmrentiva_payment_type', 'full');
		update_post_meta($this->booking, '_mhmrentiva_total_price', '3400');
		update_post_meta($this->booking, '_mhmrentiva_deposit_amount', '3400');
		update_post_meta($this->booking, '_mhmrentiva_remaining_amount', '0');
		$other = $this->vehicle(RemainingPolicy::PICKUP, 'site');

		$this->move_to($other);

		$this->assertSame((string) $other, $this->meta('_mhmrentiva_vehicle_id'));
		$this->assertSame('3', $this->meta('_mhmrentiva_rental_days'));
		$this->assertSame('3400.00', $this->meta('_mhmrentiva_total_price'));
		$this->assertSame('', BookingEditNotice::peek($this->booking));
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

	public function test_an_extension_can_refuse_a_paid_same_side_move(): void
	{
		$this->paid_offline();
		$stored = $this->meta('_mhmrentiva_vehicle_id');
		$other  = $this->vehicle(RemainingPolicy::PICKUP, 'site');
		$seen   = array();
		add_filter(
			'mhmrentiva_booking_vehicle_move_refusal',
			static function ($refusal, $booking, $from, $to) use (&$seen) {
				$seen = array( $booking, $from, $to );

				return 'Refused by the extension.';
			},
			10,
			4
		);

		$this->move_to($other);

		$this->assertSame($stored, $this->meta('_mhmrentiva_vehicle_id'), 'the stored vehicle stays');
		$this->assertSame('Note from this Update', $this->meta('_mhmrentiva_special_notes'), 'the rest of the Update is saved');
		$this->assertStringContainsString('Refused by the extension.', BookingEditNotice::peek($this->booking));
		$this->assertSame(array( $this->booking, (int) $stored, $other ), $seen, 'the filter is told the booking and both vehicles');
	}

	public function test_an_unpaid_move_does_not_ask_the_extension(): void
	{
		$other = $this->vehicle(RemainingPolicy::PICKUP, 'site');
		$asked = false;
		add_filter(
			'mhmrentiva_booking_vehicle_move_refusal',
			static function ($refusal) use (&$asked) {
				$asked = true;

				return 'Refused by the extension.';
			}
		);

		$this->move_to($other);

		$this->assertFalse($asked, 'nothing is committed: the move is taken as a new booking');
		$this->assertSame((string) $other, $this->meta('_mhmrentiva_vehicle_id'));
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

	/**
	 * The booking's checkout order for its deposit, by bank transfer, left in
	 * this status: nothing has been paid through it yet.
	 */
	private function deposit_order(string $status): \WC_Order
	{
		$product = $this->ensure_booking_product('300');
		$order   = wc_create_order(array( 'status' => 'pending' ));
		$item    = new \WC_Order_Item_Product();
		$item->set_product($product);
		$item->set_quantity(1);
		$item->set_subtotal(300.0);
		$item->set_total(300.0);
		$item->add_meta_data('_mhmrentiva_booking_id', $this->booking);
		$order->add_item($item);
		$order->set_payment_method('bacs');
		$order->update_meta_data('_mhmrentiva_booking_id', $this->booking);
		$order->calculate_totals();
		$order->save();
		update_post_meta($this->booking, '_mhmrentiva_woocommerce_order_id', $order->get_id());
		if ('pending' !== $status) {
			$order->update_status($status);
		}
		$this->assertNull(wc_get_order($order->get_id())->get_date_paid(), 'PREMISE: nothing paid');

		return $order;
	}

	public function test_unpaid_booking_with_open_bacs_order_keeps_its_split_on_a_same_side_move(): void
	{
		$this->require_woocommerce();
		$this->pickup_far();
		$order  = $this->deposit_order('on-hold');
		$online = $this->vehicle(RemainingPolicy::ONLINE, 'site');
		// A dearer car, so the move re-prices the booking whatever the weekday.
		update_post_meta($online, '_mhmrentiva_price_per_day', '1100');
		$before = $this->meta('_mhmrentiva_total_price');

		$this->move_to($online);

		$this->assertSame((string) $online, $this->meta('_mhmrentiva_vehicle_id'), 'same side: the move is saved');
		$this->assertNotSame(Money::toMinor($before), Money::toMinor($this->meta('_mhmrentiva_total_price')), 'PREMISE: the move re-priced the booking');
		$this->assertSame('', BookingEditNotice::peek($this->booking));
		$this->assertSame('deposit', $this->meta('_mhmrentiva_payment_type'), 'the open order is for the deposit: the split stays');
		$this->assertSame(Money::toMinor('300'), Money::toMinor($this->meta('_mhmrentiva_deposit_amount')), 'the deposit is what the open order asks for');
		$this->assertSame(RemainingPolicy::PICKUP, RemainingPolicy::of_booking($this->booking), 'the booking keeps the terms it was ordered under');

		// The bank transfer arrives: only the deposit has been paid.
		wc_get_order($order->get_id())->update_status('processing');

		// "paid" is the deposit order's state, as on any deposit booking whose
		// first order was paid; what is owed is the remainder beside it.
		$this->assertGreaterThan(0.0, (float) $this->meta('_mhmrentiva_remaining_amount'), 'a remainder is still owed');
		$this->assertSame('deposit', $this->meta('_mhmrentiva_payment_type'), 'not paid in full on the deposit alone');
		$this->assertSame(
			Money::toMinor($this->meta('_mhmrentiva_total_price')) - Money::toMinor('300'),
			Money::toMinor($this->meta('_mhmrentiva_remaining_amount')),
			'what is owed is the total less the deposit'
		);
		$this->assertSame(Money::toMinor('300'), PaymentState::forBooking($this->booking, true)->paidThroughOrders(), 'only the deposit came in');
	}

	public function test_unpaid_booking_with_open_order_refused_across_owner_side(): void
	{
		$this->require_woocommerce();
		$this->pickup_far();
		$this->deposit_order('on-hold');
		$vendor = $this->vehicle(RemainingPolicy::PICKUP, 'vendor');

		$this->move_to($vendor);

		$this->assertSame((string) $this->from, $this->meta('_mhmrentiva_vehicle_id'), 'vehicle kept');
		$this->assertSame('Note from this Update', $this->meta('_mhmrentiva_special_notes'), 'the rest of the Update is saved');
		$notice = BookingEditNotice::peek($this->booking);
		$this->assertStringContainsString(self::CROSS_SIDE_IN_PROGRESS, $notice);
		$this->assertStringNotContainsString(self::CROSS_SIDE, $notice, 'nothing is paid yet: not the paid message');
	}

	/** @return array<string, array{0: string}> */
	public static function in_progress_statuses(): array
	{
		return array(
			'pending' => array( 'pending' ),
			'failed'  => array( 'failed' ),
		);
	}

	/**
	 * @dataProvider in_progress_statuses
	 */
	public function test_pending_and_failed_orders_also_count_as_in_progress(string $status): void
	{
		$this->require_woocommerce();
		$this->pickup_far();
		$this->deposit_order($status);
		$this->assertTrue(BookingEditVehicleMove::money_committed($this->booking), 'a ' . $status . ' order is a payment in progress');
		$online = $this->vehicle(RemainingPolicy::ONLINE, 'site');

		$this->move_to($online);

		$this->assertSame((string) $online, $this->meta('_mhmrentiva_vehicle_id'));
		$this->assertSame('deposit', $this->meta('_mhmrentiva_payment_type'), 'the split stays');
		$this->assertSame(RemainingPolicy::PICKUP, RemainingPolicy::of_booking($this->booking));
	}

	/**
	 * The payment lands while the question is being answered: right after the
	 * first look at the order has seen it unpaid. Whichever way the answer is
	 * read, the booking is committed -- either the order is still open or it
	 * is paid.
	 */
	public function test_a_payment_landing_while_the_booking_is_checked_still_counts(): void
	{
		$this->require_woocommerce();
		$this->pickup_far();
		$order_id = (int) $this->deposit_order('pending')->get_id();

		$landed = false;
		$land   = static function ($date_paid, $order) use ($order_id, &$landed) {
			if ($landed || ! $order instanceof \WC_Order || $order_id !== (int) $order->get_id()) {
				return $date_paid;
			}
			$landed = true;
			// Another request takes the payment, after this read saw none.
			global $wpdb;
			$wpdb->update(\Automattic\WooCommerce\Utilities\OrderUtil::get_table_for_orders(), array( 'status' => 'wc-processing' ), array( 'id' => $order_id ));
			$wpdb->update($wpdb->prefix . 'wc_order_operational_data', array( 'date_paid_gmt' => gmdate('Y-m-d H:i:s') ), array( 'order_id' => $order_id ));

			return $date_paid;
		};
		add_filter('woocommerce_order_get_date_paid', $land, 10, 2);
		try {
			$committed = BookingEditVehicleMove::money_committed($this->booking);
		} finally {
			remove_filter('woocommerce_order_get_date_paid', $land, 10);
		}

		$this->assertTrue($landed, 'PREMISE: the payment landed during the check');
		$this->assertTrue($committed);
	}

	/**
	 * A cancelled order can still be paid. The payment lands after the first
	 * look has seen it cancelled, and only its status is written yet: the
	 * last look at the booking's orders sees it paid.
	 */
	public function test_a_payment_landing_on_a_cancelled_order_while_the_booking_is_checked_counts(): void
	{
		$this->require_woocommerce();
		if (! \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()) {
			$this->markTestSkipped('The order tables store is not in use.');
		}
		$this->pickup_far();
		$order_id = (int) $this->deposit_order('cancelled')->get_id();
		update_post_meta($this->booking, '_mhmrentiva_payment_status', 'pending');
		$this->assertFalse(BookingEditVehicleMove::money_committed($this->booking), 'PREMISE: a cancelled order holds nothing');

		$landed = false;
		$land   = static function ($date_paid, $order) use ($order_id, &$landed) {
			if ($landed || ! $order instanceof \WC_Order || $order_id !== (int) $order->get_id()) {
				return $date_paid;
			}
			$landed = true;
			// Another request is taking the payment: its status is written,
			// its payment date not yet.
			global $wpdb;
			$wpdb->update(\Automattic\WooCommerce\Utilities\OrderUtil::get_table_for_orders(), array( 'status' => 'wc-processing' ), array( 'id' => $order_id ));

			return $date_paid;
		};
		add_filter('woocommerce_order_get_date_paid', $land, 10, 2);
		try {
			$committed = BookingEditVehicleMove::money_committed($this->booking);
		} finally {
			remove_filter('woocommerce_order_get_date_paid', $land, 10);
		}

		$this->assertTrue($landed, 'PREMISE: the payment landed during the check');
		$this->assertTrue($committed);
	}

	/**
	 * An order whose status already says paid but whose payment date is not
	 * written yet -- the order tables store writes the status first and the
	 * payment date after it, or an order marked processing by hand that
	 * WooCommerce gives no payment date. Money is on its way, or was declared
	 * received: the booking is committed.
	 */
	public function test_an_order_marked_paid_without_a_payment_date_counts(): void
	{
		$this->require_woocommerce();
		if (! \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()) {
			$this->markTestSkipped('The order tables store is not in use.');
		}
		$this->pickup_far();
		$order_id = (int) $this->deposit_order('pending')->get_id();

		global $wpdb;
		$wpdb->update(\Automattic\WooCommerce\Utilities\OrderUtil::get_table_for_orders(), array( 'status' => 'wc-processing' ), array( 'id' => $order_id ));
		PaymentState::forgetLoadedOrders(array( $order_id ));
		$read = wc_get_order($order_id);
		$this->assertSame('processing', $read->get_status(), 'PREMISE: the status says paid');
		$this->assertNull($read->get_date_paid(), 'PREMISE: no payment date yet');

		$this->assertTrue(BookingEditVehicleMove::money_committed($this->booking));
	}

	/**
	 * A deposit booking nothing was collected for can still be sent a link for
	 * its remainder; a card payment that fails on it keeps the order open for
	 * another try, and the booking keeps pointing at it.
	 */
	public function test_a_failed_remainder_link_order_on_an_unpaid_booking_counts(): void
	{
		$this->require_woocommerce();
		$this->ensure_booking_product();
		$this->pickup_far();
		$order = RemainingPaymentHandler::get_or_create_remaining_order($this->booking);
		$this->assertInstanceOf(\WC_Order::class, $order, 'PREMISE: a link can be made with nothing collected');
		wc_get_order($order->get_id())->update_status('failed');
		$this->assertSame((string) $order->get_id(), $this->meta('_mhmrentiva_remaining_order_id'), 'a failed order stays the link');

		$this->assertTrue(BookingEditVehicleMove::money_committed($this->booking));
	}

	public function test_cancelled_order_does_not_count(): void
	{
		$this->require_woocommerce();
		$this->ensure_booking_product();
		$this->pickup_far();
		$this->deposit_order('cancelled');
		// Whatever the cancelled order did to the booking, it is open again.
		update_post_meta($this->booking, '_mhmrentiva_status', 'confirmed');
		update_post_meta($this->booking, '_mhmrentiva_payment_status', 'pending');
		$this->assertFalse(BookingEditVehicleMove::money_committed($this->booking), 'a cancelled order holds no payment');
		$online = $this->vehicle(RemainingPolicy::ONLINE, 'site');

		$this->move_to($online);

		$this->assertSame((string) $online, $this->meta('_mhmrentiva_vehicle_id'));
		$this->assertSame(RemainingPolicy::ONLINE, $this->meta(RemainingPolicy::BOOKING_META), 'taken as made on the new vehicle');
		$this->assertSame('full', $this->meta('_mhmrentiva_payment_type'));
		$this->assertSame(0.0, (float) $this->meta('_mhmrentiva_remaining_amount'));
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
