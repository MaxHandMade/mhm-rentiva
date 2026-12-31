<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Emails\Templates;

if (!defined('ABSPATH')) {
    exit;
}

use MHMRentiva\Admin\Emails\Core\EmailFormRenderer;
use MHMRentiva\Admin\Emails\Core\Templates;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\PickupWords;
use MHMRentiva\Admin\Payment\Pickup\RequestMails;
use MHMRentiva\Admin\Settings\Groups\EmailSettings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class BookingNotifications {

	public static function register(): void {
		// BookingNotifications class only uses render method, no register needed
	}

	public static function render(): void {
		echo '<h2>' . esc_html__( 'Booking Notifications', 'mhm-rentiva' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Configure email notifications for booking creation and status changes.', 'mhm-rentiva' ) . '</p>';
		echo '<p class="description">' . esc_html__( 'Available placeholders: {booking_id}, {vehicle_title}, {pickup_date}, {dropoff_date}, {pickup_time}, {return_time}, {pickup_datetime}, {return_datetime}, {total_price}, {contact_name}, {contact_email}, {status}, {site_name}, {site_url}', 'mhm-rentiva' ) . '</p>';
		echo '<p class="description">' . esc_html__( 'Allowed HTML tags: a, b, strong, em, i, u, p, br, span, ul, ol, li, h1, h2, h3, table, tr, td, th, img.', 'mhm-rentiva' ) . '</p>';

		/**
		 * Helper to get option with fallback to Gold Standard
		 */
		// The saved value as saved, else the default the sender also falls back
		// to. A saved body without a style marker used to be swapped for the
		// default on this screen while the sender used it.
		$get_val = function ( string $key, callable $default_callback ): string {
			$val = (string) get_option( $key, '' );
			// An old shipped default counts as not saved, as the sender reads it.
			if ( trim( $val ) === '' || EmailSettings::is_legacy_default_value( $key, $val ) || EmailSettings::is_untouched_text( $key, $val ) ) {
				return (string) $default_callback();
			}
			return $val;
		};

		// New Booking Email
		$booking_created_fields = array(
			array(
				'type'  => 'checkbox',
				'name'  => 'mhmrentiva_booking_created_enabled',
				'label' => __( 'Enabled', 'mhm-rentiva' ),
				'value' => get_option( 'mhmrentiva_booking_created_enabled', '1' ),
			),
			array(
				'type'  => 'text',
				'name'  => 'mhmrentiva_booking_created_subject',
				'label' => __( 'Subject', 'mhm-rentiva' ),
				'value' => $get_val( 'mhmrentiva_booking_created_subject', fn() => EmailSettings::default_subject( 'booking_created_customer' ) ),
			),
			array(
				'type'  => 'textarea',
				'name'  => 'mhmrentiva_booking_created_body',
				'label' => __( 'Content (HTML)', 'mhm-rentiva' ),
				'value' => $get_val( 'mhmrentiva_booking_created_body', array( EmailSettings::class, 'get_default_customer_confirmation_body' ) ),
				'rows'  => 12,
			),
		);

		EmailFormRenderer::render_form(
			__( 'New Booking Email', 'mhm-rentiva' ),
			__( 'Email sent to customer when a new booking is created.', 'mhm-rentiva' ),
			$booking_created_fields
		);

		// Booking Status Change Email
		$booking_status_fields = array(
			array(
				'type'  => 'checkbox',
				'name'  => 'mhmrentiva_booking_status_enabled',
				'label' => __( 'Enabled', 'mhm-rentiva' ),
				'value' => get_option( 'mhmrentiva_booking_status_enabled', '1' ),
			),
			array(
				'type'  => 'text',
				'name'  => 'mhmrentiva_booking_status_subject',
				'label' => __( 'Subject', 'mhm-rentiva' ),
				'value' => $get_val( 'mhmrentiva_booking_status_subject', fn() => EmailSettings::default_subject( 'booking_status_changed_customer' ) ),
			),
			array(
				'type'  => 'textarea',
				'name'  => 'mhmrentiva_booking_status_body',
				'label' => __( 'Content (HTML)', 'mhm-rentiva' ),
				'value' => $get_val( 'mhmrentiva_booking_status_body', array( EmailSettings::class, 'get_default_booking_status_body' ) ),
				'rows'  => 12,
			),
		);

		EmailFormRenderer::render_form(
			__( 'Booking Status Change Email', 'mhm-rentiva' ),
			__( 'Email sent when booking status changes.', 'mhm-rentiva' ),
			$booking_status_fields
		);

		// Admin Notification Email
		$booking_admin_fields = array(
			array(
				'type'  => 'checkbox',
				'name'  => 'mhmrentiva_booking_admin_enabled',
				'label' => __( 'Enabled', 'mhm-rentiva' ),
				'value' => get_option( 'mhmrentiva_booking_admin_enabled', '1' ),
			),
			array(
				'type'        => 'email',
				'name'        => 'mhmrentiva_booking_admin_to',
				'label'       => __( 'Admin Email', 'mhm-rentiva' ),
				'value'       => get_option( 'mhmrentiva_booking_admin_to', get_option( 'admin_email' ) ),
				'description' => __( 'Recipient for administrative alerts.', 'mhm-rentiva' ),
			),
			array(
				'type'  => 'text',
				'name'  => 'mhmrentiva_booking_admin_subject',
				'label' => __( 'Subject', 'mhm-rentiva' ),
				'value' => $get_val( 'mhmrentiva_booking_admin_subject', fn() => EmailSettings::default_subject( 'booking_created_admin' ) ),
			),
			array(
				'type'  => 'textarea',
				'name'  => 'mhmrentiva_booking_admin_body',
				'label' => __( 'Content (HTML)', 'mhm-rentiva' ),
				'value' => $get_val( 'mhmrentiva_booking_admin_body', array( EmailSettings::class, 'get_default_admin_notification_body' ) ),
				'rows'  => 12,
			),
		);

		EmailFormRenderer::render_form(
			__( 'Admin Notification Email', 'mhm-rentiva' ),
			__( 'Alert sent to administrator for every new reservation.', 'mhm-rentiva' ),
			$booking_admin_fields
		);

		// Auto Cancel Email
		$auto_cancel_fields = array(
			array(
				'type'  => 'text',
				'name'  => 'mhmrentiva_auto_cancel_email_subject',
				'label' => __( 'Subject', 'mhm-rentiva' ),
				'value' => $get_val( 'mhmrentiva_auto_cancel_email_subject', fn() => EmailSettings::default_subject( 'auto_cancel' ) ),
			),
			array(
				'type'  => 'textarea',
				'name'  => 'mhmrentiva_auto_cancel_email_content',
				'label' => __( 'Content (HTML)', 'mhm-rentiva' ),
				'value' => $get_val( 'mhmrentiva_auto_cancel_email_content', array( EmailSettings::class, 'get_default_auto_cancel_body' ) ),
				'rows'  => 10,
			),
		);

		EmailFormRenderer::render_form(
			__( 'Auto Cancel Email', 'mhm-rentiva' ),
			__( 'Sent when payment period expires.', 'mhm-rentiva' ),
			$auto_cancel_fields
		);

		// Booking Cancelled Email (Manual)
		$cancelled_fields = array(
			array(
				'type'  => 'checkbox',
				'name'  => 'mhmrentiva_booking_cancelled_enabled',
				'label' => __( 'Enabled', 'mhm-rentiva' ),
				'value' => get_option( 'mhmrentiva_booking_cancelled_enabled', '1' ),
			),
			array(
				'type'  => 'text',
				'name'  => 'mhmrentiva_booking_cancelled_subject',
				'label' => __( 'Subject', 'mhm-rentiva' ),
				'value' => $get_val( 'mhmrentiva_booking_cancelled_subject', fn() => EmailSettings::default_subject( 'booking_cancelled' ) ),
			),
			array(
				'type'  => 'textarea',
				'name'  => 'mhmrentiva_booking_cancelled_body',
				'label' => __( 'Content (HTML)', 'mhm-rentiva' ),
				'value' => $get_val( 'mhmrentiva_booking_cancelled_body', array( EmailSettings::class, 'get_default_booking_cancelled_body' ) ),
				'rows'  => 12,
			),
		);

		EmailFormRenderer::render_form(
			__( 'Manual Cancellation Email', 'mhm-rentiva' ),
			__( 'Sent when a booking is manually cancelled by staff.', 'mhm-rentiva' ),
			$cancelled_fields
		);

		// Booking Reminder
		$reminder_fields = array(
			array(
				'type'  => 'checkbox',
				'name'  => 'mhmrentiva_booking_reminder_enabled',
				'label' => __( 'Enabled', 'mhm-rentiva' ),
				'value' => get_option( 'mhmrentiva_booking_reminder_enabled', '1' ),
			),
			array(
				'type'  => 'text',
				'name'  => 'mhmrentiva_booking_reminder_subject',
				'label' => __( 'Subject', 'mhm-rentiva' ),
				'value' => $get_val( 'mhmrentiva_booking_reminder_subject', fn() => EmailSettings::default_subject( 'booking_reminder_customer' ) ),
			),
			array(
				'type'  => 'textarea',
				'name'  => 'mhmrentiva_booking_reminder_body',
				'label' => __( 'Content (HTML)', 'mhm-rentiva' ),
				'value' => $get_val( 'mhmrentiva_booking_reminder_body', array( EmailSettings::class, 'get_default_booking_reminder_body' ) ),
				'rows'  => 12,
			),
		);
		EmailFormRenderer::render_form(
			__( 'Pickup Reminder Email', 'mhm-rentiva' ),
			__( 'Friendly reminder sent to customer shortly before pickup.', 'mhm-rentiva' ),
			$reminder_fields
		);

		// Welcome Email (toggle is in Email Configuration → Customer Notification Toggles)
		$welcome_fields = array(
			array(
				'type'  => 'text',
				'name'  => 'mhmrentiva_welcome_email_subject',
				'label' => __( 'Subject', 'mhm-rentiva' ),
				'value' => $get_val( 'mhmrentiva_welcome_email_subject', fn() => EmailSettings::default_subject( 'welcome_customer' ) ),
			),
			array(
				'type'  => 'textarea',
				'name'  => 'mhmrentiva_welcome_email_body',
				'label' => __( 'Content (HTML)', 'mhm-rentiva' ),
				'value' => $get_val( 'mhmrentiva_welcome_email_body', array( EmailSettings::class, 'get_default_welcome_email_body' ) ),
				'rows'  => 12,
			),
		);
		EmailFormRenderer::render_form(
			__( 'Customer Welcome Email', 'mhm-rentiva' ),
			__( 'Onboarding email sent after the first successful booking.', 'mhm-rentiva' ),
			$welcome_fields
		);

		if ( PayAtPickup::any_active() ) {
			self::render_request_mails( $get_val );
		}

		// Online remainder e-mails: each has its own text and can only be
		// switched on or off here.
		$remaining_options = array(
			'remaining_reminder_customer'     => array( 'mhmrentiva_remaining_reminder_enabled', __( 'Sent 24 hours before the remaining payment is due, or when the deposit arrives if that is later.', 'mhm-rentiva' ) ),
			'remaining_expired_customer'      => array( 'mhmrentiva_remaining_expired_enabled', __( 'Sent when an unpaid remainder cancels the booking.', 'mhm-rentiva' ) ),
			'remaining_hold_customer'         => array( 'mhmrentiva_remaining_hold_enabled', __( 'Sent when a change by your team moves the payment deadline.', 'mhm-rentiva' ) ),
			'remaining_late_payment_customer' => array( 'mhmrentiva_remaining_late_payment_enabled', __( 'Sent when a payment arrives after the booking was cancelled.', 'mhm-rentiva' ) ),
		);
		$remaining_labels  = Templates::labels();
		foreach ( $remaining_options as $template_key => $remaining ) {
			list( $option, $description ) = $remaining;
			EmailFormRenderer::render_form(
				Templates::label( $template_key, $remaining_labels ),
				$description,
				array(
					array(
						'type'  => 'checkbox',
						'name'  => $option,
						'label' => __( 'Enabled', 'mhm-rentiva' ),
						'value' => get_option( $option, '1' ),
					),
				)
			);
		}
	}

	/**
	 * The three e-mails of a rental request that is paid at pickup. The hidden
	 * field says they were on the form: see EmailTemplates::save_booking_notifications().
	 *
	 * @param callable(string, callable): string $get_val The saved value, or the default.
	 */
	private static function render_request_mails( callable $get_val ): void {
		echo '<input type="hidden" name="' . esc_attr( RequestMails::SHOWN_FIELD ) . '" value="1" />';

		$site     = PickupWords::of_site();
		$kind     = PickupWords::TRANSFER === $site ? PickupWords::TRANSFER : PickupWords::RENTAL;
		$hints    = PickupWords::template_hints( $site );
		$sections = array(
			RequestMails::RECEIVED => array( 'mhmrentiva_request_received', $hints[ RequestMails::RECEIVED ] ),
			RequestMails::APPROVED => array( 'mhmrentiva_request_approved', $hints[ RequestMails::APPROVED ] ),
			RequestMails::DECLINED => array( 'mhmrentiva_request_declined', $hints[ RequestMails::DECLINED ] ),
		);
		// What a transfer changes about the text below.
		$transfers = PayAtPickup::transfers_active()
			? ' ' . __( 'While you leave the text as it is, a transfer and a rental each get their own wording. A text you change is sent for both; {transfer_route} is the route of a transfer.', 'mhm-rentiva' )
			: '';
		$labels    = Templates::labels();
		foreach ( $sections as $template_key => $section ) {
			list( $option, $description ) = $section;
			EmailFormRenderer::render_form(
				Templates::label( $template_key, $labels ),
				$description,
				array(
					array(
						'type'  => 'checkbox',
						'name'  => $option . '_enabled',
						'label' => __( 'Enabled', 'mhm-rentiva' ),
						'value' => get_option( $option . '_enabled', '1' ),
					),
					array(
						'type'        => 'text',
						'name'        => $option . '_subject',
						'label'       => __( 'Subject', 'mhm-rentiva' ),
						'value'       => $get_val( $option . '_subject', static fn() => EmailSettings::default_subject( $template_key, $kind ) ),
						'description' => __( '{request_reference} is the booking number, with the name of the vehicle when several were requested together.', 'mhm-rentiva' ),
					),
					array(
						'type'        => 'textarea',
						'name'        => $option . '_body',
						'label'       => __( 'Content (HTML)', 'mhm-rentiva' ),
						'value'       => $get_val( $option . '_body', static fn() => EmailSettings::get_default_request_body( $template_key, $kind ) ),
						'rows'        => 12,
						'description' => sprintf(
							/* translators: %s: a placeholder such as {request_note_received}. */
							__( '%s is a sentence that follows the payment. Also available: {request_deadline}, {request_due_label}, {request_due}, {request_reference}.', 'mhm-rentiva' ),
							'{' . str_replace( 'mhmrentiva_request_', 'request_note_', $option ) . '}'
						) . $transfers,
					),
				)
			);
		}
	}
}
