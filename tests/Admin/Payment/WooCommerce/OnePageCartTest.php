<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\WooCommerce;

use MHMRentiva\Admin\Payment\Remaining\RemainingCartRule;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\PricingCalendarFixture;
use MHMRentiva\Tests\Support\RentalDates;
use MHMRentiva\Tests\Support\SiteClock;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * The two cart operations of one-page booking: a chosen rental takes the place
 * of the rentals that can still be changed, and a line is changed in place.
 *
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge::enter_single_rental
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge::change_rental_line
 */
final class OnePageCartTest extends WP_UnitTestCase
{
	use SiteClock;
	use WooCommerceFixtures;

	private int $vehicle_id;

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();
		$product = $this->ensure_booking_product();
		$product->set_sold_individually(true);
		$product->save();
		WC()->cart->empty_cart();
		wc_clear_notices();
		$this->pin_site_timezone('Europe/Istanbul');
		$this->vehicle_id = $this->vehicle('One Page Sedan');
		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
	}

	public function tearDown(): void
	{
		if (function_exists('WC') && isset(WC()->cart)) {
			WC()->cart->empty_cart();
		}
		if (function_exists('wc_clear_notices')) {
			wc_clear_notices();
		}
		$this->release_site_clock();
		parent::tearDown();
	}

	public function test_a_new_choice_takes_the_place_of_every_changeable_rental(): void
	{
		WooCommerceBridge::add_booking_data_to_cart($this->rental(RentalDates::day(), RentalDates::day(2)), 200.0);
		WooCommerceBridge::add_booking_data_to_cart($this->rental(RentalDates::day(61), RentalDates::day(63), $this->vehicle('Second')), 200.0);

		$third = $this->vehicle('Third');
		$this->assertTrue(WooCommerceBridge::enter_single_rental($this->rental(RentalDates::day(91), RentalDates::day(94), $third), 300.0));

		$lines = $this->lines();
		$this->assertCount(1, $lines);
		$this->assertSame($third, $lines[0]['mhmrentiva_booking_data']['vehicle_id']);
		$this->assertTrue($lines[0]['mhmrentiva_terms_due'], 'The agreement is still to be accepted, on the checkout.');
		$this->assertSame(0, wc_notice_count(), 'The customer chose one car; nothing to explain.');
	}

	public function test_a_rental_paid_online_gives_way_as_well(): void
	{
		$online = $this->vehicle_id;
		add_filter('mhmrentiva_vehicle_remaining_policy', static fn($policy, $id): string => (int) $id === $online ? 'online' : 'pickup', 10, 2);
		$this->assertTrue(WooCommerceBridge::enter_single_rental($this->rental(RentalDates::day(), RentalDates::day(2)), 200.0));
		$this->assertTrue(RemainingCartRule::cart_holds_online_booking());

		$other = $this->vehicle('Second');
		$this->assertTrue(WooCommerceBridge::enter_single_rental($this->rental(RentalDates::day(61), RentalDates::day(63), $other), 200.0));
		$this->assertSame(array( $other ), array_column(array_column($this->lines(), 'mhmrentiva_booking_data'), 'vehicle_id'));

		// Two steps: nothing joins a rental paid online, as before.
		$this->assertTrue(WooCommerceBridge::enter_single_rental($this->rental(RentalDates::day(), RentalDates::day(2)), 200.0));
		$this->assertFalse(WooCommerceBridge::add_booking_data_to_cart($this->rental(RentalDates::day(61), RentalDates::day(63), $other), 200.0));
	}

	public function test_a_refused_entry_keeps_the_rental_that_was_there(): void
	{
		WooCommerceBridge::add_booking_data_to_cart($this->rental(RentalDates::day(), RentalDates::day(2)), 200.0);

		// A pickup in the past breaks the rental rules.
		$this->assertFalse(WooCommerceBridge::enter_single_rental($this->rental('2020-06-01', '2020-06-04'), 300.0));

		$this->assertCount(1, $this->lines());
		$this->assertSame(RentalDates::day(), $this->lines()[0]['mhmrentiva_booking_data']['pickup_date']);
	}

	public function test_the_same_rental_entered_twice_is_one_unit(): void
	{
		WooCommerceBridge::enter_single_rental($this->rental(RentalDates::day(), RentalDates::day(2)), 200.0);
		WooCommerceBridge::enter_single_rental($this->rental(RentalDates::day(), RentalDates::day(2)), 200.0);

		$this->assertCount(1, $this->lines());
		$this->assertSame(1, (int) $this->lines()[0]['quantity']);
	}

	public function test_a_changed_line_keeps_its_key_and_charges_the_new_rental(): void
	{
		WooCommerceBridge::enter_single_rental($this->rental(RentalDates::day(), RentalDates::day(2)), 200.0);
		$key = $this->key();
		WC()->cart->cart_contents[ $key ][ WooCommerceBridge::PRICE_UNCONFIRMED_CLASSIC ] = 'price';
		WC()->cart->cart_contents[ $key ][ WooCommerceBridge::PRICE_UNCONFIRMED ]         = 'price';
		WC()->cart->cart_contents[ $key ][ WooCommerceBridge::PRICE_REFUSED ]             = true;

		$this->assertTrue(WooCommerceBridge::change_rental_line($key, $this->rental(RentalDates::day(), RentalDates::day(5)), 'full'));
		WC()->cart->calculate_totals();

		$this->assertSame($key, $this->key());
		$line = $this->lines()[0];
		$this->assertSame(RentalDates::day(5), $line['mhmrentiva_booking_data']['dropoff_date']);
		$this->assertEqualsWithDelta(500.0, (float) $line['mhmrentiva_booking_price'], 0.001);
		$this->assertEqualsWithDelta(500.0, (float) WC()->cart->get_total('edit'), 0.001);
		$this->assertTrue($line['mhmrentiva_terms_due']);
		foreach (array( WooCommerceBridge::PRICE_UNCONFIRMED, WooCommerceBridge::PRICE_UNCONFIRMED_CLASSIC, WooCommerceBridge::PRICE_REFUSED ) as $mark) {
			$this->assertTrue(empty($line[ $mark ]), 'The answer shows the new total: ' . $mark);
		}
	}

	public function test_a_change_while_full_is_chosen_keeps_the_way_back_to_the_deposit(): void
	{
		WooCommerceBridge::enter_single_rental($this->with_deposit($this->rental(RentalDates::day(), RentalDates::day(2))), 40.0);

		WooCommerceBridge::change_rental_line($this->key(), $this->with_deposit($this->rental(RentalDates::day(), RentalDates::day(5))), 'full');
		$line = $this->lines()[0];
		$this->assertSame('full', $line['mhmrentiva_booking_data']['payment_type']);
		$this->assertEqualsWithDelta(500.0, (float) $line['mhmrentiva_booking_price'], 0.001);
		$this->assertEqualsWithDelta(100.0, (float) $line['mhmrentiva_booking_data']['deposit_amount'], 0.001, 'The deposit card stays.');

		WooCommerceBridge::change_rental_line($this->key(), $this->with_deposit($this->rental(RentalDates::day(), RentalDates::day(4))), 'deposit');
		$line = $this->lines()[0];
		$this->assertSame('deposit', $line['mhmrentiva_booking_data']['payment_type']);
		$this->assertEqualsWithDelta(80.0, (float) $line['mhmrentiva_booking_price'], 0.001);
		$this->assertEqualsWithDelta(320.0, (float) $line['mhmrentiva_booking_data']['remaining_amount'], 0.001);
	}

	public function test_a_change_keeps_the_agreement_already_accepted(): void
	{
		$accepted = array(
			'terms_accepted_at' => '2026-12-29 09:00:00',
			'terms_version'     => hash('sha256', 'Text'),
			'terms_text'        => 'Text',
		);
		WooCommerceBridge::enter_single_rental($this->rental(RentalDates::day(), RentalDates::day(2)) + $accepted, 200.0);

		WooCommerceBridge::change_rental_line($this->key(), $this->rental(RentalDates::day(), RentalDates::day(5)), 'full');

		$this->assertSame($accepted, array_intersect_key($this->lines()[0]['mhmrentiva_booking_data'], $accepted));
	}

	public function test_a_line_that_cannot_be_changed_is_left_alone(): void
	{
		$transfer = $this->rental(RentalDates::day(), RentalDates::day(2)) + array( 'transfer_origin_id' => 5, 'transfer_destination_id' => 6, 'service_type' => 'transfer' );
		WC()->cart->add_to_cart(
			WooCommerceBridge::get_booking_product_id(),
			1,
			0,
			array(),
			array(
				'mhmrentiva_booking_data'    => $transfer,
				'mhmrentiva_booking_price'   => 200.0,
				'mhmrentiva_booking_pending' => true,
			)
		);

		$this->assertFalse(WooCommerceBridge::change_rental_line($this->key(), $this->rental(RentalDates::day(), RentalDates::day(5)), 'full'));
		$this->assertFalse(WooCommerceBridge::change_rental_line('nothing-here', $this->rental(RentalDates::day(), RentalDates::day(5)), 'full'));
		$this->assertSame(RentalDates::day(2), $this->lines()[0]['mhmrentiva_booking_data']['dropoff_date']);
	}

	private function key(): string
	{
		return (string) array_key_first(WC()->cart->get_cart());
	}

	/** @return array<int, array<string, mixed>> */
	private function lines(): array
	{
		return array_values(WC()->cart->get_cart());
	}

	private function vehicle(string $title): int
	{
		$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish', 'post_title' => $title ));
		update_post_meta($id, '_mhmrentiva_price_per_day', '100');
		update_post_meta($id, '_mhmrentiva_vehicle_status', 'active');

		return $id;
	}

	/** @return array<string, mixed> */
	private function with_deposit(array $rental): array
	{
		$deposit = $rental['total_price'] * 0.2;

		return array_merge($rental, array(
			'payment_type'     => 'deposit',
			'deposit_amount'   => $deposit,
			'remaining_amount' => $rental['total_price'] - $deposit,
		));
	}

	/** @return array<string, mixed> */
	private function rental(string $pickup, string $dropoff, ?int $vehicle_id = null): array
	{
		$days = (int) round(( strtotime($dropoff . ' UTC') - strtotime($pickup . ' UTC') ) / DAY_IN_SECONDS);

		return array(
			'vehicle_id'      => $vehicle_id ?? $this->vehicle_id,
			'pickup_date'     => $pickup,
			'pickup_time'     => '10:00',
			'dropoff_date'    => $dropoff,
			'dropoff_time'    => '10:00',
			'guests'          => 1,
			'payment_type'    => 'full',
			'payment_method'  => 'woocommerce',
			'total_price'     => 100 * $days,
			'deposit_amount'  => 100 * $days,
			'rental_days'     => $days,
			'selected_addons' => array(),
		);
	}
}
