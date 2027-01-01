<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Frontend\Shortcodes\Rvs;

use MHMRentiva\Admin\Booking\Helpers\NextFreeWindow;
use MHMRentiva\Admin\Booking\Helpers\SiteTime;
use MHMRentiva\Admin\Booking\Helpers\Util;
use MHMRentiva\Admin\Booking\Pricing\PriceDisplay;
use MHMRentiva\Admin\Booking\Pricing\RentalPricing;
use MHMRentiva\Admin\Core\CurrencyHelper;
use MHMRentiva\Admin\Core\LocationContext;
use MHMRentiva\Admin\Core\ShortcodeUrlManager;
use MHMRentiva\Admin\Frontend\Shortcodes\Card\AlternativeVehicles;
use MHMRentiva\Admin\Frontend\Shortcodes\Card\RvsCardView;
use MHMRentiva\Admin\Frontend\Shortcodes\Card\VehicleCardLinks;
use MHMRentiva\Admin\Frontend\Shortcodes\UnifiedSearch;
use MHMRentiva\Admin\Frontend\Shortcodes\VehicleDetails;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\PickupWords;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use MHMRentiva\Admin\Vehicle\Deposit\DepositCalculator;
use MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper;
use MHMRentiva\Admin\Vehicle\Helpers\RatingHelper;
use MHMRentiva\Admin\Vehicle\Helpers\VehicleFeatureHelper;
use MHMRentiva\Admin\Vehicle\Samples\SampleGate;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * What the vehicle page shows, as plain data.
 *
 * The template (templates/shortcodes/vehicle-details.php) only prints this, and the page's
 * two AJAX endpoints return partials built from the same arrays, so the first
 * render and a later date change cannot disagree. Every amount is the one the
 * booking charges (RentalPricing, required add-ons included); a condition or
 * highlight without data is left out rather than invented.
 */
final class VehicleDetailsView {


	/** The longest window the card quotes (days). */
	private const MAX_QUOTE_DAYS = 366;

	/**
	 * @param array<string, mixed>  $atts   Shortcode attributes.
	 * @param array<string, string> $window pickup_date, pickup_time, return_date; missing values fall back to the search strip's, and without either date the page opens on dates the car is free. A pickup location in it is not read: the car has its own.
	 * @return array<string, mixed>
	 */
	public static function build(int $vehicle_id, array $atts, array $window): array
	{
		$vehicle  = get_post($vehicle_id);
		$title    = $vehicle ? (string) $vehicle->post_title : '';
		$category = self::category($vehicle_id);
		$rating   = RatingHelper::get_rating($vehicle_id);
		$undated  = '' === (string) ( $window['pickup_date'] ?? '' ) && '' === (string) ( $window['return_date'] ?? '' );
		$window   = self::window($window);
		if ($undated && self::shows_booking_card($vehicle_id, $atts)) {
			$window = self::free_window($vehicle_id, $window);
		}
		$booking  = self::booking($vehicle_id, $atts, $window);
		// A page opened with taken dates (from search) suggests free vehicles on
		// first load, as the quote does after a change -- only into a booking
		// card the page shows (no finder run for nothing).
		$booking['alternatives'] = self::shows_booking_card($vehicle_id, $atts)
			? self::alternatives($vehicle_id, $booking, $window)
			: array();

		return array(
			'uid'         => wp_unique_id('rvs-vd-'),
			'vehicle_id'  => $vehicle_id,
			'title'       => $title,
			'content'     => $vehicle ? (string) $vehicle->post_content : '',
			'category'    => $category,
			'crumbs'      => self::crumbs($title, $category),
			'rating'      => (int) ( $rating['count'] ?? 0 ) > 0
				? array(
					'average' => (float) $rating['average'],
					'count'   => (int) $rating['count'],
				)
				: null,
			/**
			 * The dealer / pick-up line under the title. Lite has no dealer data; an
			 * add-on fills it.
			 *
			 * @param string $line       Plain text; empty draws nothing.
			 * @param int    $vehicle_id The vehicle.
			 */
			'dealer_line' => (string) apply_filters('mhmrentiva_vehicle_details_dealer_line', '', $vehicle_id),
			'gallery'     => self::gallery($vehicle_id, $title),
			'highlights'  => self::highlights($vehicle_id),
			'conditions'  => self::conditions($vehicle_id),
			'months'      => self::months($vehicle_id, $window['pickup_date'], $window),
			'reviews'     => self::reviews($vehicle_id, $rating),
			'booking'     => $booking,
		);
	}

