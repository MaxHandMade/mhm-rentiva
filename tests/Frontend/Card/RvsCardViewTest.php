<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Frontend\Card;

use MHMRentiva\Admin\Booking\Pricing\PriceDisplay;
use MHMRentiva\Admin\Frontend\Shortcodes\Card\RvsCardView;
use MHMRentiva\Admin\Frontend\Shortcodes\Card\VehicleCardLinks;
use MHMRentiva\Admin\Settings\Core\SettingsSanitizer;
use MHMRentiva\Tests\Support\PricingCalendarFixture;
use MHMRentiva\Tests\Support\RentalDates;
use WP_UnitTestCase;

/**
 * Aşama 2 PR 2: the front-end standard card's data. Every number is the one
 * the booking charges.
 *
 * @covers \MHMRentiva\Admin\Frontend\Shortcodes\Card\RvsCardView
 */
final class RvsCardViewTest extends WP_UnitTestCase
{
	private int $vehicle_id;

	public function setUp(): void
	{
		parent::setUp();
		$this->vehicle_id = self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_vehicle',
			'post_status' => 'publish',
			'post_title'  => 'Hyundai Tucson',
		));
		update_post_meta($this->vehicle_id, '_mhmrentiva_price_per_day', '1000');
		update_post_meta($this->vehicle_id, '_mhmrentiva_seats', '5');
		update_post_meta($this->vehicle_id, '_mhmrentiva_transmission', 'auto');
		update_post_meta($this->vehicle_id, '_mhmrentiva_fuel_type', 'hybrid');

		// A migrated site: a season at 1.3 over the days these tests rent,
		// Saturday and Sunday at 1.2.
		$calendar            = PricingCalendarFixture::weekend(1.2);
		$calendar['enabled'] = true;
		$calendar['periods'] = array(
			array( 'id' => 'p_eb392658', 'kind' => 'range', 'name' => 'Season', 'preset' => 'summer', 'part' => 1, 'start' => substr(RentalDates::day(-7), 5), 'end' => substr(RentalDates::day(14), 5), 'multiplier' => 1.3 ),
		);
		PricingCalendarFixture::set($calendar);
		update_option('mhmrentiva_settings', SettingsSanitizer::sanitize(array( 'current_active_tab' => 'vehicle' )));
		$settings                                                  = get_option('mhmrentiva_settings');
		$settings['mhmrentiva_rental_deposit_type']                = 'percentage';
		$settings['mhmrentiva_rental_deposit_rate']                = 10;
		$settings['mhmrentiva_booking_cancellation_deadline_hours'] = 24;
		update_option('mhmrentiva_settings', $settings);
	}

	public function tearDown(): void
	{
		delete_option('mhmrentiva_settings');
		parent::tearDown();
	}

	/**
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	private function vehicle(array $extra = array()): array
	{
		return array_merge(
			array(
				'id'           => $this->vehicle_id,
				'title'        => 'Hyundai Tucson',
				'permalink'    => 'http://example.org/arac/tucson/',
				'image'        => array( 'id' => 0, 'url' => 'http://example.org/t.jpg', 'alt' => 'Tucson' ),
				'category'     => array( 'name' => 'SUV' ),
				'rating'       => array( 'average' => 4.8, 'count' => 24 ),
				'availability' => array( 'is_available' => true ),
				'booking_url'  => 'http://example.org/rezervasyon/',
				'is_favorite'  => false,
			),
			$extra
		);
	}

	public function test_transfer_only_vehicle_has_no_booking_button(): void
	{
		update_post_meta($this->vehicle_id, '_mhmrentiva_vehicle_service_type', 'transfer');
		$this->assertFalse(RvsCardView::from_vehicle($this->vehicle(), array())['booking']['show']);

		update_post_meta($this->vehicle_id, '_mhmrentiva_vehicle_service_type', 'both');
		$this->assertTrue(RvsCardView::from_vehicle($this->vehicle(), array())['booking']['show']);
	}

	public function test_brand_image_size_and_feature_cap(): void
	{
		$this->assertSame('Hyundai', RvsCardView::from_vehicle($this->vehicle(array( 'brand' => 'Hyundai' )), array())['brand']);
		$this->assertSame('', RvsCardView::from_vehicle($this->vehicle(array( 'brand' => 'Hyundai' )), array( 'show_brand' => '0' ))['brand']);
		$this->assertSame('thumbnail', RvsCardView::from_vehicle($this->vehicle(), array( 'image_size' => 'thumbnail' ))['image']['size']);
		$this->assertSame('medium_large', RvsCardView::from_vehicle($this->vehicle(), array())['image']['size']);
		$this->assertSame(1, substr_count(RvsCardView::from_vehicle($this->vehicle(), array( 'max_features' => '2' ))['specs'], ' · '));
	}

	public function test_specs_line_from_vehicle_meta(): void
	{
		$view = RvsCardView::from_vehicle($this->vehicle(), array());

		$this->assertSame('5 People · Automatic · Hybrid', $view['specs']);
	}

	public function test_terms_line_deposit_and_cancellation(): void
	{
		$this->assertSame('Deposit 10% · Free cancellation up to 24 hours before pickup', RvsCardView::from_vehicle($this->vehicle(), array())['terms']);

		update_post_meta($this->vehicle_id, '_mhmrentiva_deposit', '0');
		$settings                                   = get_option('mhmrentiva_settings');
		$settings['mhmrentiva_rental_deposit_rate'] = 0;
		update_option('mhmrentiva_settings', $settings);

		$this->assertStringStartsWith('Full payment', RvsCardView::from_vehicle($this->vehicle(), array())['terms']);
	}

	public function test_the_deposit_is_not_offered_on_a_pickup_too_near_for_an_online_remainder(): void
	{
		$online = static fn(): string => \MHMRentiva\Admin\Payment\Remaining\RemainingPolicy::ONLINE;
		add_filter('mhmrentiva_vehicle_remaining_policy', $online);
		$near = array(
			'pickup_date' => wp_date('Y-m-d', time() + 30 * HOUR_IN_SECONDS),
			'pickup_time' => wp_date('H:i', time() + 30 * HOUR_IN_SECONDS),
			'return_date' => wp_date('Y-m-d', time() + 5 * DAY_IN_SECONDS),
		);
		$far  = array(
			'pickup_date' => wp_date('Y-m-d', time() + 20 * DAY_IN_SECONDS),
			'return_date' => wp_date('Y-m-d', time() + 23 * DAY_IN_SECONDS),
		);

		$this->assertStringStartsWith('Full payment', RvsCardView::from_vehicle($this->vehicle(), array(), $near)['terms'], 'Checkout takes the whole total.');
		$this->assertStringStartsWith('Deposit 10%', RvsCardView::from_vehicle($this->vehicle(), array(), $far)['terms']);
		$this->assertStringStartsWith('Deposit 10%', RvsCardView::from_vehicle($this->vehicle(), array())['terms'], 'Undated: the general rule.');

		remove_filter('mhmrentiva_vehicle_remaining_policy', $online);
		$this->assertStringStartsWith('Deposit 10%', RvsCardView::from_vehicle($this->vehicle(), array(), $near)['terms'], 'A remainder paid at pickup leaves the deposit open.');
	}

	public function test_the_vehicle_link_carries_the_searched_dates_but_no_pickup_point(): void
	{
		$from  = wp_date('Y-m-d', time() + 20 * DAY_IN_SECONDS);
		$to    = wp_date('Y-m-d', time() + 23 * DAY_IN_SECONDS);
		$dates = array(
			'pickup_date'     => $from,
			'pickup_time'     => '09:30',
			'return_date'     => $to,
			'pickup_location' => '7',
		);
		$link  = RvsCardView::from_vehicle($this->vehicle(), array(), $dates)['permalink'];

		$this->assertStringStartsWith('http://example.org/arac/tucson/?', $link);
		$this->assertStringContainsString('mhmrentiva_pickup_date=' . $from, $link);
		$this->assertStringContainsString('mhmrentiva_return_date=' . $to, $link);
		$this->assertStringContainsString('mhmrentiva_pickup_time=', $link);
		$this->assertStringNotContainsString('pickup_location', $link);

		$plain = 'http://example.org/arac/tucson/';
		$this->assertSame($plain, RvsCardView::from_vehicle($this->vehicle(), array())['permalink']);
		$passed = array( 'pickup_date' => '2020-07-12', 'return_date' => '2020-07-15' );
		$this->assertSame($plain, RvsCardView::from_vehicle($this->vehicle(), array(), $passed)['permalink'], 'Dates nobody can book do not travel.');
	}

	public function test_the_price_carries_the_day_s_figure_as_a_number(): void
	{
		$this->assertSame(1000.0, RvsCardView::from_vehicle($this->vehicle(), array())['price']['daily_amount']);

		update_post_meta($this->vehicle_id, '_mhmrentiva_price_per_day', '');
		$this->assertSame(0.0, RvsCardView::from_vehicle($this->vehicle(), array())['price']['daily_amount']);
	}

	public function test_terms_include_daily_km_limit(): void
	{
		$vehicle = $this->vehicle();
		$this->assertStringNotContainsString('km/day', RvsCardView::from_vehicle($vehicle, array())['terms']);

		update_post_meta( (int) $vehicle['id'], \MHMRentiva\Admin\Core\MetaKeys::DAILY_KM_LIMIT, '300');
		$this->assertStringEndsWith(' · 300 km/day', RvsCardView::from_vehicle($vehicle, array())['terms']);
	}

	public function test_rating_label_or_new(): void
	{
		$view = RvsCardView::from_vehicle($this->vehicle(), array());
		$this->assertSame('★ 4.8', $view['rating']['label']);
		$this->assertFalse($view['rating']['show_count'], 'The review count is off by default (show_rating_count).');
		$this->assertTrue(RvsCardView::from_vehicle($this->vehicle(), array( 'show_rating_count' => '1' ))['rating']['show_count']);

		$new = RvsCardView::from_vehicle($this->vehicle(array( 'rating' => array( 'average' => 0, 'count' => 0 ) )), array());
		$this->assertTrue($new['rating']['is_new']);
		$this->assertSame('New', $new['rating']['label']);
	}

	public function test_total_price_with_dates_uses_rental_pricing(): void
	{
		// Monday -> Thursday (season x1.3, no weekend): 3 x 1300.
		$view = RvsCardView::from_vehicle(
			$this->vehicle(),
			array(),
			array( 'pickup_date' => RentalDates::day(), 'return_date' => RentalDates::day(3), 'pickup_time' => '10:00' )
		);

		$this->assertTrue($view['price']['is_total']);
		$this->assertSame(3, $view['price']['days']);
		$this->assertSame(PriceDisplay::for_shop(3900.0)['html'], $view['price']['primary_html']);
		$this->assertStringStartsWith('3 days total · ', $view['price']['secondary']);
		// The daily figure beside the total is the period's own day rate
		// (1000 x 1.3), not the undated base price.
		$this->assertStringContainsString(wp_strip_all_tags(PriceDisplay::for_shop(1300.0)['html']) . '/day', $view['price']['secondary']);
	}

	public function test_a_dated_daily_figure_averages_the_period_with_its_weekend(): void
	{
		// Friday -> Monday: Fri 1300 + Sat 1560 + Sun 1560 = 4420, 3 days -> 1473.33/day.
		$view = RvsCardView::from_vehicle(
			$this->vehicle(),
			array(),
			array( 'pickup_date' => RentalDates::day(4), 'return_date' => RentalDates::day(7), 'pickup_time' => '10:00' )
		);

		$this->assertSame(PriceDisplay::for_shop(4420.0)['html'], $view['price']['primary_html']);
		$this->assertStringContainsString(wp_strip_all_tags(PriceDisplay::for_shop(4420.0 / 3)['html']) . '/day', $view['price']['secondary']);
	}

	public function test_required_addon_is_part_of_the_total(): void
	{
		$addon = self::factory()->post->create(array( 'post_type' => 'mhmrentiva_addon', 'post_status' => 'publish', 'post_title' => 'Full insurance' ));
		update_post_meta($addon, 'mhmrentiva_addon_price', '25');
		update_post_meta($addon, 'mhmrentiva_addon_enabled', '1');
		update_post_meta($addon, 'mhmrentiva_addon_required', '1');

		$required = array_filter(\MHMRentiva\Admin\Addons\AddonManager::get_available_addons(), static fn ($a) => ! empty($a['required']));
		if (array() === $required) {
			$this->markTestSkipped('The add-on fixture did not register as required in this environment.');
		}

		$view = RvsCardView::from_vehicle($this->vehicle(), array(), array( 'pickup_date' => RentalDates::day(), 'return_date' => RentalDates::day(3) ));

		$this->assertSame(PriceDisplay::for_shop(3925.0)['html'], $view['price']['primary_html']);
	}

	/**
	 * Customer-eye round 2026-11-10, finding #14 (Ç6, approved 11-11): the
	 * total silently carried a required service, so 950 x 3 read 2.875 and
	 * looked wrong. The card names what is included and what it costs.
	 */
	private function required_addon(string $title, string $price): int
	{
		$addon = self::factory()->post->create(array( 'post_type' => 'mhmrentiva_addon', 'post_status' => 'publish', 'post_title' => $title ));
		update_post_meta($addon, 'mhmrentiva_addon_price', $price);
		update_post_meta($addon, 'mhmrentiva_addon_enabled', '1');
		update_post_meta($addon, 'mhmrentiva_addon_required', '1');

		return $addon;
	}

	public function test_a_dated_card_names_the_required_service_it_includes(): void
	{
		$this->required_addon('Full insurance', '25');

		$view = RvsCardView::from_vehicle($this->vehicle(), array(), array( 'pickup_date' => RentalDates::day(), 'return_date' => RentalDates::day(3) ));

		$this->assertSame(
			'Required service included: Full insurance ' . wp_strip_all_tags(PriceDisplay::for_shop(25.0)['html']),
			$view['price']['required_note']
		);
	}

	public function test_several_required_services_share_one_line_and_one_amount(): void
	{
		$this->required_addon('Full insurance', '25');
		$this->required_addon('Cleaning', '50');

		$view = RvsCardView::from_vehicle($this->vehicle(), array(), array( 'pickup_date' => RentalDates::day(), 'return_date' => RentalDates::day(3) ));

		$this->assertStringStartsWith('Required services included: ', $view['price']['required_note']);
		$this->assertStringContainsString('Full insurance', $view['price']['required_note']);
		$this->assertStringContainsString('Cleaning', $view['price']['required_note']);
		$this->assertStringEndsWith(wp_strip_all_tags(PriceDisplay::for_shop(75.0)['html']), $view['price']['required_note']);
	}

	public function test_no_note_without_dates_or_without_a_required_service(): void
	{
		$plain = RvsCardView::from_vehicle($this->vehicle(), array(), array( 'pickup_date' => RentalDates::day(), 'return_date' => RentalDates::day(3) ));
		$this->assertSame('', $plain['price']['required_note'], 'No required service, no note.');

		$this->required_addon('Full insurance', '25');
		$undated = RvsCardView::from_vehicle($this->vehicle(), array(), array( 'pickup_location' => '7' ));
		$this->assertSame('', $undated['price']['required_note'], 'A daily price includes no service.');
	}

	public function test_the_card_prints_the_note_under_the_total(): void
	{
		$this->required_addon('Full insurance', '25');
		$vehicle = $this->vehicle();
		$atts    = array();
		$dates   = array( 'pickup_date' => RentalDates::day(), 'return_date' => RentalDates::day(3) );

		ob_start();
		include dirname(__DIR__, 3) . '/templates/partials/rvs-vehicle-card.php';
		$html = (string) ob_get_clean();

		$this->assertMatchesRegularExpression('#class="rvs-card__per"[^<]*</div>\s*<div class="rvs-card__required">Required service included: Full insurance #', $html);
	}

	public function test_daily_price_without_dates(): void
	{
		$view = RvsCardView::from_vehicle($this->vehicle(), array(), array( 'pickup_location' => '7' ));

		$this->assertFalse($view['price']['is_total']);
		$this->assertSame(PriceDisplay::for_shop(1000.0)['html'], $view['price']['primary_html']);
		$this->assertSame('per day', $view['price']['secondary']);
	}

	/**
	 * The amount and WooCommerce's suffix travel together.
	 *
	 * @return array{0: array<string, mixed>, 1: array<string, mixed>}
	 */
	private function suffix_views(string $display, string $suffix): array
	{
		if (! class_exists('WC_Product_Simple')) {
			$this->markTestSkipped('WooCommerce is not loaded.');
		}
		// WooCommerce prints a suffix only with taxes on (WC_Product::get_price_suffix()).
		update_option('woocommerce_calc_taxes', 'yes');
		update_option('woocommerce_tax_display_shop', $display);
		update_option('woocommerce_price_display_suffix', $suffix);

		return array(
			RvsCardView::from_vehicle($this->vehicle(), array(), array( 'pickup_location' => '7' )),
			RvsCardView::from_vehicle($this->vehicle(), array(), array( 'pickup_date' => RentalDates::day(), 'return_date' => RentalDates::day(3), 'pickup_time' => '10:00' )),
		);
	}

	public function test_tax_inclusive_price_without_a_suffix_has_none(): void
	{
		foreach ($this->suffix_views('incl', '') as $view) {
			$this->assertSame('', trim($view['price']['suffix']));
		}
	}

	public function test_tax_exclusive_price_says_so_on_daily_and_total(): void
	{
		[ $daily, $total ] = $this->suffix_views('excl', '');

		$this->assertStringContainsString('tax_label', $daily['price']['suffix']);
		$this->assertStringContainsString('tax_label', $total['price']['suffix']);
		$this->assertStringNotContainsString(trim(wp_strip_all_tags(PriceDisplay::for_shop(1000.0)['suffix'])), $total['price']['secondary'], 'The suffix sits under the total, not inside the "per day" fragment.');
	}

	public function test_configured_suffix_on_daily_and_total_and_in_the_card_markup(): void
	{
		[ $daily, $total ] = $this->suffix_views('incl', 'incl. test VAT');

		$this->assertStringContainsString('incl. test VAT', $daily['price']['suffix']);
		$this->assertStringContainsString('incl. test VAT', $total['price']['suffix']);
		$this->assertStringNotContainsString('incl. test VAT', $total['price']['secondary'], 'The second line is the plain daily figure.');

		$card = $this->render_card();
		$this->assertStringContainsString('incl. test VAT', $card);
		$this->assertMatchesRegularExpression('#<div class="rvs-card__per">per day\s+<span class="rvs-card__suffix">.*?incl\. test VAT.*?</span>\s*</div>#s', $card, 'A daily price reads "per day (tax note)" on one line, as on the calendar.');
	}

	public function test_no_suffix_no_markup(): void
	{
		$card = $this->render_card();

		$this->assertStringNotContainsString('rvs-card__suffix', $card);
	}

	private function render_card(): string
	{
		$vehicle = $this->vehicle();
		$atts    = array();
		$dates   = array( 'pickup_location' => '7' );

		ob_start();
		include dirname(__DIR__, 3) . '/templates/partials/rvs-vehicle-card.php';

		return (string) ob_get_clean();
	}

	public function test_missing_price_shows_on_request_not_a_number(): void
	{
		delete_post_meta($this->vehicle_id, '_mhmrentiva_price_per_day');

		$view = RvsCardView::from_vehicle($this->vehicle(array( 'price' => array( 'raw' => 1000 ) )), array());

		$this->assertFalse($view['price']['has_price']);
		$this->assertSame('Price on request', $view['price']['primary_html']);
	}

	public function test_booking_toggle_aliases(): void
	{
		$this->assertFalse(RvsCardView::from_vehicle($this->vehicle(), array( 'show_booking_button' => '0' ))['booking']['show']);
		$this->assertFalse(RvsCardView::from_vehicle($this->vehicle(), array( 'show_book_button' => '0' ))['booking']['show']);
		$this->assertFalse(RvsCardView::from_vehicle($this->vehicle(), array( 'show_booking_btn' => false ))['booking']['show']);
		$this->assertTrue(RvsCardView::from_vehicle($this->vehicle(), array())['booking']['show']);
		$this->assertFalse(RvsCardView::from_vehicle($this->vehicle(), array( 'show_favorite_btn' => '0' ))['favorite']['show']);
		$this->assertFalse(RvsCardView::from_vehicle($this->vehicle(), array( 'show_compare_btn' => '0' ))['compare']['show']);
	}

	public function test_unavailable_vehicle_disables_select(): void
	{
		$view = RvsCardView::from_vehicle($this->vehicle(array( 'availability' => array( 'is_available' => false ) )), array());

		$this->assertFalse($view['available']);
		$this->assertSame('Unavailable', $view['booking']['label']);
		$this->assertSame('javascript:void(0);', $view['booking']['url']);
	}

	public function test_booking_label_from_shortcode_text(): void
	{
		$this->assertSame('Rent now', RvsCardView::from_vehicle($this->vehicle(), array( 'button_text' => 'Rent now' ))['booking']['label']);
		$this->assertSame('Book Now', RvsCardView::from_vehicle($this->vehicle(), array())['booking']['label']);
	}

	public function test_booking_url_forwards_given_dates(): void
	{
		$url = VehicleCardLinks::booking_url($this->vehicle(), array(), array( 'pickup_date' => RentalDates::day(), 'return_date' => RentalDates::day(3) ));

		$this->assertStringContainsString('mhmrentiva_vehicle_id=' . $this->vehicle_id, $url);
		$this->assertStringContainsString('mhmrentiva_pickup_date=' . RentalDates::day(), $url);
		$this->assertStringContainsString('mhmrentiva_return_date=' . RentalDates::day(3), $url);
	}
}
