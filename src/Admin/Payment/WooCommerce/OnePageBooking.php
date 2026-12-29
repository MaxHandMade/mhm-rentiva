<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\WooCommerce;

use MHMRentiva\Admin\Addons\AddonManager;
use MHMRentiva\Admin\Addons\AddonSelection;
use MHMRentiva\Admin\Core\SecurityHelper;
use MHMRentiva\Admin\Core\Security\VerifiedRequest;
use MHMRentiva\Admin\Frontend\Shortcodes\BookingForm;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use MHMRentiva\Frontend\RenderContext;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * One-page booking: dates, extras, details, payment and the rental agreement on
 * WooCommerce's own classic checkout page.
 *
 * The page stays WooCommerce's, so every payment method keeps working. A
 * chosen car goes straight into the cart and the customer to the checkout; a
 * change there travels with WooCommerce's own order review request.
 *
 * Whenever something is not known to fit -- another product in the cart, a
 * transfer, a rental paid at pickup -- the two steps of today are drawn.
 */
final class OnePageBooking {

	/** Payment tab: on for a first installation (mhmrentiva_single_site_activation()), off for a site that had the plugin before. */
	public const OPTION_KEY = 'mhmrentiva_one_page_booking';

	/** Entries that write to the cart, per visitor: 20 in 5 minutes. */
	private const ENTER_LIMIT  = 20;
	private const ENTER_WINDOW = 5 * MINUTE_IN_SECONDS;

	/** Why this request's rental did not go into the cart; the form says it under the dates. */
	private static string $refusal = '';

	public static function register(): void
	{
		add_action('template_redirect', array( self::class, 'enter_from_link' ), 20, 0);
		OnePageCheckout::register();
	}

	public static function enabled(): bool
	{
		return '1' === (string) SettingsCore::get(self::OPTION_KEY, '0');
	}

	/**
	 * Can this vehicle be booked on one page? Not one paid at pickup: its
	 * checkout is a request with pages of its own.
	 */
	public static function vehicle_allowed(int $vehicle_id): bool
	{
		return $vehicle_id > 0 && self::enabled() && ! PayAtPickup::applies_to_vehicle($vehicle_id);
	}

