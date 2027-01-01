<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Frontend\Shortcodes\Card;

use MHMRentiva\Admin\Addons\AddonManager;
use MHMRentiva\Admin\Booking\Helpers\NextFreeWindow;
use MHMRentiva\Admin\Booking\Helpers\Util;
use MHMRentiva\Admin\Core\LocationContext;
use MHMRentiva\Admin\Booking\Pricing\PriceDisplay;
use MHMRentiva\Admin\Booking\Pricing\RentalPricing;
use MHMRentiva\Admin\Core\CurrencyHelper;
use MHMRentiva\Admin\Frontend\Shortcodes\SearchResults;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\PickupWords;
use MHMRentiva\Admin\Payment\Remaining\RemainingFreeze;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use MHMRentiva\Admin\Vehicle\Deposit\DepositCalculator;
use MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper;
use MHMRentiva\Admin\Vehicle\Helpers\VehicleFeatureHelper;
use MHMRentiva\Admin\Vehicle\Samples\SampleGate;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * What the front-end standard's vehicle card shows, as plain data.
 *
 * The template (templates/partials/rvs-vehicle-card.php) only prints this. Every number is
 * the one the booking charges: with a date range the period total comes from
 * RentalPricing (required add-ons included), shown through WooCommerce's
 * shop display (PriceDisplay::for_shop()).
 */
final class RvsCardView {

	/**
	 * The specs line, in order: detail key => meta key.
	 */
	private const SPEC_META = array(
		'seats'        => '_mhmrentiva_seats',
		'transmission' => '_mhmrentiva_transmission',
		'fuel_type'    => '_mhmrentiva_fuel_type',
	);

