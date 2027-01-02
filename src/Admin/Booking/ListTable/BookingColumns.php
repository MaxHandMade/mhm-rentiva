<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\ListTable;

if (!defined('ABSPATH')) {
    exit;
}






use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Resource\BookingResources;
use MHMRentiva\Admin\Core\Utilities\OccupancyMapService;
use MHMRentiva\Admin\Core\ListTable\ListScreenLayout;
use MHMRentiva\Admin\Payment\Core\Money;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\PickupBox;
use MHMRentiva\Admin\Payment\Pickup\PickupPayment;
use MHMRentiva\Admin\Payment\Pickup\PickupView;
use MHMRentiva\Admin\Payment\Pickup\PickupWords;
use MHMRentiva\Admin\Customers\CustomerIdentity;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Admin list-table rendering/sorting needs controlled aggregate queries over booking meta.
final class BookingColumns {



	/**
	 * Flag to prevent infinite loop in title filter
	 */
	private static $in_title_filter = false;

	/**
	 * Safe sanitize text field that handles null values
	 * Includes wp_unslash for WPCS compliance with superglobal sanitization
	 */
	public static function sanitize_text_field_safe( $value ) {
		if ( $value === null || $value === '' ) {
			return '';
		}
		return sanitize_text_field( wp_unslash( (string) $value ) );
	}

	/**
	 * Filter and calendar params of the bookings list screen, registered on
	 * WordPress's `query_vars` whitelist (see register_query_vars()) so the
	 * readers below can use get_query_var() instead of reaching into $_GET.
	 *
	 * Same mechanism SearchResults uses for its public filter params — the fix
	 * the accepted approach. It matters here because these are display
	 * parameters of a bookmarkable admin URL: they change no state, and
	 * nonce-gating them would break shareable sorted/filtered links, so neither
	 * a nonce nor an annotation over a raw $_GET read is the right answer.
	 *
	 * `mhmrentiva_month`/`mhmrentiva_year` drive the booking calendar's prev/next navigation.
	 * They carry the plugin prefix rather than the bare `month`/`year` they used
	 * to: registering an unprefixed `month` on a global whitelist would collide
	 * with any other plugin doing the same, and `year` is already one of core's
	 * own public query vars (it filters the query by date).
	 *
	 * @var array<int, string>
	 */
	private const PUBLIC_QUERY_VARS = array(
		'mhmrentiva_booking_status',
		'mhmrentiva_payment_status',
		'mhmrentiva_payment_gateway',
		'mhmrentiva_booking_id',
		'mhmrentiva_license_plate',
		'mhmrentiva_month',
		'mhmrentiva_year',
		'mhmrentiva_customer_email',
		'mhmrentiva_customer_id',
		// View engine: which face of the screen is active. Same
		// bookmarkable-display-parameter reasoning as the params above.
		'mhmrentiva_view',
		// The remainder notices' lists (RemainingAdminNotices::FILTER_VAR).
		'mhmrentiva_remaining',
	);

	/**
	 * Faces this screen offers, in display order. Bookings has no cards face.
	 *
	 * @var array<int, string>
	 */
	private const VIEWS = array( 'list', 'calendar' );

	/** Characters of a customer's name the list shows before "…". */
	public const LIST_NAME_LENGTH = 40;

	/**
	 * `query_vars` filter callback.
	 *
	 * @param array<int, string> $vars Registered public query vars.
	 * @return array<int, string>
	 */
	public static function register_query_vars( array $vars ): array {
		return array_values( array_unique( array_merge( $vars, self::PUBLIC_QUERY_VARS ) ) );
	}

	/**
	 * Read sanitized query string value.
	 *
	 * A `null` sentinel default distinguishes "param absent from the request"
	 * from "param present but empty", matching the previous isset() semantics.
	 *
	 * @param string $key Query parameter key.
	 * @param string $default Default value.
	 * @return string
	 */
	private static function get_query_text( string $key, string $default = '' ): string {
		$value = get_query_var( $key, null );
		if ( null === $value || is_array( $value ) ) {
			return $default;
		}

		return sanitize_text_field( wp_unslash( (string) $value ) );
	}

	/**
	 * Read integer query parameter.
	 *
	 * @param string $key Query parameter key.
	 * @param int    $default Default value.
	 * @return int
	 */
	private static function get_query_int( string $key, int $default = 0 ): int {
		$value = get_query_var( $key, null );
		if ( null === $value || is_array( $value ) || '' === $value ) {
			return $default;
		}

		return absint( wp_unslash( (string) $value ) );
	}

	/**
	 * Whitelisted view-face getter — the ONLY way this screen's code reads
	 * `mhmrentiva_view`. Anything outside VIEWS (including an absent param)
	 * resolves to 'list', so the list-face guards below have a single safe
	 * default to reason about.
	 */
	public static function get_current_view(): string {
		$view = self::get_query_text( 'mhmrentiva_view' );
		return in_array( $view, self::VIEWS, true ) ? $view : 'list';
	}

