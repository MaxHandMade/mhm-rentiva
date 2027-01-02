<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Frontend\Shortcodes;

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded application queries are intentional in this module.

use MHMRentiva\Admin\Core\Utilities\Templates;
use MHMRentiva\Admin\Frontend\Shortcodes\Core\AbstractShortcode;
use MHMRentiva\Admin\Services\CompareService;
use MHMRentiva\Admin\Core\AssetManager;
use MHMRentiva\Frontend\PreviewSamples;
use MHMRentiva\Frontend\RenderContext;
use MHMRentiva\Frontend\StateBox;
use MHMRentiva\Admin\Frontend\Shortcodes\Rvs\VehicleDetailsView;
use MHMRentiva\Admin\Core\Security\VerifiedRequest;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Vehicle page (`rentiva_vehicle_details`) on the front-end standard.
 *
 * The page's data is VehicleDetailsView; the template prints it
 * inside `.rvs-shell`. Two endpoints (months, booking-card quote) answer with
 * the same partials.
 */
final class VehicleDetails extends AbstractShortcode {

	public const SHORTCODE = 'rentiva_vehicle_details';

	protected static bool $rvs_shell = true;

	public static function register(): void {
		parent::register();
		// The rvs page's months and live booking-card quote.
		add_action( 'wp_ajax_mhmrentiva_vd_months', array( self::class, 'ajax_months' ) );
		add_action( 'wp_ajax_nopriv_mhmrentiva_vd_months', array( self::class, 'ajax_months' ) );
		add_action( 'wp_ajax_mhmrentiva_vd_quote', array( self::class, 'ajax_quote' ) );
		add_action( 'wp_ajax_nopriv_mhmrentiva_vd_quote', array( self::class, 'ajax_quote' ) );
		add_filter( 'document_title_parts', array( self::class, 'document_title_parts' ) );
		add_filter( 'get_canonical_url', array( self::class, 'canonical_of_page' ), 10, 2 );
		// Yoast SEO and Rank Math print their own; Rank Math takes its og:url and
		// structured data from the one address, Yoast asks for each.
		add_filter( 'wpseo_canonical', array( self::class, 'canonical_url' ) );
		add_filter( 'wpseo_opengraph_url', array( self::class, 'canonical_url' ) );
		add_filter( 'wpseo_schema_graph', array( self::class, 'structured_data' ) );
		add_filter( 'rank_math/frontend/canonical', array( self::class, 'canonical_url' ) );
		// Before core's redirect_canonical (10), which would send the 404 to the bare page.
		add_action( 'template_redirect', array( self::class, 'refuse_unknown_vehicle' ), 1 );
		add_filter( 'pll_translation_url', array( self::class, 'translation_url' ) );
		add_filter( 'wp_headers', array( self::class, 'uncached_with_password' ) );
		add_action( 'post_updated', array( self::class, 'retire_pages_on_password' ), 10, 3 );
	}

	/**
	 * `wp_headers`: /vehicle-details/{slug}/ of a vehicle with a password is sent
	 * uncached, as WordPress sends a post with one. The page itself has none, so
	 * core cannot tell. Nor is any page kept that a visitor who has entered a
	 * password reads: what it opened can show on every one of them.
	 *
	 * @param mixed $headers The response headers.
	 * @return mixed
	 */
	public static function uncached_with_password( $headers ) {
		if ( ! is_array( $headers ) ) {
			return $headers;
		}
		$vehicle = '' !== (string) get_query_var( 'mhmrentiva_vehicle_slug', '' ) ? self::get_routed_vehicle_id() : 0;
		$private = ( defined( 'COOKIEHASH' ) && isset( $_COOKIE[ 'wp-postpass_' . COOKIEHASH ] ) )
			|| ( $vehicle > 0 && '' !== (string) get_post_field( 'post_password', $vehicle, 'raw' ) );
		return $private ? array_merge( $headers, wp_get_nocache_headers() ) : $headers;
	}

