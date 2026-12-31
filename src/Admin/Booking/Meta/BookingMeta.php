<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Meta;

if (! defined('ABSPATH')) {
	exit;
}


use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Resource\BookingResources;
use MHMRentiva\Admin\Booking\Resource\ResourceGate;
use MHMRentiva\Admin\Booking\Rules\RuleOverride;
use MHMRentiva\Admin\Booking\Helpers\BookingMetaReader;
use MHMRentiva\Admin\Booking\Helpers\BookingMutex;
use MHMRentiva\Admin\Booking\Helpers\BookingMutexBusy;
use MHMRentiva\Admin\Booking\Helpers\Locker;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\PickupPayment;
use MHMRentiva\Admin\Payment\Pickup\PickupWords;
use MHMRentiva\Admin\Payment\Pickup\RequestGate;
use MHMRentiva\Admin\Payment\Pickup\RequestMails;
use MHMRentiva\Admin\Settings\Settings;
use MHMRentiva\Admin\Core\MetaBoxes\AbstractMetaBox;
use MHMRentiva\Admin\Core\Security\VerifiedRequest;
use MHMRentiva\Admin\Core\Utilities\SiteLocaleString;
use MHMRentiva\Admin\Emails\Core\Mailer;
use MHMRentiva\Admin\Emails\Core\Templates;



// Include manual booking meta box
require_once __DIR__ . '/ManualBookingMetaBox.php';

// Include booking edit meta box
require_once __DIR__ . '/BookingEditMetaBox.php';

final class BookingMeta extends AbstractMetaBox {



	/**
	 * Safe sanitize text field that handles null values
	 * Includes wp_unslash for WPCS compliance with superglobal sanitization
	 */
	public static function sanitize_text_field_safe($value)
	{
		if ($value === null || $value === '') {
			return '';
		}
		return sanitize_text_field(wp_unslash( (string) $value));
	}

	/**
	 * Flag to ensure register() is called only once
	 */
	private static bool $registered = false;

	/**
	 * The "Send email to customer" types: the Settings templates the
	 * customer also receives automatically, and a custom message. "Payment
	 * reminder" left the box (user decision 2026-11-08): the payment link goes
	 * out from Payment management only. Anything else is refused.
	 */
	private const CUSTOMER_EMAIL_TEMPLATES = array( 'booking_created_customer', 'booking_reminder_customer', 'booking_cancelled' );

	/** The custom message's key in the e-mail log. */
	private const CUSTOMER_EMAIL_CUSTOM_LOG_KEY = 'manual_customer';

	/** Note types an operator may add by hand ('manual' is the AJAX default). */
	private const NOTE_TYPES = array( 'note', 'manual', 'customer_contact' );

	/**
	 * Flag to ensure admin_action_editpost hook is registered only once
	 */
	private static bool $editpostHookRegistered = false;

	protected static function get_post_type(): string
	{
		return 'mhmrentiva_booking';
	}

	protected static function get_meta_box_id(): string
	{
		return 'mhmrentiva_booking_status';
	}

	protected static function get_title(): string
	{
		return __('Booking Status', 'mhm-rentiva');
	}

	protected static function get_fields(): array
	{
		return array(
			'mhmrentiva_booking_status' => array(
				'title'    => __('Booking Status', 'mhm-rentiva'),
				'context'  => 'side',
				'priority' => 'high',
				'template' => 'render_meta_box',
			),
		);
	}

	/**
	 * Registers meta box - only for existing bookings
	 */
	public static function register(): void
	{
		// Exit if already registered
		if (self::$registered) {
			return;
		}

		self::$registered = true;

		// Show meta box only for existing bookings
		add_action('add_meta_boxes', array( self::class, 'add_meta_boxes' ));

		// Load scripts
		add_action('admin_enqueue_scripts', array( self::class, 'enqueue_scripts' ));

		// Save meta
		add_action('save_post', array( self::class, 'save_meta' ), 10, 2);

		// Payment history around every booking Update (PaymentView): opens
		// before the writers at 5 and 10, closes after them.
		add_action('save_post', array( \MHMRentiva\Admin\Booking\Core\PaymentView::class, 'open_update_scope' ), 1, 2);
		add_action('save_post', array( \MHMRentiva\Admin\Booking\Core\PaymentView::class, 'close_update_scope' ), 99, 2);

		// Re-pricing only when a price input moved (BookingPricingInputs): the
		// fingerprint is taken before the writers at 5 and 10.
		add_action('save_post', array( \MHMRentiva\Admin\Booking\Core\BookingPricingInputs::class, 'open' ), 1, 2);
		add_action('save_post', array( \MHMRentiva\Admin\Booking\Core\BookingPricingInputs::class, 'close' ), 99, 2);

		// AJAX handlers
		add_action('wp_ajax_mhmrentiva_send_customer_email', array( self::class, 'ajax_send_customer_email' ));
		add_action('wp_ajax_mhmrentiva_get_email_template', array( self::class, 'ajax_get_email_template' ));
		add_action('wp_ajax_mhmrentiva_add_booking_history_note', array( self::class, 'ajax_add_booking_history_note' ));

		// Note: "Booking created" note is added manually (in ManualBookingMetaBox and BookingForm).
		// The status-change note is hooked in Core\Hooks: transitions happen in every context.
		// `mhmrentiva_payment_status_changed` was listened for here but fired by nothing in
		// either edition, so no payment note was ever written; the listener and its
		// method are gone. Payment notes come from the payment view's scopes.

		// Show admin notices
		add_action('admin_notices', array( self::class, 'show_admin_notices' ));
		add_action('admin_notices', array( self::class, 'show_blocked_day_notice' ));

		// ✅ Auto calculation hook
		add_action('mhmrentiva_booking_meta_updated', array( self::class, 'on_booking_meta_updated' ), 10, 3);
	}

	/**
	 * Adds meta box - only for existing bookings
	 */
	public static function add_meta_boxes(): void
	{
		global $post, $pagenow;

		// Show only for existing bookings (not when creating new booking)
		if ($pagenow === 'post-new.php' || ! $post || ! $post->ID || $post->post_type !== 'mhmrentiva_booking') {
			return;
		}

		// Booking summary meta box intentionally remains disabled to avoid conflicts with BookingEditMetaBox.

		// Customer email meta box
		add_meta_box(
			'mhmrentiva_customer_email_box',
			__('Send Email to Customer', 'mhm-rentiva'),
			array( self::class, 'render_customer_email_box' ),
			self::get_post_type(),
			'side',
			'default'
		);

		// Receipt review meta box -- only when the customer uploaded a receipt
		// Without one the box only said "no receipt"; the review
		// controls inside it need an attachment to act on.
		if ( (int) get_post_meta($post->ID, '_mhmrentiva_receipt_attachment_id', true) > 0 ) {
			add_meta_box(
				'mhmrentiva_receipt_box',
				__('Payment Receipt', 'mhm-rentiva'),
				array( self::class, 'render_receipt_box' ),
				self::get_post_type(),
				'side',
				'default'
			);
		}

		// Booking history is not a box of its own any more: the
		// Payment Management box draws it (render_history_section()).
	}

	public static function enqueue_scripts(string $hook): void
	{
		global $post_type;

		// Load only on booking edit screen
		if ($hook === 'post.php' && $post_type === 'mhmrentiva_booking') {
			wp_enqueue_script(
				'mhm-rentiva-booking-email-send',
				MHMRENTIVA_PLUGIN_URL . 'assets/js/admin/booking-email-send.js',
				array( 'jquery' ),
				MHMRENTIVA_VERSION,
				true
			);

			// Get booking ID for template loading
			global $post;
			$booking_id = $post && $post->ID ? $post->ID : 0;

			// Localize script
			wp_localize_script(
				'mhm-rentiva-booking-email-send',
				'mhmBookingEmail',
				array(
					'ajaxUrl'              => admin_url( 'admin-ajax.php' ),
					'bookingId'            => $booking_id,
					'emailNonce'           => wp_create_nonce( 'mhmrentiva_send_email' ),
					'confirmCreateAccount' => __( 'Create a WordPress account for this customer?', 'mhm-rentiva' ),
					'confirmRefund'        => __( 'Proceed with refund?', 'mhm-rentiva' ),
					'priceDecimals'        => \MHMRentiva\Admin\Payment\Core\Money::decimals(),
					'strings'              => array(
						'noteEmpty'      => __( 'Please enter a note.', 'mhm-rentiva' ),
						'noteAdded'      => __( 'Note added.', 'mhm-rentiva' ),
						/* translators: %s: the error message the server returned. */
						'noteError'      => __( 'Error: %s', 'mhm-rentiva' ),
						'noteFailed'     => __( 'The note could not be added.', 'mhm-rentiva' ),
						'sending'        => __( 'Sending...', 'mhm-rentiva' ),
						'success'        => __( 'Email sent successfully!', 'mhm-rentiva' ),
						/* translators: %s: the error message the server returned. */
						'sendError'      => __( 'The e-mail was not sent: %s', 'mhm-rentiva' ),
						'sendFailed'     => __( 'The e-mail could not be sent. Please try again.', 'mhm-rentiva' ),
						'securityError'  => __( 'Please refresh the page and try again.', 'mhm-rentiva' ),
						'templateError'  => __( 'The template could not be loaded.', 'mhm-rentiva' ),
						'confirmReplace' => __( 'Replace your changes with the selected template?', 'mhm-rentiva' ),
					),
				)
			);
		}
	}

	/**
	 * Render receipt review meta box
	 */
	/**
	 * Display label for a stored receipt status key; '-' when there is none.
	 *
	 * @param string $status Stored key (submitted / approved / rejected).
	 */
	public static function receipt_status_label(string $status): string
	{
		if ('' === $status) {
			return '-';
		}

		$labels = array(
			'submitted' => __('Submitted', 'mhm-rentiva'),
			'approved'  => __('Approved', 'mhm-rentiva'),
			'rejected'  => __('Rejected', 'mhm-rentiva'),
		);

		return $labels[ $status ] ?? $status;
	}

	public static function render_receipt_box(\WP_Post $post): void
	{
		$attach_id = (int) get_post_meta($post->ID, '_mhmrentiva_receipt_attachment_id', true);
		// The stored value is a key (submitted / approved / rejected); show its label.
		$status = self::receipt_status_label( (string) get_post_meta($post->ID, '_mhmrentiva_receipt_status', true));
		// Guarded endpoint rather than the raw uploads path: the file is customer
		// financial data and `private` post status does not gate the file itself.
		$url  = $attach_id ? \MHMRentiva\Admin\Frontend\Account\AccountController::get_receipt_url( (int) $post->ID) : '';
		$note = get_post_meta($post->ID, '_mhmrentiva_receipt_note', true);

		wp_nonce_field('mhmrentiva_receipt_review', 'mhmrentiva_receipt_nonce');

		// Template kullan
		$template_data = array(
			'attach_id' => $attach_id,
			'url'       => $url,
			'status'    => $status,
			'note'      => $note,
		);

		$template_path = plugin_dir_path(__FILE__) . '../../../templates/admin/booking-meta/receipt-box.php';
		if (file_exists($template_path)) {
			include $template_path;
		} else {
			// Fallback - old method
			echo '<div class="mhm-receipt-box">';
			if ($attach_id && $url) {
				echo '<p><strong>' . esc_html__('Receipt file:', 'mhm-rentiva') . '</strong><br/>';
				echo '<a href="' . esc_url($url) . '" target="_blank" rel="noopener">' . esc_html__('View / Download', 'mhm-rentiva') . '</a></p>';
			} else {
				echo '<p>' . esc_html__('No receipt uploaded.', 'mhm-rentiva') . '</p>';
			}
			$receipt_status = '' !== (string) $status ? $status : '-';
			echo '<p><strong>' . esc_html__('Status:', 'mhm-rentiva') . '</strong> ' . esc_html($receipt_status) . '</p>';
			echo '<p><label for="mhmrentiva_receipt_note"><strong>' . esc_html__('Admin Note', 'mhm-rentiva') . '</strong></label><br/>';
			echo '<textarea id="mhmrentiva_receipt_note" name="mhmrentiva_receipt_note" rows="3" style="width:100%">' . esc_textarea($note) . '</textarea></p>';
			echo '<p>';
			echo '<button type="submit" name="mhmrentiva_receipt_action" value="approve" class="button button-primary">' . esc_html__('Approve Receipt', 'mhm-rentiva') . '</button> ';
			echo '<button type="submit" name="mhmrentiva_receipt_action" value="reject" class="button">' . esc_html__('Reject Receipt', 'mhm-rentiva') . '</button>';
			echo '</p>';
			echo '</div>';
		}
	}