	/**
	 * Can this vehicle take the place of what the cart holds now? Only of
	 * rentals that may still change: a shop product, a transfer or a line of an
	 * existing booking is never removed for it.
	 */
	public static function can_enter(int $vehicle_id): bool
	{
		if (! self::vehicle_allowed($vehicle_id) || ! PayAtPickup::checkout_page_ready() || ! BookingForm::pays_through_woocommerce()) {
			return false;
		}

		foreach (self::cart_lines() as $line) {
			if (! WooCommerceBridge::is_changeable_rental_line($line)) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Does the booking form ask for the car and the dates only? When every car
	 * it offers can go on to the one page.
	 *
	 * @param array<int|string, mixed> $vehicle_ids The form's car, or its whole list.
	 */
	public static function shortens_form(array $vehicle_ids): bool
	{
		if (array() === $vehicle_ids || ! self::enabled()) {
			return false;
		}
		foreach ($vehicle_ids as $vehicle_id) {
			if (! self::vehicle_allowed( (int) $vehicle_id)) {
				return false;
			}
		}

		return self::can_enter( (int) reset($vehicle_ids));
	}

	/**
	 * The rental the one page is drawn for, and null when the checkout keeps
	 * its two steps: switched off, a mixed cart, several rentals, a transfer, a
	 * request (pay at pickup) or a line that pays for an existing booking.
	 *
	 * `retried` is a rental the unpaid order of this same checkout has already
	 * booked: it is shown, but no longer changed.
	 *
	 * @return array{key: string, data: array<string, mixed>, retried: bool}|null
	 */
	public static function checkout_line(): ?array
	{
		if (! self::enabled()) {
			return null;
		}
		$data = WooCommerceBridge::rental_cart_data();
		if (null === $data) {
			return null;
		}

		$lines   = self::cart_lines();
		$key     = (string) array_key_first($lines);
		$line    = $lines[ $key ];
		$retried = ! PayAtPickup::is_request_line($line) && WooCommerceBridge::own_booking_of_cart_line($data) > 0;
		if (! $retried && ! WooCommerceBridge::is_changeable_rental_line($line)) {
			return null;
		}

		return array(
			'key'     => $key,
			'data'    => $data,
			'retried' => $retried,
		);
	}

	/** Why the rental of the link did not go into the cart; '' when nothing was refused. */
	public static function refusal(): string
	{
		return self::$refusal;
	}

	/** For tests: a new request starts without a refusal. */
	public static function reset_request_state(): void
	{
		self::$refusal = '';
	}

	/**
	 * "Book now" with a whole window: into the cart and on to the checkout. The
	 * booking page is drawn only when something is missing or refused.
	 *
	 * A link that puts something in the visitor's own cart, as WooCommerce's
	 * ?add-to-cart= does; no booking and no money come of it.
	 */
	public static function enter_from_link(): void
	{
		$url = self::link_target();
		if ('' !== $url && wp_safe_redirect($url)) {
			exit;
		}
	}

	/** The checkout, once the rental the link names is in the cart; '' to draw the booking page. */
	public static function link_target(): string
	{
		if (! self::enabled() || ! BookingForm::is_booking_page() || ! self::is_a_visit()) {
			return '';
		}

		$window = BookingForm::linked_window();
		if (0 === $window['vehicle_id'] || '' === $window['pickup_date'] || '' === $window['return_date'] || '' === $window['pickup_time']) {
			return '';
		}
		nocache_headers();
		if ('' !== BookingForm::access_refusal() || ! self::can_enter($window['vehicle_id'])) {
			return '';
		}

		$answer = self::enter($window['vehicle_id'], $window['pickup_date'], $window['return_date'], $window['pickup_time'], true);
		if (! $answer['ok']) {
			self::$refusal = BookingForm::refusal_text($answer['data']);

			return '';
		}

		return (string) ( $answer['data']['redirect_url'] ?? '' );
	}

	/**
	 * Put this rental in the cart as its only rental. The same window of the
	 * same car leaves the line as it is, its extras and payment choice too;
	 * another window of the same car keeps the extras already chosen for it.
	 * The caller has asked can_enter().
	 *
	 * @param bool $limited Count this entry against the visitor's limit (a link; the form has its own).
	 * @return array{ok: bool, data: array<string, mixed>} BookingForm::submit_rental().
	 */
	public static function enter(int $vehicle_id, string $pickup_date, string $return_date, string $pickup_time, bool $limited = false): array
	{
		$extras = AddonSelection::of(array());
		foreach (self::cart_lines() as $line) {
			$data = (array) ( $line['mhmrentiva_booking_data'] ?? array() );
			if ( (int) ( $data['vehicle_id'] ?? 0 ) !== $vehicle_id) {
				continue;
			}
			if (self::window_of($data) === array( $pickup_date, $return_date, $pickup_time ) && 1 === count(self::cart_lines())) {
				return BookingForm::handed_over($data);
			}
			$extras = self::extras_of($data);
		}

		if ($limited && ! SecurityHelper::check_rate_limit('one_page_enter', self::ENTER_LIMIT, self::ENTER_WINDOW)) {
			return array(
				'ok'   => false,
				'data' => array(),
			);
		}

		return BookingForm::submit_rental(
			VerifiedRequest::from(
				wp_slash(
					array(
						'vehicle_id'   => (string) $vehicle_id,
						'pickup_date'  => $pickup_date,
						'dropoff_date' => $return_date,
						'pickup_time'  => $pickup_time,
						'payment_type' => 'deposit',
						'addons'       => array_map('strval', array_unique(array_merge(self::required_addons(), $extras->ids()))),
						'addon_qty'    => array_map('strval', $extras->quantities()),
					)
				)
			),
			true
		);
	}

	/** @return list<int> The services every rental carries. */
	public static function required_addons(): array
	{
		$required = array_filter(AddonManager::get_available_addons(), static fn(array $addon): bool => ! empty($addon['required']));

		return array_values(array_map('intval', array_column($required, 'id')));
	}

	/**
	 * A page the visitor opened: not a browser fetching ahead, which must not
	 * change the cart, nor an editor preview.
	 */
	private static function is_a_visit(): bool
	{
		$method = strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? 'GET')));
		// Safari and older browsers send Purpose or X-Purpose, Firefox X-Moz.
		$purpose = '';
		foreach (array( 'HTTP_SEC_PURPOSE', 'HTTP_PURPOSE', 'HTTP_X_PURPOSE', 'HTTP_X_MOZ' ) as $header) {
			$purpose .= ' ' . strtolower(sanitize_text_field(wp_unslash($_SERVER[ $header ] ?? '')));
		}

		return 'GET' === $method
			&& 1 !== preg_match('/prefetch|prerender|preview/', $purpose)
			&& ! is_preview() && ! is_customize_preview()
			&& ! RenderContext::current()->is_preview();
	}

	/** @return array<string, array<string, mixed>> */
	private static function cart_lines(): array
	{
		$cart = function_exists('WC') ? WC()->cart : null;

		return $cart instanceof \WC_Cart ? $cart->get_cart() : array();
	}

	/**
	 * @param array<string, mixed> $data A cart line's snapshot.
	 * @return array{0: string, 1: string, 2: string} Pickup date, return date, pickup time.
	 */
	public static function window_of(array $data): array
	{
		return array(
			(string) ( $data['pickup_date'] ?? '' ),
			(string) ( $data['dropoff_date'] ?? '' ),
			(string) ( $data['pickup_time'] ?? '' ),
		);
	}

	/**
	 * The services of a line, with their quantities.
	 *
	 * @param array<string, mixed> $data A cart line's snapshot.
	 */
	public static function extras_of(array $data): AddonSelection
	{
		$ids        = $data['selected_addons'] ?? array();
		$quantities = $data['addon_quantities'] ?? array();

		return AddonSelection::of(is_array($ids) ? $ids : array(), is_array($quantities) ? $quantities : array());
	}
}