	/**
	 * Whether the page draws the booking card: show_booking and
	 * show_booking_button on (empty is on), and the car rents (a transfer-only
	 * car keeps its page without a card, a sample has a note in its place for
	 * a visitor). The template asks the same.
	 *
	 * @param array<string, mixed> $atts Shortcode attributes.
	 */
	public static function shows_booking_card(int $vehicle_id, array $atts): bool
	{
		return self::has_booking_card($vehicle_id, $atts) && ! SampleGate::refuses($vehicle_id);
	}

	/**
	 * What stands in the booking card's place on a sample's page; '' when the
	 * card is there, or when the page would have none anyway.
	 *
	 * @param array<string, mixed> $atts Shortcode attributes.
	 */
	public static function sample_note(int $vehicle_id, array $atts): string
	{
		return self::has_booking_card($vehicle_id, $atts) && SampleGate::refuses($vehicle_id) ? SampleGate::message() : '';
	}

	/**
	 * @param array<string, mixed> $atts Shortcode attributes.
	 */
	private static function has_booking_card(int $vehicle_id, array $atts): bool
	{
		$on = static function ($value): bool {
			if (null === $value || '' === $value) {
				return true;
			}
			return is_scalar($value) && in_array(strtolower( (string) $value), array( '1', 'true', 'yes', 'on' ), true);
		};
		return $on($atts['show_booking'] ?? '1')
			&& $on($atts['show_booking_button'] ?? '1')
			&& VehicleDataHelper::allows_service($vehicle_id, 'rental');
	}

	/**
	 * The car's daily price as the rvs cards and the suggestions show it
	 * (RvsCardView::price()): one day's rental amount, shop-formatted.
	 */
	public static function daily_price_html(int $vehicle_id): string
	{
		try {
			return (string) PriceDisplay::for_shop(RentalPricing::quote_for_days($vehicle_id, 1, 0)->rental_amount)['html'];
		} catch (\MHMRentiva\Admin\Booking\Pricing\PricingUnavailable $e) {
			$e->report('vehicle_details', array( 'vehicle_id' => $vehicle_id ));
			return esc_html(\MHMRentiva\Admin\Booking\Pricing\PricingUnavailable::customer_message());
		}
	}

	/**
	 * The requested window, completed with the search strip's defaults
	 * (tomorrow 10:00 -> + the default rental days, at least the minimum).
	 *
	 * No pickup location: the car is picked up and returned at its own point
	 * (LocationContext::for_vehicle), so a location in the request -- the URL,
	 * the search strip or a posted field -- is never read here.
	 *
	 * @param array<string, string> $window
	 * @return array{pickup_date: string, pickup_time: string, return_date: string}
	 */
	public static function window(array $window): array
	{
		$defaults = UnifiedSearch::values();
		// Y-m-d, or the site's date format the card's fields submit before
		// the script runs.
		$date     = static fn($v): string => is_scalar($v) ? \MHMRentiva\Admin\Core\Assets\DatepickerAssets::parse_date( (string) $v) : '';
		$pickup   = $date($window['pickup_date'] ?? '');
		$return   = $date($window['return_date'] ?? '');
		$in_range = static fn(string $d): bool => '' !== $d && $d >= '2000-01-01' && $d <= '2100-12-31';
		// Missing or malformed dates: the search strip's window. Two real dates
		// in the wrong order are the visitor's choice -- kept, and reported as
		// not bookable by the rules below rather than silently replaced.
		if (! $in_range($pickup) || ! $in_range($return)) {
			$pickup = (string) $defaults['pickup_date'];
			$return = (string) $defaults['return_date'];
		}
		// The quote walks the window day by day: a year is the most anyone rents,
		// and the rental rules below report anything longer as not bookable.
		$cap = gmdate('Y-m-d', (int) strtotime($pickup . ' +' . self::MAX_QUOTE_DAYS . ' days'));
		if ($return > $cap) {
			$return = $cap;
		}
		$time = (string) ( $window['pickup_time'] ?? '' );

		return array(
			'pickup_date' => $pickup,
			'pickup_time' => 1 === preg_match('/^([01]\d|2[0-3]):(00|30)$/', $time) ? $time : (string) $defaults['pickup_time'],
			'return_date' => $return,
		);
	}