	/**
	 * Email customer about receipt status
	 */
	private static function email_customer_receipt_status(int $booking_id, string $status): void
	{
		// Same confusion as the receipt endpoints used to have: post_author on a
		// vehicle_booking is the admin (or the staff member who created it), never
		// the customer. Without this the receipt-status email went to the site
		// owner instead of the person who uploaded the receipt.
		$user_id = (int) get_post_meta($booking_id, '_mhmrentiva_customer_user_id', true);
		$user    = get_user_by('id', $user_id);
		if (! $user) {
			return;
		}

		// Get customer name from booking meta
		$customer_name = get_post_meta($booking_id, '_mhmrentiva_customer_name', true);
		if (! $customer_name) {
			$customer_name = $user->display_name;
			if (! $customer_name) {
				$customer_name = $user->user_login;
			}
		}

		$subject = ( $status === 'approved' )
			? __('Your payment receipt has been approved', 'mhm-rentiva')
			: __('Your payment receipt has been rejected', 'mhm-rentiva');

		$note          = get_post_meta($booking_id, '_mhmrentiva_receipt_note', true);
		$booking_title = get_the_title($booking_id);
		$account_url   = \MHMRentiva\Admin\Frontend\Account\AccountController::get_account_url();
		$link          = add_query_arg(array( 'endpoint' => 'payment-history' ), $account_url);

		// Prepare template data
		$template_data = array(
			'status'        => $status,
			'customer_name' => $customer_name,
			'booking_title' => $booking_title,
			'admin_note'    => $note,
			'account_url'   => $link,
		);

		// Load HTML template
		$template_path = MHMRENTIVA_PLUGIN_PATH . 'templates/emails/receipt-status-email.html.php';
		if (file_exists($template_path)) {
			ob_start();
			// Pass template data as $args for template
			$args = $template_data;
			include $template_path;
			$html_body = ob_get_clean();
		} else {
			// Fallback to plain text
			$html_body = self::get_receipt_email_plain_text($template_data);
		}

		// Send HTML email
		$headers = array(
			'Content-Type: text/html; charset=UTF-8',
			'From: ' . get_bloginfo('name') . ' <' . get_option('admin_email') . '>',
		);

		wp_mail($user->user_email, $subject, $html_body, $headers);
	}

	/**
	 * Get plain text fallback for receipt email
	 */
	private static function get_receipt_email_plain_text(array $data): string
	{
		$status_text = ( $data['status'] === 'approved' )
			? __('Your payment receipt has been approved', 'mhm-rentiva')
			: __('Your payment receipt has been rejected', 'mhm-rentiva');

		$body = sprintf(
			"%s\n\n%s: %s\n%s: %s\n\n%s: %s",
			$status_text,
			__('Booking', 'mhm-rentiva'),
			$data['booking_title'],
			__('Status', 'mhm-rentiva'),
			ucfirst($data['status']),
			__('Details', 'mhm-rentiva'),
			$data['account_url']
		);

		if (! empty($data['admin_note'])) {
			$body .= "\n\n" . __('Admin Note', 'mhm-rentiva') . ': ' . $data['admin_note'];
		}

		return $body;
	}

	public static function render_meta_box(\WP_Post $post, array $args = array()): void
	{
		// Nonce field
		wp_nonce_field('mhmrentiva_booking_meta_action', 'mhmrentiva_booking_meta_main_nonce');

		// Mevcut durum
		$current_status = Status::get($post->ID);

		// Booking details
		$vehicle_id    = (int) get_post_meta($post->ID, '_mhmrentiva_vehicle_id', true);
		$booked        = BookingResources::label_of($post->ID);
		$pickup_date   = get_post_meta($post->ID, '_mhmrentiva_pickup_date', true);
		$pickup_time   = get_post_meta($post->ID, '_mhmrentiva_pickup_time', true);
		$dropoff_date  = get_post_meta($post->ID, '_mhmrentiva_dropoff_date', true);
		$dropoff_time  = get_post_meta($post->ID, '_mhmrentiva_dropoff_time', true);
		$rental_days   = (int) get_post_meta($post->ID, '_mhmrentiva_rental_days', true);
		$total_price   = (float) get_post_meta($post->ID, '_mhmrentiva_total_price', true);
		$contact_name  = get_post_meta($post->ID, '_mhmrentiva_contact_name', true);
		$contact_email = get_post_meta($post->ID, '_mhmrentiva_contact_email', true);

		echo '<div class="mhm-rentiva-wrap">';

		// Summary text
		echo '<div class="booking-summary-header">';
		echo '<h4>' . esc_html__('Booking Details', 'mhm-rentiva') . '</h4>';
		echo '</div>';

		// Booking summary
		echo '<div class="booking-summary">';
		echo '<h4>' . esc_html__('Booking Summary', 'mhm-rentiva') . '</h4>';

		// Vehicle
		if ($vehicle_id) {
			$vehicle_title = get_the_title($vehicle_id);
			$vehicle_link  = get_edit_post_link($vehicle_id);
			echo '<p><strong>' . esc_html__('Vehicle:', 'mhm-rentiva') . '</strong> ';
			if ($vehicle_link) {
				echo '<a href="' . esc_url($vehicle_link) . '" target="_blank">' . esc_html($vehicle_title) . '</a>';
			} else {
				echo esc_html($vehicle_title);
			}
			echo '</p>';
		} elseif ('' !== $booked) {
			echo '<p><strong>' . esc_html__('Booked service:', 'mhm-rentiva') . '</strong> ' . esc_html($booked) . '</p>';
		}

		// Editable booking details
		$guests = get_post_meta($post->ID, '_mhmrentiva_guests', true);
		if (! $guests) {
			$guests = get_post_meta($post->ID, '_mhmrentiva_booking_guests', true);
		}
		if (! $guests) {
			$guests = 1;
		}

		// Get time data from correct meta keys
		$pickup_time_correct = get_post_meta($post->ID, '_mhmrentiva_start_time', true);
		if (! $pickup_time_correct) {
			$pickup_time_correct = get_post_meta($post->ID, '_mhmrentiva_pickup_time', true);
		}
		if (! $pickup_time_correct) {
			$pickup_time_correct = get_post_meta($post->ID, '_mhmrentiva_booking_pickup_time', true);
		}

		$dropoff_time_correct = get_post_meta($post->ID, '_mhmrentiva_end_time', true);
		if (! $dropoff_time_correct) {
			$dropoff_time_correct = get_post_meta($post->ID, '_mhmrentiva_dropoff_time', true);
		}
		if (! $dropoff_time_correct) {
			$dropoff_time_correct = get_post_meta($post->ID, '_mhmrentiva_booking_dropoff_time', true);
		}

		echo '<div class="edit-section">';
		echo '<h5>' . esc_html__('Booking Details', 'mhm-rentiva') . '</h5>';

		echo '<div class="field-row">';
		echo '<div class="field-group">';
		echo '<label for="mhmrentiva_edit_pickup_date">' . esc_html__('Pickup Date', 'mhm-rentiva') . '</label>';
		echo '<input type="date" id="mhmrentiva_edit_pickup_date" name="mhmrentiva_edit_pickup_date" value="' . esc_attr($pickup_date) . '" class="regular-text">';
		echo '</div>';

		echo '<div class="field-group">';
		echo '<label for="mhmrentiva_edit_pickup_time">' . esc_html__('Pickup Time', 'mhm-rentiva') . '</label>';
		echo '<input type="time" id="mhmrentiva_edit_pickup_time" name="mhmrentiva_edit_pickup_time" value="' . esc_attr($pickup_time_correct) . '" class="regular-text">';
		echo '</div>';
		echo '</div>';

		echo '<div class="field-row">';
		echo '<div class="field-group">';
		echo '<label for="mhmrentiva_edit_dropoff_date">' . esc_html__('Return Date', 'mhm-rentiva') . '</label>';
		echo '<input type="date" id="mhmrentiva_edit_dropoff_date" name="mhmrentiva_edit_dropoff_date" value="' . esc_attr($dropoff_date) . '" class="regular-text">';
		echo '</div>';

		echo '<div class="field-group">';
		echo '<label for="mhmrentiva_edit_dropoff_time">' . esc_html__('Return Time', 'mhm-rentiva') . '</label>';
		echo '<input type="time" id="mhmrentiva_edit_dropoff_time" name="mhmrentiva_edit_dropoff_time" value="' . esc_attr($dropoff_time_correct) . '" class="regular-text">';
		echo '</div>';
		echo '</div>';

		RuleOverride::render_checkbox();

		echo '<div class="field-group">';
		echo '<label for="mhmrentiva_edit_guests">' . esc_html__('Number of Guests', 'mhm-rentiva') . '</label>';
		echo '<input type="number" id="mhmrentiva_edit_guests" name="mhmrentiva_edit_guests" value="' . esc_attr($guests) . '" min="1" max="10" class="small-text">';
		echo '</div>';
		echo '</div>';

		// Read-only summary information
		echo '<div class="readonly-section">';
		echo '<h5>' . esc_html__('Booking Summary', 'mhm-rentiva') . '</h5>';

		// Vehicle (read-only)
		if ($vehicle_id) {
			$vehicle_title = get_the_title($vehicle_id);
			$vehicle_link  = get_edit_post_link($vehicle_id);
			echo '<p><strong>' . esc_html__('Vehicle:', 'mhm-rentiva') . '</strong> ';
			if ($vehicle_link) {
				echo '<a href="' . esc_url($vehicle_link) . '" target="_blank">' . esc_html($vehicle_title) . '</a>';
			} else {
				echo esc_html($vehicle_title);
			}
			echo '</p>';
		} elseif ('' !== $booked) {
			echo '<p><strong>' . esc_html__('Booked service:', 'mhm-rentiva') . '</strong> ' . esc_html($booked) . '</p>';
		}

		// Days count (read-only) - Can be updated via JavaScript
		if ($rental_days > 0) {
			echo '<p><strong>' . esc_html__('Days:', 'mhm-rentiva') . '</strong> <span id="mhmrentiva_rental_days_display">' . esc_html( (string) $rental_days) . '</span></p>';
		}

		// Total price (read-only) - Can be updated via JavaScript
		if ($total_price > 0) {
			echo '<p><strong>' . esc_html__('Total:', 'mhm-rentiva') . '</strong> <span id="mhmrentiva_total_price_display">' . esc_html(self::format_price($total_price)) . '</span></p>';
		}
		echo '</div>';

		echo '</div>';

		echo '</div>';
	}

	/**
	 * The submitted booking meta, or null when this request carries no nonce
	 * that authorises saving this booking.
	 *
	 * Both accepted forms answer here, each as its own early return: the
	 * metabox's own form (mhmrentiva_booking_meta_main_nonce) and the classic
	 * editor's Update button (_wpnonce for core's update-post_{id}). The
	 * verified payload travels back with the verdict so the nonce check and the
	 * superglobal access stay in one scope.
	 */
	private static function verified_save_request(int $post_id): ?VerifiedRequest
	{
		$own_nonce = sanitize_text_field(wp_unslash($_POST['mhmrentiva_booking_meta_main_nonce'] ?? ''));
		if (wp_verify_nonce($own_nonce, 'mhmrentiva_booking_meta_action')) {
			return VerifiedRequest::from($_POST);
		}

		$core_nonce = sanitize_text_field(wp_unslash($_POST['_wpnonce'] ?? ''));
		if (wp_verify_nonce($core_nonce, 'update-post_' . $post_id)) {
			return VerifiedRequest::from($_POST);
		}

		return null;
	}

	/**
	 * Status and booking-detail fields of an admin save, split out of save_meta()
	 * so they can be skipped as one unit when guard_edit_availability() refuses.
	 */
	private static function save_booking_fields(int $post_id, VerifiedRequest $req, string $new_status): void
	{
		// Status update - Handle both field names from different meta boxes
		// A request paid at pickup is approved after its new times are stored
		// below: whether the vehicle is free is asked about those.
		$is_request = PayAtPickup::is_marked($post_id);
		if ($new_status && ! $is_request) {
			self::write_edit_status($post_id, $new_status);
		}

		// Update booking details
		$pickup_date  = $req->text('mhmrentiva_edit_pickup_date');
		$pickup_time  = $req->text('mhmrentiva_edit_pickup_time');
		$dropoff_date = $req->text('mhmrentiva_edit_dropoff_date');
		$dropoff_time = $req->text('mhmrentiva_edit_dropoff_time');
		// No guests field on the edit form any more: only a posted
		// value is written, so the stored guests survive an Update.
		$guests_posted = $req->has('mhmrentiva_edit_guests');
		$guests        = max(1, $req->int('mhmrentiva_edit_guests', 1));
		$special_notes = $req->textarea('mhmrentiva_edit_special_notes');

		// Same rule as the edit box's saver: a reversed range
		// keeps the stored dates. The notice is queued there.
		if (BookingEditDates::is_refused($post_id, $pickup_date, $pickup_time, $dropoff_date, $dropoff_time)) {
			// Queued here too: this saver can run alone. Not over a notice that already says it -- the edit box's saver
			// may have joined it with a price refusal in the one slot.
			if (! str_contains(BookingEditNotice::peek($post_id), BookingEditDates::notice())) {
				BookingEditNotice::queue($post_id, BookingEditDates::notice(), 'warning');
			}
		}
		// Refused or untouched: the database values stand (BookingEditDates::to_write()).
		list($pickup_date, $pickup_time, $dropoff_date, $dropoff_time) = BookingEditDates::to_write($post_id, array( $pickup_date, $pickup_time, $dropoff_date, $dropoff_time ));
		// A price change this request refused keeps the stored range here too
		// (decided in save_meta(), before the availability check).
		if (BookingEditPriceFloor::refused($post_id)) {
			list($pickup_date, $pickup_time, $dropoff_date, $dropoff_time) = BookingEditPriceFloor::stored_range($post_id);
		}

		// Update meta data
		self::write_edit_range($post_id, $pickup_date, $pickup_time, $dropoff_date, $dropoff_time);
		if ($guests_posted) {
			update_post_meta($post_id, '_mhmrentiva_guests', $guests);
		}
		// Unslashed once on input; the meta API unslashes again.
		update_post_meta($post_id, '_mhmrentiva_special_notes', wp_slash($special_notes));

		// Re-price only when a price input moved (BookingPricingInputs): the
		// dates are filled in on every Update, and re-pricing a paid booking at
		// today's rates on a status-only change rewrote what it had cost.
		if ($pickup_date && $dropoff_date && \MHMRentiva\Admin\Booking\Core\BookingPricingInputs::changed($post_id)) {
			self::recalculate_booking_costs($post_id, $pickup_date, $dropoff_date);
		}

		// ✅ WordPress hook with auto calculation
		do_action('mhmrentiva_booking_meta_updated', $post_id, $pickup_date, $dropoff_date);
		update_post_meta($post_id, '_mhmrentiva_booking_pickup_date', $pickup_date);
		update_post_meta($post_id, '_mhmrentiva_booking_pickup_time', $pickup_time);
		update_post_meta($post_id, '_mhmrentiva_booking_dropoff_date', $dropoff_date);
		update_post_meta($post_id, '_mhmrentiva_booking_dropoff_time', $dropoff_time);
		if ($guests_posted) {
			update_post_meta($post_id, '_mhmrentiva_booking_guests', $guests);
		}

		self::sync_booking_timestamps($post_id, $pickup_date, $pickup_time, $dropoff_date, $dropoff_time);
		if ($new_status && $is_request) {
			self::write_edit_status($post_id, $new_status);
		}
		self::invalidate_edit_caches( (int) get_post_meta($post_id, '_mhmrentiva_vehicle_id', true));
		self::blocked_day_notice_after_write($post_id);
	}