	/**
	 * @param array<string, mixed>  $vehicle Card data (VehiclesList::get_vehicle_data_for_shortcode() shape).
	 * @param array<string, mixed>  $atts    Shortcode attributes, canonical names or their aliases.
	 * @param array<string, string> $dates   Search context (logical keys); empty = read the request.
	 * @param array<string, mixed>  $extra   Search sections only, each drawn only when given:
	 *                                       `where` (string, the car's pickup point) or
	 *                                       `booked` ({earliest: ?int, days: int}, a car booked on the dates).
	 * @return array<string, mixed>
	 */
	public static function from_vehicle(array $vehicle, array $atts, array $dates = array(), array $extra = array()): array
	{
		$vehicle_id = (int) ( $vehicle['id'] ?? 0 );
		$available  = (bool) ( $vehicle['availability']['is_available'] ?? true );
		$on         = static fn (string $key, string ...$aliases): bool => self::toggle($atts, $key, $aliases);

		$rating_count = (int) ( $vehicle['rating']['count'] ?? 0 );
		$rating_avg   = (float) ( $vehicle['rating']['average'] ?? 0 );

		$dates = self::dates($dates);

		// The booking link carries the car's own pickup point, never the one
		// searched for: a car shown from another point of the city is
		// picked up there. '' = no point (Lite alone): the link's own fallback.
		$point      = $vehicle_id > 0 ? LocationContext::for_vehicle($vehicle_id) : null;
		$link_dates = array_merge($dates, array( 'pickup_location' => null !== $point ? (string) $point->id : '' ));

		$booked = isset($extra['booked']) && is_array($extra['booked']) ? self::booked($vehicle_id, $extra['booked']) : null;
		$price  = self::price($vehicle_id, $dates);
		$page   = self::page_url( (string) ( $vehicle['permalink'] ?? '' ), $dates);
		// "Price on request": the booking form cannot take it, so the button
		// opens the car's page, which says to get in touch.
		$on_request = $available && $vehicle_id > 0 && VehicleDataHelper::is_price_on_request($vehicle_id);

		return array(
			'id'          => $vehicle_id,
			'title'       => (string) ( $vehicle['title'] ?? '' ),
			'permalink'   => $page,
			'image'       => array(
				'id'   => (int) ( $vehicle['image']['id'] ?? 0 ),
				'url'  => (string) ( $vehicle['image']['url'] ?? '' ),
				'alt'  => (string) ( $vehicle['image']['alt'] ?? ( $vehicle['title'] ?? '' ) ),
				// The shortcode's image_size (a registered size name).
				'size' => self::image_size($atts),
			),
			'category'    => self::category_name($vehicle),
			'brand'       => self::toggle($atts, 'show_brand', array()) ? self::term_name($vehicle, 'brand') : '',
			'rating'      => array(
				'is_new'     => $rating_count <= 0,
				'average'    => $rating_avg,
				'count'      => $rating_count,
				'label'      => $rating_count > 0
					/* translators: %s: average rating, e.g. 4.8. */
					? sprintf(__('★ %s', 'mhm-rentiva'), number_format_i18n($rating_avg, 1))
					: __('New', 'mhm-rentiva'),
				// The review count is the card's show_rating_count setting (default off).
				'show_count' => $rating_count > 0 && self::toggle($atts, 'show_rating_count', array(), false),
			),
			'description' => self::toggle($atts, 'show_description', array(), false) ? (string) ( $vehicle['excerpt'] ?? '' ) : '',
			'specs'       => self::specs($vehicle_id, (array) ( $vehicle['features'] ?? array() ), (int) ( $atts['max_features'] ?? 0 )),
			'terms'       => self::terms($vehicle_id, $dates),
			'price'       => $price,
			'available'   => $available,
			// The status badge is its own setting (show_availability_status, default
			// off); `show_availability` is not read, as on the old card.
			'status'      => self::toggle($atts, 'show_availability_status', array(), false)
				? (string) ( $vehicle['availability']['text'] ?? ( $available ? __('Available', 'mhm-rentiva') : __('Out of Order', 'mhm-rentiva') ) )
				: '',
			'booking'     => array(
				// A transfer-only vehicle is not offered for rental (favourites can
				// hold one), nor a sample to a visitor: no rental booking button, as on the old card.
				'show'     => $on('show_booking_button', 'show_book_button', 'show_booking_btn')
					&& ( $vehicle_id <= 0 || ( VehicleDataHelper::allows_service($vehicle_id, 'rental') && ! SampleGate::refuses($vehicle_id) ) ),
				'url'      => $on_request ? $page : VehicleCardLinks::booking_url($vehicle, $atts, $link_dates),
				'label'    => $on_request ? self::details_label() : ( $available ? self::booking_label($atts) : __('Unavailable', 'mhm-rentiva') ),
				'details'  => $on_request,
				// No price (calendar unreadable): no booking from this card.
				'disabled' => ! empty($price['unavailable']),
			),
			'favorite'    => array(
				'show'   => $on('show_favorite_button', 'show_favorite_btn', 'show_favorite'),
				'active' => self::is_favorite($vehicle, $vehicle_id),
			),
			'compare'     => array(
				'show'   => $on('show_compare_button', 'show_compare_btn'),
				'active' => self::is_compared($vehicle, $vehicle_id),
			),
			'show'        => array(
				'image'    => $on('show_image', 'show_images'),
				'title'    => $on('show_title'),
				'rating'   => $on('show_rating'),
				'specs'    => $on('show_specs', 'show_features'),
				'price'    => $on('show_price'),
				'category' => $on('show_category'),
			),
			// The search sections' additions; '' / false on every other list.
			'where'       => is_string($extra['where'] ?? null) ? trim($extra['where']) : '',
			'booked'      => null !== $booked,
			'booked_note' => null !== $booked ? $booked['note'] : '',
			'booked_url'  => null !== $booked ? $booked['url'] : '',
		);
	}

	/**
	 * A booked car's "Earliest free: …" and the vehicle page link for that
	 * window; both '' when no free window was found within the horizon.
	 *
	 * The window has the vehicle page's shape (NextFreeWindow::fields), so
	 * the page opens on exactly the window the note names. No pickup point
	 * travels: the vehicle page takes the car's own.
	 *
	 * @param array<string, mixed> $booked {earliest: ?int, days: int}.
	 * @return array{note: string, url: string}
	 */
	private static function booked(int $vehicle_id, array $booked): array
	{
		$earliest = isset($booked['earliest']) && is_int($booked['earliest']) ? $booked['earliest'] : null;
		$window   = null !== $earliest ? NextFreeWindow::fields($earliest, max(1, (int) ( $booked['days'] ?? 1 ))) : null;
		if (null === $earliest || null === $window) {
			return array(
				'note' => '',
				'url'  => '',
			);
		}

		return array(
			/* translators: %s: date and time the car is next free, in the site's formats. */
			'note' => sprintf(__('Earliest free: %s', 'mhm-rentiva'), wp_date(get_option('date_format') . ' ' . get_option('time_format'), $earliest)),
			'url'  => VehicleCardLinks::details_url($vehicle_id, $window),
		);
	}

