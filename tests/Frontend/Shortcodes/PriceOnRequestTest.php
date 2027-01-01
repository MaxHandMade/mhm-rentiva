<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Frontend\Shortcodes;

use MHMRentiva\Admin\Booking\Pricing\RentalPricing;
use MHMRentiva\Admin\Core\Utilities\Templates;
use MHMRentiva\Admin\Frontend\Shortcodes\BookingForm;
use MHMRentiva\Admin\Frontend\Shortcodes\Card\RvsCardView;
use MHMRentiva\Admin\Frontend\Shortcodes\ComparisonView;
use MHMRentiva\Admin\Frontend\Shortcodes\Rvs\VehicleDetailsView;
use MHMRentiva\Tests\Support\RequestSimulator;
use WP_UnitTestCase;

/**
 * A published vehicle without a daily price. The booking form cannot take it,
 * so nothing before the form may show a total or offer the booking -- also
 * when a required service alone would give a quote an amount.
 */
final class PriceOnRequestTest extends WP_UnitTestCase
{
	private const MESSAGE = 'The price of this car is on request. Contact us to book it.';

	private int $vehicle_id;

	public function setUp(): void
	{
		parent::setUp();
		RequestSimulator::new_request();
		$this->vehicle_id = $this->vehicle('');
		$addon = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_addon',
			'post_status' => 'publish',
			'post_title'  => 'Tyre insurance',
		));
		update_post_meta($addon, 'mhmrentiva_addon_price', '25');
		update_post_meta($addon, 'mhmrentiva_addon_enabled', '1');
		update_post_meta($addon, 'mhmrentiva_addon_required', '1');
	}

	private function vehicle(string $price): int
	{
		$id = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_vehicle',
			'post_status' => 'publish',
			'post_title'  => 'Fiat Egea',
		));
		update_post_meta($id, '_mhmrentiva_vehicle_status', 'active');
		update_post_meta($id, '_mhmrentiva_price_per_day', $price);

		return $id;
	}

	/** @return array<string, string> */
	private function window(int $from = 10): array
	{
		return array(
			'pickup_date' => (string) wp_date('Y-m-d', time() + $from * DAY_IN_SECONDS),
			'pickup_time' => '10:00',
			'return_date' => (string) wp_date('Y-m-d', time() + ( $from + 3 ) * DAY_IN_SECONDS),
		);
	}

	/** @param array<string, mixed> $booking */
	private function card_html(int $vehicle_id, array $booking): string
	{
		return (string) Templates::render('partials/vehicle-details/booking-card', array(
			'view'       => array( 'booking' => $booking, 'vehicle_id' => $vehicle_id, 'uid' => 'x' ),
			'atts'       => array(),
			'show_price' => true,
		), true);
	}

	public function test_the_required_service_would_have_priced_it(): void
	{
		$window = RvsCardView::window($this->window());
		$quote  = RentalPricing::quote($this->vehicle_id, $window[0], $window[1], RvsCardView::required_addon_ids());

		$this->assertSame(25.0, $quote->full_amount, 'The service of this test is not a required one.');
	}

	public function test_the_vehicle_page_shows_no_total_and_offers_no_booking(): void
	{
		$booking = VehicleDetailsView::booking($this->vehicle_id, array(), $this->window());

		$this->assertFalse($booking['priced']);
		$this->assertFalse($booking['available']);
		$this->assertSame(self::MESSAGE, $booking['message']);

		$html = $this->card_html($this->vehicle_id, $booking);
		$this->assertStringContainsString(self::MESSAGE, $html);
		$this->assertStringNotContainsString('0.00', $html);
		$this->assertStringNotContainsString('25.00', $html);
		$this->assertMatchesRegularExpression('/data-rvs-vd-continue[^>]*aria-disabled="true"/s', $html);
		$this->assertStringNotContainsString('Paid in full when booking', $html);
	}

	public function test_a_card_opens_the_vehicle_page_instead_of_the_form(): void
	{
		$card = RvsCardView::from_vehicle(
			array( 'id' => $this->vehicle_id, 'title' => 'Fiat Egea', 'permalink' => 'https://example.test/egea/' ),
			array(),
			$this->window()
		);

		$this->assertTrue($card['booking']['details']);
		$this->assertStringStartsWith('https://example.test/egea/', $card['booking']['url']);
		$this->assertSame('View Details', $card['booking']['label']);

		$html = (string) Templates::render('partials/rvs-vehicle-card', array(
			'vehicle' => array( 'id' => $this->vehicle_id, 'title' => 'Fiat Egea', 'permalink' => 'https://example.test/egea/' ),
			'atts'    => array(),
			'dates'   => $this->window(),
		), true);
		$this->assertStringContainsString('Price on request', $html);
		$this->assertStringContainsString('vehicle-details-btn', $html);
		$this->assertStringNotContainsString('vehicle-book-btn', $html);
	}

	public function test_the_comparison_does_not_offer_it(): void
	{
		$priced  = $this->vehicle('100');
		$columns = ComparisonView::build(array(), array( $this->vehicle_id, $priced ), true)['columns'];

		$this->assertSame('', $columns[0]['booking_url']);
		$this->assertTrue($columns[0]['has_price']);
		$this->assertSame('Price on request', $columns[0]['price_html']);
		$this->assertNotSame('', $columns[1]['booking_url']);
	}

	public function test_it_promises_no_deposit_and_no_cancellation(): void
	{
		$priced = $this->vehicle('100');
		$terms  = static fn (int $id): string => RvsCardView::from_vehicle(array( 'id' => $id ), array())['terms'];
		$this->assertSame('', $terms($this->vehicle_id));
		$this->assertStringContainsString('Free cancellation', $terms($priced));

		$titles = fn (int $id): array => array_column(VehicleDetailsView::build($id, array(), $this->window())['conditions'], 'title');
		$this->assertNotContains('Free cancellation', $titles($this->vehicle_id));
		$this->assertCount(count($titles($this->vehicle_id)) + 2, $titles($priced));

		$this->assertTrue(ComparisonView::cell($this->vehicle_id, 'deposit', 'details')['empty']);
		$this->assertFalse(ComparisonView::cell($priced, 'deposit', 'details')['empty']);
		$rows = array_merge(...array_column(ComparisonView::build(array(), array( $this->vehicle_id, $priced ), true)['groups'], 'rows'));
		$free = array_values(array_filter($rows, static fn (array $row): bool => ComparisonView::CANCELLATION_KEY === $row['key']));
		$this->assertSame(array( true, false ), array_column($free[0]['cells'], 'empty'));
	}

	public function test_a_priced_card_still_books(): void
	{
		$card = RvsCardView::from_vehicle(
			array( 'id' => $this->vehicle('100'), 'title' => 'Fiat Egea', 'permalink' => 'https://example.test/egea/' ),
			array(),
			$this->window()
		);

		$this->assertFalse($card['booking']['details']);
		$this->assertStringStartsNotWith('https://example.test/egea/', $card['booking']['url']);
		$this->assertSame('Book Now', $card['booking']['label']);
	}

	public function test_the_booking_form_says_why_it_has_no_price(): void
	{
		$start  = time() + 10 * DAY_IN_SECONDS;
		$fields = BookingForm::payment_fields($this->vehicle_id, $start, $start + 3 * DAY_IN_SECONDS, array(), array(), 'full');

		$this->assertWPError($fields);
		$this->assertSame(self::MESSAGE, $fields->get_error_message());
	}

	/** An old link: the fields open on today, so a total would be for other days. */
	public function test_dates_that_have_passed_show_no_total(): void
	{
		$id      = $this->vehicle('100');
		$booking = VehicleDetailsView::booking($id, array(), $this->window(-20));

		$this->assertFalse($booking['priced']);
		$this->assertFalse($booking['available']);
		$this->assertNotSame('', $booking['message']);

		$html = $this->card_html($id, $booking);
		$this->assertStringNotContainsString('rvs-breakdown__total', $html);
		$this->assertStringContainsString((string) $booking['message'], $html);

		$this->assertTrue(VehicleDetailsView::booking($id, array(), $this->window())['priced']);
	}
}
