<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Availability;

use MHMRentiva\Admin\Booking\Helpers\BookingConflicts;
use MHMRentiva\Admin\Booking\Helpers\NextFreeWindow;
use MHMRentiva\Admin\Booking\Helpers\SiteTime;
use MHMRentiva\Admin\Booking\Helpers\Util;
use MHMRentiva\Admin\Booking\Pricing\PriceDisplay;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendar;
use MHMRentiva\Admin\Booking\Pricing\PricingUnavailable;
use MHMRentiva\Admin\Booking\Pricing\RentalPricing;
use MHMRentiva\Admin\Core\LocationContext;
use MHMRentiva\Admin\Core\Utilities\MetaQueryHelper;
use MHMRentiva\Admin\Frontend\Shortcodes\Card\RvsCardView;
use MHMRentiva\Admin\Payment\Core\Money;
use MHMRentiva\Admin\Vehicle\Deposit\DepositCalculator;
use MHMRentiva\Admin\Vehicle\Helpers\RatingHelper;
use MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper;
use MHMRentiva\Admin\Vehicle\PostType\Vehicle;
use MHMRentiva\Admin\Vehicle\Samples\SampleGate;
use MHMRentiva\Admin\Vehicle\Taxonomies\VehicleCategory;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * Which vehicles are free over a period, and for how much.
 *
 * The answer behind mhmrentiva_get_availability(), where its shape is
 * documented; that shape is a contract with themes. No rule lives here: who is
 * listed, refused, booked and priced comes from the classes the search, the
 * vehicle page and the booking ask, so the numbers cannot disagree with them.
 *
 * Reads only: no cache, no session, no write.
 *
 * @since 6.10.0
 */
final class AvailabilitySummary {

	/** Days are priced one by one, and the period may come from an address bar. */
	private const MAX_DAYS = 366;

	/** Details ask a live check and a second quote per vehicle. */
	private const MAX_DETAILED = 50;

	/**
	 * See mhmrentiva_get_availability().
	 *
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get(array $args): array|\WP_Error
	{
		$window = self::window($args);
		if (is_wp_error($window)) {
			return $window;
		}

		$details = ! empty($args['details']);
		$among   = self::among($args['vehicles'] ?? null);
		if ($details && ( null === $among || array() === $among || count($among) > self::MAX_DETAILED )) {
			return new \WP_Error('details_need_vehicles', 'Details need a list of 1 to ' . self::MAX_DETAILED . ' vehicles.');
		}

		$ids     = self::vehicle_ids($window, $among, (array) ( $args['location'] ?? array() ));
		$refusal = (string) ( Util::pickup_refusal($window['start'])['message'] ?? '' );
		$rows    = self::rows($ids, $window, $refusal);
		$priced  = self::price($rows, $window, $details);
		if ($details) {
			$rows = self::with_facts($rows, $window);
		}

		return array(
			'from'    => $window['from'],
			'to'      => $window['to'],
			'time'    => $window['time'],
			'days'    => $window['days'],
			'refusal' => $refusal,
		) + self::tally($rows) + array(
			'priced'     => $priced,
			'categories' => self::categories($rows),
			'locations'  => self::locations($rows),
			'vehicles'   => $rows,
		);
	}

	/**
	 * The period, read as the search reads it.
	 *
	 * @param array<string, mixed> $args
	 * @return array{from: string, to: string, time: string, start: int, end: int, days: int}|\WP_Error
	 */
	private static function window(array $args): array|\WP_Error
	{
		$from    = $args['from'] ?? '';
		$to      = $args['to'] ?? '';
		$time    = $args['time'] ?? '';
		$invalid = new \WP_Error('invalid_dates', __('Invalid date selection. Please check your pickup and return dates.', 'mhm-rentiva'));
		if (! is_string($from) || ! is_string($to) || ! is_string($time)) {
			return $invalid;
		}

		if ('' === $time) {
			$time = (string) apply_filters('mhmrentiva_default_pickup_time', '10:00');
			$time = self::is_clock_time($time) ? $time : '10:00';
		}

		$start = self::is_clock_time($time) ? SiteTime::instant($from, $time) : null;
		$end   = self::is_clock_time($time) ? SiteTime::instant($to, $time) : null;
		if (null === $start || null === $end || $end <= $start) {
			return $invalid;
		}

		$days = Util::rental_days($start, $end);
		if ($days > self::MAX_DAYS) {
			return new \WP_Error('too_long', $invalid->get_error_message());
		}

		return array(
			'from'  => $from,
			'to'    => $to,
			'time'  => $time,
			'start' => $start,
			'end'   => $end,
			'days'  => $days,
		);
	}

