<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Pickup;

use MHMRentiva\Admin\Booking\Helpers\CancellationWindow;
use MHMRentiva\Admin\Booking\Meta\BookingEditNotice;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Remaining\RemainingFreeze;
use MHMRentiva\Admin\Payment\Remaining\RemainingPolicy;
use MHMRentiva\Tests\Support\RequestFixtures;

/**
 * Staff moves a booking to another vehicle: a rental request stays on the
 * site's own vehicles, and an older booking keeps the terms it would have had
 * without the mode.
 *
 * @covers \MHMRentiva\Admin\Booking\Meta\BookingEditVehicleMove
 * @covers \MHMRentiva\Admin\Payment\Remaining\RemainingPolicy
 */
final class PickupVehicleMoveTest extends \WP_UnitTestCase
{
	use RequestFixtures;

	private const SITE_ONLY = 'A booking that is paid at pickup can only move to one of the site&#039;s own vehicles.';

	public function setUp(): void
	{
		parent::setUp();
		$this->set_up_requests();
		$this->as_administrator();
	}

	public function tearDown(): void
	{
		$this->tear_down_requests();
		parent::tearDown();
	}

	private function move(int $id, int $vehicle): string
	{
		$this->admin_update($id, array( 'mhmrentiva_edit_vehicle_id' => (string) $vehicle ));

		return html_entity_decode(BookingEditNotice::peek($id), ENT_QUOTES);
	}

	private function online_remainder(): void
	{
		add_filter('mhmrentiva_vehicle_remaining_policy', static fn (): string => RemainingPolicy::ONLINE);
	}

	public function test_a_marked_booking_stays_on_the_sites_vehicles(): void
	{
		$own    = $this->pickup_vehicle('Own');
		$vendor = $this->pickup_vehicle('Vendor');
		$this->vendor_vehicles($vendor);
		$this->online_remainder();
		$id = $this->hand_made('confirmed');
		$this->put($id, array( '_mhmrentiva_start_time' => '10:00', '_mhmrentiva_end_time' => '10:00' ));

		foreach (array( 'mode_on', 'mode_off' ) as $mode) {
			$this->$mode();
			$stored = $this->meta($id, '_mhmrentiva_vehicle_id');
			$this->assertStringContainsString(html_entity_decode(self::SITE_ONLY, ENT_QUOTES), $this->move($id, $vendor));
			$this->assertSame($stored, $this->meta($id, '_mhmrentiva_vehicle_id'), 'The vehicle stays.');
		}

		$this->assertStringNotContainsString('can only move', $this->move($id, $own));
		$this->assertSame( (string) $own, $this->meta($id, '_mhmrentiva_vehicle_id'));
		$this->assertSame(PayAtPickup::VALUE, $this->meta($id, PayAtPickup::META));
		$this->assertSame(array( 'full', '0' ), array( $this->meta($id, '_mhmrentiva_payment_type'), $this->meta($id, '_mhmrentiva_remaining_amount') ));
		$this->assertSame('offline', $this->meta($id, '_mhmrentiva_payment_method'));
		$this->assertSame('', $this->meta($id, RemainingPolicy::BOOKING_META) . $this->meta($id, RemainingFreeze::DEADLINE_META), 'No remainder terms, whatever the vehicle asks for.');
	}

	public function test_an_unpaid_booking_without_the_mark_still_moves_to_a_vendor(): void
	{
		$vendor = $this->pickup_vehicle('Vendor');
		$this->vendor_vehicles($vendor);
		$id = $this->hand_made('confirmed');
		delete_post_meta($id, PayAtPickup::META);
		$this->mode_on();

		$this->move($id, $vendor);

		$this->assertSame( (string) $vendor, $this->meta($id, '_mhmrentiva_vehicle_id'));
	}

	/** @return array<string, string> */
	private function remainder_terms(bool $mode): array
	{
		$other = $this->pickup_vehicle('Other');
		$id    = $this->hand_made('confirmed');
		delete_post_meta($id, PayAtPickup::META);
		$this->put(
			$id,
			array(
				'_mhmrentiva_payment_type'          => 'deposit',
				'_mhmrentiva_deposit_amount'        => '60',
				'_mhmrentiva_remaining_amount'      => '140',
				RemainingPolicy::BOOKING_META       => RemainingPolicy::ONLINE,
				CancellationWindow::FROZEN_HOURS_META => '24',
				RemainingFreeze::DEADLINE_META      => '2030-01-01 00:00:00',
			)
		);
		$mode ? $this->mode_on() : $this->mode_off();

		$this->move($id, $other);

		$this->assertSame( (string) $other, $this->meta($id, '_mhmrentiva_vehicle_id'), 'Moved.');
		$terms = array();
		foreach (array( RemainingPolicy::BOOKING_META, CancellationWindow::FROZEN_HOURS_META, RemainingFreeze::DEADLINE_META, '_mhmrentiva_payment_type', '_mhmrentiva_payment_method', '_mhmrentiva_remaining_amount', PayAtPickup::META ) as $key) {
			$terms[ $key ] = $this->meta($id, $key);
		}

		return $terms;
	}

	public function test_an_older_booking_keeps_its_remainder_terms_after_the_mode_is_on(): void
	{
		$this->online_remainder();

		$before = $this->remainder_terms(false);
		$this->assertSame(RemainingPolicy::ONLINE, $before[ RemainingPolicy::BOOKING_META ], 'Fixture: collected online.');
		$this->assertNotContains($before[ RemainingFreeze::DEADLINE_META ], array( '', '2030-01-01 00:00:00' ), 'Fixture: the deadline of the new vehicle.');

		$this->assertSame($before, $this->remainder_terms(true));
	}

	public function test_new_rentals_in_the_mode_have_no_online_remainder(): void
	{
		$this->online_remainder();
		$this->mode_on();

		$this->assertSame(RemainingPolicy::PICKUP, RemainingPolicy::for_vehicle($this->site_vehicle));
		$this->assertSame(RemainingPolicy::ONLINE, RemainingPolicy::for_vehicle_outside_the_mode($this->site_vehicle));
	}
}
