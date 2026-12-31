<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Meta;

if (!defined('ABSPATH')) {
    exit;
}

use MHMRentiva\Admin\Core\MetaBoxes\AbstractMetaBox;
use MHMRentiva\Admin\Core\Security\VerifiedRequest;
use MHMRentiva\Admin\Booking\Helpers\Util;
use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Resource\BookingResources;
use MHMRentiva\Admin\Booking\Rules\RuleOverride;
use MHMRentiva\Admin\Addons\AddonManager;
use MHMRentiva\Admin\Addons\AddonSelection;
use MHMRentiva\Admin\Core\MetaKeys;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Booking Edit Meta Box
 *
 * For editing existing bookings
 */
final class BookingEditMetaBox extends AbstractMetaBox {


	protected static function get_post_type(): string {
		return 'mhmrentiva_booking';
	}

	protected static function get_meta_box_id(): string {
		return 'mhmrentiva_booking_edit';
	}

	protected static function get_title(): string {
		return __( 'Edit Booking Details', 'mhm-rentiva' );
	}

	protected static function get_context(): string {
		return 'normal';
	}

	protected static function get_priority(): string {
		return 'high';
	}

	protected static function get_fields(): array {
		global $post, $pagenow;

		// Display only when editing an existing booking
		if ( $pagenow !== 'post.php' || ! $post || ! $post->ID || $post->post_type !== 'mhmrentiva_booking' ) {
			return array();
		}

		return array(
			'mhmrentiva_booking_edit_fields' => array(
				'title'    => __( 'Edit Booking Details', 'mhm-rentiva' ),
				'context'  => 'normal',
				'priority' => 'high',
				'template' => 'render',
			),
		);
	}

	public static function register(): void {
		// Register meta box
		add_action( 'add_meta_boxes', array( self::class, 'add_meta_boxes' ) );

		// Scripts and styles
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_scripts' ) );

		// Save handler - Higher priority to run before other save hooks
		add_action( 'save_post', array( self::class, 'save_booking_details' ), 5 );

		add_action( 'edit_form_top', array( self::class, 'render_header_strip' ) );

		BookingEditLayout::register();
	}

	/**
	 * Line under the core H1 on an existing booking: back to the list, and
	 * what the screen holds. Runs on edit_form_top, inside form#post: links
	 * and text only, no fields. The new-booking screen has its own
	 * (ManualBookingMetaBox::render_header_strip()).
	 */
	public static function render_header_strip( \WP_Post $post ): void {
		if ( 'mhmrentiva_booking' !== $post->post_type || 'auto-draft' === $post->post_status ) {
			return;
		}

		echo '<p class="mhm-screen-subline">';
		echo '<a href="' . esc_url( admin_url( 'edit.php?post_type=mhmrentiva_booking' ) ) . '">&larr; ' . esc_html__( 'Bookings', 'mhm-rentiva' ) . '</a> ';
		echo '<span>' . esc_html__( 'Customer, vehicle and payment details', 'mhm-rentiva' ) . '</span>';
		echo '</p>';
	}

	public static function add_meta_boxes(): void {
		global $post, $pagenow;

		// Display only when editing an existing booking
		if ( $pagenow !== 'post.php' || ! $post || ! $post->ID || $post->post_type !== 'mhmrentiva_booking' ) {
			return;
		}

		add_meta_box(
			self::get_meta_box_id(),
			self::get_title(),
			array( self::class, 'render' ),
			self::get_post_type(),
			self::get_context(),
			self::get_priority()
		);
	}

	public static function enqueue_scripts( string $hook ): void {
		global $post_type;

		// Load assets only on the booking edit screen
		if ( $hook === 'post.php' && $post_type === 'mhmrentiva_booking' ) {
			wp_enqueue_style(
				'mhm-rentiva-booking-edit-meta',
				MHMRENTIVA_PLUGIN_URL . 'assets/css/admin/booking-edit-meta.css',
				array( 'mhm-rentiva-css-variables' ),
				MHMRENTIVA_VERSION
			);

			wp_enqueue_script(
				'mhm-rentiva-booking-edit-meta',
				MHMRENTIVA_PLUGIN_URL . 'assets/js/admin/booking-edit-meta.js',
				array( 'jquery' ),
				MHMRENTIVA_VERSION,
				true
			);

			// Localize script for AJAX usage
			wp_localize_script(
				'mhm-rentiva-booking-edit-meta',
				'mhmBookingEdit',
				array(
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'nonce'   => wp_create_nonce( 'mhmrentiva_booking_edit_nonce' ),
					'text'    => array(
						'saving'              => __( 'Saving...', 'mhm-rentiva' ),
						'error'               => __( 'An error occurred', 'mhm-rentiva' ),
						'success'             => __( 'Booking updated', 'mhm-rentiva' ),
						'currentLicensePlate' => __( 'Current License Plate:', 'mhm-rentiva' ),
					),
				)
			);

			// The date check's data (not strings, so not localize): the range the
			// server drew -- the baseline an untouched form is compared to, set
			// before the script runs so input made before the page was ready still
			// counts as a change -- and Util::parse_datetimes()'s empty-time
			// defaults.
			global $post;
			if ( $post instanceof \WP_Post ) {
				list( $pickup_date, $pickup_time, $dropoff_date, $dropoff_time ) = BookingEditDates::stored( (int) $post->ID );
				wp_add_inline_script(
					'mhm-rentiva-booking-edit-meta',
					'window.mhmBookingEditDates = ' . wp_json_encode(
						array(
							'initial'      => array(
								'pickup_date'  => $pickup_date,
								'pickup_time'  => $pickup_time,
								'dropoff_date' => $dropoff_date,
								'dropoff_time' => $dropoff_time,
							),
							'defaultTimes' => BookingEditDates::default_times(),
						)
					) . ';',
					'before'
				);
			}
		}
	}