	/**
	 * The window a page opens on when nobody asked for dates: the default one,
	 * or, when the car is taken on it, the first the car is free -- the one the
	 * lists call "Earliest free" (NextFreeWindow). The default stays when there
	 * is none within the advance booking days, and the card says it is taken.
	 *
	 * @param array{pickup_date: string, pickup_time: string, return_date: string} $window Completed window (self::window()).
	 * @return array{pickup_date: string, pickup_time: string, return_date: string}
	 */
	private static function free_window(int $vehicle_id, array $window): array
	{
		$parsed = RvsCardView::window($window);
		if (null === $parsed || ! Util::has_overlap($vehicle_id, $parsed[0], $parsed[1])) {
			return $window;
		}
		$earliest = NextFreeWindow::earliest(array( $vehicle_id ), $parsed[0], $parsed[1])[ $vehicle_id ] ?? null;
		$free     = null !== $earliest ? NextFreeWindow::fields($earliest, SiteTime::rental_days($parsed[0], $parsed[1])) : null;

		return $free ?? $window;
	}

	/**
	 * Two months from the one holding $from: booked days and the selected window.
	 *
	 * @param array<string, string> $window
	 * @return list<array<string, mixed>>
	 */
	public static function months(int $vehicle_id, string $from, array $window): array
	{
		$first = \DateTimeImmutable::createFromFormat('!Y-m-d', $from, new \DateTimeZone('UTC'));
		if (false === $first) {
			// The site's current month (a UTC "this month" opened the previous
			// month on a month's last evening east of UTC).
			$first = new \DateTimeImmutable(\MHMRentiva\Admin\Booking\Helpers\SiteTime::month_start(), new \DateTimeZone('UTC'));
		}
		$first  = $first->modify('first day of this month');
		$second = $first->modify('+1 month');
		// Per-day states, so a return day reads "free from 11:00" here too.
		$booked = \MHMRentiva\Admin\Booking\Helpers\BookingConflicts::calendar_day_states($vehicle_id, $first->format('Y-m-d'), $second->format('Y-m-t'));
		$today  = wp_date('Y-m-d');
		$range  = array( (string) ( $window['pickup_date'] ?? '' ), (string) ( $window['return_date'] ?? '' ) );
		$range  = array_values(array_filter($range));

		$months = array();
		foreach (array( $first, $second ) as $month) {
			$months[] = RvsCalendar::month( (int) $month->format('Y'), (int) $month->format('n'), $booked, (string) $today, $range);
		}
		return $months;
	}

	/**
	 * The booking card: period total, breakdown, deposit, continue link.
	 *
	 * @param array<string, mixed>  $atts
	 * @param array<string, string> $window Completed window (self::window()).
	 * @return array<string, mixed>
	 */
	public static function booking(int $vehicle_id, array $atts, array $window): array
	{
		// No price of its own: a quote would be 0, or the required services
		// alone, and the booking form refuses it.
		if (VehicleDataHelper::is_price_on_request($vehicle_id)) {
			return array_merge(
				self::unpriced_booking($vehicle_id, $atts, $window),
				array(
					'deposit_text' => '',
					'cancel_text'  => '',
					'message'      => VehicleDataHelper::price_on_request_message(),
					'code'         => 'price_on_request',
				)
			);
		}

		try {
			return self::priced_booking($vehicle_id, $atts, $window);
		} catch (\MHMRentiva\Admin\Booking\Pricing\PricingUnavailable $e) {
			$e->report('vehicle_details', array( 'vehicle_id' => $vehicle_id ));
			return self::unpriced_booking($vehicle_id, $atts, $window);
		}
	}