	/**
	 * The vehicle page on the searched dates, so the car the visitor opens is
	 * priced for the days they asked about. Without a window that can be booked
	 * it is the page as it is. No pickup point travels: see booked().
	 *
	 * @param array<string, string> $dates Search context, unbookable dates emptied (dates()).
	 */
	private static function page_url(string $permalink, array $dates): string
	{
		if (null === self::window($dates)) {
			return $permalink;
		}

		return VehicleCardLinks::with_window($permalink, array_diff_key($dates, array( 'pickup_location' => '' )));
	}

	/**
	 * A toggle read under its canonical name, then its aliases; $default when absent.
	 *
	 * @param array<string, mixed> $atts
	 * @param list<string>         $aliases
	 */
	private static function toggle(array $atts, string $key, array $aliases, bool $default = true): bool
	{
		foreach (array_merge(array( $key ), $aliases) as $name) {
			if (array_key_exists($name, $atts)) {
				$value = $atts[ $name ];
				if (is_bool($value)) {
					return $value;
				}
				return ! in_array(strtolower(trim( (string) $value )), array( '0', 'false', 'no', 'off', '' ), true);
			}
		}

		return $default;
	}

	/**
	 * Favourite state, as the old card base decides it: a sample card in the
	 * favourites preview (`preview_neutral`) shows the state that page always
	 * shows -- favourite -- without revealing the editor's own list; otherwise
	 * the signed-in user's favourites.
	 *
	 * @param array<string, mixed> $vehicle
	 */
	private static function is_favorite(array $vehicle, int $vehicle_id): bool
	{
		if (! empty($vehicle['preview_neutral'])) {
			return true;
		}
		$user_id = get_current_user_id();
		if ($user_id > 0 && $vehicle_id > 0 && class_exists(\MHMRentiva\Admin\Services\FavoritesService::class)) {
			return \MHMRentiva\Admin\Services\FavoritesService::is_favorite($user_id, $vehicle_id);
		}

		return (bool) ( $vehicle['is_favorite'] ?? false );
	}

	/**
	 * Compare state; never the editor's own list on a preview sample card.
	 *
	 * @param array<string, mixed> $vehicle
	 */
	private static function is_compared(array $vehicle, int $vehicle_id): bool
	{
		if (! empty($vehicle['preview_neutral']) || $vehicle_id <= 0 || ! class_exists(\MHMRentiva\Admin\Services\CompareService::class)) {
			return false;
		}

		return \MHMRentiva\Admin\Services\CompareService::is_in_compare($vehicle_id);
	}

	/**
	 * The search context: the given keys, else the request's whitelisted query vars.
	 *
	 * Dates that cannot be booked (the pickup has passed or is not offered, or
	 * the return is not after it) come back empty: a card on them is the
	 * undated card, with the daily price and a link that carries no dates. The
	 * search says beside the list what is wrong with the dates
	 * (SearchResults::date_problem()).
	 *
	 * @param array<string, string> $dates
	 * @return array<string, string>
	 */
	public static function dates(array $dates): array
	{
		if (array() !== $dates) {
			return self::bookable($dates);
		}

		$out = array();
		foreach (VehicleCardLinks::FORWARD_KEYS as $key) {
			$value = get_query_var(SearchResults::query_var($key), '');
			// A list (pickup_location[]) is not one value: it read "Array" here.
			if (is_scalar($value) && '' !== $value) {
				$out[ $key ] = sanitize_text_field(wp_unslash( (string) $value ));
			}
		}

		return self::bookable($out);
	}

	/**
	 * The context without dates nobody can book. Emptied, not removed: a
	 * missing key makes the booking link read the request again
	 * (VehicleCardLinks::booking_url()).
	 *
	 * @param array<string, string> $dates
	 * @return array<string, string>
	 */
	private static function bookable(array $dates): array
	{
		if ('' !== SearchResults::date_problem($dates)) {
			$dates['pickup_date'] = '';
			$dates['return_date'] = '';
		}

		return $dates;
	}

	/**
	 * @param array<string, mixed> $vehicle
	 */
	private static function category_name(array $vehicle): string
	{
		return self::term_name($vehicle, 'category');
	}