	/**
	 * `post_updated`: a vehicle that got, changed or lost its password must not go
	 * on being served from HTML cached before it.
	 *
	 * @param int   $post_id The post.
	 * @param mixed $after   After the update.
	 * @param mixed $before  Before the update.
	 */
	public static function retire_pages_on_password( $post_id, $after, $before ): void {
		unset( $post_id );
		if ( $after instanceof \WP_Post && $before instanceof \WP_Post
			&& 'mhmrentiva_vehicle' === $after->post_type
			&& (string) $after->post_password !== (string) $before->post_password ) {
			self::flush_all_html_caches();
		}
	}

	/**
	 * `template_redirect`: /vehicle-details/{slug}/ is WordPress's own 404 when the
	 * slug names no vehicle this page would show. The address resolves to the page
	 * itself, so without this it answered 200 and stayed in search engines.
	 */
	public static function refuse_unknown_vehicle(): void {
		if ( '' === (string) get_query_var( 'mhmrentiva_vehicle_slug', '' ) ) {
			return;
		}
		if ( ! \MHMRentiva\Admin\Core\ShortcodeUrlManager::is_shortcode_page( self::SHORTCODE ) || self::get_routed_vehicle_id() > 0 ) {
			return;
		}

		global $wp_query;
		$wp_query->set_404();
		status_header( 404 );
		nocache_headers();
		add_filter( 'do_redirect_guess_404_permalink', '__return_false' );
		remove_action( 'template_redirect', 'redirect_canonical' );
	}

	/**
	 * Polylang's address of this page in another language (the language menu, the
	 * alternate links for search engines) is the translated details page; the
	 * vehicle the visitor is looking at goes with it.
	 *
	 * @param mixed $url The translated page, null when there is none.
	 * @return mixed
	 */
	public static function translation_url( $url ) {
		$slug = sanitize_title( (string) get_query_var( 'mhmrentiva_vehicle_slug', '' ) );
		if ( ! is_string( $url ) || '' === $slug ) {
			return $url;
		}
		$pages = array_map( 'get_permalink', \MHMRentiva\Admin\Core\ShortcodeUrlManager::get_page_ids( self::SHORTCODE ) );

		return in_array( $url, $pages, true ) ? \MHMRentiva\Admin\Core\ShortcodeUrlManager::with_vehicle( $url, $slug ) : $url;
	}

	/**
	 * The vehicle page's document title names the vehicle the URL routes to
	 * (/vehicle-details/{slug}/): one page serves every car, so without this
	 * each tab, search result and shared link reads the page's own title.
	 * Only on that page, and only for a vehicle the page would show.
	 *
	 * @param mixed $parts wp_get_document_title()'s parts.
	 * @return mixed
	 */
	public static function document_title_parts( $parts ) {
		if ( ! is_array( $parts ) ) {
			return $parts;
		}
		if ( ! \MHMRentiva\Admin\Core\ShortcodeUrlManager::is_shortcode_page( self::SHORTCODE ) ) {
			return $parts;
		}
		$vehicle = self::get_routed_vehicle_id();
		if ( $vehicle < 1 ) {
			return $parts;
		}
		// Plain text: tags out first, then entities decoded (an entity-encoded
		// "&lt;b&gt;" in a title is text, not a tag). The joined title is escaped
		// by core's own `document_title` filter (esc_html, default-filters.php).
		$parts['title'] = html_entity_decode( wp_strip_all_tags( get_the_title( $vehicle ) ), ENT_QUOTES, 'UTF-8' );
		return $parts;
	}

	/**
	 * The address of the vehicle page this request shows, '' on any other page
	 * and for a vehicle the page would not show.
	 */
	private static function routed_vehicle_url(): string {
		if ( '' === (string) get_query_var( 'mhmrentiva_vehicle_slug', '' ) || ! \MHMRentiva\Admin\Core\ShortcodeUrlManager::is_shortcode_page( self::SHORTCODE ) ) {
			return '';
		}

		return \MHMRentiva\Admin\Core\ShortcodeUrlManager::vehicle_page_url( self::get_routed_vehicle_id() );
	}