	/** The status an admin edit asks for, for both savers: the field, or the one it was called before. */
	public static function posted_status(VerifiedRequest $req): string
	{
		$status = $req->text('mhmrentiva_edit_status');

		return '' !== $status ? $status : $req->text('mhmrentiva_booking_status');
	}

	public static function save_meta(int $post_id, \WP_Post $post): void
	{
		// This handler is hooked to the UNTYPED `save_post`, so it runs for every post
		// type on the site. Nothing further down tells a booking apart from a page: the
		// nonce check below accepts core's own `update-post_{id}` nonce, which every
		// classic-editor save of every post type carries, and edit_post is true for an
		// author editing their own post. Without this line a page carrying
		// mhmrentiva_edit_status reached Status::update_status() and was given booking
		// status, history and dates.
		if ('mhmrentiva_booking' !== $post->post_type) {
			return;
		}

		// Autosave and revision check
		if (wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) {
			return;
		}

		// A valid nonce is REQUIRED. There used to be a "if our form fields are present, save
		// anyway" fallback here; it made the nonce effectively optional, so any cross-site POST
		// naming our fields wrote booking data on behalf of a logged-in editor (CSRF). The
		// metabox always renders wp_nonce_field() and the classic editor additionally sends
		// _wpnonce, so every legitimate save carries one of the two.
		$req = self::verified_save_request($post_id);
		if (null === $req) {
			return;
		}

		// Permission check
		if (! current_user_can('edit_post', $post_id)) {
			return;
		}

		// A cancellation request writes nothing here: the edit box's
		// saver ran it at priority 5, or -- when that saver did not run -- it is
		// run now. Either way the status and every price input stay as the
		// cancellation path left them. See BookingEditCancellation.
		$cancellation = BookingEditCancellation::handled($post_id);
		if (! $cancellation && BookingEditCancellation::requested($post_id, $req)) {
			BookingEditCancellation::run($post_id, $req);
			$cancellation = true;
		}

		// An edit that would put the booking on dates its vehicle is no longer free
		// for writes neither its status nor its dates; see guard_edit_availability().
		$new_status = self::posted_status($req);
		$dates   = array(
			$req->text('mhmrentiva_edit_pickup_date'),
			$req->text('mhmrentiva_edit_pickup_time'),
			$req->text('mhmrentiva_edit_dropoff_date'),
			$req->text('mhmrentiva_edit_dropoff_time'),
		);
		$range   = BookingEditDates::to_write($post_id, $dates);
		$dates   = BookingEditDates::to_check($post_id, $dates);
		// This saver writes no vehicle: it asks about the one the booking has.
		$vehicle = (int) get_post_meta($post_id, '_mhmrentiva_vehicle_id', true);
		// The same decision the edit box's saver took at priority 5 (asked once
		// per request); taken here when this saver runs alone. A refused price
		// change is checked for availability as stored.
		if (! $cancellation) {
			$written = BookingEditDates::to_write($post_id, $dates);
			if (BookingEditPriceFloor::refuse($post_id, $vehicle, $written[0], $written[1], $written[2], $written[3], BookingEditMetaBox::posted_selection($post_id, $req))) {
				$dates = BookingEditPriceFloor::stored_range($post_id);
			}
		}
		$edit_allowed = ! $cancellation && self::guard_edit_availability(
			$post_id,
			$vehicle,
			$dates[0],
			$dates[1],
			$dates[2],
			$dates[3],
			$new_status,
			RuleOverride::from_request($req),
			BookingEditPriceFloor::refused($post_id) ? $dates : $range
		);
		if ($edit_allowed) {
			self::save_booking_fields($post_id, $req, $new_status);
		}

		// Receipt review processing
		$receipt_nonce = $req->text('mhmrentiva_receipt_nonce');
		if ($receipt_nonce !== '' && wp_verify_nonce($receipt_nonce, 'mhmrentiva_receipt_review')) {
			if ($req->has('mhmrentiva_receipt_note')) {
				update_post_meta($post_id, '_mhmrentiva_receipt_note', wp_slash($req->textarea('mhmrentiva_receipt_note')));
			}
			$action = $req->text('mhmrentiva_receipt_action');
			if ($action !== '') {
				if ($action === 'approve') {
					update_post_meta($post_id, '_mhmrentiva_receipt_status', 'approved');
					SiteLocaleString::in_site_locale(static fn() => self::email_customer_receipt_status($post_id, 'approved'));
				} elseif ($action === 'reject') {
					update_post_meta($post_id, '_mhmrentiva_receipt_status', 'rejected');
					SiteLocaleString::in_site_locale(static fn() => self::email_customer_receipt_status($post_id, 'rejected'));
				}
			}
		}
	}

	/**
	 * Customer email sending meta box
	 */
	public static function render_customer_email_box(\WP_Post $post): void
	{
		// Use BookingQueryHelper to get customer info (handles multiple meta keys)
		$customer_info       = \MHMRentiva\Admin\Core\Utilities\BookingQueryHelper::getBookingCustomerInfo( (int) $post->ID);
		$customer_email      = $customer_info['email'] ?? '';
		$customer_first_name = $customer_info['first_name'] ?? '';
		$customer_last_name  = $customer_info['last_name'] ?? '';
		$customer_name       = trim($customer_first_name . ' ' . $customer_last_name);
		if (! $customer_name) {
			$customer_name = get_post_meta($post->ID, '_mhmrentiva_customer_name', true);
		}

		// Also try to get from WooCommerce order if available
		if (empty($customer_email) && class_exists('WooCommerce') && function_exists('wc_get_order')) {
			$order_id = \MHMRentiva\Admin\Core\Utilities\BookingQueryHelper::reference_order_id( (int) $post->ID );
			if ($order_id) {
				$order = call_user_func('wc_get_order', $order_id);
				if ($order) {
					$customer_email = $order->get_billing_email();
					$customer_name  = $order->get_billing_first_name() . ' ' . $order->get_billing_last_name();
				}
			}
		}

		// Also try to get from customer user ID
		if (empty($customer_email)) {
			$customer_user_id = (int) get_post_meta($post->ID, '_mhmrentiva_customer_user_id', true);
			if ($customer_user_id > 0) {
				$user = get_user_by('id', $customer_user_id);
				if ($user) {
					$customer_email = $user->user_email;
					$customer_name  = $user->display_name;
					if (! $customer_name) {
						$customer_name = $user->user_login;
					}
				}
			}
		}

		if (! $customer_email) {
			echo '<p class="description">' . esc_html__('No customer email found.', 'mhm-rentiva') . '</p>';
			return;
		}

		echo '<div class="mhm-customer-email-box">';
		if (! $customer_name) {
			$customer_name = 'N/A';
		}
		echo '<p><strong>' . esc_html__('Customer:', 'mhm-rentiva') . '</strong> ' . esc_html($customer_name) . '</p>';
		echo '<p><strong>' . esc_html__('Email:', 'mhm-rentiva') . '</strong> ' . esc_html($customer_email) . '</p>';

		echo '<hr style="margin: 15px 0;">';

		// The Settings templates the customer also gets automatically, plus a
		// custom message; type and subject side by side, the message in the
		// WordPress editor, the button on the right.
		echo '<div class="mhm-email-form" data-booking-id="' . (int) $post->ID . '">';
		wp_nonce_field('mhmrentiva_send_email', 'mhmrentiva_email_nonce');

		if (Mailer::customer_turned_off_notifications( (string) $customer_email)) {
			echo '<p class="description mhm-email-optout">' . esc_html__('The customer turned off automatic notifications. An e-mail you send here still goes out.', 'mhm-rentiva') . '</p>';
		}

		echo '<div class="mhm-email-row">';
		echo '<p class="mhm-email-field"><label for="email_type">' . esc_html__('Email type', 'mhm-rentiva') . '</label>';
		echo '<select id="email_type" class="widefat">';
		foreach (self::customer_email_type_labels( (int) $post->ID) as $type => $label) {
			echo '<option value="' . esc_attr($type) . '">' . esc_html($label) . '</option>';
		}
		echo '</select></p>';
		echo '<p class="mhm-email-field"><label for="email_subject">' . esc_html__('Subject', 'mhm-rentiva') . '</label>';
		echo '<input type="text" id="email_subject" class="widefat"></p>';
		echo '</div>';

		echo '<div class="mhm-email-message"><label for="email_message">' . esc_html__('Message', 'mhm-rentiva') . '</label>';
		wp_editor(
			'',
			'email_message',
			array(
				// Not posted with the booking form's Update: the box sends by AJAX.
				'textarea_name'  => 'mhmrentiva_email_message_draft',
				'media_buttons'  => false,
				'teeny'          => true,
				'quicktags'      => true,
				'wpautop'        => false,
				'textarea_rows'  => 8,
				'default_editor' => 'tinymce',
				'tinymce'        => array(
					'toolbar1' => 'bold,italic,link,unlink,bullist,numlist,undo,redo',
				),
			)
		);
		echo '</div>';

		echo '<p class="mhm-email-actions">';
		echo '<a href="' . esc_url(admin_url('admin.php?page=mhm-rentiva-settings&tab=email-templates&type=booking_notifications')) . '">' . esc_html__('Settings → E-mail templates', 'mhm-rentiva') . '</a>';
		echo '<button type="button" class="button button-primary mhm-email-send-btn">' . esc_html__('Send email', 'mhm-rentiva') . '</button>';
		echo '</p>';

		echo '</div>';
		echo '</div>';
	}

	/**
	 * The box's options, in the order the box shows them.
	 *
	 * @return array<string, string>
	 */
	private static function customer_email_type_labels(int $booking_id): array
	{
		$request = PayAtPickup::is_marked($booking_id)
			? PickupWords::mail_names(PickupWords::of_booking($booking_id))
			: array();

		return $request + array(
			'booking_created_customer'  => __('Booking confirmation', 'mhm-rentiva'),
			'booking_reminder_customer' => __('Booking reminder', 'mhm-rentiva'),
			'booking_cancelled'         => __('Booking cancellation', 'mhm-rentiva'),
			'custom'                    => __('Custom message', 'mhm-rentiva'),
		);
	}

	/**
	 * Booking history meta box
	 */
	/**
	 * The history as a section of the Payment Management box.
	 */
	public static function render_history_section(\WP_Post $post): void
	{
		echo '<div class="mhm-payment-history-section">';
		echo '<h4>' . esc_html__('Booking History', 'mhm-rentiva') . '</h4>';
		self::render_booking_history_box($post);
		echo '</div>';
	}