	/**
	 * The card data's `category` / `brand`: a name, or a term array.
	 *
	 * @param array<string, mixed> $vehicle
	 */
	private static function term_name(array $vehicle, string $key): string
	{
		$raw = $vehicle[ $key ] ?? ( $vehicle[ $key . '_name' ] ?? '' );

		return is_array($raw) ? (string) ( $raw['name'] ?? ( $raw['slug'] ?? '' ) ) : (string) $raw;
	}

	/**
	 * @param array<string, mixed> $atts
	 */
	private static function image_size(array $atts): string
	{
		$size = isset($atts['image_size']) && is_string($atts['image_size']) ? sanitize_key($atts['image_size']) : '';

		return '' !== $size ? $size : 'medium_large';
	}

	/**
	 * "5 People · Automatic · Hybrid", straight from the vehicle's meta; a
	 * vehicle without that meta falls back to its first three prepared
	 * features (the card data's `features`). $max (the shortcode's
	 * max_features) caps the parts; 0 = no cap.
	 *
	 * Public: the booking form's alternative-vehicle cards show the same line.
	 *
	 * @param array<int, array<string, mixed>> $features
	 */
	public static function specs(int $vehicle_id, array $features = array(), int $max = 0): string
	{
		$parts = self::specs_from_meta($vehicle_id);
		if (array() === $parts) {
			foreach (array_slice($features, 0, 3) as $feature) {
				$text = trim(wp_strip_all_tags( (string) ( $feature['text'] ?? '' ) ));
				if ('' !== $text) {
					$parts[] = $text;
				}
			}
		}

		if ($max > 0) {
			$parts = array_slice($parts, 0, $max);
		}

		return implode(' · ', $parts);
	}

	/**
	 * @return list<string>
	 */
	private static function specs_from_meta(int $vehicle_id): array
	{
		$parts = array();
		foreach (self::SPEC_META as $key => $meta) {
			$raw = get_post_meta($vehicle_id, $meta, true);
			if ('' === $raw || null === $raw) {
				continue;
			}
			$formatted = VehicleFeatureHelper::format_detail_value($key, $raw);
			if (null !== $formatted && '' !== (string) $formatted['text']) {
				$parts[] = (string) $formatted['text'];
			}
		}

		return $parts;
	}

	/**
	 * "Deposit 10% · Free cancellation up to 24 hours before pickup": the
	 * deposit this vehicle charges and the site's cancellation window.
	 *
	 * On a pickup too near to pay a remainder that is collected online,
	 * checkout takes the whole total, and the card says so. A vehicle that is
	 * paid for at pickup says that instead. One whose price is on request is
	 * not booked here, so it promises neither.
	 *
	 * @param array<string, string> $dates Search context.
	 */
	private static function terms(int $vehicle_id, array $dates): string
	{
		$rate   = DepositCalculator::resolve_rate($vehicle_id);
		$window = $rate > 0 ? self::window($dates) : null;
		if (null !== $window && ! RemainingFreeze::deposit_allowed($vehicle_id, $window[0])) {
			$rate = 0.0;
		}
		$hours = (int) SettingsCore::get('mhmrentiva_booking_cancellation_deadline_hours', 24);

		$parts = array();
		$sold  = ! VehicleDataHelper::is_price_on_request($vehicle_id);
		if ($sold) {
			$parts[] = PayAtPickup::applies_to_vehicle($vehicle_id) ? PickupWords::method(PickupWords::RENTAL) : ( $rate > 0
				/* translators: %s: deposit percentage as written in the site's language, e.g. "10%" or "%10". */
				? sprintf(__('Deposit %s', 'mhm-rentiva'), CurrencyHelper::format_percentage($rate))
				: __('Full payment', 'mhm-rentiva') );
		}
		if ($sold && $hours > 0) {
			/* translators: %d: number of hours before pickup. */
			$parts[] = sprintf(_n('Free cancellation up to %d hour before pickup', 'Free cancellation up to %d hours before pickup', $hours, 'mhm-rentiva'), $hours);
		}
		// The vehicle's daily km limit, when it has one.
		$km = VehicleFeatureHelper::format_detail_value('daily_km_limit', get_post_meta($vehicle_id, \MHMRentiva\Admin\Core\MetaKeys::DAILY_KM_LIMIT, true));
		if (null !== $km) {
			$parts[] = $km['text'];
		}

		return implode(' · ', $parts);
	}