	/**
	 * The address search engines should keep for this page: the vehicle's own. One
	 * page serves every car, so each of them named that one page and read as a
	 * copy of it.
	 *
	 * @param mixed $url The address of the page; empty when none is to be printed.
	 * @return mixed
	 */
	public static function canonical_url( $url ) {
		$vehicle_url = is_string( $url ) && '' !== $url ? self::routed_vehicle_url() : '';

		return '' !== $vehicle_url ? $vehicle_url : $url;
	}

	/**
	 * `get_canonical_url`: core asks it about any post, not only the page shown.
	 *
	 * @param mixed $url  The address of the post.
	 * @param mixed $post The post.
	 * @return mixed
	 */
	public static function canonical_of_page( $url, $post ) {
		return $post instanceof \WP_Post && get_queried_object_id() === $post->ID ? self::canonical_url( $url ) : $url;
	}

	/**
	 * `wpseo_schema_graph`: Yoast's structured data names the page (`@id`, `url`)
	 * and its parts (`…#breadcrumb`) by the address of the details page.
	 *
	 * @param mixed $graph The pieces.
	 * @return mixed
	 */
	public static function structured_data( $graph ) {
		// On the front page that address is the site's own, which other pieces carry.
		$vehicle_url = is_array( $graph ) && ! is_front_page() ? self::routed_vehicle_url() : '';
		if ( '' === $vehicle_url ) {
			return $graph;
		}
		$page_url = (string) get_permalink( get_queried_object_id() );
		array_walk_recursive(
			$graph,
			static function ( &$value ) use ( $page_url, $vehicle_url ): void {
				if ( is_string( $value ) && ( $value === $page_url || str_starts_with( $value, $page_url . '#' ) ) ) {
					$value = $vehicle_url . substr( $value, strlen( $page_url ) );
				}
			}
		);

		return $graph;
	}