	public static function render_booking_history_box(\WP_Post $post): void
	{
		// Newest first, by when each entry happened -- not by its array key.
		$history = array_reverse(self::history_sorted( (int) $post->ID));

		echo '<div class="mhm-booking-history-box">';

		// Add-note controls. Not a form of their own: the box sits inside the
		// post form, so nothing here may be `required` (that blocked Update);
		// "Add note" refuses an empty note on its own (JS and server).
		echo '<div class="mhm-add-history-note" data-booking-id="' . (int) $post->ID . '">';
		echo '<h4>' . esc_html__('Add Note', 'mhm-rentiva') . '</h4>';

		wp_nonce_field('mhmrentiva_add_history_note', 'mhmrentiva_history_nonce');

		echo '<p>';
		echo '<label for="note_content">' . esc_html__('Note:', 'mhm-rentiva') . '</label><br/>';
		echo '<textarea id="note_content" name="note_content" rows="3" class="widefat" placeholder="' . esc_attr__('Add a note about this booking...', 'mhm-rentiva') . '"></textarea>';
		echo '</p>';

		echo '<p>';
		echo '<label for="note_type">' . esc_html__('Type:', 'mhm-rentiva') . '</label><br/>';
		echo '<select id="note_type" name="note_type" class="widefat" style="margin-bottom: 10px;">';
		// Status, payment and system rows are Rentiva's own.
		echo '<option value="note">' . esc_html__('Note', 'mhm-rentiva') . '</option>';
		echo '<option value="customer_contact">' . esc_html__('Customer Contact', 'mhm-rentiva') . '</option>';
		echo '</select>';
		echo '<span class="description">' . esc_html__('MHM Rentiva writes the status, payment and system rows itself.', 'mhm-rentiva') . '</span>';
		echo '</p>';

		echo '<p>';
		echo '<button type="button" class="button button-primary mhm-add-history-btn">' . esc_html__('Add Note', 'mhm-rentiva') . '</button>';
		echo '</p>';

		echo '</div>';

		// JavaScript for AJAX forms

		echo '<hr style="margin: 20px 0;">';

		// Show history notes
		echo '<div class="mhm-history-list">';
		echo '<h4>' . esc_html__('History', 'mhm-rentiva') . '</h4>';

		if ( empty( $history ) ) {
			echo '<p class="description">' . esc_html__( 'No history found.', 'mhm-rentiva' ) . '</p>';
		} else {
			$threshold = 5;
			$total     = count( $history );
			$index     = 0;

			foreach ( $history as $note ) {
				// `timestamp` is the site-local clock reading the writer stored.
				$timestamp = (int) ( $note['timestamp'] ?? 0 );
				$date      = date_i18n( get_option( 'date_format' ), $timestamp );
				$time      = date_i18n( get_option( 'time_format' ), $timestamp );
				$user      = get_userdata( (int) ( $note['user_id'] ?? 0 ) );
				$user_name = $user ? $user->display_name : esc_html__( 'System', 'mhm-rentiva' );

				$note_type    = (string) ( $note['type'] ?? 'note' );
				$type_class   = 'mhm-history-' . $note_type;
				$type_label   = self::get_history_type_label( $note_type );
				$hidden_class = ( $index >= $threshold ) ? ' mhm-history-item--hidden' : '';

				echo '<div class="mhm-history-item ' . esc_attr( $type_class ) . esc_attr($hidden_class) . '">';
				echo '<div class="mhm-history-header">';
				echo '<span class="mhm-history-type">' . esc_html( $type_label ) . '</span>';
				echo '<span class="mhm-history-date">' . esc_html( $date . ' ' . $time ) . '</span>';
				echo '</div>';
				echo '<div class="mhm-history-content">';
				// An anonymised booking keeps payment changes with the note
				// emptied (personal data erasure); name the change instead.
				$note_text = (string) ( $note['note'] ?? '' );
				if ( '' === $note_text && isset( $note['payment_from'], $note['payment_to'] ) ) {
					$note_text = \MHMRentiva\Admin\Booking\Core\PaymentView::label( (string) $note['payment_from'] ) . ' → ' . \MHMRentiva\Admin\Booking\Core\PaymentView::label( (string) $note['payment_to'] );
				}
				if ( '' !== $note_text ) {
					echo '<p>' . esc_html( $note_text ) . '</p>';
				}
				echo '<div class="mhm-history-meta">';
				/* translators: %s: user display name */
				echo '<span class="mhm-history-user">' . esc_html( sprintf( esc_html__( 'By %s', 'mhm-rentiva' ), $user_name ) ) . '</span>';
				echo '</div>';
				echo '</div>';
				echo '</div>';

				++$index;
			}

			if ( $total > $threshold ) {
				echo '<button type="button" class="mhm-history-show-more">+ '
					. absint( $total - $threshold )
					. ' ' . esc_html__( 'more entries', 'mhm-rentiva' )
					. '</button>';
			}
		}

		echo '</div>';

		// The notes are not private to the staff.
		echo '<p class="description mhm-history-privacy">' . esc_html__("These notes are included in the customer's personal data export.", 'mhm-rentiva') . '</p>';
		echo '</div>';
	}

	/**
	 * Gets history type label
	 *
	 * Public so the personal data exporter labels entries the way this box does.
	 */
	public static function get_history_type_label(string $type): string
	{
		$labels = array(
			'note'             => __('Note', 'mhm-rentiva'),
			'status_change'    => __('Status Change', 'mhm-rentiva'),
			'payment_update'   => __('Payment Update', 'mhm-rentiva'),
			'customer_contact' => __('Customer Contact', 'mhm-rentiva'),
			'system'           => __('System', 'mhm-rentiva'),
			'rule_changed'     => __('Rule changed', 'mhm-rentiva'),
			'rule_override'    => __('Rule override', 'mhm-rentiva'),
		);

		return $labels[ $type ] ?? esc_html__('Note', 'mhm-rentiva');
	}

	/**
	 * Add history note (programmatically) -- the only writer of
	 * `_mhmrentiva_booking_history`.
	 *
	 * The key is unique per entry: it used to be the second alone, so two
	 * writes in the same second (a status change and its note) kept only the
	 * last. `timestamp` stays the site-local clock reading it always was;
	 * readers order entries by history_sorted(), never by key.
	 *
	 * @param array{status_from?: string, status_to?: string, at?: int} $fields Structured fields (status changes, 6.4.0).
	 */
	public static function add_history_note(int $booking_id, string $note, string $type = 'note', ?int $user_id = null, array $fields = array()): bool
	{
		if (! $user_id) {
			$user_id = get_current_user_id();
		}

		$history = get_post_meta($booking_id, '_mhmrentiva_booking_history', true);
		if (! is_array($history)) {
			$history = array();
		}
		$timestamp = time() + current_datetime()->getOffset();

		$entry = array(
			'note'      => $note,
			'type'      => $type,
			'user_id'   => $user_id,
			'timestamp' => $timestamp,
		);
		// payment_from/payment_to: PaymentView's rows. Not status_*: the
		// customer timeline reads status_to and must not see payments.
		foreach (array( 'status_from', 'status_to', 'payment_from', 'payment_to' ) as $field) {
			if (isset($fields[ $field ])) {
				$entry[ $field ] = (string) $fields[ $field ];
			}
		}
		// Always a UTC instant: `timestamp` is a wall clock an hour of the year cannot place.
		$entry['at'] = isset($fields['at']) ? (int) $fields['at'] : time();

		$history[ $timestamp . '-' . wp_generate_password(6, false) ] = $entry;

		// The meta API unslashes; a note's backslash must survive.
		return update_post_meta($booking_id, '_mhmrentiva_booking_history', wp_slash($history)) !== false;
	}

	/**
	 * A booking's history, oldest first, each entry with `sort_ts` (UTC).
	 *
	 * The single reader order (admin history box, customer progress). New
	 * entries carry `at` (UTC); older ones only the site-local `timestamp`, a
	 * wall clock stored as if it were UTC, so it is read back as that wall clock
	 * in the site's timezone. In the repeated autumn hour two instants share a
	 * reading; the earlier one is taken (PHP alone picks the later), so an older
	 * entry never sorts after a newer one. Entries of the same instant keep their
	 * write order.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function history_sorted(int $booking_id): array
	{
		$history = get_post_meta($booking_id, '_mhmrentiva_booking_history', true);
		if (! is_array($history)) {
			return array();
		}

		$timezone = wp_timezone();
		$entries  = array();
		foreach ($history as $entry) {
			if (! is_array($entry)) {
				continue;
			}
			if (isset($entry['at']) && is_numeric($entry['at'])) {
				$sort_ts = (int) $entry['at'];
			} else {
				$wall    = gmdate('Y-m-d H:i:s', (int) ( $entry['timestamp'] ?? 0 ));
				$local   = new \DateTimeImmutable($wall, $timezone);
				$sort_ts = $local->getTimestamp();
				if ($local->setTimestamp($sort_ts - HOUR_IN_SECONDS)->format('Y-m-d H:i:s') === $wall) {
					$sort_ts -= HOUR_IN_SECONDS;
				}
			}
			$entry['sort_ts'] = $sort_ts;
			$entries[]        = $entry;
		}

		// usort is stable (PHP 8): equal instants keep their write order.
		usort($entries, static fn(array $a, array $b): int => $a['sort_ts'] <=> $b['sort_ts']);

		return $entries;
	}

	/**
	 * Is this booking a transfer rather than a rental? Same detection the mailer uses.
	 */
	public static function is_transfer_booking(int $booking_id): bool
	{
		$is_transfer_flag = (string) get_post_meta($booking_id, '_mhmrentiva_is_transfer', true);

		return (int) get_post_meta($booking_id, '_mhmrentiva_transfer_origin_id', true) > 0
			|| 'transfer' === (string) get_post_meta($booking_id, '_mhmrentiva_service_type', true)
			|| in_array($is_transfer_flag, array( '1', 'yes', 'true' ), true);
	}

