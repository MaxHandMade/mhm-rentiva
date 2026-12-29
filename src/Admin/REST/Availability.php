<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\REST;

if (!defined('ABSPATH')) {
    exit;
}

use MHMRentiva\Admin\Booking\Helpers\Util;
use MHMRentiva\Admin\Settings\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Availability {

	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
	}

	/**
	 * Permission callback — deliberately PUBLIC, not capability-gated.
	 *
	 * `/availability` and `/availability/with-alternatives` answer "is this
	 * vehicle free for these dates." The response contains only availability
	 * status, pricing, and currency formatting (see check()/
	 * check_with_alternatives()) — no PII, no customer/vendor data, and no
	 * write side-effects — so there is nothing here a `current_user_can()`
	 * gate would protect; a public REST API for availability lookups is
	 * documented in README.md's "Authentication" / "Key Endpoints" sections.
	 *
	 * It is intentionally NOT `__return_true`, though: the request must still
	 * carry a valid `wp_rest` nonce (X-WP-Nonce) verified by
	 * `AuthHelper::verifyAuth()` and stay within `RateLimiter`'s per-IP
	 * budget. Neither check requires login or a capability — a `wp_rest`
	 * nonce is valid for logged-out visitors too — so this keeps the route
	 * same-origin-scoped and rate-limited against blind scripted/bulk
	 * scraping without turning it into an authorization gate.
	 *
	 * Caller note (re-measured 2026-10-27). Until then a `wp_rest`
	 * nonce for this route was printed on every front-end page: the
	 * `mhmRentivaAccount` payload of my-account.js carries `restNonce`, and
	 * `AccountController::enqueue_assets()` enqueued and localized that script
	 * outside its account-page conditional. It now returns early off the
	 * account pages, and both sites that localize the payload share one
	 * definition (`AccountController::enqueue_account_script()`), so the
	 * nonce is printed:
	 *
	 *   - on My Account pages and the account endpoints
	 *     (`AccountController::enqueue_assets()`);
	 *   - wherever `MyBookings` or `PaymentHistory` (or an add-on subclass of
	 *     `AbstractAccountShortcode`) renders -- still with no page-type check,
	 *     the shortcode can sit on any page;
	 *   - by `UnifiedSearch` (Frontend/Shortcodes/UnifiedSearch.php), on pages
	 *     carrying `rentiva_unified_search`.
	 *
	 * Any page carrying one of those shortcodes still hands the nonce to a
	 * logged-out visitor, so the narrower spread changes how easy it is to
	 * harvest, not whether it can be.
	 *
	 * Treat this route as anonymously callable in practice. That is why the
	 * callbacks below gate the vehicle id on
	 * `VehicleDataHelper::is_readable_by_visitor()` rather than relying on the
	 * nonce to imply an authorized caller — a nonce proves same-origin, never
	 * authorization.
	 */
	public static function permission_check( \WP_REST_Request $request ): bool {
		// 1. Nonce check (CSRF / same-origin, not an authorization check —
		// works for logged-out visitors too).
		$auth_check = \MHMRentiva\Admin\REST\Helpers\AuthHelper::verifyAuth( $request );
		if ( is_wp_error( $auth_check ) ) {
			return false;
		}

		// 2. Rate limiting check (abuse/scrape protection, IP-scoped).
		$client_ip = \MHMRentiva\Admin\Core\Utilities\RateLimiter::getClientIP();
		return \MHMRentiva\Admin\Core\Utilities\RateLimiter::check( $client_ip, 'general' );
	}

	public static function register_routes(): void {
		register_rest_route(
			'mhm-rentiva/v1',
			'/availability',
			array(
				'methods'             => array( 'GET', 'POST' ),
				'callback'            => array( self::class, 'check' ),
				'permission_callback' => array( self::class, 'permission_check' ),
				'args'                => array(
					'vehicle_id'   => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
					'pickup_date'  => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'pickup_time'  => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'dropoff_date' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'dropoff_time' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		// Alternative vehicle suggestions endpoint
		register_rest_route(
			'mhm-rentiva/v1',
			'/availability/with-alternatives',
			array(
				'methods'             => array( 'GET', 'POST' ),
				'callback'            => array( self::class, 'check_with_alternatives' ),
				'permission_callback' => array( self::class, 'permission_check' ),
				'args'                => array(
					'vehicle_id'   => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
					'pickup_date'  => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'pickup_time'  => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'dropoff_date' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'dropoff_time' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'limit'        => array(
						'required'          => false,
						'type'              => 'integer',
						'default'           => 5,
						'minimum'           => 1,
						'maximum'           => 10,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	/**
	 * Public-surface gate for the vehicle id, shaped as a normal "not found".
	 *
	 * `Util::check_availability()` does not carry this check: its precheck is
	 * shared with the operator's own (`check_availability_for_operator()`), where
	 * staff legitimately schedule a vehicle that is still a draft. The
	 * restriction belongs to the PUBLIC entry points, which is here.
	 *
	 * Returning the helper's own `vehicle_not_found` payload (rather than a 403)
	 * is deliberate: an unpublished vehicle must be indistinguishable from an id
	 * that does not exist, otherwise the difference in responses is itself an
	 * enumeration oracle for unpublished inventory.
	 *
	 * @return array{ok:bool,code:string,message:string}|null Null when allowed.
	 */
	private static function reject_non_public_vehicle( int $vehicle_id ): ?array {
		if ( \MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper::is_readable_by_visitor( $vehicle_id ) ) {
			return null;
		}

		return array(
			'ok'      => false,
			'code'    => 'vehicle_not_found',
			'message' => __( 'Selected vehicle not found. Please select a valid vehicle.', 'mhm-rentiva' ),
		);
	}

	public static function check( \WP_REST_Request $request ): \WP_REST_Response {
		$vehicle_id   = $request->get_param( 'vehicle_id' );
		$pickup_date  = $request->get_param( 'pickup_date' );
		$pickup_time  = $request->get_param( 'pickup_time' );
		$dropoff_date = $request->get_param( 'dropoff_date' );
		$dropoff_time = $request->get_param( 'dropoff_time' );

		// Availability check
		$result = self::reject_non_public_vehicle( (int) $vehicle_id )
			?? Util::check_availability( $vehicle_id, $pickup_date, $pickup_time, $dropoff_date, $dropoff_time );

		// Add currency information. The client formats these parts itself, so the
		// SOURCE must be canonical: WooCommerce decides code/symbol/placement when
		// active. Reading mhmrentiva_currency_position here handed the client
		// `right_space` whenever that option was unset, which is its normal state.
		$currency_parts    = \MHMRentiva\Admin\Core\CurrencyHelper::get_js_currency_payload();
		$currency          = $currency_parts['currency'];
		$currency_position = $currency_parts['position'];
		$currency_symbol   = $currency_parts['symbol'];

		$response_data = array(
			'ok'                => $result['ok'],
			'code'              => $result['code'],
			'message'           => $result['message'],
			'currency'          => $currency,
			'currency_symbol'   => $currency_symbol,
			'currency_position' => $currency_position,
		);

		$response_data = self::with_result_fields( $response_data, $result );

		return \MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper::for_this_visitor( new \WP_REST_Response( $response_data, $result['ok'] ? 200 : 400 ), (int) $vehicle_id );
	}

	public static function check_with_alternatives( \WP_REST_Request $request ): \WP_REST_Response {
		$vehicle_id   = $request->get_param( 'vehicle_id' );
		$pickup_date  = $request->get_param( 'pickup_date' );
		$pickup_time  = $request->get_param( 'pickup_time' );
		$dropoff_date = $request->get_param( 'dropoff_date' );
		$dropoff_time = $request->get_param( 'dropoff_time' );
		$limit        = $request->get_param( 'limit' ) ?: 5;

		// Advanced availability check (with alternative suggestions)
		$result = self::reject_non_public_vehicle( (int) $vehicle_id )
			?? Util::check_availability_with_alternatives( $vehicle_id, $pickup_date, $pickup_time, $dropoff_date, $dropoff_time );

		// Add currency information. The client formats these parts itself, so the
		// SOURCE must be canonical: WooCommerce decides code/symbol/placement when
		// active. Reading mhmrentiva_currency_position here handed the client
		// `right_space` whenever that option was unset, which is its normal state.
		$currency_parts    = \MHMRentiva\Admin\Core\CurrencyHelper::get_js_currency_payload();
		$currency          = $currency_parts['currency'];
		$currency_position = $currency_parts['position'];
		$currency_symbol   = $currency_parts['symbol'];

		$response_data = array(
			'ok'                => $result['ok'],
			'code'              => $result['code'],
			'message'           => $result['message'],
			'currency'          => $currency,
			'currency_symbol'   => $currency_symbol,
			'currency_position' => $currency_position,
		);

		$response_data = self::with_result_fields( $response_data, $result );

		// Add alternative vehicles (if available). A suggestion the calendar could
		// not price carries `price_unavailable` and no total (Util).
		if ( isset( $result['alternatives'] ) && ! empty( $result['alternatives'] ) ) {
			$response_data['alternatives'] = $result['alternatives'];
			foreach ( $result['alternatives'] as $alternative ) {
				if ( ! empty( $alternative['price_unavailable'] ) ) {
					$response_data['price_unavailable'] = true;
					break;
				}
			}
		}

		return \MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper::for_this_visitor( new \WP_REST_Response( $response_data, $result['ok'] ? 200 : 400 ), (int) $vehicle_id );
	}

	/**
	 * The availability answer's own fields on success: days, the window and
	 * its price. When the pricing calendar cannot be read (plan D14 (2)) the
	 * answer is still 200 with its availability, but carries no price fields:
	 * `price_unavailable: true` and the customer message instead.
	 *
	 * @param array<string, mixed> $response_data
	 * @param array<string, mixed> $result Util::check_availability*() answer.
	 * @return array<string, mixed>
	 */
	private static function with_result_fields( array $response_data, array $result ): array {
		if ( ! $result['ok'] ) {
			return $response_data;
		}

		if ( ! empty( $result['price_unavailable'] ) ) {
			$response_data['message'] = \MHMRentiva\Admin\Booking\Pricing\PricingUnavailable::customer_message();

			return array_merge(
				$response_data,
				array(
					'days'              => $result['days'],
					'price_unavailable' => true,
					'start_ts'          => $result['start_ts'],
					'end_ts'            => $result['end_ts'],
				)
			);
		}

		return array_merge(
			$response_data,
			array(
				'days'          => $result['days'],
				'price_per_day' => $result['price_per_day'],
				'total_price'   => $result['total_price'],
				'start_ts'      => $result['start_ts'],
				'end_ts'        => $result['end_ts'],
			)
		);
	}
}