	/**
	 * The booking card when the pricing calendar cannot be read (spec §2): no
	 * total, no breakdown, the customer message, and "Continue" disabled
	 * (`available` false). Nothing priced stands in for the missing price.
	 *
	 * @param array<string, mixed>  $atts
	 * @param array<string, string> $window Completed window (self::window()).
	 * @return array<string, mixed>
	 */
	private static function unpriced_booking(int $vehicle_id, array $atts, array $window): array
	{
		$location = LocationContext::for_vehicle($vehicle_id);

		return array(
			'window'        => $window,
			'priced'        => false,
			'days'          => 0,
			'breakdown'     => array(
				'rows'      => array(),
				'total'     => array(
					'amount' => 0.0,
					'html'   => '',
					'suffix' => '',
				),
				'deposit'   => null,
				'on_pickup' => null,
			),
			'deposit_text'  => self::deposit_text($vehicle_id, DepositCalculator::resolve_rate($vehicle_id)),
			'cancel_text'   => self::cancel_text(),
			'continue_url'  => self::continue_url($vehicle_id, $atts, $window, null !== $location ? (int) $location->id : 0),
			'available'     => false,
			'message'       => \MHMRentiva\Admin\Booking\Pricing\PricingUnavailable::customer_message(),
			'code'          => 'price_unavailable',
			'taken'         => false,
			'daily_html'    => '',
			'pickup_return' => null !== $location ? (string) $location->name : '',
		);
	}

	/**
	 * The booking() card with a readable pricing calendar.
	 *
	 * @param array<string, mixed>  $atts
	 * @param array<string, string> $window Completed window (self::window()).
	 * @return array<string, mixed>
	 * @throws \MHMRentiva\Admin\Booking\Pricing\PricingUnavailable When the pricing calendar cannot be read.
	 */
	private static function priced_booking(int $vehicle_id, array $atts, array $window): array
	{
		$parsed = RvsCardView::window($window);
		$start  = $parsed[0] ?? 0;
		$end    = $parsed[1] ?? 0;
		$quote  = RentalPricing::quote($vehicle_id, $start, $end, RvsCardView::required_addon_ids());

		$rate = DepositCalculator::resolve_rate($vehicle_id);
		// The selected pickup may leave too little time to pay a remainder that
		// is collected online: then checkout charges in full, and so does the card.
		if ($start > 0 && ! \MHMRentiva\Admin\Payment\Remaining\RemainingFreeze::deposit_allowed($vehicle_id, (int) $start)) {
			$rate = 0.0;
		}
		// The split checkout charges, not a rounding of its own: on a total with a
		// fraction of a cent the two differ by a cent.
		$deposit = $rate > 0 ? DepositCalculator::split_total($quote->full_amount, $rate)['deposit'] : 0.0;

		// The booking form's own rules first (past, same day, advance window,
		// minimum / maximum days), so "Continue" never leads to a refusal.
		$rule_error = self::rule_error($vehicle_id, $window, $start, $end);
		if ('' !== $rule_error) {
			$check = array(
				'ok'      => false,
				'message' => $rule_error,
			);
		} else {
			$check = Util::check_availability($vehicle_id, $window['pickup_date'], $window['pickup_time'], $window['return_date'], $window['pickup_time']);
		}
		$available = ! empty($check['ok']);
		// Booked on those dates (not a rule refusal): the card's one switch for
		// the daily price instead of the period total.
		$taken = ! $available && 'unavailable' === (string) ( $check['code'] ?? '' );

		// The car's own pickup point (vehicle -> vendor -> site default, a
		// rental location only); null on a site without rental locations.
		$location    = LocationContext::for_vehicle($vehicle_id);
		$location_id = null !== $location ? (int) $location->id : 0;

		return array(
			'window'        => $window,
			// Dates in the wrong order (a hand-edited link) and a pickup that has
			// passed (an old one) are kept and reported, but not priced: the card
			// shows the message, not a total beside it.
			'priced'        => $start > 0 && $end > $start && null === Util::pickup_refusal($start),
			'days'          => $quote->days,
			'breakdown'     => RvsBreakdown::from_quote($quote, $deposit, array(), $rate, \MHMRentiva\Admin\Payment\Remaining\RemainingCopy::deadline_before_booking($vehicle_id, (int) $start)),
			'deposit_text'  => self::deposit_text($vehicle_id, $rate),
			'cancel_text'   => self::cancel_text(),
			'continue_url'  => self::continue_url($vehicle_id, $atts, $window, $location_id),
			'available'     => $available,
			'message'       => $available ? '' : (string) ( $check['message'] ?? '' ),
			// Why it is not available: Util's code ('unavailable' = booked on those
			// dates), '' for a booking-rule refusal or when it is available.
			'code'          => $available ? '' : (string) ( $check['code'] ?? '' ),
			// Taken: no total block; the header and the phone bar show the daily price.
			'taken'         => $taken,
			'daily_html'    => $taken ? self::daily_price_html($vehicle_id) : '',
			// "Pickup and return: X" -- the car's point, '' without one.
			'pickup_return' => null !== $location ? (string) $location->name : '',
		);
	}