	/**
	 * Re-price a rental booking after an admin edit.
	 *
	 * Delegates to DepositCalculator::calculate_booking_deposit(), the calculator the
	 * booking form and the manual booking screen use, so an admin save produces the
	 * same total a customer would have been quoted: weekend multiplier, add-on
	 * pricing type and the vehicle's own deposit setting included. This method used
	 * to keep its own arithmetic and read two keys nothing writes, which dropped the
	 * add-ons from the total and charged a hard-coded 20% deposit.
	 *
	 * Limits: prices are read as they are today (a vehicle or add-on price changed
	 * since the booking re-prices it), and per-passenger add-ons are counted once,
	 * as the calculator counts them at checkout.
	 *
	 * Money already collected is kept (user decisions
	 * 2026-11-08/09): the offline channel's paid amount is DERIVED (PaymentState:
	 * total − remaining), so writing a higher total with remaining 0 made the
	 * whole new total read as paid. While anything has been collected, the
	 * difference between the new total and the collected amount is what remains
	 * owed; a full-payment booking that now owes something becomes a deposit
	 * booking (deposit = collected), so the existing remaining-amount surfaces
	 * show and collect it. A new total BELOW the collected amount never reaches
	 * this method from the edit screen (BookingEditPriceFloor refuses it).
	 */
	public static function recalculate_booking_costs(int $booking_id, string $pickup_date, string $dropoff_date): void
	{
		// A transfer is priced by route, not by the vehicle's daily rate; what is
		// no vehicle has no such rate.
		if (self::is_transfer_booking($booking_id) || BookingResources::is_named_booking($booking_id)) {
			return;
		}
		if (PayAtPickup::is_marked($booking_id) && ! BookingMutex::isHeld($booking_id)) {
			self::recalculate_request_costs($booking_id, $pickup_date, $dropoff_date);
			return;
		}

		$vehicle_id   = (int) get_post_meta($booking_id, '_mhmrentiva_vehicle_id', true);
		$payment_type = (string) get_post_meta($booking_id, '_mhmrentiva_payment_type', true);

		// Read before anything is written: the offline channel derives what was
		// paid from the total and the remaining amount this method rewrites.
		$state = \MHMRentiva\Admin\Payment\Core\PaymentState::forBooking($booking_id);
		// Mixed or foreign currencies, and an order shared with other bookings or
		// products, leave this booking's own share unknown. BookingEditPriceFloor refuses a
		// total change for both; the payment fields are left as they are below,
		// since rebuilding them from a deposit would reopen money already paid.
		// Collected is read on the total's own side of tax (paidOnPriceBasis()),
		// not as the orders' totals.
		$unknown   = BookingEditPriceFloor::collected_is_unknown($booking_id, $state);
		$collected = $unknown ? 0 : $state->paidOnPriceBasis();
		// A booking whose remainder is collected online owes its total less
		// what its orders hold; read before the total is rewritten.
		$online     = \MHMRentiva\Admin\Payment\Remaining\RemainingPolicy::ONLINE === \MHMRentiva\Admin\Payment\Remaining\RemainingPolicy::of_booking($booking_id);
		$due_before = $online ? \MHMRentiva\Admin\Payment\WooCommerce\RemainingPaymentHandler::online_due_minor($booking_id) : 0;

		// While money has been collected the total is computed in the
		// calculator's full mode: its deposit mode rounds to two decimals, so a
		// full -> deposit conversion would move the total on the next call.
		// A pricing calendar that cannot be read leaves every amount as it is
		// (no default price, spec §2): logged, and the operator is told.
		try {
			$quote = self::quote_total(
				$booking_id,
				$vehicle_id,
				$pickup_date,
				(string) get_post_meta($booking_id, '_mhmrentiva_start_time', true),
				$dropoff_date,
				(string) get_post_meta($booking_id, '_mhmrentiva_end_time', true),
				\MHMRentiva\Admin\Addons\AddonSelection::for_booking($booking_id),
				$collected > 0 || 'full' === $payment_type ? 'full' : 'deposit'
			);
		} catch (\MHMRentiva\Admin\Booking\Pricing\PricingUnavailable $e) {
			$e->report('booking_recalculation', array( 'booking_id' => $booking_id ));
			BookingEditNotice::queue($booking_id, __('The pricing calendar cannot be read, so the total was not recalculated. Check the booking price and save it again.', 'mhm-rentiva'));
			return;
		}
		if (null === $quote) {
			return;
		}

		// Asked before anything is written: a rental paid at pickup keeps the
		// price it was paid at, and one that is owed keeps what its order line
		// was worth at the old price.
		$is_request   = PayAtPickup::is_marked($booking_id);
		$debt_changes = $is_request && \MHMRentiva\Admin\Payment\Core\Money::toMinor($quote['total']) !== \MHMRentiva\Admin\Payment\Core\Money::toMinor( (float) get_post_meta($booking_id, '_mhmrentiva_total_price', true));
		if ($debt_changes && ! self::may_reprice_request($booking_id)) {
			return;
		}

		$days      = $quote['days'];
		$selection = $quote['selection'];
		$result    = $quote['result'];

		// The detail rows follow the new total, so the order, the account page
		// and the report do not keep the lines of the window before the edit.
		// Add-on titles from the database; slashed for the unslashing meta API
		// (backslash class).
		update_post_meta(
			$booking_id,
			'_mhmrentiva_addon_details',
			wp_slash(
				\MHMRentiva\Admin\Addons\AddonManager::build_addon_details(
					$selection->ids(),
					array(
						'rental_days'      => $days,
						'addon_quantities' => $selection->quantities(),
					)
				)
			)
		);

		$total_price  = $quote['total'];
		$stored_total = (float) get_post_meta($booking_id, '_mhmrentiva_total_price', true);

		update_post_meta($booking_id, '_mhmrentiva_rental_days', $days);
		update_post_meta($booking_id, '_mhmrentiva_addon_total', $result['addon_total']);
		update_post_meta($booking_id, '_mhmrentiva_total_price', $total_price);

		$stored_deposit = (float) get_post_meta($booking_id, '_mhmrentiva_deposit_amount', true);
		if ($is_request) {
			// A rental request is paid whole at pickup, whatever it costs now and
			// whatever its order says: no deposit, no remainder to collect.
			update_post_meta($booking_id, '_mhmrentiva_payment_type', 'full');
			update_post_meta($booking_id, '_mhmrentiva_deposit_amount', 0);
			update_post_meta($booking_id, '_mhmrentiva_remaining_amount', 0);
		} elseif ($unknown) {
			if (\MHMRentiva\Admin\Payment\Core\Money::toMinor($total_price) !== \MHMRentiva\Admin\Payment\Core\Money::toMinor($stored_total)) {
				// Only a path that skipped BookingEditPriceFloor gets here.
				\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::warning(
					'Booking re-priced while the amount collected for it is unknown; deposit and remaining amount left as they were.',
					array(
						'booking_id' => $booking_id,
						'total'      => \MHMRentiva\Admin\Payment\Core\Money::toMinor($total_price),
					),
					\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::CATEGORY_PAYMENT
				);
			}
		} elseif ($collected > 0 && $online) {
			// Every payment of this booking is an order: what it owes is the
			// new total less what its orders hold, refunds taken off, in the
			// store's own precision -- the figure its payment link is built
			// for and its payment is checked against.
			$precision = 10 ** \MHMRentiva\Admin\Payment\WooCommerce\RemainingPaymentHandler::debt_decimals();
			$due       = \MHMRentiva\Admin\Payment\WooCommerce\RemainingPaymentHandler::online_due_minor($booking_id);
			if ($due > 0 && 'deposit' !== $payment_type) {
				update_post_meta($booking_id, '_mhmrentiva_payment_type', 'deposit');
				update_post_meta($booking_id, '_mhmrentiva_deposit_amount', ( \MHMRentiva\Admin\Payment\WooCommerce\RemainingPaymentHandler::debt_minor($total_price) - $due ) / $precision);
			}
			update_post_meta($booking_id, '_mhmrentiva_remaining_amount', $due / $precision);

			// A debt the customer did not ask for: the booking is not
			// cancelled for it at its deadline, and the customer is told.
			if ($due > $due_before && $due < \MHMRentiva\Admin\Payment\WooCommerce\RemainingPaymentHandler::debt_minor($total_price)) {
				\MHMRentiva\Admin\Payment\Remaining\RemainingHold::place(
					$booking_id,
					get_current_user_id() > 0
						? \MHMRentiva\Admin\Payment\Remaining\RemainingHold::CAUSE_ADMIN_PRICE
						: \MHMRentiva\Admin\Payment\Remaining\RemainingHold::CAUSE_SYSTEM_PRICE
				);
			}
		} elseif ($collected > 0) {
			// What was collected stays collected; the rest of the new total is
			// owed. Minor units at the store's precision (Money), not "/100".
			$owed = \MHMRentiva\Admin\Payment\Core\Money::toMinor($total_price) - $collected;
			if ($owed > 0 && 'deposit' !== $payment_type) {
				update_post_meta($booking_id, '_mhmrentiva_payment_type', 'deposit');
				update_post_meta($booking_id, '_mhmrentiva_deposit_amount', \MHMRentiva\Admin\Payment\Core\Money::toMajor($collected));
			}
			if ($owed < 0) {
				// Only a path that skipped BookingEditPriceFloor gets here; the
				// collected money is not given back by writing a negative debt.
				\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::warning(
					'Booking re-priced below the amount collected; nothing is owed and the excess is not recorded.',
					array(
						'booking_id' => $booking_id,
						'collected'  => $collected,
						'total'      => \MHMRentiva\Admin\Payment\Core\Money::toMinor($total_price),
					),
					\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::CATEGORY_PAYMENT
				);
			}
			update_post_meta($booking_id, '_mhmrentiva_remaining_amount', \MHMRentiva\Admin\Payment\Core\Money::toMajor(max(0, $owed)));
		} elseif ('deposit' === $payment_type && $stored_deposit > 0 && \MHMRentiva\Admin\Payment\Core\Money::toMinor($stored_total) > 0
			&& 'percentage' === (string) get_post_meta($booking_id, '_mhmrentiva_deposit_type', true)
			&& 0 === \MHMRentiva\Admin\Core\Utilities\BookingQueryHelper::resolve_wc_order_id($booking_id)
			&& 0 === (int) get_post_meta($booking_id, '_mhmrentiva_remaining_order_id', true)
			&& self::payment_status_is_unpaid($booking_id)
		) {
			// Nothing collected, no order asking for the deposit or the
			// balance, and the stored payment status says unpaid too
			// (PaymentState's offline gate does not read the legacy key or
			// legacy values, so a booking the old writers marked paid can show
			// nothing collected): the deposit is a quote, not money taken. It follows the new total at
			// the rate the booking was made with (stored deposit / stored
			// total) -- not today's site rate, which a routine save must not
			// apply. Integer minor units, one division.
			$total_minor   = \MHMRentiva\Admin\Payment\Core\Money::toMinor($total_price);
			$deposit_minor = min(
				$total_minor,
				(int) round($total_minor * \MHMRentiva\Admin\Payment\Core\Money::toMinor($stored_deposit) / \MHMRentiva\Admin\Payment\Core\Money::toMinor($stored_total))
			);
			update_post_meta($booking_id, '_mhmrentiva_deposit_amount', \MHMRentiva\Admin\Payment\Core\Money::toMajor($deposit_minor));
			update_post_meta($booking_id, '_mhmrentiva_remaining_amount', \MHMRentiva\Admin\Payment\Core\Money::toMajor($total_minor - $deposit_minor));
		} elseif ('deposit' === $payment_type && ( $stored_deposit > 0 || 'full' === ( $result['payment_type'] ?? '' ) )) {
			// The deposit is what the order charged. Today's rate may differ (the
			// site or the vehicle changed since, or it now resolves to full
			// payment, which would call the whole total paid): keep the deposit
			// the booking carries -- none, if none was stored -- and leave the
			// rest of the new total owed.
			update_post_meta($booking_id, '_mhmrentiva_remaining_amount', max(0.0, round( (float) $total_price - $stored_deposit, 2)));
		} elseif ('deposit' === $payment_type || 'full' === $payment_type) {
			update_post_meta($booking_id, '_mhmrentiva_deposit_amount', $result['deposit_amount']);
			update_post_meta($booking_id, '_mhmrentiva_remaining_amount', $result['remaining_amount']);
		}

		// Update old meta keys for compatibility
		update_post_meta($booking_id, '_mhmrentiva_booking_rental_days', $days);
		update_post_meta($booking_id, '_mhmrentiva_booking_total_price', $total_price);
	}

	/**
	 * The price of a rental paid at pickup, and the mark that it was paid, are
	 * written under one lock: what is recorded as collected is what was owed.
	 */
	private static function recalculate_request_costs(int $booking_id, string $pickup_date, string $dropoff_date): void
	{
		$total = static fn(): int => \MHMRentiva\Admin\Payment\Core\Money::toMinor( (float) get_post_meta($booking_id, '_mhmrentiva_total_price', true));
		try {
			$changed = BookingMutex::run(
				$booking_id,
				static function () use ($booking_id, $pickup_date, $dropoff_date, $total): bool {
					wp_cache_delete($booking_id, 'post_meta');
					$before = $total();
					self::recalculate_booking_costs($booking_id, $pickup_date, $dropoff_date);

					return $total() !== $before;
				},
				BookingMutex::waitSeconds($booking_id)
			);
		} catch (BookingMutexBusy $e) {
			self::tell_price_kept($booking_id);
			return;
		}
		if ($changed) {
			PickupPayment::tell_new_debt($booking_id);
		}
	}

	private static function tell_price_kept(int $booking_id): void
	{
		$payment = (string) get_post_meta($booking_id, '_mhmrentiva_payment_status', true);
		$kept    = __('The booking could not be updated, so its total was not recalculated. Check the booking price and save it again.', 'mhm-rentiva');
		if ('paid' === $payment) {
			// Saving it again changes nothing before that.
			$kept = RequestGate::received_message() . ' ' . $kept;
		} elseif (PayAtPickup::is_collected($booking_id)) {
			$kept = RequestGate::refunded_message();
		}
		BookingEditNotice::queue($booking_id, $kept);
	}

	/**
	 * May the total of a rental paid at pickup change now? Only a path that
	 * skipped BookingEditPriceFloor asks about one that is paid already.
	 */
	private static function may_reprice_request(int $booking_id): bool
	{
		$why = 'it is marked as paid';
		if (! PayAtPickup::is_collected($booking_id)) {
			try {
				PickupPayment::keep_price_base($booking_id);

				return true;
			} catch (\RuntimeException $e) {
				$why = 'what its order line was worth could not be kept';
			}
		}
		self::tell_price_kept($booking_id);
		\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::warning(
			'A booking paid at pickup was not re-priced: ' . $why . '.',
			array( 'booking_id' => $booking_id ),
			\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::CATEGORY_PAYMENT
		);

		return false;
	}

	/**
	 * Whether the stored payment status says nothing was paid: the current
	 * key is 'pending', or neither the current nor the legacy key holds a
	 * value. Raw values on purpose -- PaymentView reads the legacy
	 * 'processing' / 'on-hold' as pending, and WooCommerce's 'processing'
	 * means the money was taken.
	 */
	private static function payment_status_is_unpaid(int $booking_id): bool
	{
		$current = (string) get_post_meta($booking_id, '_mhmrentiva_payment_status', true);
		if ('' !== $current) {
			return 'pending' === $current;
		}

		return '' === (string) get_post_meta($booking_id, '_mhmrentiva_booking_payment_status', true);
	}

	/**
	 * What a rental would cost with these inputs, written nowhere.
	 *
	 * The total comes back at the store's precision (Money); in full mode it is
	 * the calculator's total as it is, in deposit mode the calculator rounds.
	 * Null when the inputs cannot be priced (no vehicle, unreadable dates, the
	 * calculator refused).
	 *
	 * The day rules see the booking (spec §3 context): its id, the moment it
	 * was made (`post_date_gmt`) and purpose `recalc`.
	 *
	 * @param string $mode 'full' or 'deposit'.
	 * @return array{days: int, total: string, selection: \MHMRentiva\Admin\Addons\AddonSelection, result: array<string, mixed>}|null
	 */
	public static function quote_total(int $booking_id, int $vehicle_id, string $pickup_date, string $pickup_time, string $dropoff_date, string $dropoff_time, \MHMRentiva\Admin\Addons\AddonSelection $selection, string $mode): ?array
	{
		if ($vehicle_id <= 0) {
			return null;
		}

		$datetimes = \MHMRentiva\Admin\Booking\Helpers\Util::parse_datetimes($pickup_date, $pickup_time, $dropoff_date, $dropoff_time);
		if (is_wp_error($datetimes)) {
			return null;
		}

		$days   = \MHMRentiva\Admin\Booking\Helpers\Util::rental_days($datetimes['start_ts'], $datetimes['end_ts']);
		$result = \MHMRentiva\Admin\Vehicle\Deposit\DepositCalculator::calculate_booking_deposit(
			$vehicle_id,
			$days,
			'full' === $mode ? 'full' : 'deposit',
			$selection->ids(),
			$datetimes['start_ts'],
			$selection->quantities(),
			self::pricing_context($booking_id)
		);
		if (empty($result['success'])) {
			return null;
		}

		return array(
			'days'      => $days,
			'total'     => \MHMRentiva\Admin\Payment\Core\Money::toMajor(\MHMRentiva\Admin\Payment\Core\Money::toMinor( (float) $result['total_amount'])),
			'selection' => $selection,
			'result'    => $result,
		);
	}

	/**
	 * The day-rule context of re-pricing a stored booking: its id and the
	 * moment it was booked (`post_date_gmt`; omitted while WordPress has none,
	 * so the engine's default applies).
	 *
	 * @return array<string, mixed>
	 */
	private static function pricing_context(int $booking_id): array
	{
		if ($booking_id <= 0) {
			return array( 'purpose' => 'recalc' );
		}

		$context = array(
			'booking_id' => $booking_id,
			'purpose'    => 'recalc',
		);
		$booked  = get_post_time('U', true, $booking_id);
		if (is_int($booked) && $booked > 0) {
			$context['booked_ts'] = $booked;
		}
		return $context;
	}

	/**
	 * Statuses that hold a vehicle: the live statuses of the booking rule in
	 * BookingConflicts (STATUS_SQL). That rule also counts a completed booking
	 * whose return is still ahead: it is checked when the edit moves it, not
	 * when it is only completed.
	 */
	private const BLOCKING_STATUSES = array( 'pending_payment', 'pending', 'confirmed', 'in_progress' );

	/**
	 * One verdict per booking per request, so the two save_post handlers that
	 * both write an admin edit (BookingEditMetaBox at 5, save_meta at 10) see
	 * the same answer and only one notice is queued.
	 *
	 * @var array<int, bool>
	 */
	private static array $edit_availability_verdicts = array();

	/**
	 * Closed days an allowed edit reaches, held until the edit is written.
	 *
	 * @var array<int, list<string>>
	 */
	private static array $pending_blocked_days = array();

	/**
	 * The rental rule an allowed edit breaks under the operator's override,
	 * held until the verdict is final so it is noted once and only for a save.
	 *
	 * @var array<int, \WP_Error>
	 */
	private static array $pending_rule_overrides = array();

	/**
	 * Status changes an admin edit wrote under the vehicle's lock, held until
	 * the saver reaches its status step, where the listeners are told.
	 *
	 * @var array<int, array{0: string, 1: string}> Booking => from, to.
	 */
	private static array $written_statuses = array();

	/** @var array<int, true> Bookings whose vehicle, dates and times are stored as this edit wants them. */
	private static array $written_ranges = array();

	/** @var array<int, string> The status this edit has asked for already. */
	private static array $asked_statuses = array();