	/**
	 * Period total with a date range, daily price without; nothing invented
	 * for a vehicle without a price, nor when the pricing calendar cannot be
	 * read (`unavailable`: the customer message instead, spec §2).
	 *
	 * @param array<string, string> $dates
	 * `daily_amount` is the day's figure as a number, before formatting (0
	 * without a price): a theme's own card need not ask for the price again.
	 *
	 * @return array{has_price: bool, is_total: bool, primary_html: string, suffix: string, secondary: string, required_note: string, days: int, unavailable: bool, daily_amount: float}
	 */
	private static function price(int $vehicle_id, array $dates): array
	{
		$daily = VehicleDataHelper::get_price_per_day($vehicle_id);
		if ($daily <= 0) {
			return array(
				'has_price'     => false,
				'is_total'      => false,
				'primary_html'  => esc_html__('Price on request', 'mhm-rentiva'),
				'suffix'        => '',
				'secondary'     => '',
				'required_note' => '',
				'days'          => 0,
				'unavailable'   => false,
				'daily_amount'  => 0.0,
			);
		}

		try {
			return self::quoted_price($vehicle_id, $dates);
		} catch (\MHMRentiva\Admin\Booking\Pricing\PricingUnavailable $e) {
			$e->report('vehicle_card', array( 'vehicle_id' => $vehicle_id ));
			return array(
				'has_price'     => false,
				'is_total'      => false,
				'primary_html'  => esc_html(\MHMRentiva\Admin\Booking\Pricing\PricingUnavailable::customer_message()),
				'suffix'        => '',
				'secondary'     => '',
				'required_note' => '',
				'days'          => 0,
				'unavailable'   => true,
				'daily_amount'  => 0.0,
			);
		}
	}

	/**
	 * The price() of a vehicle with a daily price.
	 *
	 * @param array<string, string> $dates
	 * @return array{has_price: bool, is_total: bool, primary_html: string, suffix: string, secondary: string, required_note: string, days: int, unavailable: bool, daily_amount: float}
	 * @throws \MHMRentiva\Admin\Booking\Pricing\PricingUnavailable When the pricing calendar cannot be read.
	 */
	private static function quoted_price(int $vehicle_id, array $dates): array
	{
		$daily = PriceDisplay::for_shop(RentalPricing::quote_for_days($vehicle_id, 1, 0)->rental_amount);

		$window = self::window($dates);
		if (null !== $window) {
			$required = self::required_addons();
			$quote    = RentalPricing::quote($vehicle_id, $window[0], $window[1], array_keys($required));
			$total    = PriceDisplay::for_shop($quote->full_amount);
			// The day rate beside a dated total comes from the same quote: the
			// period's rental divided by its days, so a season or weekend
			// multiplier shows in both figures. The undated base price read
			// "1 day total 1,755 · 1,950/day" in a discounted season.
			$daily = PriceDisplay::for_shop($quote->rental_amount / max(1, $quote->days));

			return array(
				'has_price'     => true,
				'is_total'      => true,
				'primary_html'  => $total['html'],
				'suffix'        => $total['suffix'],
				/* translators: 1: number of days, 2: formatted daily price. */
				'secondary'     => sprintf(_n('%1$d day total · %2$s/day', '%1$d days total · %2$s/day', $quote->days, 'mhm-rentiva'), $quote->days, wp_strip_all_tags($daily['html'])),
				'required_note' => self::required_note($required, $quote->addon_total),
				'days'          => $quote->days,
				'unavailable'   => false,
				'daily_amount'  => (float) $daily['amount'],
			);
		}

		return array(
			'has_price'     => true,
			'is_total'      => false,
			'primary_html'  => $daily['html'],
			'suffix'        => $daily['suffix'],
			'secondary'     => __('per day', 'mhm-rentiva'),
			'required_note' => '',
			'days'          => 0,
			'unavailable'   => false,
			'daily_amount'  => (float) $daily['amount'],
		);
	}