	/**
	 * The nonce-checked request (VerifiedRequest), or a JSON error.
	 */
	private static function verified_request(): VerifiedRequest {
		if ( ! check_ajax_referer( 'mhmrentiva_vd_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'mhm-rentiva' ) ) );
		}
		return VerifiedRequest::from( $_POST );
	}

	/**
	 * A vehicle this visitor may read, offered for rental, or a JSON error.
	 * The vehicle page's and the availability calendar's endpoints share it.
	 */
	public static function requested_vehicle( VerifiedRequest $req ): int {
		$vehicle_id = $req->int( 'vehicle_id' );
		// Published and public, its password (if any) entered -- an unreadable vehicle is
		// indistinguishable from a missing one. These endpoints answer about rental
		// days and prices, which a transfer-only vehicle does not have.
		if ( $vehicle_id <= 0
			|| ! \MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper::is_readable_by_visitor( $vehicle_id )
			|| ! \MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper::allows_service( $vehicle_id, 'rental' ) ) {
			wp_send_json_error( array( 'message' => __( 'Vehicle not found.', 'mhm-rentiva' ) ) );
		}
		// The sample's page is public, so it is named, not hidden.
		if ( \MHMRentiva\Admin\Vehicle\Samples\SampleGate::refuses( $vehicle_id ) ) {
			wp_send_json_error( array( 'message' => \MHMRentiva\Admin\Vehicle\Samples\SampleGate::message() ) );
		}
		return $vehicle_id;
	}

	/**
	 * @param list<array<string, mixed>> $months
	 */
	public static function months_html( array $months ): string {
		$html = '';
		foreach ( $months as $month ) {
			$html .= (string) Templates::render( 'partials/rvs/calendar-month', array( 'calendar' => $month ), true );
		}
		return $html;
	}

	/**
	 * Two months from year/month, for the vehicle page's month navigation.
	 */
	public static function ajax_months(): void {
		$req = self::verified_request();
		// The availability calendar's month navigation allowance: one bucket for
		// both public month endpoints, so a visitor cannot walk months unbounded.
		\MHMRentiva\Admin\Core\SecurityHelper::check_rate_limit_or_die( 'calendar_months', 60, 60, __( 'Too many requests. Please wait.', 'mhm-rentiva' ) );
		$vehicle_id = self::requested_vehicle( $req );
		if ( $vehicle_id <= 0 ) {
			return;
		}
		$year  = $req->int( 'year' );
		$month = $req->int( 'month' );
		if ( $year < 2000 || $year > 2100 || $month < 1 || $month > 12 ) {
			wp_send_json_error( array( 'message' => __( 'Invalid month.', 'mhm-rentiva' ) ) );
		}
		$window = VehicleDetailsView::window( self::posted_window( $req ) );
		$months = VehicleDetailsView::months( $vehicle_id, sprintf( '%04d-%02d-01', $year, $month ), $window );
		wp_send_json_success( array( 'html' => self::months_html( $months ) ) );
	}

	/**
	 * The booking card for a new window: total, breakdown, continue link,
	 * availability, and the months around it -- the page's own partials.
	 */
	public static function ajax_quote(): void {
		$req = self::verified_request();
		// Same allowance as the booking form's price endpoint: a visitor trying a
		// few date ranges fires a request per change.
		\MHMRentiva\Admin\Core\SecurityHelper::check_rate_limit_or_die( 'vehicle_quote', 30, 60, __( 'Too many price requests. Please wait.', 'mhm-rentiva' ) );
		$vehicle_id = self::requested_vehicle( $req );
		if ( $vehicle_id <= 0 ) {
			return;
		}

		$window       = VehicleDetailsView::window( self::posted_window( $req ) );
		$booking      = VehicleDetailsView::booking( $vehicle_id, array(), $window );
		$months       = VehicleDetailsView::months( $vehicle_id, $window['pickup_date'], $window );
		$alternatives = VehicleDetailsView::alternatives( $vehicle_id, $booking, $window );

		// Dates the server cannot price (wrong order) carry no total, days or
		// breakdown: the card shows the message alone. A taken car carries none
		// either, but its daily price.
		$priced  = ! empty( $booking['priced'] );
		$taken   = ! empty( $booking['taken'] );
		$totaled = $priced && ! $taken;

		wp_send_json_success(
			array(
				'priced'            => $priced,
				// The card's one switch: daily price instead of the total block.
				'taken'             => $taken,
				'daily_html'        => (string) $booking['daily_html'],
				'days'              => $totaled ? (int) $booking['days'] : 0,
				'total_html'        => $totaled ? (string) $booking['breakdown']['total']['html'] : '',
				'breakdown_html'    => $totaled ? (string) Templates::render( 'partials/rvs/breakdown', array(
					'breakdown'   => $booking['breakdown'],
					'collapsible' => true,
				), true ) : '',
				// The deposit bullet for the quoted window: a late pickup on a
				// vehicle whose remainder is paid online takes no deposit.
				'deposit_text'      => (string) $booking['deposit_text'],
				'continue_url'      => (string) $booking['continue_url'],
				'available'         => (bool) $booking['available'],
				'message'           => (string) $booking['message'],
				// Free vehicles for a taken window: the data, and the box's markup.
				'alternatives'      => $alternatives,
				'alternatives_html' => self::alternatives_html( $alternatives, $vehicle_id ),
				'months_html'       => self::months_html( $months ),
				// The window actually quoted, so the fields show what the total is for.
				'window'            => $window,
			)
		);
	}

	/**
	 * The booking card's suggestions box content (partials/vehicle-details/alternatives):
	 * the one markup the page renders on first load and the quote answers with.
	 * '' without suggestions, so the box stays :empty.
	 *
	 * @param array<int, array<string, mixed>> $alternatives VehicleDetailsView::alternatives().
	 * @param int                              $vehicle_id   The page's vehicle: part of each title id, so two vehicle roots on a page never share one.
	 */
	public static function alternatives_html( array $alternatives, int $vehicle_id ): string {
		if ( array() === $alternatives ) {
			return '';
		}
		return trim(
			(string) Templates::render(
				'partials/vehicle-details/alternatives',
				array(
					'alternatives' => $alternatives,
					'vehicle_id'   => $vehicle_id,
				),
				true
			)
		);
	}

	/**
	 * The posted window; VehicleDetailsView::window() validates each value.
	 * No pickup location: the car has its own.
	 *
	 * @return array<string, string>
	 */
	private static function posted_window( VerifiedRequest $req ): array {
		$window = array();
		foreach ( array( 'pickup_date', 'pickup_time', 'return_date' ) as $key ) {
			$window[ $key ] = $req->text( $key );
		}
		return $window;
	}

	protected static function get_shortcode_tag(): string {
		return self::SHORTCODE;
	}

	protected static function get_template_path(): string {
		return 'shortcodes/vehicle-details';
	}

	protected static function get_default_attributes(): array {
		return array(
			'vehicle_id'             => '',
			'show_gallery'           => '1',
			'show_features'          => '1',
			'show_pricing'           => '1',
			'show_booking'           => '1',
			'show_calendar'          => '1',
			// The Rental conditions section.
			'show_conditions'        => '1',
			'show_price'             => '1',
			'show_booking_button'    => '1',
			'show_favorite_button'   => '1',
			'show_compare_button'    => '1',
			// The rating line, the reviews section and the
			// similar section; an empty limit keeps the template's mobile 6 / desktop 3.
			'show_rating'            => '1',
			'show_reviews'           => '1',
			'show_similar_vehicles'  => '1',
			'similar_vehicles_limit' => '',
			'class'                  => '',
		);
	}

	protected static function get_css_filename(): string {
		return 'vehicle-details.css';
	}

	/**
	 * The nested rating form's assets go by each render's show_reviews, not only the
	 * first one's: the parent's own enqueue runs once a page, and on a cache hit the
	 * nested shortcode never runs.
	 *
	 * @param array<string, mixed> $atts Shortcode attributes.
	 */
	protected static function enqueue_assets_once( array $atts = array() ): void {
		parent::enqueue_assets_once( $atts );

		// The template's rule: empty is the default (on).
		$show_reviews = strtolower( (string) ( $atts['show_reviews'] ?? '' ) );
		if ( in_array( $show_reviews, array( '', '1', 'true', 'yes', 'on' ), true ) ) {
			VehicleRatingForm::enqueue_nested_assets();
		}
	}

	/**
	 * The rvs page: the vehicle stylesheet (card, calendar, breakdown, dialog
	 * underneath), the dialog module, favourites/compare, the date picker and
	 * the page script. The old vehicle-details.css / .js are not loaded here.
	 *
	 * @param array<string, mixed> $atts Shortcode attributes.
	 */
	protected static function enqueue_assets( array $atts = array() ): void {
		AssetManager::enqueue_core_js();
		AssetManager::enqueue_rvs_vehicle_styles();
		AssetManager::enqueue_rvs_dialog();
		AssetManager::enqueue_vehicle_interactions();
		\MHMRentiva\Admin\Core\Assets\DatepickerAssets::enqueue();

		wp_enqueue_script( 'mhm-rentiva-rvs-vehicle-js' );
		wp_localize_script(
			'mhm-rentiva-rvs-vehicle-js',
			'mhmRentivaVehicle',
			array(
				'ajax_url' => admin_url( 'admin-ajax.php' ),
				// Authorizes only public reads (months, the booking-card quote), so it
				// stays real in an editor preview like the other public-read nonces.
				'nonce'    => wp_create_nonce( 'mhmrentiva_vd_nonce' ),
				// The return moves to pickup + this many days when pickup passes it
				// (the search strip's rule, Settings > Booking).
				'min_days' => BookingForm::min_rental_days(),
				// The card's calendars read the vehicle's day states from
				// REST vehicles/{id}/blocked-dates (6.6.2), as the booking form does.
				'rest_url' => rest_url( 'mhm-rentiva/v1/' ),
				'i18n'     => array(
					'error'     => __( 'Something went wrong. Please try again.', 'mhm-rentiva' ),
					/* translators: %s: number of rental days. */
					'days_one'  => __( '%s day total', 'mhm-rentiva' ),
					/* translators: %s: number of rental days. */
					'days_many' => __( '%s days total', 'mhm-rentiva' ),
				),
			)
		);
	}

	protected static function get_js_filename(): string {
		return 'vehicle-details.js';
	}

	protected static function get_script_object_name(): string {
		return 'mhmRentivaVehicleDetails';
	}

	protected static function get_localized_strings(): array {
		return array(
			'loading'        => __( 'Loading...', 'mhm-rentiva' ),
			'error_occurred' => __( 'An error occurred', 'mhm-rentiva' ),
			'try_again'      => __( 'Please try again', 'mhm-rentiva' ),
			'book_now'       => __( 'Book Now', 'mhm-rentiva' ),
			'view_gallery'   => __( 'View Gallery', 'mhm-rentiva' ),
		);
	}

	protected static function get_localized_data(): array {
		$data          = parent::get_localized_data();
		$data['nonce'] = wp_create_nonce( 'mhmrentiva_vd_nonce' );
		return $data;
	}

	protected static function prepare_template_data( array $atts ): array {
		// An explicit id is checked by the shared rule; the URL slug is only consulted
		// when none is given. Neither a rejected id nor a missing context renders the
		// page skeleton: render_template() draws a short empty state instead.
		$given  = (int) ( $atts['vehicle_id'] ?? 0 );
		$routed = 0 === $given ? self::get_routed_vehicle_id() : 0;

		// The vehicle's own page asks for its password; nothing else of it is drawn.
		$locked = 0 === $given ? PreviewSamples::awaiting_password( $routed ) : 0;
		if ( $locked > 0 ) {
			return array(
				'vehicle_id'     => 0,
				'locked_vehicle' => $locked,
			);
		}

		[ $vehicle_id, $badge ] = PreviewSamples::resolve_vehicle( $given, $routed );
		if ( $vehicle_id <= 0 ) {
			return array(
				'vehicle_id'            => 0,
				self::PREVIEW_BADGE_KEY => $badge,
			);
		}

		$vehicle = get_post( $vehicle_id );

		// Public shortcode: an unpublished vehicle renders as "not found" rather
		// than exposing its title, gallery, specification and price to anyone
		// who knows or guesses the ID.
		if ( ! $vehicle || $vehicle->post_type !== 'mhmrentiva_vehicle' || $vehicle->post_status !== 'publish' ) {
			return self::get_default_template_data( $atts );
		}

		$template_data = array(
			'vehicle_id'      => $vehicle_id,
			// Behind a password no list shows it: neither the favorites nor the comparison.
			'is_listed'       => \MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper::is_publicly_readable( $vehicle_id ),
			'atts'            => $atts,
			'view'            => VehicleDetailsView::build( $vehicle_id, $atts, UnifiedSearch::values( false ) ),
			// A transfer-only vehicle, and a sample for a visitor, keeps its page but gets no rental booking card.
			'rental_bookable' => \MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper::allows_service( $vehicle_id, 'rental' )
				&& ! \MHMRentiva\Admin\Vehicle\Samples\SampleGate::refuses( $vehicle_id ),
			'is_favorite'     => \MHMRentiva\Admin\Frontend\Shortcodes\VehiclesList::is_favorite( $vehicle_id ),
			'is_in_compare'   => class_exists( CompareService::class ) ? CompareService::is_in_compare( $vehicle_id ) : false,
		);

		$template_data[ self::PREVIEW_BADGE_KEY ] = $badge;

		return $template_data;
	}

	/**
	 * WordPress's own form: its text, translation, cookie and filters. It returns
	 * to the permalink and says "Invalid password." only to a visitor coming from
	 * it; a vehicle's permalink redirects to this page, so for the form's sake the
	 * permalink is this page's address, with the rental dates it was opened with.
	 */
	private static function password_form( int $vehicle_id ): string {
		$vehicle = get_post( $vehicle_id );
		if ( ! $vehicle instanceof \WP_Post ) {
			return '';
		}

		$query_args = array();
		wp_parse_str( (string) wp_parse_url( add_query_arg( array() ), PHP_URL_QUERY ), $query_args );
		$here    = \MHMRentiva\Plugin::vehicle_redirect_url( $vehicle, $query_args );
		$address = static fn( $link, $post ) => $post instanceof \WP_Post && $post->ID === $vehicle_id ? $here : $link;

		add_filter( 'post_type_link', $address, PHP_INT_MAX, 2 );
		try {
			return get_the_password_form( $vehicle );
		} finally {
			remove_filter( 'post_type_link', $address, PHP_INT_MAX );
		}
	}

	/**
	 * The badge (if any) is prefixed by the base class; a missing vehicle is a short
	 * empty state, never the page skeleton and never an internal path.
	 *
	 * @param array<string,mixed> $template_data Prepared template data.
	 */
	protected static function render_template( array $template_data ): string {
		if ( (int) ( $template_data['vehicle_id'] ?? 0 ) > 0 ) {
			return parent::render_template( $template_data );
		}

		$locked = (int) ( $template_data['locked_vehicle'] ?? 0 );
		if ( $locked > 0 ) {
			return '<div class="rvs-vd-locked"><div class="rvs-empty rvs-state" data-rvs-empty="vehicle_locked">' . self::password_form( $locked ) . '</div></div>';
		}

		// A badge with no vehicle is the invalid-vehicle badge: it already says what
		// to check, so no second, contradictory instruction follows it. (Outside a
		// preview the badge is '' and the visitor's neutral state below is drawn.)
		$badge      = (string) ( $template_data[ self::PREVIEW_BADGE_KEY ] ?? '' );
		$badge_html = '' !== $badge ? RenderContext::badge( $badge ) : '';
		if ( '' !== $badge_html ) {
			return $badge_html;
		}

		$is_preview = RenderContext::current()->is_preview();
		if ( $is_preview ) {
			return StateBox::html(
				array(
					'title' => __( 'No vehicle selected', 'mhm-rentiva' ),
					'text'  => __( 'Set a vehicle ID in the widget settings, or place this widget on a vehicle page.', 'mhm-rentiva' ),
					'state' => 'vehicle_missing',
				)
			);
		}

		return StateBox::html(
			array(
				'kicker'       => __( 'Vehicle not found', 'mhm-rentiva' ),
				'title'        => __( 'This vehicle could not be shown', 'mhm-rentiva' ),
				'text'         => __( 'It may have been removed, or the link may be wrong.', 'mhm-rentiva' ),
				'action_label' => __( 'Browse cars', 'mhm-rentiva' ),
				'action_url'   => StateBox::browse_url(),
				'state'        => 'vehicle_missing',
			)
		);
	}

	/**
	 * The vehicle the URL names (SEO sub-path slug), or 0.
	 */
	private static function get_routed_vehicle_id(): int {
		// Support SEO-friendly sub-path routing: /vehicle-details/car-slug/ → mhmrentiva_vehicle_slug
		// query var, registered via Plugin::register_vehicle_rewrite_rules() +
		// add_rewrite_tag('%mhmrentiva_vehicle_slug%', ...). The URL itself is unchanged;
		// only the internal query-var name carries the plugin prefix.
		$get_slug = sanitize_title( get_query_var( 'mhmrentiva_vehicle_slug', '' ) );
		if ( '' !== $get_slug ) {
			// Use get_posts() instead of get_page_by_path() — the latter is designed for
			// hierarchical post types and can return unexpected results for CPTs.
			$matches = get_posts( array(
				'post_type'      => 'mhmrentiva_vehicle',
				'post_status'    => 'publish',
				'name'           => $get_slug,
				'posts_per_page' => 1,
				'no_found_rows'  => true,
				'fields'         => 'ids',
				'meta_query'     => array(
					\MHMRentiva\Admin\Core\Utilities\MetaQueryHelper::get_active_vehicle_meta_query(),
				),
			) );
			if ( ! empty( $matches ) ) {
				return (int) $matches[0];
			}
		}
		return 0;
	}

	/**
	 * The vehicle's cache key includes the vehicle the URL names: every
	 * /vehicle-details/{slug}/ page shares one page id.
	 *
	 * @return array<string, mixed>
	 */
	protected static function cache_request_factors(): array {
		$factors                 = parent::cache_request_factors();
		$factors['vehicle_slug'] = (string) get_query_var( 'mhmrentiva_vehicle_slug', '' );
		return $factors;
	}

	/**
	 * Days the vehicle is taken between $from and $to (inclusive, `Y-m-d`):
	 * the shared calendar rule, so the grid agrees with search and booking.
	 * The calendar is a guide; the booking card checks the exact window with
	 * Util::check_availability().
	 *
	 * @return list<string>
	 */
	public static function booked_dates( int $vehicle_id, string $from, string $to ): array {
		return \MHMRentiva\Admin\Booking\Helpers\BookingConflicts::calendar_days( $vehicle_id, $from, $to );
	}

	/**
	 * Gallery attachment ids, displayable ones only (legacy keys included).
	 *
	 * @return list<int>
	 */
	public static function gallery_ids( int $vehicle_id ): array {
		return array_values( array_map( static fn( array $image ): int => (int) $image['id'], self::get_gallery( $vehicle_id ) ) );
	}

	private static function get_gallery( int $vehicle_id ): array {
		// prefix-rename:ignore-start
		// Try multiple possible meta keys for compatibility.
		//
		// This was a three-rung fallback and the 6.0.0 rename collapsed two of the
		// rungs onto one name -- '_mhm_rentiva_gallery_images' and
		// '_mhm_gallery_images' both become '_mhmrentiva_gallery_images', so the
		// list read as a duplicate and a rung was silently lost. Both pre-rename
		// spellings are listed explicitly, because a site that has not run the
		// 13's migration still stores its gallery under one of them and would
		// otherwise render no gallery at all.
		$keys = array(
			'_mhmrentiva_gallery_images',
			'_mhm_rentiva_gallery_images',
			'_mhm_gallery_images',
			'_mhmrentiva_gallery',
			'_mhm_rentiva_gallery',
		);
		// prefix-rename:ignore-end
		$gallery_data = '';

		foreach ( $keys as $key ) {
			$val = get_post_meta( $vehicle_id, $key, true );
			if ( ! empty( $val ) ) {
				$gallery_data = $val;
				break;
			}
		}

		if ( empty( $gallery_data ) ) {
			return array();
		}

		$gallery_ids = \MHMRentiva\Admin\Vehicle\Meta\VehicleGallery::normalize_gallery( $gallery_data );

		$gallery = array();
		foreach ( $gallery_ids as $item ) {
			$id = \MHMRentiva\Admin\Vehicle\Meta\VehicleGallery::entry_id( $item );
			if ( $id > 0 && \MHMRentiva\Admin\Vehicle\Meta\VehicleGallery::is_displayable_image( $vehicle_id, $id ) ) {
				$gallery[] = array(
					'id'        => $id,
					'url'       => wp_get_attachment_image_url( $id, 'medium' ),
					'url_large' => wp_get_attachment_image_url( $id, 'large' ),
					'url_full'  => wp_get_attachment_image_url( $id, 'full' ),
					'alt'       => get_post_meta( $id, '_wp_attachment_image_alt', true ) ?: '',
				);
			}
		}
		return $gallery;
	}

	private static function get_default_template_data( array $atts ): array {
		unset( $atts );
		return array( 'vehicle_id' => 0 );
	}
}