	/**
	 * May this admin edit be saved without putting the booking on dates its
	 * vehicle is no longer free for?
	 *
	 * Every other booking-writing path (checkout, manual booking) checks the
	 * vehicle under Locker::withLock(); an admin edit never did, so a booking
	 * could be moved onto someone else's dates, or a cancelled booking
	 * re-confirmed after its dates were sold. Only an edit that changes the
	 * vehicle, the dates or times, or moves the booking into a status that holds
	 * the vehicle is checked: an unrelated edit (a note, the guest count) on a
	 * booking that already overlaps another must not lock the operator out.
	 *
	 * An edit that was counted is also written here, under the same lock: what
	 * the count depends on (vehicle, dates, times, the status that holds the
	 * vehicle), all of it or nothing, so that a checkout cannot sell the same
	 * dates in between. The handlers write the rest, and tell the listeners of
	 * the new status (write_edit_status()).
	 *
	 * @param list<string>|null $range         Pickup date and time, return date and time as the handler writes them; null writes nothing here.
	 * @param bool              $write_vehicle Whether the handler writes the vehicle too.
	 */
	public static function guard_edit_availability(int $booking_id, int $vehicle_id, string $pickup_date, string $pickup_time, string $dropoff_date, string $dropoff_time, string $new_status, bool $rules_override = false, ?array $range = null, bool $write_vehicle = false): bool
	{
		if (! isset(self::$edit_availability_verdicts[ $booking_id ])) {
			$verdict = self::edit_availability_verdict($booking_id, $vehicle_id, $pickup_date, $pickup_time, $dropoff_date, $dropoff_time, $new_status, $rules_override, $range, $write_vehicle);
			$allowed = 'free' === $verdict;

			self::$edit_availability_verdicts[ $booking_id ] = $allowed;
			if ($allowed && null !== $range && self::edit_moves_nothing($booking_id, $vehicle_id, $range)) {
				self::$written_ranges[ $booking_id ] = true;
			}

			// The override is noted only for an edit that is saved.
			if ($allowed && isset(self::$pending_rule_overrides[ $booking_id ])) {
				RuleOverride::record($booking_id, self::$pending_rule_overrides[ $booking_id ]);
			}
			unset(self::$pending_rule_overrides[ $booking_id ]);

			if (! $allowed) {
				// 'conflict' or 'unverified': a check that could not run refuses
				// too, because it is the only thing between this edit and a
				// double booking. 'min_days' / 'max_days': the rental rule,
				// without the operator's override.
				$notices = array(
					'unverified'          => 'availability_unverified',
					'service'             => 'service_unavailable',
					'min_days'            => 'min_days_refused',
					'max_days'            => 'max_days_refused',
					'pricing_unavailable' => 'pricing_unavailable',
				);
				self::queue_admin_notice($notices[ $verdict ] ?? 'availability_conflict');

				// Core would still add ?message=1 and show "Booking updated." next to
				// our refusal. Drop it for this booking only.
				add_filter(
					'redirect_post_location',
					static function (string $location, int $post_id) use ($booking_id): string {
						return $post_id === $booking_id ? remove_query_arg('message', $location) : $location;
					},
					10,
					2
				);
			}
		}

		return self::$edit_availability_verdicts[ $booking_id ];
	}

	public static function edit_availability_allowed(int $booking_id): bool
	{
		return self::$edit_availability_verdicts[ $booking_id ] ?? true;
	}

	public static function reset_edit_availability_verdicts(): void
	{
		self::$edit_availability_verdicts = array();
		self::$pending_blocked_days       = array();
		self::$pending_rule_overrides     = array();
		self::$written_statuses           = array();
		self::$written_ranges             = array();
		self::$asked_statuses             = array();
	}

	/**
	 * Did guard_edit_availability() write the vehicle, dates and times of this
	 * edit, or find them stored? They are not written again: the lock is gone,
	 * and another request may have moved the booking and sold its dates since.
	 */
	public static function edit_range_is_written(int $booking_id): bool
	{
		return isset(self::$written_ranges[ $booking_id ]);
	}

	/**
	 * Is all this edit would write already stored? Then it leaves it alone: the
	 * values it carries are as old as the form.
	 *
	 * @param list<string> $range Pickup date and time, return date and time.
	 */
	private static function edit_moves_nothing(int $booking_id, int $vehicle_id, array $range): bool
	{
		if ($vehicle_id > 0 && $vehicle_id !== (int) get_post_meta($booking_id, '_mhmrentiva_vehicle_id', true)) {
			return false;
		}
		foreach (self::edit_writes($range, 0, '') as $key => $value) {
			// All of its rows: a doubled field is not as this edit wants it.
			if (array( (string) $value ) !== array_map('strval', get_post_meta($booking_id, $key))) {
				return false;
			}
		}

		return true;
	}

	/** The dates and times of an admin edit, for both savers. */
	public static function write_edit_range(int $booking_id, string $pickup_date, string $pickup_time, string $dropoff_date, string $dropoff_time): void
	{
		if (self::edit_range_is_written($booking_id)) {
			return;
		}
		update_post_meta($booking_id, '_mhmrentiva_pickup_date', $pickup_date);
		update_post_meta($booking_id, '_mhmrentiva_start_time', $pickup_time);
		update_post_meta($booking_id, '_mhmrentiva_pickup_time', $pickup_time);
		update_post_meta($booking_id, '_mhmrentiva_dropoff_date', $dropoff_date);
		update_post_meta($booking_id, '_mhmrentiva_end_time', $dropoff_time);
		update_post_meta($booking_id, '_mhmrentiva_dropoff_time', $dropoff_time);
	}

	/**
	 * The status step of an admin edit, for both savers. A change that
	 * guard_edit_availability() already wrote is announced, once; any other is
	 * asked for here, and a refusal is shown on the edit screen. The second
	 * saver does not ask for it again: the booking may have been cancelled in
	 * between, or the screen would show a refusal that no longer stands.
	 */
	public static function write_edit_status(int $booking_id, string $status): void
	{
		if ( ( self::$asked_statuses[ $booking_id ] ?? '' ) === $status) {
			return;
		}
		self::$asked_statuses[ $booking_id ] = $status;
		if (isset(self::$written_statuses[ $booking_id ])) {
			list($from, $to) = self::$written_statuses[ $booking_id ];
			unset(self::$written_statuses[ $booking_id ]);
			do_action('mhmrentiva_booking_status_changed', $booking_id, $from, $to);
			return;
		}
		$from = Status::get($booking_id);
		if (! Status::update_status($booking_id, $status, get_current_user_id())) {
			RequestGate::tell_editor($booking_id);
			ResourceGate::tell_editor($booking_id);
			if ($from !== Status::get($booking_id)) {
				BookingEditNotice::add($booking_id, RequestGate::changed_message());
			}
		}
	}

	/**
	 * Queue the closed-days notice of an edit that has just been written.
	 * Called by each handler that writes an admin edit, after its writes; the
	 * first one queues it, the rest find nothing left.
	 */
	public static function blocked_day_notice_after_write(int $booking_id): void
	{
		if (! isset(self::$pending_blocked_days[ $booking_id ])) {
			return;
		}

		self::queue_blocked_day_notice($booking_id, self::$pending_blocked_days[ $booking_id ]);
		unset(self::$pending_blocked_days[ $booking_id ]);
	}

	/**
	 * @return string 'free', 'conflict', 'service' when a rental booking is moved
	 *                onto a vehicle not offered for rental, 'min_days' / 'max_days'
	 *                when a changed rental breaks the duration rule without the
	 *                operator's override, 'pricing_unavailable' when that rule could
	 *                not be read, or 'unverified' when it could not be decided:
	 *                the locked query or the write failed, or the booking is being
	 *                changed, or was changed, by another request.
	 *
	 * @param list<string>|null $range See guard_edit_availability().
	 */
	private static function edit_availability_verdict(int $booking_id, int $vehicle_id, string $pickup_date, string $pickup_time, string $dropoff_date, string $dropoff_time, string $new_status, bool $rules_override, ?array $range, bool $write_vehicle): string
	{
		// It keeps its times here, and its status is asked of its resource
		// (ResourceGate).
		if (BookingResources::is_named_booking($booking_id)) {
			return 'free';
		}

		// Only a vehicle CHANGE is gated: a booking made before the service gate
		// existed must still accept a date fix on the vehicle it already has.
		if ($vehicle_id > 0
			&& $vehicle_id !== (int) get_post_meta($booking_id, '_mhmrentiva_vehicle_id', true)
			&& 'mhmrentiva_vehicle' === get_post_type($vehicle_id)
			&& ! self::is_transfer_booking($booking_id)
			&& ! \MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper::allows_service($vehicle_id, 'rental')
		) {
			return 'service';
		}

		// The rental rule does not look at the status: a date change into a
		// status that frees the vehicle is still a booking on those dates.
		$rule = self::edit_rule_verdict($booking_id, $vehicle_id, $pickup_date, $pickup_time, $dropoff_date, $dropoff_time, $rules_override);
		if ('' !== $rule) {
			return $rule;
		}

		$old_status = Status::get($booking_id);
		$status     = ( '' !== $new_status && Status::can_transition($old_status, $new_status) ) ? $new_status : $old_status;
		if (Status::COMPLETED === $status && RequestGate::covers($booking_id, $old_status, $status)) {
			// The gate will refuse that: the booking goes on waiting on these dates.
			$status = $old_status;
		}

		$completed = Status::COMPLETED === $status;
		if (! $completed && ! in_array($status, self::BLOCKING_STATUSES, true)) {
			return 'free';
		}

		// Same rule BookingEditMetaBox applies before it writes a new vehicle.
		$old_vehicle_id = (int) get_post_meta($booking_id, '_mhmrentiva_vehicle_id', true);
		if ($vehicle_id <= 0 || 'mhmrentiva_vehicle' !== get_post_type($vehicle_id)) {
			$vehicle_id = $old_vehicle_id;
		}
		if ($vehicle_id <= 0) {
			return 'free';
		}

		$new_range = \MHMRentiva\Admin\Booking\Helpers\Util::parse_datetimes($pickup_date, $pickup_time, $dropoff_date, $dropoff_time);
		if (is_wp_error($new_range)) {
			// Unparseable dates were never checked here; refusing them now would
			// be a behaviour change outside this guard's job.
			return 'free';
		}

		if ($completed && $new_range['end_ts'] <= time()) {
			return 'free';
		}

		$stays = ! self::rental_window_changed($booking_id, $vehicle_id, $pickup_date, $pickup_time, $dropoff_date, $dropoff_time);
		// A request paid at pickup is moved by its own gate, after its times.
		$moves = $status !== $old_status && ! PayAtPickup::is_marked($booking_id);
		// One that waits for a payment may lapse any moment: whether it still
		// holds its dates is asked under the lock, when its status moves.
		$may_lapse = $moves && in_array($old_status, array( Status::PENDING_PAYMENT, Status::PENDING ), true);
		// Completed holds the vehicle until its return; one that is over is asked
		// about when it goes on.
		if ($stays && ! $may_lapse && ( Status::COMPLETED === $old_status ? $new_range['end_ts'] > time() : self::status_holds_vehicle($booking_id, $old_status) )) {
			return 'free';
		}
		// The dates it is said to stay on, as they are stored.
		$stays_on = $stays ? self::stored_edit_range($booking_id) : array();

		// Read the database, not a request cache filled before the lock.
		if (class_exists(\MHMRentiva\Admin\Booking\Helpers\Cache::class)) {
			\MHMRentiva\Admin\Booking\Helpers\Cache::invalidateVehicle($vehicle_id);
		}

		// Bookings only: an operator may put a booking on a blocked day (or keep
		// one that a day was closed under later) -- it is saved and the days are
		// named in a notice, never refused.
		$writes = null === $range ? array() : self::edit_writes($range, $write_vehicle && $vehicle_id !== $old_vehicle_id ? $vehicle_id : 0, $moves ? $status : '');
		try {
			$outcome = BookingMutex::run(
				$booking_id,
				static fn() => Locker::withLock(
					$vehicle_id,
					static function () use ($vehicle_id, $new_range, $booking_id, $old_vehicle_id, $old_status, $writes, $stays, $stays_on): ?int {
						// The verdict was reached on these; another request may have changed them.
						BookingMetaReader::lockBookingRow($booking_id);
						$stored = BookingMetaReader::one($booking_id, '_mhmrentiva_status', true);
						if ($old_status !== ( in_array($stored, Status::allowed(), true) ? $stored : Status::PENDING )
							|| $old_vehicle_id !== (int) BookingMetaReader::one($booking_id, '_mhmrentiva_vehicle_id', true)
						) {
							return null;
						}
						wp_cache_delete($booking_id, 'post_meta');
						if ($stays && $stays_on !== self::stored_edit_range($booking_id)) {
							// Moved meanwhile: this edit would put it back on dates it has let go.
							return null;
						}
						$overlaps = $stays && self::status_holds_vehicle($booking_id, $old_status)
							? 0
							: \MHMRentiva\Admin\Booking\Helpers\BookingConflicts::count_booking_overlaps_locked($vehicle_id, $new_range['start_ts'], $new_range['end_ts'], $booking_id);
						if (0 === $overlaps) {
							RequestGate::store($booking_id, $writes);
						}

						return $overlaps;
					}
				),
				BookingMutex::waitSeconds($booking_id)
			);
		} catch (\RuntimeException $e) {
			// Busy, unreadable, or a value that did not hold: rolled back whole.
			$outcome = null;
		} finally {
			wp_cache_delete($booking_id, 'post_meta');
		}

		if (null === $outcome) {
			return 'unverified';
		}

		if ($outcome > 0) {
			return 'conflict';
		}

		if (array() !== $writes) {
			self::$written_ranges[ $booking_id ] = true;
		}
		if (isset($writes['_mhmrentiva_status'])) {
			self::$written_statuses[ $booking_id ] = array( $old_status, $status );
		}

		// The notice says "saved anyway": it is queued by the write that
		// follows (blocked_day_notice_after_write()), not here.
		wp_cache_delete($vehicle_id, 'post_meta');
		self::$pending_blocked_days[ $booking_id ] = \MHMRentiva\Admin\Booking\Helpers\BookingConflicts::blocked_days_in($vehicle_id, $new_range['start_ts'], $new_range['end_ts']);

		return 'free';
	}