	/**
	 * Start/end timestamps from the search context, normalised as the booking
	 * form does (return time = pickup time), or null without a full range.
	 *
	 * @param array<string, string> $dates
	 * @return array{0: int, 1: int}|null
	 */
	public static function window(array $dates): ?array
	{
		$pickup = (string) ( $dates['pickup_date'] ?? '' );
		$return = (string) ( $dates['return_date'] ?? '' );
		if ('' === $pickup || '' === $return) {
			return null;
		}
		// The return is at the pickup's time, defaulted or not (the search's rule).
		$time   = SearchResults::window_time($pickup, (string) ( $dates['pickup_time'] ?? '' ));
		$parsed = Util::parse_datetimes($pickup, $time, $return, $time);

		return is_wp_error($parsed) ? null : array( (int) $parsed['start_ts'], (int) $parsed['end_ts'] );
	}

	/**
	 * The big figure of each vehicle's dated card, as a number rounded the way
	 * it is printed; null for a vehicle without a price ("Price on request").
	 * The search filters and sorts by it.
	 *
	 * @param list<int>             $vehicle_ids
	 * @param array{0: int, 1: int} $window Start/end timestamps.
	 * @return array<int, float|null> id => total, in the given order.
	 * @throws \MHMRentiva\Admin\Booking\Pricing\PricingUnavailable When the pricing calendar cannot be read.
	 */
	public static function period_totals(array $vehicle_ids, array $window): array
	{
		$required = self::required_addon_ids();
		$decimals = function_exists('wc_get_price_decimals') ? wc_get_price_decimals() : 2;

		$quoted = array();
		foreach ($vehicle_ids as $id) {
			// Asked before the quote: the required services alone would give a
			// car without a price a total.
			if (VehicleDataHelper::get_price_per_day($id) > 0) {
				$quoted[ $id ] = RentalPricing::quote($id, $window[0], $window[1], $required)->full_amount;
			}
		}
		$shown = PriceDisplay::shop_amounts($quoted);

		$totals = array();
		foreach ($vehicle_ids as $id) {
			$totals[ $id ] = isset($shown[ $id ]) ? round($shown[ $id ], $decimals) : null;
		}

		return $totals;
	}

	/**
	 * Services the operator marked required: a booking cannot leave them out,
	 * so the period total includes them.
	 *
	 * @return list<int>
	 */
	public static function required_addon_ids(): array
	{
		return array_keys(self::required_addons());
	}

	/**
	 * The required services, id => title.
	 *
	 * @return array<int, string>
	 */
	private static function required_addons(): array
	{
		$addons = array();
		foreach (AddonManager::get_available_addons() as $addon) {
			if (! empty($addon['required'])) {
				$addons[ (int) $addon['id'] ] = (string) $addon['title'];
			}
		}

		return $addons;
	}

	/**
	 * The line under a dated total that names the required services it
	 * includes and what they add: without
	 * it 950 x 3 read 2.875 and looked like a pricing error. Empty when the
	 * operator marked nothing required or the services add nothing.
	 *
	 * @param array<int, string> $required id => title.
	 */
	private static function required_note(array $required, float $addon_total): string
	{
		if (array() === $required || $addon_total <= 0) {
			return '';
		}

		return sprintf(
			/* translators: 1: comma-separated service names, 2: formatted amount they add to the total. */
			_n('Required service included: %1$s %2$s', 'Required services included: %1$s %2$s', count($required), 'mhm-rentiva'),
			implode(', ', $required),
			wp_strip_all_tags(PriceDisplay::for_shop($addon_total)['html'])
		);
	}

	/**
	 * The label of a button that opens the vehicle's page: the operator's
	 * "View details" text, else "View Details".
	 */
	private static function details_label(): string
	{
		$setting = trim( (string) SettingsCore::get('mhmrentiva_text_view_details', '') );

		return '' !== $setting ? $setting : __('View Details', 'mhm-rentiva');
	}

	/**
	 * The booking button's label -- the old card's rule, kept: the shortcode's
	 * own text, else the `booking_btn_text` carrier (the operator's global
	 * "Book now" text), else that global text, else "Book Now".
	 *
	 * @param array<string, mixed> $atts
	 */
	private static function booking_label(array $atts): string
	{
		foreach (array( 'button_text', 'booking_btn_text' ) as $key) {
			$text = trim( (string) ( $atts[ $key ] ?? '' ) );
			if ('' !== $text) {
				return $text;
			}
		}

		$setting = trim( (string) SettingsCore::get('mhmrentiva_text_book_now', '') );

		return '' !== $setting ? $setting : __('Book Now', 'mhm-rentiva');
	}
}