	public static function render( \WP_Post $post, array $args = array() ): void {
		wp_nonce_field( 'mhmrentiva_booking_edit_action', 'mhmrentiva_booking_edit_meta_nonce' );

		// Fetch current booking data
		$vehicle_id = get_post_meta( $post->ID, '_mhmrentiva_vehicle_id', true ) ?: get_post_meta( $post->ID, '_mhmrentiva_booking_vehicle_id', true );
		// The one reader the date rule compares against (BookingEditDates).
		list( $pickup_date, $pickup_time, $dropoff_date, $dropoff_time ) = BookingEditDates::stored( (int) $post->ID );

		$status = Status::get( $post->ID );

		// Additional booking information
		$display_id        = mhmrentiva_get_display_id( $post->ID );
		$booking_prefix    = __( 'BK-', 'mhm-rentiva' );
		$booking_reference = $booking_prefix . str_pad( (string) $display_id, 6, '0', STR_PAD_LEFT );
		$booking_type      = get_post_meta( $post->ID, '_mhmrentiva_booking_type', true ) ?: 'online';
		$rental_days       = get_post_meta( $post->ID, '_mhmrentiva_rental_days', true );
		$special_notes     = get_post_meta( $post->ID, '_mhmrentiva_special_notes', true ) ?: '';

		// Calculate rental days if not set
		if ( empty( $rental_days ) && $pickup_date && $dropoff_date ) {
			$start       = new \DateTime( $pickup_date );
			$end         = new \DateTime( $dropoff_date );
			$rental_days = $start->diff( $end )->days ?: 1;
		}

		echo '<div class="mhm-booking-edit-form">';

		// Booking reference and type (info grid - similar to deposit info grid)
		echo '<div class="mhm-booking-info-grid">';

		echo '<div class="mhm-booking-info-item">';
		echo '<div class="mhm-booking-info-label">' . esc_html__( 'Booking Reference', 'mhm-rentiva' ) . '</div>';
		echo '<div class="mhm-booking-info-value">';
		echo '<span class="mhm-booking-reference-badge">' . esc_html( $booking_reference ) . '</span>';
		echo '</div>';
		echo '</div>';

		echo '<div class="mhm-booking-info-item">';
		echo '<div class="mhm-booking-info-label">' . esc_html__( 'Booking Type', 'mhm-rentiva' ) . '</div>';
		echo '<div class="mhm-booking-info-value">';
		$booking_type_class = $booking_type === 'manual' ? 'manual' : 'online';
		$booking_type_label = $booking_type === 'manual' ? __( 'Manual', 'mhm-rentiva' ) : __( 'Online', 'mhm-rentiva' );
		echo '<span class="mhm-booking-type-badge ' . esc_attr( $booking_type_class ) . '">' . esc_html( $booking_type_label ) . '</span>';
		echo '</div>';
		echo '</div>';

		echo '</div>';

		// What takes no vehicle shows its name; its times are not edited here.
		$named = BookingResources::is_named_booking( $post->ID );
		if ( $named ) {
			self::render_named( $post->ID, (int) $vehicle_id );
		} else {
			self::render_vehicle_select( (int) $vehicle_id );
		}

		// Booking details
		echo '<div class="mhm-booking-details">';
		echo '<h4>' . esc_html__( 'Booking Details', 'mhm-rentiva' ) . '</h4>';

		echo '<div class="mhm-field-row">';
		echo '<div class="mhm-field-group mhm-field-half">';
		echo '<label for="mhmrentiva_booking_edit_pickup_date" class="mhm-field-label">' . esc_html__( 'Pickup Date', 'mhm-rentiva' ) . '</label>';
		echo '<input type="date" id="mhmrentiva_booking_edit_pickup_date" name="mhmrentiva_edit_pickup_date" class="mhm-field-input" value="' . esc_attr( $pickup_date ) . '"' . wp_readonly( $named, true, false ) . '>';
		echo '</div>';

		echo '<div class="mhm-field-group mhm-field-half">';
		echo '<label for="mhmrentiva_booking_edit_pickup_time" class="mhm-field-label">' . esc_html__( 'Pickup Time', 'mhm-rentiva' ) . '</label>';
		echo '<input type="time" id="mhmrentiva_booking_edit_pickup_time" name="mhmrentiva_edit_pickup_time" class="mhm-field-input" value="' . esc_attr( $pickup_time ) . '"' . wp_readonly( $named, true, false ) . '>';
		echo '</div>';
		echo '</div>';

		echo '<div class="mhm-field-row">';
		echo '<div class="mhm-field-group mhm-field-half">';
		echo '<label for="mhmrentiva_booking_edit_dropoff_date" class="mhm-field-label">' . esc_html__( 'Return Date', 'mhm-rentiva' ) . '</label>';
		echo '<input type="date" id="mhmrentiva_booking_edit_dropoff_date" name="mhmrentiva_edit_dropoff_date" class="mhm-field-input" value="' . esc_attr( $dropoff_date ) . '"' . wp_readonly( $named, true, false ) . '>';
		echo '</div>';

		echo '<div class="mhm-field-group mhm-field-half">';
		echo '<label for="mhmrentiva_booking_edit_dropoff_time" class="mhm-field-label">' . esc_html__( 'Return Time', 'mhm-rentiva' ) . '</label>';
		echo '<input type="time" id="mhmrentiva_booking_edit_dropoff_time" name="mhmrentiva_edit_dropoff_time" class="mhm-field-input" value="' . esc_attr( $dropoff_time ) . '"' . wp_readonly( $named, true, false ) . '>';
		echo '</div>';
		echo '</div>';

		if ( ! $named ) {
			RuleOverride::render_checkbox();
		}

		echo '<div class="mhm-field-row">';
		echo '<div class="mhm-field-group mhm-field-half">';
		echo '<label for="mhmrentiva_booking_edit_status" class="mhm-field-label">' . esc_html__( 'Status', 'mhm-rentiva' ) . '</label>';
		echo '<select id="mhmrentiva_booking_edit_status" name="mhmrentiva_edit_status" class="mhm-field-select">';
		echo '<option value="pending"' . selected( $status, 'pending', false ) . '>' . esc_html__( 'Pending', 'mhm-rentiva' ) . '</option>';
		echo '<option value="confirmed"' . selected( $status, 'confirmed', false ) . '>' . esc_html__( 'Confirmed', 'mhm-rentiva' ) . '</option>';
		echo '<option value="in_progress"' . selected( $status, 'in_progress', false ) . '>' . esc_html__( 'In Progress', 'mhm-rentiva' ) . '</option>';
		echo '<option value="completed"' . selected( $status, 'completed', false ) . '>' . esc_html__( 'Completed', 'mhm-rentiva' ) . '</option>';
		// Only an actor who may cancel is offered "Cancelled" (user decision
		// 2026-11-07). A booking that already IS cancelled always shows it,
		// selected: without the option the browser would post the first one
		// (pending), and cancelled -> pending is an allowed transition -- a
		// notes-only Update would silently re-book it.
		if ( 'cancelled' === $status || BookingEditCancellation::actor_may_cancel( (int) $post->ID ) ) {
			echo '<option value="cancelled"' . selected( $status, 'cancelled', false ) . '>' . esc_html__( 'Cancelled', 'mhm-rentiva' ) . '</option>';
		}
		echo '</select>';
		echo '</div>';
		echo '</div>';

		// Additional services selection
		echo '<div class="mhm-field-group">';
		echo '<label class="mhm-field-label">' . esc_html__( 'Additional Services', 'mhm-rentiva' ) . '</label>';

		// Read the selection FIRST: the offered list is derived from it below.
		$selected_addons = get_post_meta( $post->ID, '_mhmrentiva_selected_addons', true )
	    ?: get_post_meta( $post->ID, 'mhmrentiva_selected_addons', true )
	    ?: array();

		$selected_ids = array_map( 'intval', (array) $selected_addons );
		$selection    = AddonSelection::of( $selected_ids, (array) get_post_meta( $post->ID, MetaKeys::BOOKING_ADDON_QUANTITIES, true ) );

		// Fetch current add-ons
		$addons = get_posts(
			array(
				'post_type'      => 'mhmrentiva_addon',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => 'menu_order',
				'order'          => 'ASC',
			)
		);

		// The union below can only work on services this query returned, and it
		// asks for 'publish' only -- so a service the operator moved to the
		// TRASH was never a candidate for "already attached" in the first
		// place. It vanished from the screen, the form posted without it, and
		// the next save deleted it from the booking: the exact failure the
		// comment below describes, one status further along. Anything the
		// booking already carries is pulled back in by id regardless of status.
		$pool_ids = array_map( 'intval', wp_list_pluck( $addons, 'ID' ) );
		$missing  = array_values( array_diff( $selected_ids, $pool_ids ) );

		if ( ! empty( $missing ) ) {
			$addons = array_merge(
				$addons,
				get_posts(
					array(
						'post_type'      => 'mhmrentiva_addon',
						'post__in'       => $missing,
						'post_status'    => array( 'publish', 'pending', 'draft', 'private', 'future', 'trash' ),
						'posts_per_page' => -1,
						'orderby'        => 'menu_order',
						'order'          => 'ASC',
					)
				)
			);
		}

		// Offered = sellable UNION already-attached, and the union is the whole
		// point. A booking taken last month may carry a service switched off
		// since; drop it from this screen and its checkbox disappears, the form
		// posts without it, and saving the booking deletes a service the
		// customer paid for. Filtering subtracts from what may be ADDED, never
		// from what is already ON the booking.
		$available_addons = array();
		foreach ( $addons as $addon ) {
			$addon_id    = (int) $addon->ID;
			$is_attached = in_array( $addon_id, $selected_ids, true );

			if ( ! $is_attached && ! \MHMRentiva\Admin\Addons\AddonManager::is_sellable( $addon_id ) ) {
				continue;
			}

			$title = $addon->post_title;

			// Say why it is here. Without this the operator sees a service the
			// add-ons screen shows as Pasif and has no way to tell that it is
			// listed because the booking already carries it.
			if ( $is_attached && ! \MHMRentiva\Admin\Addons\AddonManager::is_sellable( $addon_id ) ) {
				/* translators: %s: additional service name. */
				$title = sprintf( __( '%s (inactive)', 'mhm-rentiva' ), $title );
			}

			$available_addons[] = array(
				'id'          => $addon_id,
				'title'       => $title,
				'price'       => get_post_meta( $addon_id, 'mhmrentiva_addon_price', true ) ?: '0',
				'description' => $addon->post_excerpt,
				'required'    => (bool) get_post_meta( $addon_id, 'mhmrentiva_addon_required', true ),
				'max'         => AddonSelection::max_quantity( $addon_id ),
			);
		}

		if ( ! empty( $available_addons ) ) {
			echo '<div class="mhm-addon-selection">';
			echo '<p class="description">' . esc_html__( 'Select the additional services needed for this booking.', 'mhm-rentiva' ) . '</p>';

			echo '<div class="mhm-addon-grid">';
			foreach ( $available_addons as $addon ) {
				$is_attached   = in_array( (int) $addon['id'], $selected_ids, true );
				$checked       = $is_attached ? 'checked' : '';
				$checked      .= $addon['required'] ? ' disabled' : '';
				$required_text = $addon['required'] ? ' <span class="required">*</span>' : '';

				echo '<div class="mhm-addon-card">';
				echo '<label class="mhm-addon-item">';
				echo '<input type="checkbox" name="mhmrentiva_edit_selected_addons[]" value="' . esc_attr( $addon['id'] ) . '" class="mhm-addon-checkbox" data-price="' . esc_attr( $addon['price'] ) . '" ' . esc_attr( $checked ) . '>';

				// A disabled control is not submitted, so a required service
				// that is already on the booking would be dropped by the next
				// save -- save_booking_details() treats the posted list as the
				// whole truth, which is right for a checkbox the operator can
				// actually clear. Only the ones the form CANNOT post get this;
				// an ordinary attached service must stay removable by simply
				// unchecking it.
				if ( $is_attached && $addon['required'] ) {
					echo '<input type="hidden" name="mhmrentiva_edit_selected_addons[]" value="' . esc_attr( (string) $addon['id'] ) . '">';
				}
				echo '<div class="mhm-addon-content">';
				echo '<div class="mhm-addon-header">';
				echo '<span class="mhm-addon-title">' . esc_html( $addon['title'] ) . wp_kses_post( $required_text ) . '</span>';
				// Canonical formatting; this used to pin the symbol to the right.
				echo '<span class="mhm-addon-price">+ ' . esc_html( \MHMRentiva\Admin\Core\CurrencyHelper::format_price( (float) $addon['price'], 2 ) ) . '</span>';
				echo '</div>';
				if ( ! empty( $addon['description'] ) ) {
					echo '<div class="mhm-addon-description">' . esc_html( $addon['description'] ) . '</div>';
				}
				// Sold more than once: the quantity this booking carries, under
				// the title (after the checkbox, so the box stays the label's control).
				// A booked quantity above a maximum lowered since stays editable.
				$quantity = max( 1, $selection->quantity( (int) $addon['id'] ) );
				$cap      = max( (int) $addon['max'], $quantity );
				if ( $cap > 1 ) {
					echo '<div class="mhm-addon-qty-row">' . esc_html__( 'Quantity', 'mhm-rentiva' ) . ' ';
					echo '<input type="number" name="mhmrentiva_edit_addon_qty[' . esc_attr( (string) $addon['id'] ) . ']" class="mhm-addon-qty small-text" min="1" max="' . esc_attr( (string) $cap ) . '" step="1" value="' . esc_attr( (string) $quantity ) . '" aria-label="' . esc_attr( sprintf( /* translators: %s: additional service name. */ __( 'Quantity: %s', 'mhm-rentiva' ), $addon['title'] ) ) . '">';
					echo '</div>';
				}
				echo '</div>';
				echo '</label>';
				echo '</div>';
			}
			echo '</div>';

			// The stored total of the booked services. It was a
			// hidden "0,00" that nothing on this screen ever filled. It reflects
			// the booking as saved; a ticked or unticked box counts after Update.
			$addon_total = (float) get_post_meta( $post->ID, '_mhmrentiva_addon_total', true );
			if ( $addon_total > 0 ) {
				echo '<div class="mhm-addon-total">';
				echo '<strong>' . esc_html__( 'Additional Services Total:', 'mhm-rentiva' ) . ' <span class="mhm-addon-total-amount">' . esc_html( \MHMRentiva\Admin\Core\CurrencyHelper::format_price( $addon_total, 2 ) ) . '</span></strong>';
				echo '</div>';
			}

			echo '</div>';
		} else {
			echo '<p class="description">' . esc_html__( 'No additional services available.', 'mhm-rentiva' ) . '</p>';
		}
		echo '</div>';

		// Special notes/requests
		echo '<div class="mhm-field-group mhm-special-notes-section">';
		echo '<label for="mhmrentiva_booking_edit_special_notes" class="mhm-field-label">' . esc_html__( 'Special Notes / Requests', 'mhm-rentiva' ) . '</label>';
		echo '<textarea id="mhmrentiva_booking_edit_special_notes" name="mhmrentiva_edit_special_notes" class="mhm-field-textarea" rows="4" placeholder="' . esc_attr__( 'Enter any special notes or customer requests...', 'mhm-rentiva' ) . '">' . esc_textarea( $special_notes ) . '</textarea>';
		echo '<p class="description">' . esc_html__( 'Add any special notes or customer requests for this booking.', 'mhm-rentiva' ) . '</p>';
		echo '</div>';

		echo '</div>';

		echo '</div>';
	}