	public static function register(): void {
		add_filter( 'query_vars', array( self::class, 'register_query_vars' ) );
		add_filter( 'manage_mhmrentiva_booking_posts_columns', array( self::class, 'columns' ) );
		add_action( 'manage_mhmrentiva_booking_posts_custom_column', array( self::class, 'render' ), 10, 2 );
		add_filter( 'manage_edit-mhmrentiva_booking_sortable_columns', array( self::class, 'sortable' ) );
		add_filter( 'default_hidden_columns', array( self::class, 'default_hidden_columns' ), 10, 2 );
		add_action( 'pre_get_posts', array( self::class, 'apply_sorting' ) );
		add_action( 'restrict_manage_posts', array( self::class, 'status_filter' ) );
		add_action( 'pre_get_posts', array( self::class, 'apply_status_filter' ) );
		add_action( 'restrict_manage_posts', array( self::class, 'booking_id_filter' ) );
		add_action( 'restrict_manage_posts', array( self::class, 'license_plate_filter' ) );
		add_action( 'pre_get_posts', array( self::class, 'apply_custom_filters' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_scripts' ) );
		add_filter( 'the_title', array( self::class, 'modify_booking_title' ), 10, 2 );
		// "Approve" row action -- the only per-row link
		// surface this screen has (the in-place transform added no
		// row-level links of its own), so it goes into the same native
		// post_row_actions slot core's Edit/Quick Edit/Trash/View already
		// use, rather than a second link location.
		add_filter( 'post_row_actions', array( self::class, 'add_approve_row_action' ), 10, 2 );
		add_filter( 'post_class', array( self::class, 'add_completed_row_class' ), 10, 3 );
		// Layout blocks print from ListScreenLayout's server-side seams, which
		// fire INSIDE `.wrap` — the header slot after the page <h1>, the face
		// slot after the list table. They used to print from `admin_notices`
		// (above `.wrap`) and get dragged into place by jQuery afterwards,
		// which is exactly the layout jump this seam removes. Priority alone
		// decides the visual order now; there is no relocation script left.

		// Optional UI extras; now enabled by default (safe after export form fix)
		if ( apply_filters( 'mhmrentiva_enable_booking_admin_extras', true ) ) {
			add_action( ListScreenLayout::HEADER_ACTION, array( self::class, 'add_booking_stats_cards' ) );
		}
		// Chips are the status filter UI itself (not an "extra"): they replace
		// the old dropdown and must survive the extras filter being disabled.
		add_action( ListScreenLayout::HEADER_ACTION, array( self::class, 'status_chips' ), 15 );
		// One toolbar row carrying the view toggle and, when a Pro subscriber
		// answers the neutral seam, its actions — the flex row jQuery used to
		// build with wrapAll() is server markup now.
		add_action( ListScreenLayout::HEADER_ACTION, array( self::class, 'render_toolbar_row' ), 5 );
		// Calendar face (view engine) — replaces the retired
		// add_booking_calendar(). Genuine always-on Lite functionality (a
		// screen FACE, not a Pro teaser), so — like the toolbar row above —
		// it is unconditional rather than gated behind the extras filter the
		// old renderer sat inside.
		add_action( ListScreenLayout::FACE_ACTION, array( self::class, 'render_calendar_view' ), 20 );
	}

	/**
	 * Add 'status-completed' CSS class to completed booking rows.
	 *
	 * @param string[] $classes  Existing CSS classes.
	 * @param string[] $css_class Additional classes passed to get_post_class().
	 * @param int      $post_id  Post ID.
	 * @return string[]
	 */
	public static function add_completed_row_class( array $classes, array $css_class, int $post_id ): array {
		if ( get_post_type( $post_id ) !== 'mhmrentiva_booking' ) {
			return $classes;
		}
		$status = get_post_meta( $post_id, '_mhmrentiva_status', true );
		if ( $status === 'completed' ) {
			$classes[] = 'status-completed';
		}
		return $classes;
	}

	/**
	 * `post_row_actions` filter callback -- adds the "Approve" link
	 * for `pending` bookings only, and "Reject" beside it when the booking is a
	 * rental request that waits for an answer. Styling (green pill/button
	 * look) lives in the stylesheet; this emits plain markup: `rv-bkl-approve` class
	 * + `data-booking-id`, consumed by assets/js/admin/booking-approve.js.
	 *
	 * Placed FIRST in the returned array (rather than appended) so it reads
	 * as the primary action for a booking awaiting approval, ahead of
	 * Edit/Quick Edit/Trash/View.
	 *
	 * @param array<string, string> $actions Existing row actions.
	 * @param \WP_Post              $post    The row's post.
	 * @return array<string, string>
	 */
	public static function add_approve_row_action( array $actions, \WP_Post $post ): array {
		if ( 'mhmrentiva_booking' !== $post->post_type ) {
			return $actions;
		}

		// Core applies post_row_actions unconditionally in the Trash view too
		// (it only hides Edit there) -- without this check the link would
		// render for a trashed booking, whose _mhmrentiva_status meta is
		// untouched by trashing and still reads PENDING below. Bookings are
		// only ever created with post_status 'publish' (every
		// wp_insert_post()/wp_update_post() call across
		// ManualBookingMetaBox/BookingEditMetaBox/Util.php uses it) --
		// 'private'/'pending' appear only as defensive inclusions in a few
		// READ-side aggregate queries elsewhere in this file, never as a
		// state a booking actually reaches. Restricting to the one real
		// state a live booking has rejects every non-publish state (trash,
		// draft, auto-draft, future) in a single check.
		if ( 'publish' !== $post->post_status ) {
			return $actions;
		}

		// Status::get() folds a missing/unrecognized meta value to PENDING --
		// the same canonical fold the chip counts and the occupancy map use
		// (OccupancyMapService's docblock). Reading the raw meta value here
		// instead would disagree with what the status column right next to
		// this link already displays.
		if ( Status::PENDING !== Status::get( $post->ID ) ) {
			return $actions;
		}

		$approve = array(
			'mhmrentiva_approve' => sprintf(
				'<a href="#" class="rv-bkl-approve" data-booking-id="%d">%s</a>',
				absint( $post->ID ),
				esc_html__( 'Approve', 'mhm-rentiva' )
			),
		);
		if ( PayAtPickup::is_marked( $post->ID ) && PickupBox::may_reject( $post->ID ) ) {
			$approve['mhmrentiva_reject'] = sprintf(
				'<a href="#" class="rv-bkl-reject" data-booking-id="%d">%s</a>',
				absint( $post->ID ),
				esc_html__( 'Reject', 'mhm-rentiva' )
			);
		}

		return $approve + $actions;
	}

	public static function columns( array $cols ): array {
		// Keep title; move date column to the end
		$date = $cols['date'] ?? null;
		unset( $cols['date'] );

		// The title cell already shows "Name - phone" (modify_booking_title)
		// and carries the row actions — it IS the customer column, the header
		// now says so. License Plate lives as the sub-line of Vehicle; Days as
		// the sub-line of Dates (their standalone columns are gone). Every
		// remaining column is visible by default except the three listed in
		// default_hidden_columns() — user decision 2026-12-01, which narrowed
		// the 2026-08-10 "everything visible" one after measuring 1200 px.
		$cols['title'] = __( 'Customer', 'mhm-rentiva' );

		$cols['mhmrentiva_booking_id']        = __( 'Booking ID', 'mhm-rentiva' );
		$cols['mhmrentiva_booking_vehicle']   = __( 'Vehicle', 'mhm-rentiva' );
		$cols['mhmrentiva_booking_dates']     = __( 'Dates', 'mhm-rentiva' );
		$cols['mhmrentiva_booking_total']     = __( 'Total', 'mhm-rentiva' );
		$cols['mhmrentiva_booking_deposit']   = __( 'Deposit Amount', 'mhm-rentiva' );
		$cols['mhmrentiva_booking_remaining'] = __( 'Remaining Amount', 'mhm-rentiva' );
		$cols['mhmrentiva_booking_payment']   = __( 'Payment', 'mhm-rentiva' );
		$cols['mhmrentiva_booking_status']    = __( 'Status', 'mhm-rentiva' );
		$cols['mhmrentiva_booking_type']      = __( 'Booking Type', 'mhm-rentiva' );

		if ( $date !== null ) {
			$cols['date'] = $date;
		}
		return $cols;
	}


	/**
	 * Columns a first-time user does not see until Screen Options turns them on.
	 *
	 * Measured at a 1200 px window (Turkish, Pro active): the list has 983 px
	 * and its twelve columns need 1333 px before a word has to split, so
	 * "Remaining Amount" broke as "Remainin-g" and dates as "30.11.202/6".
	 * These three give back 379 px (146 + 130 + 103), which fits. WordPress
	 * consults this only while the user has never saved Screen Options for the
	 * screen, so anyone who already chose their columns keeps them.
	 *
	 * @param string[]   $hidden Hidden column IDs.
	 * @param \WP_Screen $screen Current screen.
	 * @return string[]
	 */
	public static function default_hidden_columns( array $hidden, $screen ): array {
		if ( ! $screen instanceof \WP_Screen || 'edit-mhmrentiva_booking' !== $screen->id ) {
			return $hidden;
		}

		return array_values(
			array_unique(
				array_merge(
					$hidden,
					array( 'mhmrentiva_booking_id', 'mhmrentiva_booking_type', 'mhmrentiva_booking_deposit' )
				)
			)
		);
	}

	public static function enqueue_scripts( string $hook ): void {
		global $post_type;

		// Load only on booking list page
		if ( $hook === 'edit.php' && $post_type === 'mhmrentiva_booking' ) {
			// KPI strip markup/styling now comes from the ui-core kit.
			\MHMRentiva\Admin\Core\AssetManager::enqueue_kit( 'admin' );

			wp_enqueue_style(
				'mhm-rentiva-shared-admin',
				MHMRENTIVA_PLUGIN_URL . 'src-react/shared/admin.css',
				array(),
				\MHMRentiva\Admin\Core\AssetManager::get_file_version( 'src-react/shared/admin.css' )
			);

			// Load simple calendar CSS
			wp_enqueue_style(
				'mhm-rentiva-simple-calendars',
				MHMRENTIVA_PLUGIN_URL . 'assets/css/components/calendars.css',
				array( 'mhm-rentiva-css-variables' ),
				\MHMRentiva\Admin\Core\AssetManager::get_file_version( 'assets/css/components/calendars.css' )
			);

			wp_enqueue_style(
				'mhm-rentiva-booking-calendar',
				MHMRENTIVA_PLUGIN_URL . 'assets/css/admin/booking-calendar.css',
				array( 'mhm-rentiva-css-variables', 'mhm-rentiva-simple-calendars' ),
				\MHMRentiva\Admin\Core\AssetManager::get_file_version( 'assets/css/admin/booking-calendar.css' )
			);

			// Screen skin: toggle + occupancy matrix + approve action.
			// Declared as a dependency of booking-list.css below so it loads
			// after the base calendar files but before the screen skin.
			wp_enqueue_style(
				'mhm-rentiva-occupancy-matrix',
				MHMRENTIVA_PLUGIN_URL . 'assets/css/admin/occupancy-matrix.css',
				array( 'mhm-rentiva-simple-calendars', 'mhm-rentiva-booking-calendar' ),
				\MHMRentiva\Admin\Core\AssetManager::get_file_version( 'assets/css/admin/occupancy-matrix.css' )
			);

			// Refined skin — now declares its dependency chain explicitly
			// (it used to declare none, unlike vehicle-list.css's equivalent,
			// so load order relied on call order alone).
			wp_enqueue_style(
				'mhm-rentiva-booking-list',
				MHMRENTIVA_PLUGIN_URL . 'assets/css/admin/booking-list.css',
				array( 'mhm-rentiva-shared-admin', 'mhm-rentiva-simple-calendars', 'mhm-rentiva-booking-calendar', 'mhm-rentiva-occupancy-matrix' ),
				\MHMRentiva\Admin\Core\AssetManager::get_file_version( 'assets/css/admin/booking-list.css' )
			);

			// assets/js/admin/booking-calendar.js is NOT enqueued here
			// (retired): it drove the old aggregate grid's month-nav
			// by querying DOM ids (`monthYear`/`calendarDays`/`prevMonth`/
			// `nextMonth`) that renderer never actually printed — the markup
			// used `.calendar-nav-btn`/`.calendar-current` instead, so the
			// script's querySelectors always returned null and it early-
			// returned on every load. It was already dead before this
			// retirement; FleetOccupancyMatrix's month-nav is server-rendered
			// links (add_query_arg()), no JS needed. File left on disk
			// (unreferenced) rather than deleted — cheap to revert if wrong.

			// Note: rely on WordPress core bulk-action behavior to avoid interference.

			// Add body class
			add_filter( 'admin_body_class', array( self::class, 'add_body_class' ) );

			// Filters UX: auto-submit on change
			wp_enqueue_script(
				'mhm-rentiva-booking-list-filters',
				MHMRENTIVA_PLUGIN_URL . 'assets/js/admin/booking-list-filters.js',
				array( 'jquery' ),
				\MHMRentiva\Admin\Core\AssetManager::get_file_version( 'assets/js/admin/booking-list-filters.js' ),
				true
			);

			// Calendar day popup behavior (rendered by render_calendar_view()
			// via the shared FleetOccupancyMatrix renderer's popup partial).
			wp_enqueue_script(
				'mhm-rentiva-booking-popup',
				MHMRENTIVA_PLUGIN_URL . 'assets/js/admin/booking-popup.js',
				array( 'jquery' ),
				\MHMRentiva\Admin\Core\AssetManager::get_file_version( 'assets/js/admin/booking-popup.js' ),
				true
			);

			wp_localize_script(
				'mhm-rentiva-booking-popup',
				'mhmBookingPopup',
				array(
					'i18n' => array(
						'bookingsOnThisDay' => __( 'bookings on this day', 'mhm-rentiva' ),
						'customer'          => __( 'Customer', 'mhm-rentiva' ),
						'pickup'            => __( 'Pickup', 'mhm-rentiva' ),
						'returnLabel'       => __( 'Return', 'mhm-rentiva' ),
						'total'             => __( 'Total', 'mhm-rentiva' ),
						'editBooking'       => __( 'Edit Booking', 'mhm-rentiva' ),
					),
				)
			);

			// "Approve" row action. Own small script rather
			// than folded into booking-list-filters.js: that file is layout/
			// filter-submit plumbing with no AJAX writes in it anywhere, and
			// this is the one write endpoint on this screen -- keeping it
			// in its own file keeps the guard-carrying network call isolated
			// and easy to find/remove independently of the layout script.
			wp_enqueue_script(
				'mhm-rentiva-booking-approve',
				MHMRENTIVA_PLUGIN_URL . 'assets/js/admin/booking-approve.js',
				array( 'jquery' ),
				\MHMRentiva\Admin\Core\AssetManager::get_file_version( 'assets/js/admin/booking-approve.js' ),
				true
			);

			wp_localize_script(
				'mhm-rentiva-booking-approve',
				'mhmBookingApprove',
				array(
					'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
					'nonce'       => wp_create_nonce( 'mhmrentiva_approve_booking' ),
					'rejectNonce' => wp_create_nonce( 'mhmrentiva_reject_request' ),
					'i18n'        => array(
						'approve'       => __( 'Approve', 'mhm-rentiva' ),
						'approving'     => __( 'Approving…', 'mhm-rentiva' ),
						'approved'      => __( 'Booking approved.', 'mhm-rentiva' ),
						'failed'        => __( 'This booking could not be approved. It may have changed — reload the list.', 'mhm-rentiva' ),
						'reject'        => __( 'Reject', 'mhm-rentiva' ),
						'rejecting'     => __( 'Rejecting…', 'mhm-rentiva' ),
						'rejected'      => __( 'Request rejected.', 'mhm-rentiva' ),
						'rejectFailed'  => \MHMRentiva\Admin\Booking\Actions\BookingApproveAjax::reject_failed_message(),
						'confirmReject' => PickupBox::reject_question(),
					),
				)
			);
		}
	}

	public static function add_body_class( string $classes ): string {
		$classes .= ' mhm-booking-list';

		// View engine: face-scoped visibility CSS keys off this class
		// (booking-list.css); 'list' carries no face class at all.
		$view = self::get_current_view();
		if ( 'calendar' === $view ) {
			$classes .= ' mhm-view-calendar';
		}

		return $classes;
	}

	public static function render( string $column, int $post_id ): void {
		switch ( $column ) {
			case 'mhmrentiva_booking_id':
				echo '<span class="booking-id">#' . esc_html( mhmrentiva_get_display_id( $post_id ) ) . '</span>';
				break;

			case 'mhmrentiva_booking_vehicle':
				// Check both old and new meta keys
				$vehicle_id = (int) ( get_post_meta( $post_id, '_mhmrentiva_booking_vehicle_id', true ) ?: get_post_meta( $post_id, '_mhmrentiva_vehicle_id', true ) );
				if ( $vehicle_id ) {
					$vehicle_title = get_the_title( $vehicle_id );
					$vehicle_link  = get_edit_post_link( $vehicle_id );
					echo '<div class="vehicle-info">';
					if ( $vehicle_link ) {
						echo '<span class="vehicle-name"><a href="' . esc_url( $vehicle_link ) . '">' . esc_html( $vehicle_title ) . '</a></span>';
					} else {
						echo '<span class="vehicle-name">' . esc_html( $vehicle_title ) . '</span>';
					}
					// Plate sub-line. `_mhmrentiva_license_plate` is the key the
					// vehicle editor actually writes (measured: the old
					// `_mhmrentiva_vehicle_plate` read here had zero rows, so
					// this sub-line rendered empty while a standalone License
					// Plate column carried the data — that column is gone now).
					$vehicle_plate = get_post_meta( $vehicle_id, '_mhmrentiva_license_plate', true )
						?: get_post_meta( $vehicle_id, '_mhmrentiva_vehicle_plate', true );
					if ( $vehicle_plate ) {
						echo '<span class="vehicle-plate">' . esc_html( $vehicle_plate ) . '</span>';
					}
					echo '</div>';
				} else {
					$booked = BookingResources::label_of( $post_id );
					echo '' !== $booked ? '<div class="vehicle-info"><span class="vehicle-name">' . esc_html( $booked ) . '</span></div>' : '—';
				}
				break;

			case 'mhmrentiva_booking_dates':
				// Check both old and new meta keys
				$pickup_date  = get_post_meta( $post_id, '_mhmrentiva_booking_pickup_date', true ) ?: get_post_meta( $post_id, '_mhmrentiva_pickup_date', true );
				$pickup_time  = get_post_meta( $post_id, '_mhmrentiva_booking_pickup_time', true ) ?: get_post_meta( $post_id, '_mhmrentiva_pickup_time', true ) ?: get_post_meta( $post_id, '_mhmrentiva_start_time', true );
				$dropoff_date = get_post_meta( $post_id, '_mhmrentiva_booking_dropoff_date', true ) ?: get_post_meta( $post_id, '_mhmrentiva_dropoff_date', true );
				$dropoff_time = get_post_meta( $post_id, '_mhmrentiva_booking_dropoff_time', true ) ?: get_post_meta( $post_id, '_mhmrentiva_dropoff_time', true ) ?: get_post_meta( $post_id, '_mhmrentiva_end_time', true );

				if ( $pickup_date && $dropoff_date ) {
					// Normalize date format (convert to DD.MM.YYYY format)
					$formatted_pickup  = self::format_date_for_display( $pickup_date );
					$formatted_dropoff = self::format_date_for_display( $dropoff_date );

					echo '<div class="date-info">';
					// Show date and time information together
					$pickup_datetime = $formatted_pickup;
					if ( $pickup_time ) {
						$pickup_datetime .= ', ' . esc_html( $pickup_time );
					}

					$dropoff_datetime = $formatted_dropoff;
					if ( $dropoff_time ) {
						$dropoff_datetime .= ', ' . esc_html( $dropoff_time );
					}

					echo '<div class="date-range">' . esc_html( $pickup_datetime . ' - ' . $dropoff_datetime ) . '</div>';

					// Day count sub-line (its standalone column is gone).
					$days = (int) ( get_post_meta( $post_id, '_mhmrentiva_booking_rental_days', true ) ?: get_post_meta( $post_id, '_mhmrentiva_rental_days', true ) );
					if ( $days > 0 ) {
						/* translators: %d: number of rental days */
						echo '<div class="date-days">' . esc_html( sprintf( _n( '%d day', '%d days', $days, 'mhm-rentiva' ), $days ) ) . '</div>';
					}
					echo '</div>';
				} else {
					echo '—';
				}
				break;

			case 'mhmrentiva_booking_total':
				// Check both old and new meta keys
				$total = (float) ( get_post_meta( $post_id, '_mhmrentiva_booking_total_price', true ) ?: get_post_meta( $post_id, '_mhmrentiva_total_price', true ) );
				if ( $total > 0 ) {
					echo '<span class="total-amount">' . esc_html( self::format_price( $total ) ) . '</span>';
				} else {
					echo '—';
				}
				break;

			case 'mhmrentiva_booking_deposit':
				// Check payment type
				$payment_type = get_post_meta( $post_id, '_mhmrentiva_payment_type', true );

				if ( 'deposit' === $payment_type ) {
					// Get deposit amount (already calculated)
					$deposit_amount = get_post_meta( $post_id, '_mhmrentiva_deposit_amount', true );

					if ( $deposit_amount && $deposit_amount > 0 ) {
						echo '<span class="deposit-amount">' . esc_html( self::format_price( floatval( $deposit_amount ) ) ) . '</span>';
					} else {
						echo '—';
					}
				} else {
					// Full payment made
					echo '—';
				}
				break;

			case 'mhmrentiva_booking_remaining':
				if ( PayAtPickup::is_marked( $post_id ) ) {
					self::render_pickup_debt( $post_id );
					break;
				}

				// Check payment type and amounts
				$payment_type = get_post_meta( $post_id, '_mhmrentiva_payment_type', true );

				if ( 'deposit' === $payment_type ) {
					// Get remaining amount (already calculated)
					$remaining_amount = get_post_meta( $post_id, '_mhmrentiva_remaining_amount', true );

					// A cancelled or refunded booking's leftover balance is no
					// longer collected: keep the figure, drop the debt styling.
					$is_void = in_array( Status::get( $post_id ), array( Status::CANCELLED, Status::REFUNDED ), true );

					if ( $remaining_amount && $remaining_amount > 0 && $is_void ) {
						echo '<span class="remaining-amount is-void">' . esc_html( self::format_price( floatval( $remaining_amount ) ) ) . '</span>';
					} elseif ( $remaining_amount && $remaining_amount > 0 ) {
						echo '<span class="remaining-amount">' . esc_html( self::format_price( floatval( $remaining_amount ) ) ) . '</span>';
					} else {
						echo '<span class="remaining-amount paid">' . esc_html__( 'Paid', 'mhm-rentiva' ) . '</span>';
					}
				} else {
					self::render_full_payment_debt( $post_id );
				}
				break;

			case 'mhmrentiva_booking_status':
				$status = Status::get( $post_id );
				$label  = Status::get_label( $status );
				echo '<span class="badge status-' . esc_attr( $status ) . '">' . esc_html( $label ) . '</span>';
				if ( PickupView::WAITING === PickupView::state( $post_id ) ) {
					$answer_by = PickupView::deadline_text( $post_id );
					if ( PickupView::lapsed_but_paid( $post_id ) ) {
						echo '<span class="mhm-answer-by is-late">' . esc_html( PickupView::lapsed_but_paid_text() ) . '</span>';
					} elseif ( '' !== $answer_by ) {
						/* translators: %s: date and time a rental request is to be answered by. */
						echo '<span class="mhm-answer-by">' . esc_html( sprintf( __( 'until %s', 'mhm-rentiva' ), $answer_by ) ) . '</span>';
					}
				}
				break;

			case 'mhmrentiva_booking_payment':
				// Check both old and new meta keys
				// The derived payment view (PaymentView): a paid deposit that still
				// owes reads "Partially paid"; the current key wins over the legacy
				// one (the old order here read the legacy key first).
				$status    = \MHMRentiva\Admin\Booking\Core\PaymentView::status( $post_id );
				$amount    = \MHMRentiva\Admin\Payment\Core\PaymentState::forBooking( $post_id )->ownPaid();
				$currency  = (string) ( get_post_meta( $post_id, '_mhmrentiva_booking_payment_currency', true ) ?: get_post_meta( $post_id, '_mhmrentiva_payment_currency', true ) );
				$gateway   = (string) ( get_post_meta( $post_id, '_mhmrentiva_booking_payment_gateway', true ) ?: get_post_meta( $post_id, '_mhmrentiva_payment_gateway', true ) );
				$receiptId = (int) ( get_post_meta( $post_id, '_mhmrentiva_booking_offline_receipt_id', true ) ?: get_post_meta( $post_id, '_mhmrentiva_offline_receipt_id', true ) );

				if ( '' === $currency ) {
					$currency = \MHMRentiva\Admin\Core\CurrencyHelper::get_currency_code();
				}

				echo '<div class="payment-info">';
				$label       = \MHMRentiva\Admin\Booking\Core\PaymentView::label( $status );
				$status_slug = sanitize_html_class( $status );

				// Paid at pickup: what is still to be collected, and since when.
				$pickup_state = PickupView::state( $post_id );
				$pickup_label = PickupView::payment_label( $pickup_state, PickupWords::of_booking( (int) $post_id ) );
				if ( '' !== $pickup_label ) {
					$label       = $pickup_label;
					$status_slug = match ( $pickup_state ) {
						PickupView::UNMARKED => 'not_marked',
						PickupView::CLOSED => 'cancelled',
						default => 'at_pickup',
					};
					$amount = PickupView::CLOSED === $pickup_state ? 0 : PickupPayment::due_minor( $post_id );
				}
				echo '<span class="badge payment-status-' . esc_attr( $status_slug ) . '">' . esc_html( $label ) . '</span>';

				if ( $amount > 0 ) {
					$val = number_format_i18n( (float) Money::toMajor( (int) $amount ), Money::decimals() );
					echo '<div class="amount">' . esc_html( $val . ' ' . strtoupper( $currency ) ) . '</div>';
				}

				$gw = $gateway !== '' ? $gateway : ( $receiptId ? 'offline' : '' );
				if ( '' !== $pickup_state || \MHMRentiva\Admin\Core\Utilities\BookingQueryHelper::reference_order_id( (int) $post_id ) > 0 ) {
					// Same words as the payment box: the order's own method.
					$gateway_label = \MHMRentiva\Admin\Payment\Core\PaymentMethodLabel::for_booking( (int) $post_id )['label'];
					if ( '' !== $gateway_label ) {
						echo '<span class="mhm-gateway-pill">' . esc_html( $gateway_label ) . '</span>';
					}
				} elseif ( $gw !== '' ) {
					$gateway_label = self::get_payment_gateway_label( $gw );
					echo '<span class="mhm-gateway-pill">' . esc_html( $gateway_label ) . '</span>';
				}
				echo '</div>';
				break;

			case 'mhmrentiva_booking_type':
				$is_transfer = (bool) get_post_meta( $post_id, '_mhmrentiva_transfer_origin_id', true );
				$is_manual   = get_post_meta( $post_id, '_mhmrentiva_booking_type', true ) === 'manual';

				if ( $is_transfer ) {
					echo '<span class="booking-type transfer">&#x2708; ' . esc_html__( 'Transfer', 'mhm-rentiva' ) . '</span>';
				} else {
					echo '<span class="booking-type rental">&#x1F697; ' . esc_html__( 'Rental', 'mhm-rentiva' ) . '</span>';
				}

				if ( $is_manual ) {
					echo '<span class="booking-type-manual-badge" title="' . esc_attr__( 'Manual entry', 'mhm-rentiva' ) . '">M</span>';
				}
				break;
		}
	}

	/**
	 * The Remaining Amount of a booking that is paid in one go: all of it until
	 * the payment came, as the payment column beside it says.
	 */
	private static function render_full_payment_debt( int $post_id ): void {
		$payment = \MHMRentiva\Admin\Booking\Core\PaymentView::status( $post_id );
		$total   = (float) ( get_post_meta( $post_id, '_mhmrentiva_total_price', true ) ?: get_post_meta( $post_id, '_mhmrentiva_booking_total_price', true ) );

		if ( 'refunded' === $payment ) {
			echo '<span class="remaining-amount refunded">' . esc_html__( 'Refunded', 'mhm-rentiva' ) . '</span>';
		} elseif ( in_array( $payment, array( 'paid', 'partially_paid', 'partially_refunded' ), true ) ) {
			echo '<span class="remaining-amount paid">' . esc_html__( 'Paid', 'mhm-rentiva' ) . '</span>';
		} elseif ( $total <= 0 ) {
			// Nothing was asked for it, so nothing was paid either.
			echo '<span class="remaining-amount">&mdash;</span>';
		} else {
			$is_void = in_array( Status::get( $post_id ), array( Status::CANCELLED, Status::REFUNDED ), true );
			echo '<span class="remaining-amount' . ( $is_void ? ' is-void' : '' ) . '">' . esc_html( self::format_price( $total ) ) . '</span>';
		}
	}

	/** The Remaining Amount of a booking paid at pickup: all of it, until it was received. */
	private static function render_pickup_debt( int $post_id ): void {
		$state = PickupView::state( $post_id );
		if ( PickupView::REFUNDED === $state ) {
			echo '<span class="remaining-amount refunded">' . esc_html__( 'Refunded', 'mhm-rentiva' ) . '</span>';
		} elseif ( PickupView::CLOSED === $state ) {
			echo '<span class="remaining-amount is-void">' . esc_html( PickupView::due_text( $post_id ) ) . '</span>';
		} elseif ( PickupView::owes( $post_id ) ) {
			echo '<span class="remaining-amount at-pickup">' . esc_html( PickupView::due_text( $post_id ) ) . '</span>';
		} else {
			echo '<span class="remaining-amount paid">' . esc_html__( 'Paid', 'mhm-rentiva' ) . '</span>';
		}
	}

	public static function sortable( array $cols ): array {
		$cols['mhmrentiva_booking_total']   = 'mhmrentiva_booking_total';
		$cols['mhmrentiva_booking_dates']   = 'mhmrentiva_booking_dates';
		$cols['mhmrentiva_booking_payment'] = 'mhmrentiva_booking_payment';
		return $cols;
	}

	public static function apply_sorting( \WP_Query $q ): void {
		if ( ! is_admin() || ! $q->is_main_query() ) {
			return;
		}
		if ( ( $q->get( 'post_type' ) ?? '' ) !== 'mhmrentiva_booking' ) {
			return;
		}

		$orderby = $q->get( 'orderby' );
		if ( $orderby === 'mhmrentiva_booking_total' ) {
			// Check both old and new meta keys
			$q->set(
				'meta_query',
				array(
					'relation' => 'OR',
					array(
						'key'     => '_mhmrentiva_booking_total_price',
						'compare' => 'EXISTS',
					),
					array(
						'key'     => '_mhmrentiva_total_price',
						'compare' => 'EXISTS',
					),
				)
			);
			$q->set( 'orderby', 'meta_value_num' );
		} elseif ( $orderby === 'mhmrentiva_booking_dates' ) {
			// Check both old and new meta keys
			$q->set(
				'meta_query',
				array(
					'relation' => 'OR',
					array(
						'key'     => '_mhmrentiva_booking_start_ts',
						'compare' => 'EXISTS',
					),
					array(
						'key'     => '_mhmrentiva_start_ts',
						'compare' => 'EXISTS',
					),
				)
			);
			$q->set( 'orderby', 'meta_value_num' );
		} elseif ( $orderby === 'mhmrentiva_booking_payment' ) {
			// A derived amount has no column to sort on. The sort
			// moves to _mhmrentiva_total_price, which IS stored. Sorting by the
			// retired key produced an empty result set on every site, so this
			// is a repair, not a behaviour change.
			$q->set(
				'meta_query',
				array(
					array(
						'key'     => '_mhmrentiva_total_price',
						'compare' => 'EXISTS',
					),
				)
			);
			$q->set( 'orderby', 'meta_value_num' );
		}
	}

	/**
	 * Toolbar action links above the booking list — a neutral extension seam.
	 *
	 * With no subscriber the filter returns an empty array and NOTHING is
	 * rendered, container included. Each subscriber-provided item is
	 * array{label: string, url: string, class?: string}.
	 */
	public static function toolbar_actions(): void {
		global $pagenow, $post_type;

		if ( $pagenow !== 'edit.php' || $post_type !== 'mhmrentiva_booking' ) {
			return;
		}

		self::render_toolbar_actions( self::toolbar_action_items() );
	}

	/**
	 * Renders a fetched set of toolbar action items.
	 *
	 * Split out of toolbar_actions() so render_toolbar_row() can fetch the
	 * seam's items once via toolbar_action_items() and hand the same array
	 * both to the "do we need a wrapper" check and to this renderer, instead
	 * of asking the accessor — and firing
	 * `mhmrentiva_booking_list_toolbar_actions` — a second time in the same
	 * request.
	 *
	 * @param array<int, array{label: string, url: string, class?: string}> $actions Toolbar actions.
	 */
	private static function render_toolbar_actions( array $actions ): void {
		if ( empty( $actions ) ) {
			return;
		}

		echo '<div class="rv-bkl-toolbar">';
		foreach ( $actions as $action ) {
			if ( empty( $action['label'] ) || empty( $action['url'] ) ) {
				continue;
			}
			$class = 'button rv-bkl-toolbar__btn' . ( empty( $action['class'] ) ? '' : ' ' . $action['class'] );
			printf(
				'<a class="%s" href="%s">%s</a>',
				esc_attr( $class ),
				esc_url( $action['url'] ),
				esc_html( $action['label'] )
			);
		}
		echo '</div>';
	}

	/**
	 * The toolbar seam's items.
	 *
	 * Fetches — and fires `mhmrentiva_booking_list_toolbar_actions` — exactly
	 * once per call. render_toolbar_row() is the seam's only production
	 * caller: it needs the items to decide whether to open the
	 * `.rv-bkl-toolbar-row` flex wrapper BEFORE it renders anything (an empty
	 * row would leave a stray box on a Lite install, which the neutral-seam
	 * contract forbids), so it fetches once here and hands that same array to
	 * render_toolbar_actions() rather than asking this accessor again.
	 * toolbar_actions() is the standalone public entry point tests use to
	 * exercise the seam in isolation; calling it directly still goes through
	 * this same accessor once.
	 *
	 * @return array<int, array{label: string, url: string, class?: string}>
	 */
	private static function toolbar_action_items(): array {
		/**
		 * Filters the action links rendered above the booking list table.
		 *
		 * @param array<int, array{label: string, url: string, class?: string}> $actions Toolbar actions.
		 */
		$actions = apply_filters( 'mhmrentiva_booking_list_toolbar_actions', array() );

		return is_array( $actions ) ? $actions : array();
	}

	/**
	 * The screen's top row: the view toggle, plus the Pro toolbar seam's
	 * actions when a subscriber answered it.
	 *
	 * Both blocks used to print separately into the `admin_notices` stream and
	 * booking-list-filters.js wrapped them into `.rv-bkl-toolbar-row` with
	 * jQuery `wrapAll()` after relocating them. Printing the wrapper here keeps
	 * that exact row markup (toggle first, seam actions second) without any
	 * script, and keeps the seam's contract intact: with no subscriber there is
	 * no row wrapper and no toolbar container at all, only the toggle.
	 */
	public static function render_toolbar_row(): void {
		global $pagenow, $post_type;

		if ( $pagenow !== 'edit.php' || $post_type !== 'mhmrentiva_booking' ) {
			return;
		}

		$actions     = self::toolbar_action_items();
		$has_toolbar = ! empty( $actions );

		if ( $has_toolbar ) {
			echo '<div class="rv-bkl-toolbar-row">';
		}

		self::render_view_toggle();
		self::render_toolbar_actions( $actions );

		if ( $has_toolbar ) {
			echo '</div>';
		}
	}

	/**
	 * Segmented view-switch control (List | Calendar) — view engine.
	 *
	 * Its own block rather than folded into toolbar_actions(): that method's
	 * neutral-seam contract is a house rule pinned by BookingToolbarSeamTest
	 * (renders NOTHING, container included, when no Pro subscriber adds
	 * actions — no empty box teasing an absent feature). The toggle is not
	 * that: it is genuine, always-on Lite functionality. render_toolbar_row()
	 * prints the two together inside one `.rv-bkl-toolbar-row` flex wrapper
	 * WHEN a Pro subscriber actually answers the seam; when nothing
	 * subscribes there is no wrapper and no `.rv-bkl-toolbar` in the DOM at
	 * all, and the toggle simply stands alone.
	 *
	 * Markup only (`rv-view-toggle` / `rv-view-toggle__btn` / `is-active`);
	 * styling lives in the stylesheet.
	 */
	public static function render_view_toggle(): void {
		global $pagenow, $post_type;

		if ( $pagenow !== 'edit.php' || $post_type !== 'mhmrentiva_booking' ) {
			return;
		}

		$current = self::get_current_view();
		$faces   = array(
			'list'     => __( 'List', 'mhm-rentiva' ),
			'calendar' => __( 'Calendar', 'mhm-rentiva' ),
		);

		echo '<div class="rv-view-toggle">';
		foreach ( $faces as $face => $label ) {
			$url   = 'list' === $face ? remove_query_arg( 'mhmrentiva_view' ) : add_query_arg( 'mhmrentiva_view', $face );
			$class = 'rv-view-toggle__btn' . ( $current === $face ? ' is-active' : '' );
			printf(
				'<a class="%s" href="%s">%s</a>',
				esc_attr( $class ),
				esc_url( $url ),
				esc_html( $label )
			);
		}
		echo '</div>';
	}

	/**
	 * Base URL for the chip strip: this screen's edit.php PLUS the active
	 * view context.
	 *
	 * The view toggle preserves context (it calls add_query_arg() on the
	 * CURRENT URL); the chips are built from a bare base, so without this a
	 * chip click on the Calendar face dropped `mhmrentiva_view` and silently
	 * returned the user to the List face. The calendar's month/year travel
	 * with it for the same reason — filtering must not also navigate you
	 * back to the current month.
	 */
	private static function chip_base(): string {
		$base = admin_url( 'edit.php?post_type=mhmrentiva_booking' );

		$view = self::get_current_view();
		if ( 'list' === $view ) {
			return $base;
		}

		$base = add_query_arg( 'mhmrentiva_view', $view, $base );
		foreach ( array( 'mhmrentiva_month', 'mhmrentiva_year' ) as $key ) {
			$value = self::get_query_int( $key );
			if ( $value > 0 ) {
				$base = add_query_arg( $key, $value, $base );
			}
		}

		return $base;
	}

	/**
	 * Status chip strip — replaces the old status dropdown.
	 *
	 * Same URL contract: each chip is a plain link carrying the registered
	 * `mhmrentiva_booking_status` public query var, consumed by
	 * apply_status_filter() unchanged, so old bookmarks keep working. Counts
	 * come from the canonical stats (DashboardService enumeration). Every
	 * status with a non-zero count gets a chip; the five core statuses are
	 * always shown so the strip does not jump around as data changes, while
	 * rare empty states (draft, no_show, ...) stay out of the way.
	 */
	public static function status_chips(): void {
		global $pagenow, $post_type;

		if ( $pagenow !== 'edit.php' || $post_type !== 'mhmrentiva_booking' ) {
			return;
		}

		$stats     = self::get_booking_stats();
		$by_status = is_array( $stats['by_status'] ?? null ) ? $stats['by_status'] : array();
		$current   = self::get_query_text( 'mhmrentiva_booking_status' );
		$base      = self::chip_base();

		$always_shown = array(
			Status::PENDING,
			Status::CONFIRMED,
			Status::IN_PROGRESS,
			Status::COMPLETED,
			Status::CANCELLED,
		);

		echo '<div class="rv-bkl-chips">';

		printf(
			'<a class="rv-bkl-chip%s" href="%s">%s <span class="rv-bkl-chip__count">%d</span></a>',
			'' === $current && '' === \MHMRentiva\Admin\Payment\Remaining\RemainingAdminNotices::active_filter() ? ' is-active' : '',
			esc_url( $base ),
			esc_html__( 'All', 'mhm-rentiva' ),
			(int) $stats['total']
		);

		foreach ( Status::allowed() as $status ) {
			$count = (int) ( $by_status[ $status ] ?? 0 );
			if ( 0 === $count && ! in_array( $status, $always_shown, true ) ) {
				continue;
			}

			printf(
				'<a class="rv-bkl-chip%s" href="%s">%s <span class="rv-bkl-chip__count">%d</span></a>',
				$current === $status ? ' is-active' : '',
				esc_url( add_query_arg( 'mhmrentiva_booking_status', $status, $base ) ),
				esc_html( Status::get_label( $status ) ),
				absint( $count )
			);
		}

		// Online bookings handed back with money still owed: the one finding
		// of the remainder notices that is also a chip of this list.
		\MHMRentiva\Admin\Payment\Remaining\RemainingAdminNotices::render_chip( $base );

		echo '</div>';
	}

	public static function status_filter( string $post_type ): void {
		if ( $post_type !== 'mhmrentiva_booking' ) {
			return;
		}

		// The status dropdown that used to render here became the chip strip
		// (status_chips()) — same registered query var, one filter UI.

		// Payment status filter — offers the statuses the row badges show
		// (PaymentView::status()), only those some booking actually has.
		$pcur   = self::get_query_text( 'mhmrentiva_payment_status' );
		$in_use = self::get_payment_statuses_in_use( 'trash' === get_query_var( 'post_status' ) );
		echo '<select name="mhmrentiva_payment_status" class="postform">';
		echo '  <option value="">' . esc_html__( 'All payments', 'mhm-rentiva' ) . '</option>';
		foreach ( \MHMRentiva\Admin\Booking\Core\PaymentView::statuses() as $s ) {
			if ( ! in_array( $s, $in_use, true ) && $pcur !== $s ) {
				continue;
			}
			$label = \MHMRentiva\Admin\Booking\Core\PaymentView::label( $s );
			echo '  <option value="' . esc_attr( $s ) . '"' . selected( $pcur, $s, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';

		// Payment gateway filter — enumerates the DISTINCT gateway values
		// bookings actually carry, not WC's full registered-gateway list
		// (bacs/cheque/cod/sandbox noise whose selection the apply logic
		// never even filtered by). Hidden entirely when no booking has a
		// gateway yet.
		$in_use = self::get_gateways_in_use();
		if ( ! empty( $in_use ) ) {
			$gcur = self::get_query_text( 'mhmrentiva_payment_gateway' );
			echo '<select name="mhmrentiva_payment_gateway" class="postform">';
			echo '  <option value="">' . esc_html__( 'All payment methods', 'mhm-rentiva' ) . '</option>';
			foreach ( $in_use as $gw ) {
				$label = self::get_payment_gateway_label( $gw );
				echo '  <option value="' . esc_attr( $gw ) . '"' . selected( $gcur, $gw, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select>';
		}
	}

	/**
	 * Derived payment statuses (PaymentView::status()) some booking has.
	 *
	 * @return array<int, string>
	 */
	private static function get_payment_statuses_in_use( bool $trash = false ): array {
		return array_values( array_unique( self::payment_status_by_booking( $trash ) ) );
	}

	/**
	 * PaymentView::status() of every booking, resolved in one query:
	 * booking ID => derived payment status.
	 *
	 * Mirrors status(): the current key wins over the legacy one, none is
	 * 'unpaid', the legacy values completed / processing / on-hold read as
	 * paid / pending / pending (PaymentView::LEGACY), and a paid deposit
	 * booking with a balance is partially paid. BookingPaymentFilterTest pins
	 * that the two agree. Each key is a key-restricted LEFT JOIN, so the cost
	 * is linear in the number of bookings; a meta_query OR over the two
	 * status keys is not (see the status chip note in apply_status_filter()).
	 * Auto-drafts are left out, and trash unless $trash (the Trash view lists
	 * only trashed bookings).
	 *
	 * @return array<int, string>
	 */
	private static function payment_status_by_booking( bool $trash ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT b.ID, CASE
                    WHEN b.status = 'paid'
                        AND b.payment_type = 'deposit'
                        AND CAST(COALESCE(NULLIF(b.remaining, ''), '0') AS DECIMAL(20,6)) > 0
                    THEN 'partially_paid'
                    ELSE b.status
                END AS payment_status
                FROM (
                    SELECT p.ID,
                        CASE COALESCE(NULLIF(ps1.meta_value, ''), NULLIF(ps2.meta_value, ''), 'unpaid')
                            WHEN 'completed' THEN 'paid'
                            WHEN 'processing' THEN 'pending'
                            WHEN 'on-hold' THEN 'pending'
                            ELSE COALESCE(NULLIF(ps1.meta_value, ''), NULLIF(ps2.meta_value, ''), 'unpaid')
                        END AS status,
                        pt.meta_value AS payment_type,
                        pr.meta_value AS remaining
                    FROM {$wpdb->posts} p
                    LEFT JOIN {$wpdb->postmeta} ps1 ON ps1.post_id = p.ID AND ps1.meta_key = %s
                    LEFT JOIN {$wpdb->postmeta} ps2 ON ps2.post_id = p.ID AND ps2.meta_key = %s
                    LEFT JOIN {$wpdb->postmeta} pt ON pt.post_id = p.ID AND pt.meta_key = %s
                    LEFT JOIN {$wpdb->postmeta} pr ON pr.post_id = p.ID AND pr.meta_key = %s
                    WHERE p.post_type = %s
                    AND p.post_status <> 'auto-draft' AND ( p.post_status = 'trash' ) = %d
                ) b",
				'_mhmrentiva_payment_status',
				'_mhmrentiva_booking_payment_status',
				'_mhmrentiva_payment_type',
				'_mhmrentiva_remaining_amount',
				'mhmrentiva_booking',
				$trash ? 1 : 0
			),
			ARRAY_A
		);

		$by_booking = array();
		foreach ( (array) $rows as $row ) {
			$by_booking[ (int) $row['ID'] ] = (string) $row['payment_status'];
		}

		return $by_booking;
	}

	/**
	 * DISTINCT payment gateway values present on non-trash bookings.
	 *
	 * @return array<int, string>
	 */
	private static function get_gateways_in_use(): array {
		$cached = wp_cache_get( 'mhmrentiva_booking_gateways_in_use' );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;
		$values = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT pm.meta_value FROM {$wpdb->postmeta} pm
                INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                WHERE pm.meta_key = %s AND pm.meta_value != ''
                AND p.post_type = %s AND p.post_status IN ('publish', 'private', 'pending') AND p.post_status != 'trash'
                ORDER BY pm.meta_value",
				'_mhmrentiva_payment_gateway',
				'mhmrentiva_booking'
			)
		);

		$values = array_values( array_filter( array_map( 'strval', (array) $values ) ) );
		wp_cache_set( 'mhmrentiva_booking_gateways_in_use', $values, '', 3600 );

		return $values;
	}

	public static function apply_status_filter( \WP_Query $q ): void {
		if ( ! is_admin() || ! $q->is_main_query() ) {
			return;
		}
		if ( ( $q->get( 'post_type' ) ?? '' ) !== 'mhmrentiva_booking' ) {
			return;
		}

		$meta = array();

		$booking_status_filter = self::get_query_text( 'mhmrentiva_booking_status' );
		if ( '' !== $booking_status_filter && in_array( $booking_status_filter, Status::allowed(), true ) ) {
			// Resolve the status by the SAME priority the chip counts use
			// (DashboardService::get_booking_stats()):
			// COALESCE(NULLIF(_mhmrentiva_status,''), NULLIF(_mhmrentiva_booking_status,''), 'pending').
			// The new key wins when set, the legacy key decides only when the
			// new key is absent/empty, and a row with neither is pending -- so
			// every booking lands in exactly one chip and the chip's list
			// agrees with its count (BookingStatsConsistencyTest).
			//
			// Do NOT express this priority as a nested meta_query again. That
			// was the previous shape: WP_Meta_Query compiles every
			// `key = value` clause under an OR into its own postmeta self-join
			// with no meta_key restriction, so the pending chip produced eight
			// joins, five unrestricted, and never returned on a site with 33
			// meta rows per booking (33^5 intermediate rows per booking; see
			// BookingStatusFilterQueryShapeTest). Two key-restricted LEFT JOINs
			// resolve the IDs once and the list query carries no join at all.
			global $wpdb;
			$status_ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT p.ID
                    FROM {$wpdb->posts} p
                    LEFT JOIN {$wpdb->postmeta} pm_s1 ON p.ID = pm_s1.post_id AND pm_s1.meta_key = %s
                    LEFT JOIN {$wpdb->postmeta} pm_s2 ON p.ID = pm_s2.post_id AND pm_s2.meta_key = %s
                    WHERE p.post_type = %s
                    AND p.post_status <> 'auto-draft' AND ( p.post_status = 'trash' ) = %d
                    AND COALESCE(NULLIF(pm_s1.meta_value, ''), NULLIF(pm_s2.meta_value, ''), 'pending') = %s",
					\MHMRentiva\Admin\Core\MetaKeys::BOOKING_STATUS,
					'_mhmrentiva_booking_status',
					'mhmrentiva_booking',
					'trash' === $q->get( 'post_status' ) ? 1 : 0,
					$booking_status_filter
				)
			);

			// An empty post__in means "no restriction" to WP_Query; array( 0 )
			// is how a chip with no matching booking lists nothing.
			$status_ids = array_values( array_unique( array_map( 'intval', $status_ids ) ) );
			$q->set( 'post__in', ! empty( $status_ids ) ? $status_ids : array( 0 ) );
		}
		$payment_status_filter = self::get_query_text( 'mhmrentiva_payment_status' );
		if ( in_array( $payment_status_filter, \MHMRentiva\Admin\Booking\Core\PaymentView::statuses(), true ) ) {
			// Same derivation as the row badge (PaymentView::status()), resolved
			// to IDs in one pass. Not a meta_query: an OR over the two status
			// keys compiles to unrestricted postmeta self-joins (see the status
			// chip note above).
			$payment_ids = array_keys(
				array_filter(
					self::payment_status_by_booking( 'trash' === $q->get( 'post_status' ) ),
					static fn ( string $status ): bool => $status === $payment_status_filter
				)
			);

			// Narrow the status chip's set instead of replacing it.
			$current = array_map( 'intval', (array) $q->get( 'post__in' ) );
			if ( ! empty( $current ) ) {
				$payment_ids = array_values( array_intersect( $current, $payment_ids ) );
			}
			$q->set( 'post__in', ! empty( $payment_ids ) ? $payment_ids : array( 0 ) );
		}
		$payment_gateway_filter = self::get_query_text( 'mhmrentiva_payment_gateway' );
		if ( '' !== $payment_gateway_filter ) {
			$val = $payment_gateway_filter;
			// Whitelist = the same in-use set the dropdown offers; the old
			// code special-cased 'woocommerce' and silently ignored every
			// other selection.
			if ( in_array( $val, self::get_gateways_in_use(), true ) ) {
				$meta[] = array(
					array(
						'key'     => '_mhmrentiva_payment_gateway',
						'value'   => $val,
						'compare' => '=',
					),
				);
			}
		}
		if ( ! empty( $meta ) ) {
			$meta['relation'] = 'AND';
			$q->set( 'meta_query', $meta );
		}
	}

