<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Frontend\Shortcodes;

use MHMRentiva\Admin\Booking\Helpers\SiteTime;
use MHMRentiva\Admin\Booking\Pricing\PriceDisplay;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendar;
use MHMRentiva\Admin\Booking\Pricing\PricingUnavailable;
use MHMRentiva\Admin\Frontend\Shortcodes\Card\RvsCardView;
use MHMRentiva\Admin\Frontend\Shortcodes\SearchResults;
use MHMRentiva\Tests\Support\CanonicalHtml;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use MHMRentiva\Tests\Support\WooCommerceOptionSandbox;
use WP_Ajax_UnitTestCase;

/**
 * A dated search filters and sorts by the figure its cards show: the rental
 * period's total, not the vehicle's base daily price.
 *
 * Three days are searched. The fixture's pricing rule doubles one car, so its
 * daily price (500) is the lowest and its total (3000) the highest.
 *
 * @covers \MHMRentiva\Admin\Frontend\Shortcodes\SearchResults
 */
final class SearchResultsTotalPriceTest extends WP_Ajax_UnitTestCase
{
	use WooCommerceFixtures;
	use WooCommerceOptionSandbox;

	/** @var string */
	protected $_last_response;

	/** @var array<string, int> */
	private array $cars = array();

	public function setUp(): void
	{
		parent::setUp();
		SearchResults::register();
		wp_set_current_user(0);
		add_filter('mhmrentiva_shortcode_html_cache_enabled', '__return_false');
		delete_transient(SearchResults::FILTERS_CACHE_KEY);
		PricingCalendar::reset_request_state();

		$this->cars['seasonal'] = $this->vehicle('Zt Seasonal', '500');
		$this->cars['plain']    = $this->vehicle('Zt Plain', '600');
		$this->cars['mid']      = $this->vehicle('Zt Mid', '800');

		$double = $this->cars['seasonal'];
		add_filter(
			PricingCalendar::RULE_HOOK,
			static function (array $rule, int $vehicle_id) use ($double): array {
				$rule['kind']    = 'multiplier';
				$rule['value']   = $vehicle_id === $double ? 2.0 : 1.0;
				$rule['weekday'] = false;
				return $rule;
			},
			10,
			2
		);
	}

	public function tearDown(): void
	{
		$this->restore_sandboxed_options();
		foreach (array_merge(SearchResults::FILTER_PARAMS, array( 'pickup_time' )) as $key) {
			set_query_var(SearchResults::query_var($key), '');
		}
		set_query_var('page', '');
		remove_all_filters(PricingCalendar::RULE_HOOK);
		remove_all_filters('mhmrentiva_vehicle_query_args');
		PricingCalendar::reset_request_state();
		parent::tearDown();
	}