	/**
	 * What the availability count of an edit depends on, as the handlers write
	 * it. A range that cannot be parsed keeps the stored timestamps, as
	 * sync_booking_timestamps() does.
	 *
	 * @param list<string> $range      Pickup date and time, return date and time.
	 * @param int          $vehicle_id 0: not written.
	 * @param string       $status     '': not written.
	 * @return array<string, string|int>
	 */
	private static function edit_writes(array $range, int $vehicle_id, string $status): array
	{
		list($pickup_date, $pickup_time, $dropoff_date, $dropoff_time) = $range;

		$writes = array(
			'_mhmrentiva_pickup_date'  => $pickup_date,
			'_mhmrentiva_start_time'   => $pickup_time,
			'_mhmrentiva_pickup_time'  => $pickup_time,
			'_mhmrentiva_dropoff_date' => $dropoff_date,
			'_mhmrentiva_end_time'     => $dropoff_time,
			'_mhmrentiva_dropoff_time' => $dropoff_time,
		);
		$parsed = \MHMRentiva\Admin\Booking\Helpers\Util::parse_datetimes($pickup_date, $pickup_time, $dropoff_date, $dropoff_time);
		if (! is_wp_error($parsed)) {
			$writes['_mhmrentiva_start_ts'] = $parsed['start_ts'];
			$writes['_mhmrentiva_end_ts']   = $parsed['end_ts'];
		}
		if ($vehicle_id > 0) {
			$writes['_mhmrentiva_vehicle_id']         = $vehicle_id;
			$writes['_mhmrentiva_booking_vehicle_id'] = $vehicle_id; // Legacy support.
		}
		if ('' !== $status) {
			$writes['_mhmrentiva_status'] = $status;
		}

		return $writes;
	}

	/**
	 * The dates, times and timestamps the booking has: every row of each.
	 *
	 * @return array<string, list<string>>
	 */
	private static function stored_edit_range(int $booking_id): array
	{
		$rows = array();
		foreach (array( 'pickup_date', 'start_time', 'pickup_time', 'dropoff_date', 'end_time', 'dropoff_time', 'start_ts', 'end_ts' ) as $key) {
			$rows[ $key ] = array_map('strval', get_post_meta($booking_id, '_mhmrentiva_' . $key));
		}

		return $rows;
	}

	/**
	 * Does this edit move the booking -- another vehicle, date or time than the
	 * stored ones? Independent of the status.
	 *
	 * A vehicle that is not posted (0) or is not a vehicle means the stored one,
	 * as the savers write it. Ranges are compared as parsed instants, so an
	 * untouched form never reads as changed. A stored range that cannot be
	 * parsed, or a posted one that cannot, counts as changed.
	 */
	public static function rental_window_changed(int $booking_id, int $vehicle_id, string $pickup_date, string $pickup_time, string $dropoff_date, string $dropoff_time): bool
	{
		$old_vehicle_id = (int) get_post_meta($booking_id, '_mhmrentiva_vehicle_id', true);
		if ($vehicle_id <= 0 || 'mhmrentiva_vehicle' !== get_post_type($vehicle_id)) {
			$vehicle_id = $old_vehicle_id;
		}
		if ($vehicle_id !== $old_vehicle_id) {
			return true;
		}

		$new_range = \MHMRentiva\Admin\Booking\Helpers\Util::parse_datetimes($pickup_date, $pickup_time, $dropoff_date, $dropoff_time);
		$old_range = \MHMRentiva\Admin\Booking\Helpers\Util::parse_datetimes(
			(string) get_post_meta($booking_id, '_mhmrentiva_pickup_date', true),
			(string) ( get_post_meta($booking_id, '_mhmrentiva_start_time', true) ?: get_post_meta($booking_id, '_mhmrentiva_pickup_time', true) ),
			(string) get_post_meta($booking_id, '_mhmrentiva_dropoff_date', true),
			(string) ( get_post_meta($booking_id, '_mhmrentiva_end_time', true) ?: get_post_meta($booking_id, '_mhmrentiva_dropoff_time', true) )
		);

		return is_wp_error($new_range) || is_wp_error($old_range) || $old_range !== $new_range;
	}

	/**
	 * The rental duration rule for an admin edit: '' when it passes, is not
	 * asked (a transfer, an edit that does not move the booking, a range that
	 * cannot be parsed) or is overridden; otherwise the rule's error code, or
	 * 'pricing_unavailable' when the rule could not be read.
	 *
	 * An override is held in $pending_rule_overrides and noted by
	 * guard_edit_availability() once the edit is allowed.
	 */
	private static function edit_rule_verdict(int $booking_id, int $vehicle_id, string $pickup_date, string $pickup_time, string $dropoff_date, string $dropoff_time, bool $rules_override): string
	{
		if (self::is_transfer_booking($booking_id)
			|| ! self::rental_window_changed($booking_id, $vehicle_id, $pickup_date, $pickup_time, $dropoff_date, $dropoff_time)
		) {
			return '';
		}

		$range = \MHMRentiva\Admin\Booking\Helpers\Util::parse_datetimes($pickup_date, $pickup_time, $dropoff_date, $dropoff_time);
		if (is_wp_error($range)) {
			return '';
		}

		$old_vehicle_id = (int) get_post_meta($booking_id, '_mhmrentiva_vehicle_id', true);
		if ($vehicle_id <= 0 || 'mhmrentiva_vehicle' !== get_post_type($vehicle_id)) {
			$vehicle_id = $old_vehicle_id;
		}

		$context = array(
			'path'       => 'admin',
			'booking_id' => $booking_id,
		);
		// The rule may come through the pricing calendar (an add-on's
		// minimum per period). One that cannot be read refuses the move: an
		// unchecked rule is not a passed one (spec §2).
		try {
			$result = \MHMRentiva\Admin\Booking\Helpers\Util::validate_rental_duration($range['start_ts'], $range['end_ts'], $vehicle_id, $context);
			if (! is_wp_error($result)) {
				return '';
			}

			// Only the vehicle changed: the edit breaks the rule only when the old
			// vehicle passes it for the same range. A booking already outside the
			// rule (made before it rose, or saved outside it) is not the edit's
			// doing and saves without the box (spec §4).
			if ($vehicle_id !== $old_vehicle_id
				&& ! self::rental_window_changed($booking_id, $old_vehicle_id, $pickup_date, $pickup_time, $dropoff_date, $dropoff_time)
				&& is_wp_error(\MHMRentiva\Admin\Booking\Helpers\Util::validate_rental_duration($range['start_ts'], $range['end_ts'], $old_vehicle_id, $context))
			) {
				return '';
			}
		} catch (\MHMRentiva\Admin\Booking\Pricing\PricingUnavailable $e) {
			$e->report('booking_edit', array( 'booking_id' => $booking_id ));
			return 'pricing_unavailable';
		}

		if ($rules_override) {
			self::$pending_rule_overrides[ $booking_id ] = $result;
			return '';
		}

		return 'max_days' === $result->get_error_code() ? 'max_days' : 'min_days';
	}

	/**
	 * Transient key holding the closed days of the operator's last booking save.
	 */
	private static function blocked_day_notice_key(): string
	{
		return 'mhmrentiva_admin_blocked_day_notice_' . get_current_user_id();
	}

	/**
	 * Leave a one-shot notice naming the closed days a booking the operator
	 * just saved reaches (manual booking, booking edit). Nothing when there
	 * are none. It is shown on that booking's edit screen only.
	 *
	 * @param list<string> $days `Y-m-d`, site-local.
	 */
	public static function queue_blocked_day_notice(int $booking_id, array $days): void
	{
		if (array() === $days || $booking_id <= 0) {
			return;
		}

		set_transient(
			self::blocked_day_notice_key(),
			array(
				'booking_id' => $booking_id,
				'days'       => array_values($days),
			),
			300
		);
	}

	/**
	 * Show the closed-days notice once, on the edit screen of the booking it
	 * is about, then forget it. Any other screen leaves it waiting: "the
	 * booking was saved anyway" next to an unrelated list would read as being
	 * about something else.
	 */
	public static function show_blocked_day_notice(): void
	{
		global $pagenow, $post;

		$notice = get_transient(self::blocked_day_notice_key());
		if (! is_array($notice) || ! isset($notice['booking_id'], $notice['days'])) {
			return;
		}

		if ('post.php' !== $pagenow || ! $post instanceof \WP_Post || (int) $post->ID !== (int) $notice['booking_id']) {
			return;
		}

		delete_transient(self::blocked_day_notice_key());
		$days = $notice['days'];

		$labels = array();
		foreach ( (array) $days as $day) {
			$noon = \MHMRentiva\Admin\Booking\Helpers\SiteTime::instant( (string) $day, '12:00');
			if (null !== $noon) {
				$labels[] = wp_date( (string) get_option('date_format'), $noon);
			}
		}
		if (array() === $labels) {
			return;
		}

		echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html(
			sprintf(
				/* translators: %s: list of the vehicle's closed days, joined by the site's list format ("1 June, 2 June and 3 June"). */
				__('This vehicle has closed days in this period: %s. The booking was saved anyway.', 'mhm-rentiva'),
				wp_sprintf('%l', $labels)
			)
		) . '</p></div>';
	}