	/**
	 * Return localized label for payment gateway.
	 */
	private static function get_payment_gateway_label( string $gateway ): string {
		$labels = array(
			'offline'       => __( 'Offline', 'mhm-rentiva' ),
			'woocommerce'   => __( 'Online Payment', 'mhm-rentiva' ),
			'bank_transfer' => __( 'Bank Transfer', 'mhm-rentiva' ),
			'cash'          => __( 'Cash', 'mhm-rentiva' ),
		);

		return $labels[ $gateway ] ?? ucwords( str_replace( '_', ' ', $gateway ) );
	}

	private static function format_price( float $price ): string {
		// Canonical currency formatting (WC-aware symbol/position/separators);
		// this screen must not hand-format money differently from the rest.
		return \MHMRentiva\Admin\Core\CurrencyHelper::format_price( $price, 2 );
	}

	/**
	 * Format date for display according to settings.
	 */
	private static function format_date_for_display( string $date ): string {
		if ( empty( $date ) ) {
			return '';
		}

		// Get date format from settings
		// ✅ Use SettingsCore::get() instead of removed BookingSettings method
		$date_format = \MHMRentiva\Admin\Settings\Core\SettingsCore::get( 'mhmrentiva_date_format', 'Y-m-d' );

		// If already in desired format, return as is
		if ( $date_format === 'DD.MM.YYYY' && preg_match( '/^\d{2}\.\d{2}\.\d{4}$/', $date ) ) {
			return $date;
		}

		if ( $date_format === 'YYYY-MM-DD' && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return $date;
		}

		// If in YYYY-MM-DD format, convert to desired format
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			$date_obj = \DateTime::createFromFormat( 'Y-m-d', $date );
			if ( $date_obj !== false ) {
				switch ( $date_format ) {
					case 'DD.MM.YYYY':
						return $date_obj->format( 'd.m.Y' );
					case 'YYYY-MM-DD':
						return $date_obj->format( 'Y-m-d' );
					case 'MM/DD/YYYY':
						return $date_obj->format( 'm/d/Y' );
					case 'DD-MM-YYYY':
						return $date_obj->format( 'd-m-Y' );
					default:
						return $date_obj->format( 'd.m.Y' );
				}
			}
		}