	/**
	 * The deposit bullet: the payment step offers deposit or full payment
	 * (WooCommerceBridge); the card does not choose for the customer. A vehicle
	 * that is paid for at pickup takes no money when it is booked.
	 */
	private static function deposit_text(int $vehicle_id, float $rate): string
	{
		if (PayAtPickup::applies_to_vehicle($vehicle_id)) {
			return PickupWords::pay_whole(PickupWords::RENTAL);
		}

		return $rate > 0
			? __('Choose deposit or full payment at the payment step', 'mhm-rentiva')
			: __('Paid in full when booking', 'mhm-rentiva');
	}

	/**
	 * "Free cancellation up to N hours before pickup", '' when cancellation is off.
	 */
	private static function cancel_text(): string
	{
		$hours = (int) SettingsCore::get('mhmrentiva_booking_cancellation_deadline_hours', 24);

		return $hours > 0
			/* translators: %d: hours before pickup. */
			? sprintf(_n('Free cancellation up to %d hour before pickup', 'Free cancellation up to %d hours before pickup', $hours, 'mhm-rentiva'), $hours)
			: '';
	}

	/**
	 * The booking card's "Continue" link for the window, at the car's own point.
	 *
	 * @param array<string, mixed>  $atts
	 * @param array<string, string> $window Completed window (self::window()).
	 */
	private static function continue_url(int $vehicle_id, array $atts, array $window, int $location_id): string
	{
		return VehicleCardLinks::booking_url(
			array(
				'id'           => $vehicle_id,
				'booking_url'  => \MHMRentiva\Admin\Frontend\Shortcodes\Core\BookingUrl::base_url(),
				'location_id'  => $location_id,
				'availability' => array( 'is_available' => true ),
			),
			$atts,
			array(
				'pickup_date'     => $window['pickup_date'],
				'pickup_time'     => $window['pickup_time'],
				'return_date'     => $window['return_date'],
				'return_time'     => $window['pickup_time'],
				'pickup_location' => $location_id > 0 ? (string) $location_id : '',
			)
		);
	}

