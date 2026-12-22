<?php
/**
 * Pricing calendar benchmark (K3 plan D6). Not PHPUnit; run on the dev site:
 *
 *   wp eval-file wp-content/plugins/mhm-rentiva/tests/manual/pricing-calendar-bench.php
 *
 * Cases (warmed up, median of 5 runs):
 *   1. 365-day RentalPricing::quote(), no hook            -> <= 25 ms
 *   2. same, mhmrentiva_pricing_rule_for_date at prio 20  -> <= 50 ms
 *   3. dated search page render, calendar on vs off       -> delta <= 100 ms
 *
 * Leaves the site as it found it: the calendar option is backed up and put back
 * exactly (or removed when it was absent) in a finally block, and again at
 * shutdown when a fatal error or a timeout skipped it. Nothing is written when
 * the backup could not be read. A killed process (SIGKILL, Ctrl+C) restores
 * nothing. No post is created or changed.
 *
 * @package MHMRentiva
 */

use MHMRentiva\Admin\Booking\Helpers\SiteTime;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendarStore;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendar;
use MHMRentiva\Admin\Booking\Pricing\RentalPricing;
use MHMRentiva\Admin\Frontend\Shortcodes\SearchResults;
use MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper;

if (! defined('ABSPATH')) {
	exit;
}

const BENCH_RUNS = 5;

function bench_median(callable $fn): array
{
	$fn(); // Warm-up.
	$times = array();
	for ($i = 0; $i < BENCH_RUNS; $i++) {
		$t = hrtime(true);
		$fn();
		$times[] = ( hrtime(true) - $t ) / 1e6;
	}
	sort($times);
	return array(
		'median' => $times[ intdiv(BENCH_RUNS, 2) ],
		'runs'   => $times,
	);
}

function bench_calendar(bool $enabled): array
{
	$periods = array();
	for ($m = 1; $m <= 12; $m++) {
		$periods[] = array(
			'id'         => sprintf('p_%08x', $m),
			'kind'       => 'range',
			'name'       => 'Bench ' . $m,
			'start'      => sprintf('%02d-01', $m),
			'end'        => sprintf('%02d-20', $m),
			'multiplier' => 1.0 + ( $m % 5 ) / 10,
		);
	}
	foreach (array( '2027-12-24', '2027-07-01', '2027-04-10', '2027-09-15' ) as $i => $start) {
		$periods[] = array(
			'id'         => sprintf('p_%08x', 100 + $i),
			'kind'       => 'special',
			'name'       => 'Bench special ' . $i,
			'start'      => $start,
			'end'        => gmdate('Y-m-d', strtotime($start . ' +6 days')),
			'multiplier' => 1.5,
		);
	}
	return array(
		'version'         => 1,
		'enabled'         => $enabled,
		'base_multiplier' => 1.0,
		'weekdays'        => array( '1' => 1.0, '2' => 1.0, '3' => 1.0, '4' => 1.0, '5' => 1.0, '6' => 1.2, '7' => 1.2 ),
		'periods'         => $periods,
		'extensions'      => array(),
	);
}

function bench_put(array $calendar): void
{
	global $wpdb;
	$raw = serialize($calendar);
	$cur = PricingCalendarStore::read();
	if ($cur['exists']) {
		$res = PricingCalendarStore::compare_and_swap((string) $cur['raw'], $raw);
	} else {
		$res = PricingCalendarStore::insert($raw);
	}
	if ('ok' !== $res) {
		throw new \RuntimeException('calendar write failed: ' . $res . ' ' . $wpdb->last_error);
	}
	PricingCalendar::reset_request_state();
}

// --- backup ---------------------------------------------------------------
global $wpdb;
// query(), not get_row(): a failed read must not look like "no option", or the
// restore would delete the site's calendar.
// phpcs:ignore
$backup_found = $wpdb->query($wpdb->prepare("SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", PricingCalendarStore::OPTION));
if (false === $backup_found || '' !== (string) $wpdb->last_error) {
	throw new \RuntimeException('backup read failed, nothing written: ' . $wpdb->last_error);
}
$backup_row  = isset($wpdb->last_result[0]) ? get_object_vars($wpdb->last_result[0]) : null;
$flag_before = get_option(PricingCalendarStore::FLAG, null);
$db_version  = get_option('mhmrentiva_db_version');

$vehicles = get_posts(
	array(
		'post_type'      => 'mhmrentiva_vehicle',
		'post_status'    => 'publish',
		'numberposts'    => 50,
		'fields'         => 'ids',
		'orderby'        => 'ID',
		'order'          => 'ASC',
		'no_found_rows'  => true,
	)
);
$vehicle_id = 0;
foreach ($vehicles as $vid) {
	if (VehicleDataHelper::get_price_per_day( (int) $vid) > 0) {
		$vehicle_id = (int) $vid;
		break;
	}
}