		// Try other formats as well
		$timestamp = strtotime( $date );
		if ( $timestamp !== false ) {
			return gmdate( 'd.m.Y', $timestamp );
		}

		// If none work, return original value
		return $date;
	}

	/**
	 * Output booking statistics cards.
	 */
	public static function add_booking_stats_cards(): void {
		global $pagenow, $post_type;

		// Show only on booking list page
		if ( $pagenow !== 'edit.php' || $post_type !== 'mhmrentiva_booking' ) {
			return;
		}

		// Get statistics data
		$stats = self::get_booking_stats();

		$cards = array(
			array(
				'label' => __( 'Total Bookings', 'mhm-rentiva' ),
				'value' => (string) $stats['total'],
				'icon'  => 'bookings',
				'sub'   => sprintf(
					/* translators: %s: number of bookings created this month. */
					__( '%s this month', 'mhm-rentiva' ),
					$stats['monthly']
				),
			),
			array(
				'label' => __( 'Pending', 'mhm-rentiva' ),
				'value' => (string) $stats['pending'],
				'icon'  => 'pending',
				// The only tone in this migration: "pending" is a state that asks
				// for action, and the label says so without the colour (WCAG 1.4.1).
				'tone'  => 'warning',
				'sub'   => sprintf(
					/* translators: %s: number of pending bookings created this week. */
					__( '%s this week', 'mhm-rentiva' ),
					$stats['pending_this_week']
				),
			),
			array(
				'label' => __( 'Completed', 'mhm-rentiva' ),
				'value' => (string) $stats['completed'],
				'icon'  => 'completed',
				'sub'   => sprintf(
					/* translators: %s: number of bookings completed this month. */
					__( '%s this month', 'mhm-rentiva' ),
					$stats['completed_this_month']
				),
			),
			array(
				'label' => __( 'Bookings Value This Month', 'mhm-rentiva' ),
				'value' => self::format_price( $stats['monthly_revenue'] ),
				'icon'  => 'revenue',
				'delta' => array(
					'direction' => $stats['revenue_trend'] > 0 ? 'up' : ( $stats['revenue_trend'] < 0 ? 'down' : 'flat' ),
					// Accessible name for the delta line (kit 0.13.0): the kit has no
					// text domain and cannot translate "increase"/"decrease"/"no
					// change" itself, so up vs. down would otherwise announce
					// identically to a screen reader (the arrow mark is aria-hidden).
					'label'     => $stats['revenue_trend'] > 0
						? __( 'increase', 'mhm-rentiva' )
						: ( $stats['revenue_trend'] < 0 ? __( 'decrease', 'mhm-rentiva' ) : __( 'no change', 'mhm-rentiva' ) ),
					'text'      => sprintf(
						/* translators: %s: percentage change against last month (magnitude only; direction is carried by the arrow). */
						__( '%s%% vs last month', 'mhm-rentiva' ),
						abs( $stats['revenue_trend'] )
					),
				),
				'sub'   => __( 'vs last month', 'mhm-rentiva' ),
			),
		);

		echo '<div class="mhmui-admin mhm-kpi-strip">';
		echo wp_kses_post( \MHMRentiva\Admin\Core\AssetManager::stats_grid_html( $cards, 4 ) );
		echo '</div>';
	}

	/**
	 * Collect booking statistics data.
	 *
	 * Status counts and monthly revenue come from DashboardService — the
	 * canonical source — so this band can never disagree with the dashboard
	 * (it used to carry its own copy of the SQL, publish-only and dual
	 * meta-key; the canonical definition won). Only the windowed sub-metrics
	 * (this-week/this-month breakdowns, revenue trend) live here, because
	 * this screen is their only consumer.
	 */
	public static function get_booking_stats(): array {
		// Try to get stats from cache
		$cache_key = 'mhmrentiva_booking_stats';
		$stats     = wp_cache_get( $cache_key );

		if ( false === $stats ) {
			global $wpdb;

			$dashboard = \MHMRentiva\Admin\Utilities\Dashboard\DashboardService::get_booking_stats();
			$metrics   = \MHMRentiva\Admin\Utilities\Dashboard\DashboardService::get_dashboard_metrics();

			// Pending bookings this week (check both old and new meta keys)
			$pending_this_week = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->postmeta} pm 
                 INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID 
                 WHERE p.post_type = %s AND p.post_status = %s 
                 AND ((pm.meta_key = %s AND pm.meta_value = %s) OR (pm.meta_key = %s AND pm.meta_value = %s))
                 AND p.post_date >= %s",
					'mhmrentiva_booking',
					'publish',
					'_mhmrentiva_booking_status',
					'pending',
					'_mhmrentiva_status',
					'pending',
					gmdate( 'Y-m-d', strtotime( '-7 days' ) )
				)
			);

			// Confirmed bookings this month (check both old and new meta keys)
			$confirmed_this_month = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->postmeta} pm 
                 INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID 
                 WHERE p.post_type = %s AND p.post_status = %s 
                 AND ((pm.meta_key = %s AND pm.meta_value = %s) OR (pm.meta_key = %s AND pm.meta_value = %s))
                 AND p.post_date >= %s",
					'mhmrentiva_booking',
					'publish',
					'_mhmrentiva_booking_status',
					'confirmed',
					'_mhmrentiva_status',
					'confirmed',
					gmdate( 'Y-m-01' )
				)
			);

			// Completed bookings this month (check both old and new meta keys)
			$completed_this_month = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->postmeta} pm 
                 INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID 
                 WHERE p.post_type = %s AND p.post_status = %s 
                 AND ((pm.meta_key = %s AND pm.meta_value = %s) OR (pm.meta_key = %s AND pm.meta_value = %s))
                 AND p.post_date >= %s",
					'mhmrentiva_booking',
					'publish',
					'_mhmrentiva_booking_status',
					'completed',
					'_mhmrentiva_status',
					'completed',
					gmdate( 'Y-m-01' )
				)
			);

			$trend_range   = (int) \MHMRentiva\Admin\Settings\Core\SettingsCore::get( 'mhmrentiva_booking_stats_trend_range', 30 );
			$revenue_trend = self::calculate_revenue_trend( $trend_range );

			$stats = array(
				'total'                => $dashboard['total'],
				'monthly'              => $dashboard['monthly'],
				'pending'              => $dashboard['pending'],
				'confirmed'            => $dashboard['confirmed'],
				'in_progress'          => $dashboard['in_progress'],
				'completed'            => $dashboard['completed'],
				'cancelled'            => $dashboard['cancelled'],
				'by_status'            => $dashboard['by_status'],
				'pending_this_week'    => $pending_this_week,
				'confirmed_this_month' => $confirmed_this_month,
				'completed_this_month' => $completed_this_month,
				'monthly_revenue'      => (float) $metrics['monthly_revenue'],
				'revenue_trend'        => $revenue_trend,
			);

			wp_cache_set( $cache_key, $stats, '', 3600 );
		}

		return $stats;
	}

	/**
	 * Calculate revenue trend.
	 */
	private static function calculate_revenue_trend( int $trend_range_days ): float {
		// Current period: full current calendar month
		$current_period_start = gmdate( 'Y-m-01' );
		$current_period_end   = gmdate( 'Y-m-t' ) . ' 23:59:59'; // last day of current month, end of day

		// Previous period: full previous calendar month
		$previous_period_start = gmdate( 'Y-m-01', strtotime( 'first day of last month' ) );
		$previous_period_end   = gmdate( 'Y-m-t', strtotime( 'last day of last month' ) ) . ' 23:59:59'; // last day of previous month, end of day

		// The canonical booking value (confirmed, in progress, completed) --
		// the same figure the dashboard and the vehicles list show.
		$current_revenue  = \MHMRentiva\Admin\Utilities\Dashboard\DashboardService::booking_value_between( $current_period_start . ' 00:00:00', $current_period_end );
		$previous_revenue = \MHMRentiva\Admin\Utilities\Dashboard\DashboardService::booking_value_between( $previous_period_start . ' 00:00:00', $previous_period_end );

		// Calculate revenue trend.
		if ( $previous_revenue > 0 ) {
			$trend = ( ( $current_revenue - $previous_revenue ) / $previous_revenue ) * 100;
			return round( $trend, 1 );
		} elseif ( $current_revenue > 0 ) {
			return 100.0;
		} else {
			return 0.0;
		}
	}

	/**
	 * Calendar face (view engine). Replaces the retired
	 * add_booking_calendar()/get_booking_calendar_days() below-table
	 * aggregate grid: rows are the vehicles with an "occupied" booking (see
	 * OccupancyMapService's docblock for that definition) overlapping the
	 * requested month, AFTER the screen's active filters (status chip,
	 * gateway, search) are applied — painted through the same
	 * FleetOccupancyMatrix renderer the Vehicles Calendar face
	 * uses.
	 *
	 * Prints from ListScreenLayout's face slot
	 * (`manage_posts_extra_tablenav`, bottom), the one core extension point
	 * that sits after the list table and still inside `.wrap` — so the face
	 * lands below the filter row on the server, where the relocation script
	 * used to drag it after the fact.
	 */
	public static function render_calendar_view(): void {
		global $pagenow, $post_type;

		if ( $pagenow !== 'edit.php' || $post_type !== 'mhmrentiva_booking' ) {
			return;
		}

		if ( 'calendar' !== self::get_current_view() ) {
			return;
		}

		// Month/year bounds: current year ± 10, same rule the old renderer
		// used (and VehicleColumns' Calendar face converged on).
		// The site's month and year, not UTC's.
		$today         = \MHMRentiva\Admin\Booking\Helpers\SiteTime::today();
		$this_month    = (int) substr( $today, 5, 2 );
		$this_year     = (int) substr( $today, 0, 4 );
		$current_month = self::get_query_int( 'mhmrentiva_month', $this_month );
		$current_year  = self::get_query_int( 'mhmrentiva_year', $this_year );

		if ( $current_month < 1 || $current_month > 12 ) {
			$current_month = $this_month;
		}
		if ( $current_year < ( $this_year - 10 ) || $current_year > ( $this_year + 10 ) ) {
			$current_year = $this_year;
		}

		$row_source = self::get_calendar_row_source( $current_month, $current_year );
		// Nearest departure first, decided over the whole set before the cap
		// below trims it.
		$vehicle_ids       = \MHMRentiva\Admin\Core\Utilities\NearestDeparture::order(
			$row_source['vehicle_ids'],
			\MHMRentiva\Admin\Core\Utilities\NearestDeparture::reference_for_month( $current_month, $current_year )
		);
		$vehicleless_count = $row_source['vehicleless_count'];

		/**
		 * Filters the number of vehicle rows the Bookings Calendar face
		 * renders before trimming. Test-visible knob so a lower cap can be
		 * exercised without seeding 100+ fixture vehicles; production
		 * default is 100.
		 *
		 * @param int $cap Row cap, applied after the nearest-departure sort.
		 */
		$cap = (int) apply_filters( 'mhmrentiva_occupancy_matrix_row_cap', 100 );
		if ( $cap <= 0 ) {
			$cap = 100;
		}

		$vehicle_query = new \WP_Query(
			array(
				'post_type'           => 'mhmrentiva_vehicle',
				'post__in'            => ! empty( $vehicle_ids ) ? $vehicle_ids : array( 0 ),
				'post_status'         => 'publish',
				'orderby'             => 'post__in',
				'posts_per_page'      => $cap,
				'no_found_rows'       => false,
				'ignore_sticky_posts' => true,
			)
		);
		$vehicle_posts = $vehicle_query->posts;

		if ( $vehicle_query->found_posts > count( $vehicle_posts ) ) {
			// `inline` is core's own documented opt-out from the DOMContentLoaded
			// notice relocation (`wp-admin/js/common.js`, `.not('.inline,
			// .below-h2')`) and from ListScreenLayout's own early sweep, which
			// honours the same class. This is OUR face explaining ITSELF, not a
			// third-party notice -- it must render exactly where it is echoed,
			// beside the matrix it explains, not get swept up to the header band.
			printf(
				'<div class="notice notice-info mhm-occupancy-matrix-cap-notice inline"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %d: number of vehicle rows shown before the fleet is trimmed. */
						__( 'Showing first %d vehicles — narrow the filters to see the rest.', 'mhm-rentiva' ),
						$cap
					)
				)
			);
		}

		$row_ids = array();
		foreach ( $vehicle_posts as $vehicle_post ) {
			$row_ids[] = (int) $vehicle_post->ID;
		}
		if ( ! empty( $row_ids ) ) {
			// Vehicle posts are NOT part of this screen's main query (which
			// is over mhmrentiva_booking) -- prime titles/plates in ONE call
			// instead of 2 queries per row-head.
			_prime_post_caches( $row_ids, false, true );
		}

		$status_filter = self::get_query_text( 'mhmrentiva_booking_status' );

		// An active status chip outside the
		// occupied-status set (cancelled/refunded/no_show/draft/
		// pending_payment) makes get_calendar_row_source()'s own HAVING
		// unsatisfiable -- ANY status = that chip on top of the base
		// occupied-status restriction is always false, so $vehicle_posts is
		// unconditionally empty. FleetOccupancyMatrix::render() prints
		// nothing for an empty $vehicles array (correctly, for its OTHER
		// caller -- Vehicles legitimately renders zero-booking vehicle
		// rows), so a bare header with no explanation is what the user
		// would see without this branch. No silent empties: explain instead
		// of rendering the matrix.
		if ( empty( $vehicle_posts ) ) {
			// "Can this chip ever paint?" — asked of the ONE occupied-status
			// set OccupancyMapService owns, not of a local copy of it.
			if ( '' !== $status_filter && ! in_array( $status_filter, OccupancyMapService::PAINTED_STATUSES, true ) ) {
				printf(
					'<div class="notice notice-info mhm-occupancy-matrix-empty inline"><p>%s</p></div>',
					esc_html(
						sprintf(
							/* translators: %s: the active status chip's label (e.g. "Cancelled"). */
							__( 'The %s filter has no calendar view — cancelled and similar bookings do not occupy vehicles. Switch to the List view to see them.', 'mhm-rentiva' ),
							Status::get_label( $status_filter )
						)
					)
				);
			} else {
				printf(
					'<div class="notice notice-info mhm-occupancy-matrix-empty inline"><p>%s</p></div>',
					esc_html__( 'No bookings match the current filters in this month.', 'mhm-rentiva' )
				);
			}
		} else {
			\MHMRentiva\Admin\Core\ListTable\FleetOccupancyMatrix::render(
				$vehicle_posts,
				$current_month,
				$current_year,
				array(
					'show_plate'          => false,
					'enable_block_toggle' => false,
					'filter_statuses'     => '' !== $status_filter ? array( $status_filter ) : array(),
					'screen'              => 'bookings',
				)
			);
		}

		if ( $vehicleless_count > 0 ) {
			// A `div.notice`, exactly like the cap and empty notices above.
			// It used to be a bare `<p>`, which core's common.js does not
			// relocate (it only moves `div.updated/.error/.notice`), so the
			// note stayed stranded wherever it printed while its two siblings
			// travelled into the notice slot — and it was unstyled besides
			// (only the `-empty` and `-cap-notice` classes had CSS). Same
			// element, same class family, same skin as its siblings now --
			// including `inline`, core's opt-out from relocation, so all
			// three stay put beside the matrix instead of being swept away
			// from the emptiness they explain.
			printf(
				'<div class="notice notice-info mhm-occupancy-matrix-vehicleless-note inline"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: number of bookings with no vehicle assigned (transfers etc.), formatted for display. */
						_n(
							'%s booking has no vehicle assigned and is not shown in this view — see the List view.',
							'%s bookings have no vehicle assigned and are not shown in this view — see the List view.',
							$vehicleless_count,
							'mhm-rentiva'
						),
						number_format_i18n( $vehicleless_count )
					)
				)
			);
		}
	}

	/**
	 * Row source for the Calendar face: one unpaginated query mirroring
	 * OccupancyMapService::get_map()'s WHERE/HAVING shape (same dual-key
	 * COALESCE resolution for vehicle/pickup/dropoff/status, same
	 * pickup<=month-end AND dropoff>=month-start overlap window, same
	 * occupied-status set and pending-deadline exemption — the exact
	 * definition of "occupied" get_map()'s own docblock says is defined
	 * once, for every consumer), narrowed by whichever of the status chip /
	 * gateway filter / search box this screen currently carries.
	 *
	 * That get_map() call is not reusable here: it aggregates rows into a
	 * per-day-per-vehicle map with no row-level filter hook, so this
	 * mirrors its SQL shape instead of calling it. Runs as ONE query returning every in-scope booking's
	 * resolved vehicle id (0/empty included) rather than two, so the
	 * vehicle-less count below is a by-product of the same result set the
	 * row ids come from, not a second query.
	 *
	 * @return array{vehicle_ids: int[], vehicleless_count: int}
	 */
	private static function get_calendar_row_source( int $month, int $year ): array {
		global $wpdb;

		$start = sprintf( '%04d-%02d-01', $year, $month );
		$end   = sprintf( '%04d-%02d-%02d', $year, $month, (int) gmdate( 't', mktime( 0, 0, 0, $month, 1, $year ) ) );

		// Search 's': the same 3-field LIKE WP_Query's own parse_search()
		// runs for the list face's native admin search box -- no custom
		// search filter is registered for bookings anywhere in this plugin.
		$search      = self::get_query_text( 's' );
		$search_like = '' !== $search ? '%' . $wpdb->esc_like( $search ) . '%' : '';

		// Gateway filter: same whitelist apply_status_filter() enforces
		// (the DISTINCT in-use set, not WC's full registered-gateway list).
		// A value outside the whitelist is folded to '' -- i.e. no filter --
		// exactly as the old fragment-appending shape did by not appending.
		$gateway_filter = self::get_query_text( 'mhmrentiva_payment_gateway' );
		if ( '' !== $gateway_filter && ! in_array( $gateway_filter, self::get_gateways_in_use(), true ) ) {
			$gateway_filter = '';
		}

		// Status chip: mirrors apply_status_filter()'s allowed-value check;
		// the base HAVING below already restricts to the occupied-status
		// set, so a chip value outside it (e.g. 'cancelled') simply yields
		// zero rows -- the same degenerate result FleetOccupancyMatrix's own
		// filter_statuses produces for a status get_map() never painted. A
		// value outside Status::allowed() is folded to '' (no filter), again
		// matching the old shape.
		$status_filter = self::get_query_text( 'mhmrentiva_booking_status' );
		if ( '' !== $status_filter && ! in_array( $status_filter, Status::allowed(), true ) ) {
			$status_filter = '';
		}

		// ONE literal SQL string with a FIXED placeholder set: every
		// optional filter is expressed as a neutralizing `%s = '' OR ...`
		// pair rather than a concatenated fragment, so nothing is appended
		// to the query text at runtime and prepare() sees a constant
		// statement. The previous shape was safe (literal-only fragments)
		// but it was still a shape -- Plugin Check's
		// PluginCheck.Security.DirectDB.UnescapedDBParameter fires on the
		// concatenation itself, and a documented suppression is input to a
		// human WP.org reviewer. Eliminate the shape, not the warning.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT b.ID AS booking_id,
                    COALESCE(NULLIF(pm_v1.meta_value, ''), pm_v2.meta_value) AS vehicle_id,
                    COALESCE(NULLIF(pm_p1.meta_value, ''), pm_p2.meta_value) AS pickup_date,
                    COALESCE(NULLIF(pm_d1.meta_value, ''), pm_d2.meta_value, pm_d3.meta_value) AS dropoff_date,
                    COALESCE(NULLIF(pm_s1.meta_value, ''), NULLIF(pm_s2.meta_value, ''), 'pending') AS status,
                    pm_deadline.meta_value AS deadline
            FROM {$wpdb->posts} b
            LEFT JOIN {$wpdb->postmeta} pm_s1 ON b.ID = pm_s1.post_id AND pm_s1.meta_key = %s
            LEFT JOIN {$wpdb->postmeta} pm_s2 ON b.ID = pm_s2.post_id AND pm_s2.meta_key = %s
            LEFT JOIN {$wpdb->postmeta} pm_v1 ON b.ID = pm_v1.post_id AND pm_v1.meta_key = %s
            LEFT JOIN {$wpdb->postmeta} pm_v2 ON b.ID = pm_v2.post_id AND pm_v2.meta_key = %s
            LEFT JOIN {$wpdb->postmeta} pm_p1 ON b.ID = pm_p1.post_id AND pm_p1.meta_key = %s
            LEFT JOIN {$wpdb->postmeta} pm_p2 ON b.ID = pm_p2.post_id AND pm_p2.meta_key = %s
            LEFT JOIN {$wpdb->postmeta} pm_d1 ON b.ID = pm_d1.post_id AND pm_d1.meta_key = %s
            LEFT JOIN {$wpdb->postmeta} pm_d2 ON b.ID = pm_d2.post_id AND pm_d2.meta_key = %s
            LEFT JOIN {$wpdb->postmeta} pm_d3 ON b.ID = pm_d3.post_id AND pm_d3.meta_key = %s
            LEFT JOIN {$wpdb->postmeta} pm_deadline ON b.ID = pm_deadline.post_id AND pm_deadline.meta_key = %s
            LEFT JOIN {$wpdb->postmeta} pm_gw ON b.ID = pm_gw.post_id AND pm_gw.meta_key = %s
            WHERE b.post_type = %s
            AND b.post_status IN ('publish', 'private', 'pending')
            AND ( %s = '' OR ( b.post_title LIKE %s OR b.post_excerpt LIKE %s OR b.post_content LIKE %s ) )
            AND ( %s = '' OR pm_gw.meta_value = %s )
            HAVING pickup_date IS NOT NULL AND dropoff_date IS NOT NULL
            AND pickup_date <= %s AND dropoff_date >= %s
            AND FIND_IN_SET(status, %s) > 0
            AND (
                status != 'pending' OR
                deadline IS NULL OR
                deadline = '' OR
                deadline > %s
            )
            AND ( %s = '' OR status = %s )",
				'_mhmrentiva_status',
				'_mhmrentiva_booking_status',
				'_mhmrentiva_vehicle_id',
				'_mhmrentiva_booking_vehicle_id',
				'_mhmrentiva_pickup_date',
				'_mhmrentiva_booking_pickup_date',
				'_mhmrentiva_dropoff_date',
				'_mhmrentiva_return_date',
				'_mhmrentiva_end_date',
				'_mhmrentiva_payment_deadline',
				'_mhmrentiva_payment_gateway',
				'mhmrentiva_booking',
				$search,
				$search_like,
				$search_like,
				$search_like,
				$gateway_filter,
				$gateway_filter,
				$end,
				$start,
				OccupancyMapService::painted_statuses_csv(),
				current_time( 'mysql', true ),
				$status_filter,
				$status_filter
			)
		);

		$vehicle_ids       = array();
		$vehicleless_count = 0;

		foreach ( (array) $rows as $row ) {
			$vehicle_id = (int) $row->vehicle_id;
			if ( $vehicle_id > 0 ) {
				$vehicle_ids[ $vehicle_id ] = true;
			} else {
				++$vehicleless_count;
			}
		}

		// A vehicle in use for something that is not a booking gets a row too.
		// The filters and the search ask about bookings, so not under them.
		if ( '' === $search && '' === $gateway_filter && '' === $status_filter ) {
			$vehicle_ids += array_fill_keys( OccupancyMapService::held_vehicle_ids( $start, $end ), true );
		}

		return array(
			'vehicle_ids'       => array_map( 'intval', array_keys( $vehicle_ids ) ),
			'vehicleless_count' => $vehicleless_count,
		);
	}

	/**
	 * Render booking ID filter input.
	 */
	public static function booking_id_filter( string $post_type ): void {
		if ( $post_type !== 'mhmrentiva_booking' ) {
			return;
		}

		$current = self::get_query_text( 'mhmrentiva_booking_id' );

		echo '<input type="text" name="mhmrentiva_booking_id" value="' . esc_attr( $current ) . '" placeholder="' . esc_attr__( 'Booking ID', 'mhm-rentiva' ) . '" class="postform" style="width: 120px;" />';
	}

	/**
	 * Render vehicle license plate filter.
	 */
	public static function license_plate_filter( string $post_type ): void {
		if ( $post_type !== 'mhmrentiva_booking' ) {
			return;
		}

		$current = self::get_query_text( 'mhmrentiva_license_plate' );

		echo '<input type="text" name="mhmrentiva_license_plate" value="' . esc_attr( $current ) . '" placeholder="' . esc_attr__( 'License Plate', 'mhm-rentiva' ) . '" class="postform" style="width: 120px;" />';
	}

	/**
	 * Apply custom filters to query.
	 */
	public static function apply_custom_filters( \WP_Query $q ): void {
		if ( ! is_admin() || ! $q->is_main_query() ) {
			return;
		}
		if ( ( $q->get( 'post_type' ) ?? '' ) !== 'mhmrentiva_booking' ) {
			return;
		}

		$meta_query = $q->get( 'meta_query' ) ?: array();

		// Customer e-mail filter — the Customers screen links here with
		// ?mhmrentiva_customer_email=… ("View Bookings"); without this clause
		// the parameter was silently ignored and the full list rendered.
		// Registered query var, read through the same helper the sibling
		// filters use.
		//
		// The Customers screen's own queries count a booking toward a
		// customer when it is linked by user ID OR by e-mail
		// (CustomerIdentity's ownership predicate). Matching on e-mail meta alone here
		// would make this link disagree with that count: a booking linked
		// only by user ID shows in the row's total but not behind "View
		// Bookings". Resolving the e-mail to its account and reusing the
		// same predicate keeps the two in sync. When no account carries
		// this e-mail (a guest booking, a stale address) there is nothing to
		// widen the match with, so behaviour stays exactly what it was:
		// e-mail meta alone.
		$customer_email = sanitize_email( self::get_query_text( 'mhmrentiva_customer_email' ) );
		if ( '' !== $customer_email ) {
			$customer_account = get_user_by( 'email', $customer_email );
			$customer_user_id = ( $customer_account instanceof \WP_User ) ? (int) $customer_account->ID : 0;

			$meta_query[] = $customer_user_id > 0
				? CustomerIdentity::meta_query_owned_by( $customer_user_id, $customer_email )
				: array(
					'key'   => '_mhmrentiva_customer_email',
					'value' => $customer_email,
				);
			$q->set( 'meta_query', $meta_query );
		}

		// Booking ID filter
		$booking_id_filter = self::get_query_int( 'mhmrentiva_booking_id' );
		if ( $booking_id_filter > 0 ) {
			$booking_id = $booking_id_filter;
			if ( $booking_id > 0 ) {
				$q->set( 'p', $booking_id );
			}
		}

		// License plate filter
		$license_plate = self::get_query_text( 'mhmrentiva_license_plate' );
		if ( '' !== $license_plate ) {

			// Lookup vehicle IDs by license plate fragment
			global $wpdb;
			$vehicle_ids = $wpdb->get_col(
				$wpdb->prepare(
					"
                SELECT DISTINCT p.ID 
                FROM {$wpdb->posts} p
                INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
                WHERE p.post_type = 'mhmrentiva_vehicle'
                    AND p.post_status = 'publish'
                    AND pm.meta_key = '_mhmrentiva_license_plate'
                    AND pm.meta_value LIKE %s
            ",
					'%' . $wpdb->esc_like( $license_plate ) . '%'
				)
			);

			if ( ! empty( $vehicle_ids ) ) {
				// Collect bookings for those vehicles
				$vehicle_ids = array_values( array_map( 'intval', $vehicle_ids ) );
				$booking_ids = $wpdb->get_col(
					$wpdb->prepare(
						"
					SELECT DISTINCT p.ID
					FROM {$wpdb->posts} p
					INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
					WHERE p.post_type = 'mhmrentiva_booking'
						AND p.post_status = 'publish'
						AND pm.meta_key IN ('_mhmrentiva_booking_vehicle_id', '_mhmrentiva_vehicle_id')
						AND pm.meta_value IN (" . implode( ', ', array_fill( 0, count( $vehicle_ids ), '%d' ) ) . ')
				',
						$vehicle_ids
					)
				);

				if ( ! empty( $booking_ids ) ) {
					// apply_status_filter() runs first and may already have
					// narrowed the list to one chip's IDs; the plate narrows
					// that set instead of replacing it.
					$booking_ids = array_map( 'intval', $booking_ids );
					$already_in  = array_map( 'intval', (array) $q->get( 'post__in' ) );
					if ( ! empty( $already_in ) ) {
						$booking_ids = array_values( array_intersect( $booking_ids, $already_in ) );
					}
					$q->set( 'post__in', ! empty( $booking_ids ) ? $booking_ids : array( 0 ) );
				} else {
					// No bookings found
					$q->set( 'post__in', array( 0 ) );
				}
			} else {
				// No vehicles found
				$q->set( 'post__in', array( 0 ) );
			}
		}

		if ( ! empty( $meta_query ) ) {
			$q->set( 'meta_query', $meta_query );
		}
	}

	/**
	 * Get booking title display text for list table
	 */
	/**
	 * Build the admin Title column's text for a booking, unescaped.
	 *
	 * This used to escape its own return and was called get_booking_title_display().
	 * WordPress.org's review flagged the caller, modify_booking_title(), for
	 * returning unescaped data into the `the_title` filter -- the escaping was
	 * real, but it happened one call deep, where neither their scanner nor a
	 * reader of the filter callback can see it. Escaping a callback's return has
	 * to be provable on the line that returns, so the escape moved to the caller
	 * and this returns raw. Do not re-add esc_html() here: it would double-encode.
	 *
	 * @param int $post_id Booking post ID.
	 * @return string Raw, unescaped title text.
	 */
	public static function get_booking_title_raw( int $post_id ): string {
		// Use BookingQueryHelper to get customer info (handles multiple meta keys)
		$customer_info = array();
		if ( class_exists( '\\MHMRentiva\\Admin\\Core\\Utilities\\BookingQueryHelper' ) ) {
			$customer_info = \MHMRentiva\Admin\Core\Utilities\BookingQueryHelper::getBookingCustomerInfo( (int) $post_id );
		}

		$customer_first_name = $customer_info['first_name'] ?? '';
		$customer_last_name  = $customer_info['last_name'] ?? '';
		$customer_email      = $customer_info['email'] ?? '';
		$customer_phone      = $customer_info['phone'] ?? '';

		// Build customer name
		if ( $customer_first_name && $customer_last_name ) {
			$customer_name = trim( $customer_first_name . ' ' . $customer_last_name );
		} elseif ( $customer_first_name ) {
			$customer_name = $customer_first_name;
		} elseif ( $customer_last_name ) {
			$customer_name = $customer_last_name;
		} else {
			// Fallback to legacy meta fields
			$customer_name = get_post_meta( $post_id, '_mhmrentiva_booking_customer_name', true ) ?:
				get_post_meta( $post_id, '_mhmrentiva_customer_name', true ) ?:
				get_post_meta( $post_id, '_mhmrentiva_contact_name', true );
		}

		// If still empty, resolve via related WP user
		if ( ! $customer_name ) {
			$user_id = get_post_meta( $post_id, '_mhmrentiva_customer_user_id', true );
			if ( $user_id ) {
				$user = get_userdata( $user_id );
				if ( $user ) {
					$customer_name = $user->display_name ?: trim( $user->first_name . ' ' . $user->last_name );
					if ( empty( $customer_email ) ) {
						$customer_email = $user->user_email;
					}
					if ( empty( $customer_phone ) ) {
						$customer_phone = \MHMRentiva\Admin\Customers\CustomerContact::phone( (int) $user_id );
					}
				}
			}
		}

		// If still no customer name, try WooCommerce order
		if ( ! $customer_name && function_exists( 'wc_get_order' ) ) {
			// Try multiple order ID meta keys
			$order_id = \MHMRentiva\Admin\Core\Utilities\BookingQueryHelper::reference_order_id( (int) $post_id );

			if ( $order_id ) {
				$order = wc_get_order( $order_id );
				if ( $order ) {
					$customer_name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
					if ( empty( $customer_email ) ) {
						$customer_email = $order->get_billing_email();
					}
					if ( empty( $customer_phone ) ) {
						$customer_phone = $order->get_billing_phone();
					}
				}
			}
		}

		// If still no customer name, try to extract from email
		if ( ! $customer_name && $customer_email ) {
			// Extract name from email (part before @)
			$email_parts = explode( '@', $customer_email );
			if ( ! empty( $email_parts[0] ) ) {
				$customer_name = $email_parts[0];
				// Replace dots and underscores with spaces, capitalize first letter
				$customer_name = str_replace( array( '.', '_', '-' ), ' ', $customer_name );
				$customer_name = ucwords( strtolower( $customer_name ) );
			}
		}

		// Without a customer name, use default title
		if ( ! $customer_name ) {
			// Get post title directly from database to avoid infinite loop with the_title filter
			$post          = get_post( $post_id );
			$default_title = $post ? $post->post_title : '';
			if ( empty( $default_title ) || $default_title === __( 'Auto Draft', 'mhm-rentiva' ) ) {
				/* translators: %d: booking ID */
				return sprintf( __( 'Booking #%d', 'mhm-rentiva' ), $post_id );
			}
			return $default_title;
		}

		// Return plain text summary prioritizing phone over email. A very long name
		// is shortened, so the row keeps its height and the phone stays whole; the
		// booking's own screen shows the full name.
		$new_title = mb_strlen( $customer_name ) > self::LIST_NAME_LENGTH
			? rtrim( mb_substr( $customer_name, 0, self::LIST_NAME_LENGTH ) ) . '…'
			: $customer_name;

		if ( $customer_phone ) {
			$new_title .= ' - ' . $customer_phone;
		} elseif ( $customer_email ) {
			$new_title .= ' - ' . $customer_email;
		}

		// Raw on purpose -- see the docblock. The single caller escapes on its
		// own return line, which is where the `the_title` filter hands the value
		// to WordPress and where the escaping has to be visible.
		return $new_title;
	}

	/**
	 * Replace booking title with customer details.
	 */
	public static function modify_booking_title( string $title, ?int $post_id = null ): string {
		// Prevent infinite loop
		if ( self::$in_title_filter ) {
			return $title;
		}

		// Apply only within admin booking list context
		if ( ! is_admin() || ! $post_id ) {
			return $title;
		}

		// Check if we're on the booking list page
		if ( ! function_exists( 'get_current_screen' ) ) {
			return $title;
		}

		$screen = get_current_screen();
		if ( ! $screen || $screen->post_type !== 'mhmrentiva_booking' || $screen->base !== 'edit' ) {
			return $title;
		}

		// Set flag to prevent recursion
		self::$in_title_filter = true;

		// Raw, so the escaping below is on this method's own return line.
		$new_title = self::get_booking_title_raw( $post_id );

		// Reset flag
		self::$in_title_filter = false;

		// The value this filter introduces is assembled from DB-read data (post
		// meta, user profile, WooCommerce order fields) and is escaped here, on
		// the line that hands it back to WordPress.
		//
		// $title on the empty branch is core's own value for this call, passed
		// through untouched. It is deliberately NOT escaped: `the_title` fires
		// for every title on the screen, and re-escaping a value core already
		// ran through wptexturize()/convert_chars() double-encodes titles this
		// plugin never authored. Same reasoning as
		// WooCommerceIntegration::endpoint_title(), which had it first.
		return '' !== $new_title ? esc_html( $new_title ) : $title;
	}
}