	/**
	 * Does a booking in this status hold its vehicle right now?
	 *
	 * Mirrors the booking rule (BookingConflicts::PAYMENT_SQL): a pending booking whose payment
	 * deadline has passed is not counted there, so its dates may already have
	 * been sold. Re-confirming it is a change, not a no-op.
	 */
	private static function status_holds_vehicle(int $booking_id, string $status): bool
	{
		if (! in_array($status, self::BLOCKING_STATUSES, true)) {
			return false;
		}

		if (in_array($status, array( 'pending_payment', 'pending' ), true)) {
			$deadline = (string) get_post_meta($booking_id, '_mhmrentiva_payment_deadline', true);
			if ('' !== $deadline && $deadline <= current_time('mysql', true)) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Drop what was cached about the vehicles an admin edit wrote to.
	 *
	 * Status changes already clear these through mhmrentiva_booking_status_changed;
	 * a vehicle or date edit fires no such event. Util::check_availability()
	 * serves a cached "unavailable" without rechecking, so the vehicle a booking
	 * left would stay unbookable on dates it no longer holds.
	 */
	public static function invalidate_edit_caches(int ...$vehicle_ids): void
	{
		foreach (array_unique(array_filter($vehicle_ids)) as $vehicle_id) {
			\MHMRentiva\Admin\Booking\Helpers\Cache::invalidateVehicle($vehicle_id);
		}

		\MHMRentiva\Admin\Core\Utilities\OccupancyMapService::invalidate();
	}

	/**
	 * Keep the stored timestamps in step with the stored dates.
	 *
	 * The overlap query reads `_mhmrentiva_start_ts` / `_mhmrentiva_end_ts`
	 * before it falls back to the date and time fields, so a booking whose
	 * dates were edited without these kept occupying its OLD dates and left
	 * the new ones open for sale.
	 *
	 * Timestamps are the real instants of the local date and time in the site
	 * timezone (Util::parse_datetimes() -> SiteTime::instant()), the same
	 * reading as the booking form, the WooCommerce checkout and the overlap
	 * query's date fallback. Rows the checkout stored before 4.8.0 (wall time
	 * read as UTC) are rebuilt by DatabaseMigrator::normalise_booking_timestamps_480().
	 */
	public static function sync_booking_timestamps(int $booking_id, string $pickup_date, string $pickup_time, string $dropoff_date, string $dropoff_time): void
	{
		$range = \MHMRentiva\Admin\Booking\Helpers\Util::parse_datetimes($pickup_date, $pickup_time, $dropoff_date, $dropoff_time);
		// The instants of a booking without a vehicle are its resource's: its
		// places are counted by them, and they are not edited here.
		if (is_wp_error($range) || self::edit_range_is_written($booking_id) || BookingResources::is_named_booking($booking_id)) {
			return;
		}

		update_post_meta($booking_id, '_mhmrentiva_start_ts', $range['start_ts']);
		update_post_meta($booking_id, '_mhmrentiva_end_ts', $range['end_ts']);
	}

	/**
	 * ✅ WordPress hook listener - Auto calculation when meta is updated
	 */
	public static function on_booking_meta_updated(int $post_id, string $pickup_date, string $dropoff_date): void
	{
		// Same rule as save_booking_fields(): no re-pricing without a moved input.
		if (\MHMRentiva\Admin\Booking\Core\BookingPricingInputs::changed($post_id)) {
			self::recalculate_booking_costs($post_id, $pickup_date, $dropoff_date);
		}
	}

	/**
	 * Add status change note
	 */
	public static function auto_add_status_change_note(int $booking_id, string $old_status, string $new_status): void
	{
		$status_labels = array(
			'pending'     => __('Pending', 'mhm-rentiva'),
			'confirmed'   => __('Confirmed', 'mhm-rentiva'),
			'in_progress' => __('In Progress', 'mhm-rentiva'),
			'completed'   => __('Completed', 'mhm-rentiva'),
			'cancelled'   => __('Cancelled', 'mhm-rentiva'),
		);

		$old_label = $status_labels[ $old_status ] ?? $old_status;
		$new_label = $status_labels[ $new_status ] ?? $new_status;

		$note = sprintf(
			/* translators: 1: old status, 2: new status */
			__('Status changed from %1$s to %2$s', 'mhm-rentiva'),
			$old_label,
			$new_label
		);

		// The sentence is for staff; the customer's progress reads the
		// structured fields, never the sentence.
		self::add_history_note(
			$booking_id,
			$note,
			'status_change',
			null,
			array(
				'status_from' => $old_status,
				'status_to'   => $new_status,
				'at'          => time(),
			)
		);
	}

	/**
	 * Transient key holding the pending one-shot admin notice for one user.
	 */
	private static function admin_notice_key(): string
	{
		return 'mhmrentiva_booking_notice_' . get_current_user_id();
	}

	/**
	 * Queue a one-shot admin notice to survive the redirect that follows.
	 *
	 * @param string $notice One of the keys handled by show_admin_notices().
	 */
	private static function queue_admin_notice(string $notice): void
	{
		set_transient(self::admin_notice_key(), $notice, MINUTE_IN_SECONDS);
	}

	/**
	 * Read and consume the pending one-shot admin notice.
	 */
	private static function take_admin_notice(): string
	{
		$notice = get_transient(self::admin_notice_key());
		if (false === $notice) {
			return '';
		}

		delete_transient(self::admin_notice_key());

		return (string) $notice;
	}

	/**
	 * Shows admin notices
	 */
	public static function show_admin_notices(): void
	{
		global $pagenow, $post;

		// Show only on booking edit page
		if ($pagenow !== 'post.php' || ! $post || $post->post_type !== 'mhmrentiva_booking') {
			return;
		}

		// The notice travels in a short-lived per-user transient set just before
		// our own redirect, not in the URL. `?message=` is WordPress core's own
		// post.php parameter -- core indexes $messages[$post_type][ $message ]
		// with it -- so putting our string keys there both collided with core's
		// numeric indices and left the notice replayable on refresh.
		$message = self::take_admin_notice();

		switch ($message) {
			case 'availability_conflict':
				echo '<div class="notice notice-error"><p>' . esc_html__('The vehicle is already booked for these dates. The booking details were not saved.', 'mhm-rentiva') . '</p></div>';
				break;
			case 'service_unavailable':
				echo '<div class="notice notice-error"><p>' . esc_html__('This vehicle is not available for rental. Please select another vehicle.', 'mhm-rentiva') . '</p></div>';
				break;
			case 'availability_unverified':
				echo '<div class="notice notice-error"><p>' . esc_html__('Vehicle availability could not be checked. The booking details were not saved. Please try again.', 'mhm-rentiva') . '</p></div>';
				break;
			case 'min_days_refused':
				echo '<div class="notice notice-error"><p>' . esc_html(sprintf(
					/* translators: %s: the label of the override checkbox. */
					__('The rental is shorter than the minimum rental period. The booking details were not saved. To save them anyway, tick "%s".', 'mhm-rentiva'),
					\MHMRentiva\Admin\Booking\Rules\RuleOverride::label()
				)) . '</p></div>';
				break;
			case 'pricing_unavailable':
				echo '<div class="notice notice-error"><p>' . esc_html(\MHMRentiva\Admin\Booking\Pricing\PricingUnavailable::admin_message()) . '</p></div>';
				break;
			case 'max_days_refused':
				echo '<div class="notice notice-error"><p>' . esc_html(sprintf(
					/* translators: %s: the label of the override checkbox. */
					__('The rental is longer than the maximum rental period. The booking details were not saved. To save them anyway, tick "%s".', 'mhm-rentiva'),
					\MHMRentiva\Admin\Booking\Rules\RuleOverride::label()
				)) . '</p></div>';
				break;
		}
	}

	private static function format_price(float $price): string
	{
		// Canonical currency formatting. The placement was already canonical here,
		// but number_format_i18n() takes its separators from the WP locale rather
		// than from WooCommerce, so this cell could still drift from the rest.
		return \MHMRentiva\Admin\Core\CurrencyHelper::format_price($price, 2);
	}

	/**
	 * AJAX: Get email template for selected type
	 */
	public static function ajax_get_email_template()
	{
		// Nonce check
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'mhmrentiva_send_email' ) ) {
			wp_send_json_error( __( 'Security check failed.', 'mhm-rentiva' ) );
			return;
		}

		$req = VerifiedRequest::from($_POST);

		$booking_id = $req->int('booking_id');

		// edit_post on the booking the request actually names, not the blanket
		// edit_posts: this handler acts on whichever booking_id arrives, so a
		// generic "can edit something" check was not a check on this object.
		if ($booking_id && ! current_user_can('edit_post', $booking_id)) {
			wp_send_json_error(__('You do not have permission to perform this action.', 'mhm-rentiva'));
			return;
		}

		// edit_post answers "may this user edit that post", never "is that post a
		// booking". map_meta_cap grants it for any post the caller owns, so without a
		// type check this handler acts on whatever id arrives.
		if ($booking_id && 'mhmrentiva_booking' !== get_post_type($booking_id)) {
			// No return after this: wp_send_json_error() ends the request through
			// wp_die(), so a return here would be unreachable.
			wp_send_json_error(__('Booking not found.', 'mhm-rentiva'));
		}

		$email_type = $req->text('email_type');

		if (! $booking_id || ! self::is_customer_email_type($email_type, $booking_id)) {
			wp_send_json_error(__('Missing required fields.', 'mhm-rentiva'));
			return;
		}

		// The Settings template with the context the automatic e-mail uses, in
		// the site language; a custom message starts empty.
		$template = SiteLocaleString::in_site_locale(
			static function () use ($booking_id, $email_type): array {
				if ('custom' === $email_type) {
					return array(
						'subject' => '',
						'message' => '',
					);
				}
				$context = self::customer_email_context($booking_id, $email_type);
				return array(
					'subject' => Templates::compile_subject($email_type, $context),
					'message' => Templates::editable_body($email_type, $context),
				);
			}
		);

		wp_send_json_success($template);
	}

	public static function ajax_send_customer_email()
	{
		// Nonce check
		$nonce = isset($_POST['mhmrentiva_email_nonce']) ? sanitize_text_field(wp_unslash( (string) $_POST['mhmrentiva_email_nonce'])) : '';
		if (! wp_verify_nonce($nonce, 'mhmrentiva_send_email')) {
			wp_send_json_error(__('Security check failed.', 'mhm-rentiva'));
			return;
		}

		$req = VerifiedRequest::from($_POST);

		$booking_id = $req->int('booking_id');

		// edit_post on the booking the request actually names, not the blanket
		// edit_posts: this handler acts on whichever booking_id arrives, so a
		// generic "can edit something" check was not a check on this object.
		if (! $booking_id || ! current_user_can('edit_post', $booking_id)) {
			wp_send_json_error(__('You do not have permission to perform this action.', 'mhm-rentiva'));
			return;
		}

		// edit_post answers "may this user edit that post", never "is that post a
		// booking". map_meta_cap grants it for any post the caller owns, so without a
		// type check this handler acts on whatever id arrives.
		if ('mhmrentiva_booking' !== get_post_type($booking_id)) {
			// No return after this: wp_send_json_error() ends the request through
			// wp_die(), so a return here would be unreachable.
			wp_send_json_error(__('Booking not found.', 'mhm-rentiva'));
		}

		$email_type = $req->text('email_type');
		$subject    = $req->line('email_subject');
		// wp_kses_post rather than sanitize_text_field: the body is authored in a
		// rich-text field and its HTML formatting has to survive into the email.
		$message = wp_kses_post( (string) ( $req->raw('email_message') ?? '' ) );

		if (! self::is_customer_email_type($email_type, $booking_id)) {
			wp_send_json_error(__('Missing required fields.', 'mhm-rentiva'));
			return;
		}

		if ('custom' === $email_type && ( '' === trim($subject) || '' === trim(wp_strip_all_tags($message)) )) {
			wp_send_json_error(__('Please enter a subject and a message.', 'mhm-rentiva'));
		}

		// Rendered in the site language, from the context the automatic e-mail
		// uses; an empty subject or message takes the template's.
		$email                            = SiteLocaleString::in_site_locale(
			static function () use ($booking_id, $email_type, $subject, $message): array {
				$context = self::customer_email_context($booking_id, $email_type);
				if ('custom' === $email_type) {
					return array( $context, $subject, Templates::wrapWithLayout($context, $subject, $message) );
				}
				$edited_subject = '' !== trim($subject) ? $subject : null;
				$subject        = $edited_subject ?? Templates::compile_subject($email_type, $context);
				$message        = '' !== trim(wp_strip_all_tags($message)) ? $message : Templates::editable_body($email_type, $context);
				// The heading is the operator's subject when they wrote one; else
				// render_body()'s own (the file branch compiles it from the
				// filtered context).
				return array( $context, $subject, Templates::send_body($email_type, $context, $message, $edited_subject) );
			}
		);
		list( $context, $subject, $html ) = $email;

		$to = (string) ( $context['customer']['email'] ?? '' );
		if ('' === $to) {
			wp_send_json_error(__('Customer email not found.', 'mhm-rentiva'));
			return;
		}

		$opted_out = Mailer::customer_turned_off_notifications($to);
		$result    = Mailer::send_operator_message('custom' === $email_type ? self::CUSTOMER_EMAIL_CUSTOM_LOG_KEY : $email_type, $to, $subject, $html, $context);

		if (! $result['sent']) {
			wp_send_json_error(__('Failed to send email. Please check your WordPress email configuration.', 'mhm-rentiva'));
		}

		// In the booking history: which e-mail went out, to
		// the test address in test mode, and whether the customer had turned
		// automatic notifications off.
		/* translators: %s: e-mail subject */
		$note = sprintf(__('E-mail sent to the customer: %s', 'mhm-rentiva'), $subject);
		if ($result['to'] !== $to) {
			/* translators: %s: the test address the e-mail went to instead. */
			$note .= ' ' . sprintf(__('(test mode: sent to %s)', 'mhm-rentiva'), $result['to']);
		}
		if ($opted_out) {
			$note .= ' ' . __('(the customer turned off automatic notifications)', 'mhm-rentiva');
		}
		self::add_history_note($booking_id, $note, 'customer_contact');

		wp_send_json_success(__('Email sent successfully!', 'mhm-rentiva'));
	}

	private static function is_customer_email_type(string $type, int $booking_id): bool
	{
		return 'custom' === $type
			|| in_array($type, self::CUSTOMER_EMAIL_TEMPLATES, true)
			|| ( in_array($type, RequestMails::KEYS, true) && PayAtPickup::is_marked($booking_id) );
	}

	/**
	 * The context the automatic e-mail of this type is built from: the
	 * booking's, plus the status change and cancellation reason a cancellation
	 * e-mail carries (BookingNotifications::status_change_context()).
	 *
	 * @return array<string, mixed>
	 */
	private static function customer_email_context(int $booking_id, string $email_type): array
	{
		$context = Mailer::getBookingContext($booking_id) ?? array();
		if ('booking_cancelled' === $email_type) {
			// A cancellation e-mail announces the change TO cancelled, whatever
			// the booking's status is now (on a confirmed booking
			// the reason was left out).
			$status  = (string) get_post_meta($booking_id, '_mhmrentiva_status', true);
			$context = array_merge($context, \MHMRentiva\Admin\Emails\Notifications\BookingNotifications::status_change_context($booking_id, $status, Status::CANCELLED));
		}

		return $context;
	}

	/**
	 * AJAX: Add history note
	 */
	public static function ajax_add_booking_history_note()
	{
		// Nonce check
		$nonce = isset($_POST['mhmrentiva_history_nonce']) ? sanitize_text_field(wp_unslash( (string) $_POST['mhmrentiva_history_nonce'])) : '';
		if (! wp_verify_nonce($nonce, 'mhmrentiva_add_history_note')) {
			wp_send_json_error(__('Security check failed.', 'mhm-rentiva'));
			return;
		}

		$req = VerifiedRequest::from($_POST);

		$booking_id = $req->int('booking_id');

		// edit_post on the booking the request actually names, not the blanket
		// edit_posts: this handler acts on whichever booking_id arrives, so a
		// generic "can edit something" check was not a check on this object.
		if (! $booking_id || ! current_user_can('edit_post', $booking_id)) {
			wp_send_json_error(__('You do not have permission to perform this action.', 'mhm-rentiva'));
			return;
		}

		// edit_post answers "may this user edit that post", never "is that post a
		// booking". map_meta_cap grants it for any post the caller owns, so without a
		// type check this handler acts on whatever id arrives.
		if ('mhmrentiva_booking' !== get_post_type($booking_id)) {
			// No return after this: wp_send_json_error() ends the request through
			// wp_die(), so a return here would be unreachable.
			wp_send_json_error(__('Booking not found.', 'mhm-rentiva'));
		}

		$note_type    = $req->text('note_type', 'manual');
		$note_content = $req->textarea('note_content');

		// A hand-made status/payment/system row would read as Rentiva's own.
		if (! in_array($note_type, self::NOTE_TYPES, true)) {
			// wp_send_json_error() ends the request (wp_die()); no return after it.
			wp_send_json_error(__('Missing required fields.', 'mhm-rentiva'));
		}

		if (! $note_content) {
			wp_send_json_error(__('Missing required fields.', 'mhm-rentiva'));
			return;
		}

		// Add note
		$result = self::add_history_note($booking_id, $note_content, $note_type);

		if ($result) {
			wp_send_json_success(__('Note added successfully!', 'mhm-rentiva'));
		} else {
			wp_send_json_error(__('Failed to add note.', 'mhm-rentiva'));
		}
	}
}