	/**
	 * Owner request (2026-11-02): up to two free vehicles for a window the car is
	 * booked on, as the booking form suggests them (the same finder, page link
	 * and specs line), plus what the card's compact row shows: an image (the
	 * booking form's placeholder without one) and the daily price the rvs cards
	 * show. Empty when the car is free or a booking rule refused the dates.
	 * The page's first render and the quote endpoint both call it.
	 *
	 * @param array<string, mixed>  $booking self::booking().
	 * @param array<string, string> $window  Completed window (self::window()).
	 * @return list<array{id: int, title: string, image: string, specs: string, price_html: string, permalink: string}>
	 */
	public static function alternatives(int $vehicle_id, array $booking, array $window): array
	{
		if (empty($booking['taken'])) {
			return array();
		}

		// The return is at the pickup time (the card has no return time field).
		$result = Util::check_availability_with_alternatives($vehicle_id, $window['pickup_date'], $window['pickup_time'], $window['return_date'], $window['pickup_time']);
		$found  = isset($result['alternatives']) && is_array($result['alternatives']) ? array_slice($result['alternatives'], 0, 2) : array();
		if (array() === $found) {
			return array();
		}

		$found       = AlternativeVehicles::enrich(
			$found,
			array(
				'pickup_date' => $window['pickup_date'],
				'pickup_time' => $window['pickup_time'],
				'return_date' => $window['return_date'],
				'return_time' => $window['pickup_time'],
			)
		);
		$placeholder = VehicleDataHelper::get_placeholder_image_url();

		$out = array();
		foreach ($found as $alternative) {
			$alt_id = (int) ( $alternative['id'] ?? 0 );
			$image  = $alternative['image'] ?? '';
			$out[]  = array(
				'id'         => $alt_id,
				'title'      => (string) ( $alternative['title'] ?? '' ),
				'image'      => is_string($image) && '' !== $image ? $image : $placeholder,
				'specs'      => (string) ( $alternative['specs'] ?? '' ),
				// The rvs cards' daily figure (RvsCardView::price()).
				'price_html' => self::daily_price_html($alt_id),
				'permalink'  => (string) ( $alternative['permalink'] ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * Why the booking form would refuse this window, or ''.
	 *
	 * @param array<string, string> $window
	 */
	private static function rule_error(int $vehicle_id, array $window, int $start, int $end): string
	{
		$refusal = Util::pickup_date_refusal( (string) $window['pickup_date']);
		if ('' !== $refusal) {
			return $refusal;
		}
		if ($start <= 0 || $end <= $start) {
			return __('Invalid date selection. Please check your pickup and return dates.', 'mhm-rentiva');
		}
		$duration = Util::validate_rental_duration($start, $end, $vehicle_id, array( 'path' => 'form' ));
		return is_wp_error($duration) ? $duration->get_error_message() : '';
	}

	/**
	 * @return array{name: string, url: string}|null
	 */
	private static function category(int $vehicle_id): ?array
	{
		$terms = get_the_terms($vehicle_id, 'mhmrentiva_vehicle_category');
		if (! is_array($terms) || array() === $terms) {
			return null;
		}
		$link = get_term_link($terms[0]);
		return array(
			'name' => (string) $terms[0]->name,
			'url'  => is_wp_error($link) ? '' : (string) $link,
		);
	}

	/**
	 * "Rental cars / SUV / Hyundai Tucson".
	 *
	 * @param array{name: string, url: string}|null $category
	 * @return list<array{label: string, url: string}>
	 */
	private static function crumbs(string $title, ?array $category): array
	{
		$crumbs = array(
			array(
				'label' => __('Rental cars', 'mhm-rentiva'),
				'url'   => (string) ShortcodeUrlManager::get_page_url('rentiva_search_results'),
			),
		);
		if (null !== $category) {
			$crumbs[] = array(
				'label' => $category['name'],
				'url'   => $category['url'],
			);
		}
		$crumbs[] = array(
			'label' => $title,
			'url'   => '',
		);
		return $crumbs;
	}

	/**
	 * Featured image first, then the gallery, without duplicates.
	 *
	 * @return list<array{id: int, full: string, large: string, thumb: string, large_set: string, thumb_set: string, alt: string}>
	 */
	private static function gallery(int $vehicle_id, string $title): array
	{
		$ids      = array();
		$featured = (int) get_post_thumbnail_id($vehicle_id);
		if ($featured > 0) {
			$ids[] = $featured;
		}
		foreach (VehicleDetails::gallery_ids($vehicle_id) as $id) {
			if (! in_array($id, $ids, true)) {
				$ids[] = $id;
			}
		}

		$images = array();
		foreach ($ids as $id) {
			$large = (string) wp_get_attachment_image_url($id, 'large');
			if ('' === $large) {
				continue;
			}
			$alt      = (string) get_post_meta($id, '_wp_attachment_image_alt', true);
			$images[] = array(
				'id'        => $id,
				'full'      => (string) wp_get_attachment_image_url($id, 'full'),
				'large'     => $large,
				'thumb'     => (string) wp_get_attachment_image_url($id, 'medium_large'),
				'large_set' => self::srcset_up_to($id, 'large'),
				'thumb_set' => self::srcset_up_to($id, 'medium_large'),
				'alt'       => '' !== $alt ? $alt : $title,
			);
		}
		return $images;
	}

	/**
	 * The picture's files no wider than $size.
	 *
	 * Core's list goes up to 2048 pixels. A phone with a dense screen takes the
	 * largest it is offered, so a small photo would arrive heavier than the one
	 * file it is served without a list.
	 */
	private static function srcset_up_to(int $id, string $size): string
	{
		$image = wp_get_attachment_image_src($id, $size);
		$max   = is_array($image) ? (int) $image[1] : 0;
		$files = array_filter(
			explode(', ', (string) wp_get_attachment_image_srcset($id, $size)),
			static fn (string $file): bool => 1 === preg_match('/ (\d+)w$/', $file, $width) && (int) $width[1] <= $max
		);

		return count($files) > 1 ? implode(', ', $files) : '';
	}

	/**
	 * Exactly the admin's "Vehicle Detail Highlighted Features" selection
	 * (Vehicle Settings), in its order: details with their value, features as
	 * "Yes". Nothing is added unasked; a selected
	 * field without a value, or a Passive feature, is left out.
	 *
	 * @return list<array{key: string, label: string, value: string}>
	 */
	private static function highlights(int $vehicle_id): array
	{
		$out = array();
		foreach (VehicleFeatureHelper::collect_detail_items($vehicle_id) as $item) {
			$is_detail = VehicleFeatureHelper::TYPE_DETAIL === $item['type'];
			$out[]     = array(
				'key'   => (string) $item['key'],
				'label' => $is_detail ? (string) $item['label'] : (string) $item['text'],
				'value' => $is_detail ? (string) $item['text'] : __('Yes', 'mhm-rentiva'),
			);
		}
		return $out;
	}

	/**
	 * Deposit, free cancellation, security deposit and fuel notes -- from data only.
	 *
	 * @return list<array{title: string, text: string}>
	 */
	private static function conditions(int $vehicle_id): array
	{
		$conditions = array();
		$rate       = DepositCalculator::resolve_rate($vehicle_id);
		$at_pickup  = array(
			'title' => PickupWords::method(PickupWords::RENTAL),
			'text'  => PickupWords::pay_whole(PickupWords::RENTAL),
		);
		$paid       = $rate > 0
			? array(
				/* translators: %s: deposit percentage, e.g. "10%". */
				'title' => sprintf(__('Deposit %s', 'mhm-rentiva'), CurrencyHelper::format_percentage($rate)),
				'text'  => \MHMRentiva\Admin\Payment\Remaining\RemainingPolicy::ONLINE === \MHMRentiva\Admin\Payment\Remaining\RemainingPolicy::for_vehicle($vehicle_id)
					? __('Paid when booking; the rest online before the free cancellation period ends.', 'mhm-rentiva')
					: __('Paid when booking; the rest at pickup.', 'mhm-rentiva'),
			)
			: array(
				'title' => __('Full payment', 'mhm-rentiva'),
				'text'  => __('Paid in full when booking.', 'mhm-rentiva'),
			);

		// A vehicle whose price is on request is not booked here.
		$sold = ! VehicleDataHelper::is_price_on_request($vehicle_id);
		if ($sold) {
			$conditions[] = PayAtPickup::applies_to_vehicle($vehicle_id) ? $at_pickup : $paid;
		}

		$hours = (int) SettingsCore::get('mhmrentiva_booking_cancellation_deadline_hours', 24);
		if ($sold && $hours > 0) {
			$conditions[] = array(
				'title' => __('Free cancellation', 'mhm-rentiva'),
				/* translators: %d: hours before pickup. */
				'text'  => sprintf(_n('Up to %d hour before pickup.', 'Up to %d hours before pickup.', $hours, 'mhm-rentiva'), $hours),
			);
		}

		$notes = array(
			'mhmrentiva_booking_security_deposit_note' => __('Security deposit', 'mhm-rentiva'),
			'mhmrentiva_booking_fuel_policy_note'      => __('Fuel policy', 'mhm-rentiva'),
		);
		foreach ($notes as $key => $title) {
			$text = trim( (string) SettingsCore::get($key, ''));
			if ('' !== $text) {
				$conditions[] = array(
					'title' => $title,
					'text'  => $text,
				);
			}
		}
		return $conditions;
	}

	/**
	 * The review summary, or null without reviews.
	 *
	 * @param array<string, mixed> $rating RatingHelper::get_rating().
	 * @return array<string, mixed>|null ReviewsView::summary().
	 */
	private static function reviews(int $vehicle_id, array $rating): ?array
	{
		return \MHMRentiva\Admin\Frontend\Shortcodes\ReviewsView::summary($rating, RatingHelper::get_distribution($vehicle_id));
	}
}