	/**
	 * The submitted booking edit, or null when this request carries no nonce
	 * that authorises editing this booking.
	 *
	 * Two forms can legitimately reach save_post: the metabox's own form (which
	 * renders mhmrentiva_booking_edit_meta_nonce) and the classic editor's Update button
	 * (which sends _wpnonce for one of core's update-post actions). Both answers
	 * live here, each as its own early return, so the caller keeps a single `if`
	 * instead of accumulating a validity flag across branching conditions.
	 *
	 * The verified payload comes back with the verdict rather than being read
	 * again by the caller: that keeps the nonce check and the superglobal access
	 * in one scope, which is the property VerifiedRequest exists to preserve.
	 */
	private static function verified_edit_request( int $post_id ): ?VerifiedRequest {
		$own_nonce = sanitize_text_field( wp_unslash( $_POST['mhmrentiva_booking_edit_meta_nonce'] ?? '' ) );
		if ( wp_verify_nonce( $own_nonce, 'mhmrentiva_booking_edit_action' ) ) {
			return VerifiedRequest::from( $_POST );
		}

		$core_nonce = sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ?? '' ) );
		foreach ( array( 'update-post_' . $post_id, 'update-post', 'post_' . $post_id ) as $core_action ) {
			if ( wp_verify_nonce( $core_nonce, $core_action ) ) {
				return VerifiedRequest::from( $_POST );
			}
		}

		return null;
	}

	/**
	 * The add-on selection the form posts, as the save writes it: only real
	 * add-ons, each once, quantities held to the add-on's maximum (a booked
	 * quantity above a maximum lowered since stays). Shared with the
	 * cancellation request's "did the form change anything" check.
	 */
	public static function posted_selection( int $post_id, VerifiedRequest $request ): AddonSelection {
		$selected_addons = array();
		$quantities      = array();
		$posted_qty      = $request->arr( 'mhmrentiva_edit_addon_qty' );
		// What the booking already carries is kept: a maximum lowered since
		// must not re-price a booking on its next unrelated save.
		$stored = AddonSelection::for_booking( $post_id );
		foreach ( $request->intList( 'mhmrentiva_edit_selected_addons' ) as $addon_id ) {
			if ( 'mhmrentiva_addon' !== get_post_type( $addon_id ) || in_array( $addon_id, $selected_addons, true ) ) {
				continue;
			}
			$selected_addons[] = $addon_id;
			$booked            = $stored->quantity( $addon_id );
			$raw               = $posted_qty[ $addon_id ] ?? max( 1, $booked );
			$cap               = max( AddonSelection::max_quantity( $addon_id ), $booked );
			$quantity          = is_scalar( $raw ) ? max( 1, min( (int) $raw, $cap ) ) : max( 1, $booked );
			if ( $quantity > 1 ) {
				$quantities[ $addon_id ] = $quantity;
			}
		}
		return AddonSelection::of( $selected_addons, $quantities );
	}

	/**
	 * Persist booking edits.
	 */
	public static function save_booking_details( int $post_id ): void {
		// Autosave and revision check
		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}

		// A valid nonce is REQUIRED. There used to be a "if our form fields are present, save
		// anyway" fallback here; it made the nonce effectively optional, so any cross-site POST
		// carrying those field names could persist booking edits on behalf of a logged-in editor
		// (CSRF). The metabox always renders wp_nonce_field() (see render()), and the classic
		// editor additionally sends _wpnonce, so every legitimate save has one of the two.
		$request = self::verified_edit_request( $post_id );
		if ( null === $request ) {
			return;
		}

		// Capability check
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		// Ensure post type is vehicle_booking
		if ( get_post_type( $post_id ) !== 'mhmrentiva_booking' ) {
			return;
		}

		// "Cancelled" + Update is a cancellation request and nothing else: the
		// cancellation path refunds from the stored total and frees the stored
		// dates, so no field that moves money may be written first. See
		// BookingEditCancellation.
		// Already handled in this request (a listener re-saved the booking):
		// the cancellation request still writes nothing here.
		if ( BookingEditCancellation::handled( $post_id ) ) {
			return;
		}
		if ( BookingEditCancellation::requested( $post_id, $request ) ) {
			BookingEditCancellation::run( $post_id, $request );
			return;
		}

		// The payment deadline of an online remainder follows the pickup; read
		// before anything is written (RemainingSchedule::after_admin_edit()).
		$remaining_before = \MHMRentiva\Admin\Payment\Remaining\RemainingSchedule::snapshot( $post_id );

		// Fetch and persist data
		// What takes no vehicle is not given one: its places would stay sold.
		$new_vehicle_id = BookingResources::is_named_booking( $post_id ) ? 0 : $request->int( 'mhmrentiva_edit_vehicle_id' );
		$pickup_date    = $request->text( 'mhmrentiva_edit_pickup_date' );
		$pickup_time    = $request->text( 'mhmrentiva_edit_pickup_time' );
		$dropoff_date   = $request->text( 'mhmrentiva_edit_dropoff_date' );
		$dropoff_time   = $request->text( 'mhmrentiva_edit_dropoff_time' );
		// The guests field left the form. Without it the stored
		// value stands: the old default of 1 would have reset every booking's
		// guests on its next Update.
		$guests_posted = $request->has( 'mhmrentiva_edit_guests' );
		$guests        = max( 1, $request->int( 'mhmrentiva_edit_guests', 1 ) );
		// Without the status field (a form that does not carry it) the booking
		// keeps its status -- the old 'pending' default silently reset it.
		$status        = BookingMeta::posted_status( $request );
		$status_posted = '' !== $status;
		$status        = $status_posted ? $status : Status::get( $post_id );

		// Get special notes - always save if field exists
		$special_notes = $request->textarea( 'mhmrentiva_edit_special_notes' );

		// A return before the pickup is not saved; the stored range stands and
		// the rest of the Update goes on.
		if ( BookingEditDates::is_refused( $post_id, $pickup_date, $pickup_time, $dropoff_date, $dropoff_time ) ) {
			BookingEditNotice::queue( $post_id, BookingEditDates::notice(), 'warning' );
		}
		// Refused or untouched: the database values stand (BookingEditDates::to_write());
		// the availability check reads a range it can parse (to_check()).
		$posted_range = array( $pickup_date, $pickup_time, $dropoff_date, $dropoff_time );
		$check_range  = BookingEditDates::to_check( $post_id, $posted_range );
		list( $pickup_date, $pickup_time, $dropoff_date, $dropoff_time ) = BookingEditDates::to_write( $post_id, $posted_range );

		// Process selected add-ons. Not filter_sellable(): a booking may carry a
		// service switched off since, and this save must not delete it. Each
		// quantity is held to its add-on's maximum; the rows are priced for the
		// rental the way every other path prices them (they used to be written
		// at the unit price, so a per-day service read as one day).
		$selection = self::posted_selection( $post_id, $request );

		// A paid booking, or one with a payment in progress, does not move to a
		// vehicle on the other side of the site/vendor line: the stored vehicle
		// stays and the price floor below decides on it. On the same side it
		// keeps its remainder terms. See BookingEditVehicleMove.
		if ( BookingEditVehicleMove::refuse( $post_id, $new_vehicle_id ) ) {
			$new_vehicle_id = (int) get_post_meta( $post_id, '_mhmrentiva_vehicle_id', true );
		}

		// A price change that cannot be written yet (below what was collected, a
		// remaining-payment link exists, ...) keeps the vehicle, dates, times and
		// add-ons as stored; the rest of the Update goes on. Decided before
		// anything is written. See BookingEditPriceFloor.
		if ( BookingEditPriceFloor::refuse( $post_id, $new_vehicle_id, $pickup_date, $pickup_time, $dropoff_date, $dropoff_time, $selection ) ) {
			$new_vehicle_id = (int) get_post_meta( $post_id, '_mhmrentiva_vehicle_id', true );
			list( $pickup_date, $pickup_time, $dropoff_date, $dropoff_time ) = BookingEditPriceFloor::stored_range( $post_id );
			$check_range = array( $pickup_date, $pickup_time, $dropoff_date, $dropoff_time );
			$selection   = AddonSelection::for_booking( $post_id );
		}

		// This handler runs first (priority 5) and writes the vehicle and dates
		// before anything else does, so the availability check has to come before
		// that. A refused edit writes nothing; see guard_edit_availability().
		// The rental duration rule is decided there too, with the override box.
		// What was counted is written there, so the old vehicle is read first.
		$old_vehicle_id = get_post_meta( $post_id, '_mhmrentiva_vehicle_id', true );
		if ( ! BookingMeta::guard_edit_availability( $post_id, $new_vehicle_id, $check_range[0], $check_range[1], $check_range[2], $check_range[3], $status, RuleOverride::from_request( $request ), array( $pickup_date, $pickup_time, $dropoff_date, $dropoff_time ), true ) ) {
			return;
		}

		// Update vehicle if changed
		$vehicle_changed = false;
		if ( $new_vehicle_id > 0 && $new_vehicle_id != $old_vehicle_id ) {
			// Verify vehicle exists
			$vehicle_post = get_post( $new_vehicle_id );
			if ( $vehicle_post && $vehicle_post->post_type === 'mhmrentiva_vehicle' ) {
				if ( ! BookingMeta::edit_range_is_written( $post_id ) ) {
					update_post_meta( $post_id, '_mhmrentiva_vehicle_id', $new_vehicle_id );
					update_post_meta( $post_id, '_mhmrentiva_booking_vehicle_id', $new_vehicle_id ); // Legacy support
				}

				// Update booking title to reflect new vehicle
				$new_title = sprintf(
					/* translators: %s: vehicle title. */
					__( 'Booking - %s', 'mhm-rentiva' ),
					$vehicle_post->post_title
				);
				// The vehicle title comes from the database; wp_update_post()
				// unslashes (backslash class, second write).
				wp_update_post(
					wp_slash(
						array(
							'ID'         => (int) $post_id,
							'post_title' => $new_title,
						)
					)
				);

				$vehicle_changed = true;
			}
		}

		// Update meta values
		BookingMeta::write_edit_range( $post_id, $pickup_date, $pickup_time, $dropoff_date, $dropoff_time );
		if ( $guests_posted ) {
			update_post_meta( $post_id, '_mhmrentiva_guests', $guests );
		}
		// Unslashed once on input; the meta API unslashes again.
		update_post_meta( $post_id, '_mhmrentiva_special_notes', wp_slash( $special_notes ) );

		$selection->store( $post_id );

		// Days and add-on lines are priced at today's rates: only when a price
		// input moved (BookingPricingInputs), or a status-only Update rewrites
		// the lines of a booking whose total it keeps.
		if ( \MHMRentiva\Admin\Booking\Core\BookingPricingInputs::changed( $post_id ) ) {
			if ( $pickup_date && $dropoff_date ) {
				$start       = new \DateTime( $pickup_date );
				$end         = new \DateTime( $dropoff_date );
				$rental_days = $start->diff( $end )->days ?: 1;
				update_post_meta( $post_id, '_mhmrentiva_rental_days', $rental_days );
			}

			$addon_details = AddonManager::build_addon_details(
				$selection->ids(),
				array(
					'rental_days'      => (int) get_post_meta( $post_id, '_mhmrentiva_rental_days', true ),
					'addon_quantities' => $selection->quantities(),
				)
			);
			// Add-on titles from the database; slashed for the unslashing meta API.
			update_post_meta( $post_id, '_mhmrentiva_addon_details', wp_slash( $addon_details ) );
			update_post_meta( $post_id, '_mhmrentiva_addon_total', (float) array_sum( array_column( $addon_details, 'line_total' ) ) );
		}

		// A booking nothing is paid or being paid for takes the remainder terms
		// of its new vehicle, read from the dates just written and before it is
		// re-priced.
		if ( $vehicle_changed ) {
			BookingEditVehicleMove::reevaluate( $post_id, $new_vehicle_id );
		}

		// A new vehicle re-prices the booking -- after the add-ons and times are
		// written, so the calculator reads this Update's inputs, not the ones it
		// replaces.
		if ( $vehicle_changed && $pickup_date && $dropoff_date ) {
			BookingMeta::recalculate_booking_costs( $post_id, $pickup_date, $dropoff_date );
		}

		// Update status. The status-change history note is written by the
		// mhmrentiva_booking_status_changed hook update_status() fires
		// (BookingMeta::auto_add_status_change_note); calling it here as well
		// wrote every change twice.
		//
		// A request paid at pickup is approved after its new times are stored
		// below: whether the vehicle is free is asked about those.
		$is_request = PayAtPickup::is_marked( $post_id );
		if ( $status_posted && ! $is_request ) {
			BookingMeta::write_edit_status( $post_id, $status );
		}

		// Update legacy meta keys for backward compatibility
		update_post_meta( $post_id, '_mhmrentiva_booking_pickup_date', $pickup_date );
		update_post_meta( $post_id, '_mhmrentiva_booking_pickup_time', $pickup_time );
		update_post_meta( $post_id, '_mhmrentiva_booking_dropoff_date', $dropoff_date );
		update_post_meta( $post_id, '_mhmrentiva_booking_dropoff_time', $dropoff_time );
		if ( $guests_posted ) {
			update_post_meta( $post_id, '_mhmrentiva_booking_guests', $guests );
		}

		BookingMeta::sync_booking_timestamps( $post_id, $pickup_date, $pickup_time, $dropoff_date, $dropoff_time );
		if ( $status_posted && $is_request ) {
			BookingMeta::write_edit_status( $post_id, $status );
		}
		BookingMeta::invalidate_edit_caches( (int) $old_vehicle_id, (int) get_post_meta( $post_id, '_mhmrentiva_vehicle_id', true ) );
		BookingMeta::blocked_day_notice_after_write( $post_id );

		// A date the site moved, or a booking it reopened: the deadline and its
		// events follow, and a customer left with less than a day is not
		// cancelled automatically.
		\MHMRentiva\Admin\Payment\Remaining\RemainingSchedule::after_admin_edit( $post_id, $remaining_before );
	}

	/**
	 * The vehicle field of the edit form.
	 */
	private static function render_vehicle_select( int $vehicle_id ): void {
		echo '<div class="mhm-field-group">';
		echo '<label for="mhmrentiva_booking_edit_vehicle_id" class="mhm-field-label">' . esc_html__( 'Vehicle', 'mhm-rentiva' ) . '</label>';

		// Get all available vehicles
		$vehicles = get_posts(
			array(
				'post_type'      => 'mhmrentiva_vehicle',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);

		// The booking's own vehicle is offered whatever its status: listing
		// published vehicles only left a booking whose vehicle went to the
		// Trash (or back to draft) on "Select Vehicle", with no sign of the
		// vehicle it holds (manager-lens #15). Other unpublished vehicles are
		// not offered.
		$own_vehicle = $vehicle_id > 0 ? get_post( $vehicle_id ) : null;
		$own_status  = '';
		if ( $own_vehicle instanceof \WP_Post && 'mhmrentiva_vehicle' === $own_vehicle->post_type && 'publish' !== $own_vehicle->post_status ) {
			$own_status = $own_vehicle->post_status;
			array_unshift( $vehicles, $own_vehicle );
		}

		echo '<select id="mhmrentiva_booking_edit_vehicle_id" name="mhmrentiva_edit_vehicle_id" class="mhm-field-select">';
		echo '<option value="">' . esc_html__( 'Select Vehicle', 'mhm-rentiva' ) . '</option>';

		foreach ( $vehicles as $vehicle_option ) {
			$plate         = get_post_meta( $vehicle_option->ID, '_mhmrentiva_license_plate', true );
			$plate_display = $plate ? ' (' . $plate . ')' : '';
			$status_note   = '';
			if ( '' !== $own_status && (int) $vehicle_option->ID === $vehicle_id ) {
				$status_note = ' — ' . self::vehicle_status_label( $own_status );
			}
			// The plate stays last: the edit screen's script reads it from "(PLATE)" at the end.
			echo '<option value="' . esc_attr( (string) $vehicle_option->ID ) . '"' . selected( $vehicle_id, (int) $vehicle_option->ID, false ) . '>' . esc_html( $vehicle_option->post_title . $status_note . $plate_display ) . '</option>';
		}

		echo '</select>';

		if ( '' !== $own_status ) {
			$note = 'trash' === $own_status
				? __( 'This vehicle is in the Trash: customers can no longer open its page. Restore it from the Vehicles list, or pick another vehicle.', 'mhm-rentiva' )
				: __( 'This vehicle is not published: customers can no longer open its page.', 'mhm-rentiva' );
			echo '<p class="description mhm-vehicle-status-note" data-vehicle-id="' . esc_attr( (string) $vehicle_id ) . '">' . esc_html( $note ) . '</p>';
		}

		// Plate is shown inside the vehicle dropdown option and updated dynamically by JS

		echo '</div>';
	}

	/**
	 * What stands in its place for a booking without a vehicle. A record that
	 * names both shows its vehicle; nobody answers for it.
	 */
	private static function render_named( int $booking_id, int $vehicle_id ): void {
		$label = $vehicle_id > 0 ? get_the_title( $vehicle_id ) : BookingResources::label_of( $booking_id );

		echo '<div class="mhm-field-group">';
		echo '<span class="mhm-field-label">' . ( $vehicle_id > 0 ? esc_html__( 'Vehicle', 'mhm-rentiva' ) : esc_html__( 'Booked service', 'mhm-rentiva' ) ) . '</span>';
		echo '<strong>' . esc_html( '' !== $label ? $label : '—' ) . '</strong>';
		if ( $vehicle_id <= 0 && ! BookingResources::is_answered( $booking_id ) ) {
			echo '<p class="description">' . esc_html__( 'The add-on that sold this booking is not active, so its places cannot be checked.', 'mhm-rentiva' ) . '</p>';
		}
		echo '<p class="description">' . esc_html__( 'The dates and times of this booking are those of the service and are not changed here.', 'mhm-rentiva' ) . '</p>';
		echo '</div>';
	}

	/**
	 * The word shown beside an unpublished vehicle in the selector.
	 */
	private static function vehicle_status_label( string $status ): string {
		if ( 'trash' === $status ) {
			return __( 'In Trash', 'mhm-rentiva' );
		}
		$object = get_post_status_object( $status );

		return $object && is_string( $object->label ) ? $object->label : $status;
	}
}