echo "dev DB version: {$db_version} | migrated flag: " . var_export($flag_before, true) . " | option present: " . ( $backup_row ? 'yes' : 'no' ) . "\n";
echo 'published vehicles measured: ' . count($vehicles) . " | price vehicle: {$vehicle_id}\n";

$restored = false;
$restore  = static function () use (&$restored, $backup_row, $flag_before): void {
	if ($restored) {
		return;
	}
	global $wpdb;
	// phpcs:disable
	if ($backup_row) {
		$wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s, autoload = %s WHERE option_name = %s", $backup_row['option_value'], $backup_row['autoload'], PricingCalendarStore::OPTION));
	} else {
		$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s", PricingCalendarStore::OPTION));
	}
	wp_cache_delete(PricingCalendarStore::OPTION, 'options');
	wp_cache_delete('alloptions', 'options');
	wp_cache_delete('notoptions', 'options');
	PricingCalendarStore::forget();
	PricingCalendar::reset_request_state();

	$found     = $wpdb->query($wpdb->prepare("SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", PricingCalendarStore::OPTION));
	// phpcs:enable
	$row_after = isset($wpdb->last_result[0]) ? get_object_vars($wpdb->last_result[0]) : null;
	// On a mismatch the shutdown call tries once more.
	$restored = false !== $found && $row_after === $backup_row && get_option(PricingCalendarStore::FLAG, null) === $flag_before;
	echo 'restore check: ' . ( $restored ? 'IDENTICAL to before' : 'MISMATCH' ) . "\n";
};
register_shutdown_function($restore);

$results = array();
try {
	$start = SiteTime::instant('2027-01-01', '10:00');
	$end   = SiteTime::instant('2028-01-01', '10:00');
	if (null === $start || null === $end || $vehicle_id <= 0) {
		throw new \RuntimeException('no vehicle with a price, or bad dates');
	}

	bench_put(bench_calendar(true));

	$q = static function () use ($vehicle_id, $start, $end) {
		return RentalPricing::quote($vehicle_id, $start, $end);
	};
	$days = $q()->days;
	echo "quote days: {$days} | total " . $q()->full_amount . "\n";
	$results['quote365_nohook'] = bench_median($q) + array( 'limit' => 25.0, 'days' => $days );

	$hook = static function (array $rule): array {
		if ('multiplier' === $rule['kind']) {
			$rule['value'] = $rule['value'] * 1.1;
		}
		return $rule;
	};
	add_filter('mhmrentiva_pricing_rule_for_date', $hook, 20);
	$results['quote365_hook'] = bench_median($q) + array( 'limit' => 50.0, 'days' => $days );
	remove_filter('mhmrentiva_pricing_rule_for_date', $hook, 20);

	// Dated search page: render with the HTML cache off, query vars set the way
	// the page reads them.
	add_filter('mhmrentiva_shortcode_html_cache_enabled', '__return_false');
	$set = static function (): void {
		set_query_var('mhmrentiva_pickup_date', '2027-06-10');
		set_query_var('mhmrentiva_return_date', '2027-06-24');
		set_query_var('mhmrentiva_sort', 'price_asc');
	};
	$page = static function () use ($set): string {
		$set();
		return SearchResults::render(array( 'results_per_page' => '50' ));
	};

	bench_put(bench_calendar(false));
	$off  = bench_median($page);
	$html = $page();
	bench_put(bench_calendar(true));
	$on      = bench_median($page);
	$html_on = $page();
	// Visible text only: element ids differ on every render, prices are text.
	if (wp_strip_all_tags($html) === wp_strip_all_tags($html_on)) {
		throw new \RuntimeException('search page is the same with the calendar on and off: the calendar was not measured');
	}

	$results['search_off'] = $off + array( 'limit' => null, 'cards' => preg_match_all('/data-vehicle-id=|class="[^"]*vehicle-card/', $html), 'bytes' => strlen($html) );
	$results['search_on']  = $on + array( 'limit' => 100.0, 'delta' => $on['median'] - $off['median'] );
} finally {
	$restore();
}

foreach ($results as $name => $r) {
	printf(
		"%-16s median %8.2f ms | runs %s%s\n",
		$name,
		$r['median'],
		implode(', ', array_map(static fn($x) => number_format($x, 1), $r['runs'])),
		isset($r['limit']) ? sprintf(' | limit %s ms', $r['limit']) : ''
	);
}
if (isset($results['search_on']['delta'])) {
	printf("search delta on-off: %.2f ms (limit 100) | html bytes: %d | card markers: %d\n", $results['search_on']['delta'], $results['search_off']['bytes'], $results['search_off']['cards']);
}