	private static function is_clock_time(string $time): bool
	{
		return 1 === preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time);
	}

	/**
	 * The requested vehicles; null when none were named. A list that names no
	 * vehicle stays an empty list, it does not turn into "all".
	 *
	 * @param mixed $raw
	 * @return list<int>|null
	 */
	private static function among($raw): ?array
	{
		if (null === $raw || '' === $raw || array() === $raw) {
			return null;
		}

		$ids = array_map('intval', array_filter( (array) $raw, 'is_scalar'));

		return array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
	}

	/**
	 * The vehicles a visitor can rent, newest first.
	 *
	 * @param array{from: string, to: string, time: string, start: int, end: int, days: int} $window
	 * @param list<int>|null                                                                $among
	 * @param array<int|string, mixed>                                                      $location
	 * @return list<int>
	 */
	private static function vehicle_ids(array $window, ?array $among, array $location): array
	{
		if (array() === $among) {
			return array();
		}

		$args = array(
			'meta_query'       => array( MetaQueryHelper::get_active_vehicle_meta_query() ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Answered by prefilter_service_clause() below before the query runs.
			'no_found_rows'    => true,
			'suppress_filters' => false, // A language plugin keeps the list to one language.
		);
		if (null !== $among) {
			$args['post__in'] = $among;
		}
		$fixed = array(
			'post_type'      => Vehicle::POST_TYPE,
			'post_status'    => 'publish',
			'has_password'   => false,
			'fields'         => 'ids',
			'posts_per_page' => -1,
			'orderby'        => array(
				'date' => 'DESC',
				'ID'   => 'DESC',
			),
		);
		$args  = VehicleDataHelper::restrict_query_to_service($fixed + $args, 'rental');

		/** This filter is documented in src/Admin/Frontend/Shortcodes/SearchResults.php */
		$args = (array) apply_filters(
			'mhmrentiva_vehicle_query_args',
			$args,
			'availability',
			array(
				'pickup_date' => $window['from'],
				'return_date' => $window['to'],
				'pickup_time' => $window['time'],
			),
			array()
		);

		// The filter narrows the list; it cannot open it.
		$ids = array_map('intval', get_posts(VehicleDataHelper::prefilter_service_clause($fixed + $args)));
		if (null !== $among) {
			$ids = array_intersect($ids, $among);
		}

		_prime_post_caches($ids, true, true);
		LocationContext::prime_vehicles(array_values($ids));

		$points = LocationContext::effective_selected($location);

		return array_values(
			array_filter(
				$ids,
				// The query asks the listing's status; the booking also asks the vehicle's own.
				static fn(int $id): bool => Util::is_vehicle_available($id)
					&& VehicleDataHelper::allows_service($id, 'rental')
					&& ( array() === $points || in_array(self::location_id($id), $points, true) )
			)
		);
	}

	private static function location_id(int $vehicle_id): int
	{
		return (int) ( LocationContext::for_vehicle($vehicle_id)->id ?? 0 );
	}

	/**
	 * One row per vehicle, without amounts. A refusal comes before "booked".
	 *
	 * @param list<int>                                                                      $ids
	 * @param array{from: string, to: string, time: string, start: int, end: int, days: int} $window
	 * @param string                                                                         $refusal Why the period itself is refused, or ''.
	 * @return list<array<string, mixed>>
	 */
	private static function rows(array $ids, array $window, string $refusal): array
	{
		$booked = '' === $refusal ? array_flip(BookingConflicts::booked_vehicle_ids($window['start'], $window['end'], $ids)) : array();

		$rows = array();
		foreach ($ids as $id) {
			$why   = '' !== $refusal ? $refusal : self::refusal($id, $window['start'], $window['end']);
			$terms = get_the_terms($id, VehicleCategory::TAXONOMY);

			$rows[] = array(
				'id'         => $id,
				'state'      => '' !== $why ? 'refused' : ( isset($booked[ $id ]) ? 'booked' : 'free' ),
				'refusal'    => $why,
				'total'      => null,
				'categories' => is_array($terms) ? array_values(array_map('intval', wp_list_pluck($terms, 'term_id'))) : array(),
				'location'   => self::location_id($id),
			);
		}

		return $rows;
	}

	/**
	 * Why the booking form would refuse this vehicle for the period, or ''.
	 */
	private static function refusal(int $vehicle_id, int $start, int $end): string
	{
		if (SampleGate::refuses($vehicle_id)) {
			return SampleGate::message();
		}
		$valid = Util::validate_rental_duration($start, $end, $vehicle_id, array( 'path' => 'form' ));

		return is_wp_error($valid) ? $valid->get_error_message() : '';
	}

	/**
	 * Fills in the amounts, as the vehicle card shows them: required services
	 * included, in the shop's tax display. An unreadable pricing calendar leaves
	 * every amount null, not the ones after it.
	 *
	 * @param list<array<string, mixed>>                                                     $rows
	 * @param array{from: string, to: string, time: string, start: int, end: int, days: int} $window
	 * @return bool Whether the pricing calendar could be read.
	 */
	private static function price(array &$rows, array $window, bool $details): bool
	{
		$none    = $details ? array(
			'daily'     => null,
			'deposit'   => null,
			'remaining' => null,
		) : array();
		$amounts = array();
		$priced  = true;

		try {
			PricingCalendar::current();
			$addons = array() === $rows ? array() : RvsCardView::required_addon_ids();
			foreach ($rows as $row) {
				$amounts[] = self::amounts($row, $window, $addons, $details) + $none;
			}
		} catch (PricingUnavailable $e) {
			$e->report('availability_summary');
			$priced  = false;
			$amounts = array_fill(0, count($rows), $none);
		}

		foreach ($rows as $i => $row) {
			$rows[ $i ] = array_merge($row, $amounts[ $i ]);
		}

		return $priced;
	}

	/**
	 * @param array<string, mixed>                                                           $row
	 * @param array{from: string, to: string, time: string, start: int, end: int, days: int} $window
	 * @param list<int>                                                                      $addons Required services.
	 * @return array<string, float|null>
	 * @throws PricingUnavailable When the pricing calendar cannot be read.
	 */
	private static function amounts(array $row, array $window, array $addons, bool $details): array
	{
		$id = (int) $row['id'];
		// Without its own price a vehicle would show the required services as its total.
		if (VehicleDataHelper::get_price_per_day($id) <= 0) {
			return array();
		}

		$amounts = array();
		if ($details) {
			$amounts['daily'] = self::shown(RentalPricing::quote_for_days($id, 1, 0)->rental_amount);
		}
		if ('free' !== $row['state']) {
			return $amounts;
		}

		$amounts['total'] = self::shown(RentalPricing::quote($id, $window['start'], $window['end'], $addons)->full_amount);
		if ($details) {
			$split = DepositCalculator::calculate_booking_deposit($id, $window['days'], 'deposit', $addons, $window['start']);
			if ('deposit' === ( $split['payment_type'] ?? '' ) && $split['deposit_amount'] > 0 && $split['remaining_amount'] > 0) {
				$amounts['deposit']   = self::shown( (float) $split['deposit_amount']);
				$amounts['remaining'] = round($amounts['total'] - $amounts['deposit'], Money::decimals());
			}
		}

		return $amounts;
	}

	private static function shown(float $amount): float
	{
		return (float) PriceDisplay::for_shop($amount)['amount'];
	}

	/**
	 * What `details` adds beside the amounts.
	 *
	 * @param list<array<string, mixed>>                                                     $rows
	 * @param array{from: string, to: string, time: string, start: int, end: int, days: int} $window
	 * @return list<array<string, mixed>>
	 */
	private static function with_facts(array $rows, array $window): array
	{
		$booked = array_column(array_filter($rows, static fn(array $row): bool => 'booked' === $row['state']), 'id');
		$starts = NextFreeWindow::earliest($booked, $window['start'], $window['end']);

		foreach ($rows as $i => $row) {
			$id     = (int) $row['id'];
			$rating = RatingHelper::get_rating($id);

			$rows[ $i ] = array_merge(
				$row,
				array(
					'next'         => isset($starts[ $id ]) ? self::next($id, $starts[ $id ], $window['days']) : null,
					'seats'        => VehicleDataHelper::get_seats($id),
					'transmission' => VehicleDataHelper::get_transmission_label( (string) get_post_meta($id, '_mhmrentiva_transmission', true)),
					'fuel'         => VehicleDataHelper::get_fuel_type_label( (string) get_post_meta($id, '_mhmrentiva_fuel_type', true)),
					'rating'       => (float) $rating['average'],
					'reviews'      => (int) $rating['count'],
				)
			);
		}

		return $rows;
	}

	/**
	 * The free period starting at $start. The scan looks at bookings only: a
	 * period the pickup and length rules refuse is not one to send a visitor to.
	 *
	 * @return array{from: string, to: string, time: string}|null
	 */
	private static function next(int $vehicle_id, int $start, int $days): ?array
	{
		$window = NextFreeWindow::window($start, $days);
		$fields = NextFreeWindow::fields($start, $days);
		if (null === $window || null === $fields || null !== Util::pickup_refusal($window[0]) || '' !== self::refusal($vehicle_id, $window[0], $window[1])) {
			return null;
		}

		return array(
			'from' => $fields['pickup_date'],
			'to'   => $fields['return_date'],
			'time' => $fields['pickup_time'],
		);
	}

	/**
	 * @param list<array<string, mixed>> $rows
	 * @return array{vehicle_count: int, free_count: int, lowest_total: float|null}
	 */
	private static function tally(array $rows): array
	{
		$free   = array_filter($rows, static fn(array $row): bool => 'free' === $row['state']);
		$totals = array_filter(array_column($free, 'total'), 'is_float');

		return array(
			'vehicle_count' => count($rows),
			'free_count'    => count($free),
			'lowest_total'  => array() === $totals ? null : min($totals),
		);
	}

	/**
	 * @param list<array<string, mixed>> $rows
	 * @return array<int, array{name: string, vehicle_count: int, free_count: int, lowest_total: float|null}>
	 */
	private static function categories(array $rows): array
	{
		$groups = array();
		foreach ($rows as $row) {
			foreach ($row['categories'] as $term_id) {
				$groups[ $term_id ][] = $row;
			}
		}

		$categories = array();
		foreach ($groups as $term_id => $members) {
			$term                   = get_term($term_id, VehicleCategory::TAXONOMY);
			$categories[ $term_id ] = array( 'name' => $term instanceof \WP_Term ? html_entity_decode($term->name, ENT_QUOTES, 'UTF-8') : '' ) + self::tally($members);
		}

		return $categories;
	}

	/**
	 * The pickup points that have a listed vehicle, in the site's order.
	 *
	 * @param list<array<string, mixed>> $rows
	 * @return array<int, array{name: string, city: string, vehicle_count: int, free_count: int, lowest_total: float|null}>
	 */
	private static function locations(array $rows): array
	{
		$locations = array();
		foreach (LocationContext::rental_locations() as $point) {
			$members = array_values(array_filter($rows, static fn(array $row): bool => $point->id === $row['location']));
			if (array() !== $members) {
				$locations[ $point->id ] = array(
					'name' => html_entity_decode($point->name, ENT_QUOTES, 'UTF-8'),
					'city' => html_entity_decode($point->city, ENT_QUOTES, 'UTF-8'),
				) + self::tally($members);
			}
		}

		return $locations;
	}
}