	private function vehicle(string $title, ?string $price): int
	{
		$id = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_vehicle',
			'post_status' => 'publish',
			'post_title'  => $title,
		));
		if (null !== $price) {
			update_post_meta($id, '_mhmrentiva_price_per_day', $price);
		}
		update_post_meta($id, '_mhmrentiva_vehicle_status', 'active');

		return $id;
	}

	/**
	 * @return array<string, string>
	 */
	private static function dates(): array
	{
		return array(
			'mhmrentiva_pickup_date' => SiteTime::days_ahead(30),
			'mhmrentiva_return_date' => SiteTime::days_ahead(33),
		);
	}

	/**
	 * @param array<string, mixed> $post
	 * @return array<string, mixed>
	 */
	private function search(array $post = array(), bool $dated = true): array
	{
		$_POST = array_merge(
			array(
				'nonce'           => wp_create_nonce('mhmrentiva_search_results'),
				'per_page'        => '12',
				'mhmrentiva_sort' => 'price_asc',
			),
			$dated ? self::dates() : array(),
			$post
		);
		try {
			$this->_handleAjax('mhmrentiva_filter_results');
		} catch (\WPAjaxDieContinueException | \WPAjaxDieStopException $e) {
			unset($e);
		}
		$decoded              = json_decode( (string) $this->_last_response, true);
		$this->_last_response = '';
		$this->assertTrue($decoded['success'] ?? false);

		return $decoded['data'];
	}

	/**
	 * The fixture's titles in the order they appear.
	 *
	 * @return list<string>
	 */
	private static function titles(string $html): array
	{
		preg_match_all('/<h3[^>]*>.*?(Zt [A-Za-z0-9]+).*?<\/h3>/s', $html, $m);

		return $m[1];
	}

	private function page(): string
	{
		return (string) do_shortcode('[rentiva_search_results]');
	}

	private function set_dates(): void
	{
		foreach (self::dates() as $key => $value) {
			set_query_var($key, $value);
		}
	}

	private function booked(int $vehicle_id): void
	{
		$id = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_booking',
			'post_status' => 'publish',
		));
		update_post_meta($id, '_mhmrentiva_vehicle_id', $vehicle_id);
		update_post_meta($id, '_mhmrentiva_status', 'confirmed');
		update_post_meta($id, '_mhmrentiva_start_ts', (int) SiteTime::instant(SiteTime::days_ahead(29), '10:00'));
		update_post_meta($id, '_mhmrentiva_end_ts', (int) SiteTime::instant(SiteTime::days_ahead(34), '10:00'));
	}

	/* Sorting --------------------------------------------------------------- */

	public function test_dated_price_sorts_follow_the_total(): void
	{
		$this->assertSame(array( 'Zt Plain', 'Zt Mid', 'Zt Seasonal' ), self::titles($this->search()['html']));
		$this->assertSame(array( 'Zt Seasonal', 'Zt Mid', 'Zt Plain' ), self::titles($this->search(array( 'mhmrentiva_sort' => 'price_desc' ))['html']));
	}

	public function test_undated_price_sort_stays_on_the_daily_price(): void
	{
		$this->assertSame(array( 'Zt Seasonal', 'Zt Plain', 'Zt Mid' ), self::titles($this->search(array(), false)['html']));
	}

	public function test_a_car_without_a_price_comes_last_both_ways(): void
	{
		$this->vehicle('Zt Free', '0');

		$this->assertSame('Zt Free', self::titles($this->search()['html'])[3]);
		$this->assertSame('Zt Free', self::titles($this->search(array( 'mhmrentiva_sort' => 'price_desc' ))['html'])[3]);
	}

	public function test_equal_totals_keep_the_newest_first_on_every_page(): void
	{
		// All at 1800, like Zt Plain; ids rise, dates are equal or later.
		$this->vehicle('Zt B1', '600');
		$this->vehicle('Zt B2', '600');

		$seen = array();
		foreach (array( '1', '2', '3' ) as $page) {
			$data = $this->search(array( 'per_page' => '2', 'page' => $page ));
			$this->assertSame(array( 5, 3 ), array( $data['meta']['total'], $data['meta']['max_pages'] ));
			$seen = array_merge($seen, self::titles($data['html']));
		}

		$this->assertSame(array( 'Zt B2', 'Zt B1', 'Zt Plain', 'Zt Mid', 'Zt Seasonal' ), $seen);
	}

	public function test_a_page_past_the_last_is_empty_as_before(): void
	{
		$undated = $this->search(array( 'page' => '9' ), false);
		$dated   = $this->search(array( 'page' => '9' ));

		$this->assertSame($undated['meta']['total'], $dated['meta']['total']);
		$this->assertSame($undated['meta']['max_pages'], $dated['meta']['max_pages']);
	}

	/* The limits ------------------------------------------------------------ */

	public function test_limits_compare_the_total_and_include_the_bound(): void
	{
		$this->assertSame(array( 'Zt Plain', 'Zt Mid' ), self::titles($this->search(array( 'mhmrentiva_max_total' => '2400' ))['html']));
		$this->assertSame(array( 'Zt Mid', 'Zt Seasonal' ), self::titles($this->search(array( 'mhmrentiva_min_total' => '2400' ))['html']));

		$both = $this->search(array( 'mhmrentiva_min_total' => '1801', 'mhmrentiva_max_total' => '2999' ));
		$this->assertSame(array( 'Zt Mid' ), self::titles($both['html']));
		$this->assertSame(1, $both['meta']['total']);
		$this->assertSame(2, $both['meta']['active_filters']);
	}

	public function test_a_limit_keeps_the_picked_order(): void
	{
		$data = $this->search(array( 'mhmrentiva_max_total' => '3000', 'mhmrentiva_sort' => 'name_desc' ));

		$this->assertSame(array( 'Zt Seasonal', 'Zt Plain', 'Zt Mid' ), self::titles($data['html']));
	}

	public function test_a_car_without_a_price_is_out_under_a_limit_even_with_a_required_service(): void
	{
		$this->vehicle('Zt Free', '0');
		$addon = self::factory()->post->create(array( 'post_type' => 'mhmrentiva_addon', 'post_status' => 'publish' ));
		update_post_meta($addon, 'mhmrentiva_addon_price', '100');
		update_post_meta($addon, 'mhmrentiva_addon_enabled', '1');
		update_post_meta($addon, 'mhmrentiva_addon_required', '1');
		update_post_meta($addon, '_mhmrentiva_addon_pricing_type', 'per_booking');

		// Zt Plain is 1800 + 100.
		$this->assertSame(array( 'Zt Plain' ), self::titles($this->search(array( 'mhmrentiva_max_total' => '1900' ))['html']));
		$this->assertSame(0, $this->search(array( 'mhmrentiva_max_total' => '1899' ))['meta']['total']);
	}

	public function test_the_compared_total_is_the_one_on_the_card(): void
	{
		update_post_meta($this->cars['plain'], '_mhmrentiva_price_per_day', '333.337');
		$dates  = array(
			'pickup_date' => SiteTime::days_ahead(30),
			'return_date' => SiteTime::days_ahead(33),
		);
		$window = RvsCardView::window($dates);
		$this->assertNotNull($window);

		$card  = RvsCardView::from_vehicle(array( 'id' => $this->cars['plain'] ), array(), $dates);
		$total = RvsCardView::period_totals(array( $this->cars['plain'] ), $window)[ $this->cars['plain'] ];

		$this->assertSame($card['price']['primary_html'], PriceDisplay::for_shop( (float) $total)['html']);
		$this->assertSame(round( (float) $total, 2), $total);
	}

	public function test_the_limit_compares_the_figure_with_tax_when_the_shop_shows_it(): void
	{
		$this->require_woocommerce();
		$this->ensure_booking_product('1');
		$this->sandbox_option('woocommerce_calc_taxes', 'yes');
		$this->sandbox_option('woocommerce_prices_include_tax', 'no');
		$this->sandbox_option('woocommerce_tax_based_on', 'base');
		$this->sandbox_option('woocommerce_default_customer_address', 'base');
		$this->sandbox_option('woocommerce_tax_display_shop', 'incl');
		$rate = (int) \WC_Tax::_insert_tax_rate(array(
			'tax_rate_country'  => '',
			'tax_rate_state'    => '',
			'tax_rate'          => '20.0000',
			'tax_rate_name'     => 'VAT',
			'tax_rate_priority' => 1,
			'tax_rate_compound' => 0,
			'tax_rate_shipping' => 1,
			'tax_rate_order'    => 1,
			'tax_rate_class'    => '',
		));
		try {
			// Zt Plain: 1800 + 20% = 2160.
			$this->assertSame(array( 'Zt Plain' ), self::titles($this->search(array( 'mhmrentiva_max_total' => '2160' ))['html']));
			$this->assertSame(0, $this->search(array( 'mhmrentiva_max_total' => '2159' ))['meta']['total']);
			$this->sandbox_option('woocommerce_tax_display_shop', 'excl');
			$this->assertSame(1, $this->search(array( 'mhmrentiva_max_total' => '1800' ))['meta']['total']);
		} finally {
			\WC_Tax::_delete_tax_rate($rate);
		}
	}

	public function test_a_broken_time_searches_and_shows_the_same_period(): void
	{
		$data = $this->search(array( 'mhmrentiva_pickup_time' => 'abc', 'mhmrentiva_max_total' => '1800' ));

		$this->assertSame(array( 'Zt Plain' ), self::titles($data['html']));
		$this->assertStringContainsString('3 days total', $data['html']);
	}

	public function test_without_dates_a_total_limit_is_no_filter(): void
	{
		$data = $this->search(array( 'mhmrentiva_max_total' => '1' ), false);

		$this->assertSame(3, $data['meta']['total']);
		$this->assertSame(0, $data['meta']['active_filters']);
	}

	public function test_an_old_daily_limit_still_filters_a_dated_search(): void
	{
		$data = $this->search(array( 'mhmrentiva_max_price' => '600' ));

		$this->assertSame(array( 'Zt Plain', 'Zt Seasonal' ), self::titles($data['html']));
		$this->assertSame(1, $data['meta']['active_filters']);
	}

	public function test_the_booked_section_follows_the_limit_before_its_cap(): void
	{
		$this->booked($this->cars['seasonal']);
		$this->booked($this->cars['mid']);

		$data = $this->search(array( 'mhmrentiva_max_total' => '2400' ));

		$this->assertStringContainsString('Zt Mid', $data['booked_html']);
		$this->assertStringNotContainsString('Zt Seasonal', $data['booked_html']);
	}

	/* Extensions, errors ---------------------------------------------------- */

	public function test_an_extension_that_sets_its_own_order_and_page_size_keeps_them(): void
	{
		add_filter('mhmrentiva_vehicle_query_args', static function (array $args): array {
			$args['orderby']        = array( 'title' => 'DESC' );
			$args['posts_per_page'] = 2;
			return $args;
		});

		$data = $this->search(array( 'mhmrentiva_max_total' => '9999' ));

		$this->assertSame(array( 'Zt Seasonal', 'Zt Plain' ), self::titles($data['html']));
		$this->assertSame(array( 3, 2 ), array( $data['meta']['total'], $data['meta']['max_pages'] ));
	}

	public function test_the_page_query_passes_the_posts_filters(): void
	{
		$hidden = $this->cars['mid'];
		$hide   = static fn(array $posts): array => array_values(array_filter($posts, static fn($post): bool => ! $post instanceof \WP_Post || $post->ID !== $hidden));
		add_filter('the_posts', $hide);
		try {
			$html = $this->search()['html'];
		} finally {
			remove_filter('the_posts', $hide);
		}

		$this->assertSame(array( 'Zt Plain', 'Zt Seasonal' ), self::titles($html));
	}

	public function test_an_unreadable_calendar_lists_by_daily_price_and_does_not_filter(): void
	{
		add_filter(PricingCalendar::RULE_HOOK, static function (): array {
			throw new PricingUnavailable('read');
		}, 20);
		$log = ini_set('error_log', '/dev/null');
		try {
			$data = $this->search(array( 'mhmrentiva_max_total' => '1' ));
		} finally {
			ini_set('error_log', (string) $log);
		}

		$this->assertSame(array( 'Zt Seasonal', 'Zt Plain', 'Zt Mid' ), self::titles($data['html']));
	}

	/* The page -------------------------------------------------------------- */

	public function test_the_filter_column_asks_for_the_figure_the_cards_show(): void
	{
		$undated = $this->page();
		$this->assertStringContainsString('>Daily price</legend>', $undated);
		$this->assertStringContainsString('name="mhmrentiva_min_price"', $undated);
		$this->assertStringNotContainsString('mhmrentiva_min_total', $undated);

		$this->set_dates();
		set_query_var('mhmrentiva_max_total', '2400');
		$dated = $this->page();
		$this->assertStringContainsString('>Total price (3 days)</legend>', $dated);
		$this->assertStringNotContainsString('name="mhmrentiva_min_price"', $dated);
		$this->assertMatchesRegularExpression('/name="mhmrentiva_max_total"[^>]*value="2400"/', $dated);
		$this->assertStringContainsString('Total up to ', $dated);
		$this->assertSame(array( 'Zt Plain', 'Zt Mid' ), self::titles($dated));
	}

	public function test_a_dated_page_carries_an_old_daily_limit_the_column_has_no_field_for(): void
	{
		$this->set_dates();
		set_query_var('mhmrentiva_max_price', '600');

		$this->assertMatchesRegularExpression('/<input data-rvs-filter name="mhmrentiva_max_price" type="hidden" value="600">/', CanonicalHtml::of($this->page()));
	}

	public function test_the_undated_page_does_not_send_the_daily_limit_twice(): void
	{
		set_query_var('mhmrentiva_max_price', '600');

		$this->assertSame(1, substr_count($this->page(), ' name="mhmrentiva_max_price"'));
	}
}
