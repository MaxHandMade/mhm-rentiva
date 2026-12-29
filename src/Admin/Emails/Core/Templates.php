<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Emails\Core;

if (!defined('ABSPATH')) {
    exit;
}


if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use MHMRentiva\Admin\Payment\Pickup\PickupWords;
use MHMRentiva\Admin\Payment\Pickup\RequestMails;
use MHMRentiva\Admin\Settings\Groups\EmailSettings;

final class Templates {


	/**
	 * Template registry with translatable subjects.
	 *
	 * Each entry's 'subject' is translated once, via a literal __() call, at its
	 * definition site in self::registry() below — never re-translated later.
	 */
	public static function register(): void {
		// No hooks yet; exists for consistency and future extensions
	}

	/**
	 * Template registry with translatable subjects
	 *
	 * Not memoised: the subjects are translated, and an e-mail is rendered in
	 * the SITE locale (Mailer switches to it when the asker's differs). A
	 * static copy built in the asker's locale earlier in the same request --
	 * the preview dropdown builds one -- would hand that switch English
	 * subjects. Eleven __() lookups are not worth a cache.
	 */
	public static function registry(): array {
		$registry = array(
			// Booking notifications
			'booking_created_customer'        => array(
				'subject' => __( 'Booking #{{booking.order_id}} Received - {{site.name}}', 'mhm-rentiva' ),
				'file'    => 'booking-created-customer',
			),
			'booking_created_admin'           => array(
				'subject' => __( 'New Booking Request #{{booking.order_id}} - {{site.name}}', 'mhm-rentiva' ),
				'file'    => 'booking-created-admin',
			),
			'booking_status_changed_customer' => array(
				'subject' => __( 'Booking #{{booking.order_id}} Status Updated - {{site.name}}', 'mhm-rentiva' ),
				'file'    => 'booking-status-changed-customer',
			),
			'booking_status_changed_admin'    => array(
				'subject' => __( 'Booking #{{booking.order_id}} Status Updated - {{site.name}}', 'mhm-rentiva' ),
				'file'    => 'booking-status-changed-admin',
			),
			'booking_reminder_customer'       => array(
				'subject' => __( 'Reminder: Your Booking #{{booking.order_id}} Starts Soon - {{site.name}}', 'mhm-rentiva' ),
				'file'    => 'booking-reminder-customer',
			),
			'remaining_payment_link_customer' => array(
				'subject' => __( 'Complete Your Payment - {{site.name}}', 'mhm-rentiva' ),
				'file'    => 'remaining-payment-link-customer',
			),
			// An online remainder: the reminder a day before its deadline, the
			// cancellation at the deadline, and a change the customer did not ask for.
			'remaining_reminder_customer'     => array(
				'subject' => __( 'Your remaining payment is due by {{remaining.deadline}}', 'mhm-rentiva' ),
				'file'    => 'remaining-reminder-customer',
			),
			'remaining_expired_customer'      => array(
				'subject' => __( 'Your booking was cancelled', 'mhm-rentiva' ),
				'file'    => 'remaining-expired-customer',
			),
			'remaining_hold_customer'         => array(
				'subject' => __( 'Your booking changed', 'mhm-rentiva' ),
				'file'    => 'remaining-hold-customer',
			),
			// A remaining payment that arrived after its booking was cancelled.
			'remaining_late_payment_customer' => array(
				'subject' => __( 'We received your payment after your booking was cancelled', 'mhm-rentiva' ),
				'file'    => 'remaining-late-payment-customer',
			),
			// A rental request that is paid at pickup.
			RequestMails::RECEIVED            => array(
				'subject' => (string) EmailSettings::default_subject( RequestMails::RECEIVED ),
				'file'    => '',
			),
			RequestMails::APPROVED            => array(
				'subject' => (string) EmailSettings::default_subject( RequestMails::APPROVED ),
				'file'    => '',
			),
			RequestMails::DECLINED            => array(
				'subject' => (string) EmailSettings::default_subject( RequestMails::DECLINED ),
				'file'    => '',
			),
			// Welcome Email (One-time)
			'welcome_customer'                => array(
				'subject' => __( 'Welcome to {{site.name}}', 'mhm-rentiva' ),
				'file'    => 'welcome-customer',
			),

			// Manual Cancel
			'booking_cancelled'               => array(
				'subject' => __( 'Booking #{{booking.order_id}} Cancelled - {{site.name}}', 'mhm-rentiva' ),
				'file'    => 'booking-cancelled',
			),

			// Auto Cancel
			'auto_cancel'                     => array(
				'subject' => __( 'Booking #{{booking.order_id}} Cancelled - {{site.name}}', 'mhm-rentiva' ),
				'file'    => 'booking-cancelled',
			),

			// Refund templates
			'refund_customer'                 => array(
				'subject' => __( 'Refund Processed for Booking #{{booking.order_id}}', 'mhm-rentiva' ),
				'file'    => 'refund-customer',
			),
			'refund_admin'                    => array(
				'subject' => __( 'Refund Alert: Booking #{{booking.order_id}}', 'mhm-rentiva' ),
				'file'    => 'refund-admin',
			),

			// Legal documents, sent by staff from the booking screen.
			'rental_agreement_copy_customer'  => array(
				'subject' => __( 'Your copy of the rental agreement — booking #{{booking.order_id}}', 'mhm-rentiva' ),
				'file'    => 'rental-agreement-copy-customer',
			),
			'handover_pickup_customer'        => array(
				'subject' => __( 'Vehicle handover record — booking #{{booking.order_id}}', 'mhm-rentiva' ),
				'file'    => 'handover-pickup-customer',
			),
			'handover_return_customer'        => array(
				'subject' => __( 'Vehicle return record — booking #{{booking.order_id}}', 'mhm-rentiva' ),
				'file'    => 'handover-return-customer',
			),
		);

		return apply_filters( 'mhmrentiva_email_registry', $registry );
	}

	/**
	 * Human names of the templates, for the screens that list them.
	 *
	 * Lite names its own; an extension that adds templates to the registry
	 * names them through `mhmrentiva_email_template_labels`. Before this map
	 * had a filter, every extension template reached the preview dropdown as
	 * its key run through ucfirst() -- "Iban change approved" -- an English
	 * non-label on any site.
	 *
	 * @return array<string, string> Template key => translated label (plain text).
	 */
	public static function labels(): array {
		$labels = array(
			// Booking
			'booking_created_customer'        => __( 'Booking Confirmation (Customer)', 'mhm-rentiva' ),
			'booking_created_admin'           => __( 'New Booking Alert (Admin)', 'mhm-rentiva' ),
			'booking_status_changed_admin'    => __( 'Status Change (Admin)', 'mhm-rentiva' ),
			'booking_status_changed_customer' => __( 'Status Change (Customer)', 'mhm-rentiva' ),
			'booking_cancelled'               => __( 'Booking Cancelled (Customer)', 'mhm-rentiva' ),
			'auto_cancel'                     => __( 'Auto Cancel Notification (Customer)', 'mhm-rentiva' ),
			'booking_reminder_customer'       => __( 'Booking Reminder (Customer)', 'mhm-rentiva' ),
			'welcome_customer'                => __( 'Welcome Email (Customer)', 'mhm-rentiva' ),
			'refund_customer'                 => __( 'Refund Notification (Customer)', 'mhm-rentiva' ),
			'refund_admin'                    => __( 'Refund Alert (Admin)', 'mhm-rentiva' ),
			'remaining_payment_link_customer' => __( 'Remaining Payment Link (Customer)', 'mhm-rentiva' ),
			'remaining_reminder_customer'     => __( 'Remaining Payment Reminder (Customer)', 'mhm-rentiva' ),
			'remaining_expired_customer'      => __( 'Cancelled: Remaining Payment Not Received (Customer)', 'mhm-rentiva' ),
			'remaining_hold_customer'         => __( 'Booking Changed: Remaining Payment (Customer)', 'mhm-rentiva' ),
			'remaining_late_payment_customer' => __( 'Payment Received After Cancellation (Customer)', 'mhm-rentiva' ),
			'rental_agreement_copy_customer'  => __( 'Rental Agreement Copy (Customer)', 'mhm-rentiva' ),
			'handover_pickup_customer'        => __( 'Vehicle Handover Record (Customer)', 'mhm-rentiva' ),
			'handover_return_customer'        => __( 'Vehicle Return Record (Customer)', 'mhm-rentiva' ),
		) + PickupWords::template_names( PickupWords::of_site() );

		/**
		 * Name the templates an extension adds to the registry.
		 *
		 * @param array<string, string> $labels Template key => translated, plain-text label.
		 */
		$labels = apply_filters( 'mhmrentiva_email_template_labels', $labels );

		return is_array( $labels ) ? $labels : array();
	}

	/**
	 * One template's label; its key, made readable, only when nobody named it
	 * (an older extension that predates the filter).
	 *
	 * @param string                     $key    Template key.
	 * @param array<string, string>|null $labels Labels already fetched by a caller listing many keys.
	 */
	public static function label( string $key, ?array $labels = null ): string {
		$label = ( $labels ?? self::labels() )[ $key ] ?? '';

		return is_string( $label ) && '' !== trim( $label )
			? $label
			: ucfirst( str_replace( '_', ' ', $key ) );
	}

	public static function locate_template( string $slug ): ?string {
		// Get template path from settings
		$template_path = \MHMRentiva\Admin\Settings\Groups\EmailSettings::get_template_path();
		$rel           = $template_path . $slug . '.html.php';

		$themePath = trailingslashit( get_stylesheet_directory() ) . $rel;
		if ( file_exists( $themePath ) ) {
			return $themePath;
		}
		$parentPath = trailingslashit( get_template_directory() ) . $rel;
		if ( file_exists( $parentPath ) ) {
			return $parentPath;
		}
		$plugin = MHMRENTIVA_PLUGIN_PATH . 'templates/emails/' . $slug . '.html.php';
		if ( file_exists( $plugin ) ) {
			return $plugin;
		}
		// Additional template directories registered by other extensions (e.g. an
		// active extension ships its own email templates and registers its path here).
		foreach ( apply_filters( 'mhmrentiva_email_template_dirs', array() ) as $dir ) {
			$candidate = trailingslashit( (string) $dir ) . $slug . '.html.php';
			if ( file_exists( $candidate ) ) {
				return $candidate;
			}
		}
		return null;
	}

	public static function compile_subject( string $key, array $context ): string {
		// Subject override from settings (if defined and non-empty)
		$subject = self::getSubjectOverride( $key, $context );
		if ( $subject !== null ) {
			return $subject;
		}

		$reg = self::registry();
		// $tpl is already translated: each registry entry's 'subject' passes through a
		// literal __() call at definition time in self::registry() (or, if the key is
		// unknown, a dynamic 'Notification: {key}' fallback that was never
		// translatable). Re-wrapping either in __() here would be invalid i18n
		// (variable first argument) — pass the value through as-is.
		// The Settings screen's default first, so an unsaved subject goes out as
		// the screen shows it; otherwise the registry's.
		$tpl = EmailSettings::default_subject( $key, self::kind_of( $key, $context ) ) ?? ( $reg[ $key ]['subject'] ?? ( 'Notification: ' . $key ) );
		$sub = self::replace_placeholders( $tpl, $context );
		$sub = apply_filters( 'mhmrentiva_email_subject', $sub, $key, $context );
		$sub = apply_filters( 'mhmrentiva_email_subject_' . $key, $sub, $context );
		return $sub;
	}

	/**
	 * Under the booking confirmation of a bank-transfer rental: the time the
	 * transfer must be approved by, or the booking is cancelled (the same time
	 * the thank-you page shows, RentalCheckoutLook::transfer_send_by()). It is
	 * added after the body, so a body the operator edited keeps it. Empty for
	 * any other e-mail, payment method, or a booking nothing will cancel.
	 *
	 * @param array<string, mixed> $context Template context.
	 */
	private static function transfer_deadline_notice( string $key, array $context ): string {
		if ( 'booking_created_customer' !== $key || ! function_exists( 'wc_get_order' ) ) {
			return '';
		}
		$booking_id = (int) ( $context['booking']['id'] ?? 0 );
		if ( $booking_id <= 0 ) {
			return '';
		}
		$order = wc_get_order( \MHMRentiva\Admin\Core\Utilities\BookingQueryHelper::resolve_wc_order_id( $booking_id ) );
		if ( ! $order instanceof \WC_Order || ! \MHMRentiva\Admin\Payment\Core\PaymentDeadline::is_transfer( (string) $order->get_payment_method() ) ) {
			return '';
		}
		$by = \MHMRentiva\Admin\Payment\WooCommerce\RentalCheckoutLook::transfer_send_by( $order, true );
		if ( '' === $by ) {
			return '';
		}

		return '
<div style="background: #fff8e1; padding: 15px; border-radius: 6px; border-left: 4px solid #f9a825; margin: 20px 0;">
    <p style="margin: 0; font-weight: bold;">' . esc_html(
			sprintf(
				/* translators: %s: date and time the bank transfer must be approved by. */
				__( 'Send your transfer by: %s', 'mhm-rentiva' ),
				$by
			)
		) . '</p>
    <p style="margin: 5px 0 0 0; font-size: 13px;">' . esc_html__( 'If the payment is not approved by then, the booking is cancelled automatically.', 'mhm-rentiva' ) . '</p>
</div>';
	}

	/**
	 * What is added under the body, whoever wrote it.
	 *
	 * @param array<string, mixed> $context Template context.
	 */
	private static function notices( string $key, array $context ): string {
		return self::transfer_deadline_notice( $key, $context ) . RequestMails::notice( $key, $context );
	}

	/** Add the notices: inside the body, last, when the HTML is a full document. */
	private static function with_notices( string $html, string $notice ): string {
		$end = '' === $notice ? false : strripos( $html, '</body>' );

		return false === $end ? $html . $notice : substr( $html, 0, $end ) . $notice . substr( $html, $end );
	}

	public static function render_body( string $key, array $context ): string {
		// Body override from settings if available (HTML)
		$override = self::getBodyOverride( $key, $context );
		if ( $override !== null && $override !== '' ) {
			$html = (string) $override;
			$html     = self::with_notices( $html, self::notices( $key, $context ) );
			// If override is only a fragment (no full HTML), wrap with standard layout
			if ( stripos( $html, '<html' ) === false && stripos( $html, '<body' ) === false ) {
				$subject = self::compile_subject( $key, $context );
				$html    = self::wrapWithLayout( $context, $subject, $html );
			}
			$html = apply_filters( 'mhmrentiva_email_body', $html, $key, $context );
			$html = apply_filters( 'mhmrentiva_email_body_' . $key, $html, $context );
			return $html;
		}

		$reg  = self::registry();
		$slug = $reg[ $key ]['file'] ?? $key;
		$path = self::locate_template( $slug );
		$ctx  = apply_filters( 'mhmrentiva_email_context', $context, $key );
		$ctx  = apply_filters( 'mhmrentiva_email_context_' . $key, $ctx );
		if ( $path ) {
			ob_start();
			$data = $ctx;
			include $path;
			$html = ob_get_clean();
		} else {
			// Fallback: render a simple message if no file found (or use override body)
			$html     = '';
			$override = self::getBodyOverride( $key, $ctx );
			if ( $override ) {
				$html = $override;
			}
			if ( ! $html ) {
				// Default fallback
				$html = '<p>' . esc_html__( 'No content available for this email.', 'mhm-rentiva' ) . '</p>';
			}
		}

		$html = self::with_notices( (string) $html, self::notices( $key, $ctx ) );

		// Filter valid HTML
		$html = apply_filters( 'mhmrentiva_email_body', $html, $key, $ctx );

		// Check if allow partials or strict full HTML
		// If the template does NOT start with <!DOCTYPE or <html, we wrap it.
		if ( stripos( $html, '<html' ) === false ) {
			$subject = self::compile_subject( $key, $ctx ); // Re-compile subject ensuring context usage
			$html    = self::wrapWithLayout( $ctx, $subject, $html );
		}

		return $html;
	}

	/**
	 * The inner part of a template that the booking's e-mail box lets the
	 * operator edit. Mirrors render_body()'s branches:
	 * - a saved or default body (getBodyOverride): that body, raw context, no
	 *   filters -- render_body() filters the WRAPPED document in this branch;
	 *   a full document or a <body>-only one gives its <body> content;
	 * - a file template: context filters, the file, then mhmrentiva_email_body
	 *   on the inner HTML, as render_body() does;
	 * - no file: the same fallback paragraph.
	 * send_body() wraps it the way render_body() would for the same branch.
	 */
	public static function editable_body( string $key, array $context ): string {
		// The transfer deadline is part of the fragment the operator edits, as
		// render_body() adds it to the automatic send: kept unless they take it out.
		$notice   = self::notices( $key, $context );
		$override = self::getBodyOverride( $key, $context );
		if ( $override !== null && $override !== '' ) {
			return self::inner_html( (string) $override ) . $notice;
		}

		$ctx = self::filtered_context( $key, $context );

		return self::inner_html( (string) apply_filters( 'mhmrentiva_email_body', self::file_body( $key, $ctx ), $key, $ctx ) ) . $notice;
	}

	/**
	 * The full e-mail for a fragment from editable_body() -- edited or not --
	 * wrapped once, with render_body()'s filter order for the template's branch.
	 * The branch is worked out here again, never taken from the request.
	 * $subject is the subject that goes out when the operator changed it: the
	 * layout prints it as the e-mail's heading.
	 */
	public static function send_body( string $key, array $context, string $fragment, ?string $subject = null ): string {
		$override = self::getBodyOverride( $key, $context );
		if ( $override !== null && $override !== '' ) {
			$html = self::wrapWithLayout( $context, $subject ?? self::compile_subject( $key, $context ), $fragment );
			$html = apply_filters( 'mhmrentiva_email_body', $html, $key, $context );

			return (string) apply_filters( 'mhmrentiva_email_body_' . $key, $html, $context );
		}

		$ctx = self::filtered_context( $key, $context );

		return self::wrapWithLayout( $ctx, $subject ?? self::compile_subject( $key, $ctx ), $fragment );
	}

	/**
	 * The context render_body() hands a file template.
	 *
	 * @param array<string, mixed> $context
	 * @return array<string, mixed>
	 */
	private static function filtered_context( string $key, array $context ): array {
		$ctx = apply_filters( 'mhmrentiva_email_context', $context, $key );

		return (array) apply_filters( 'mhmrentiva_email_context_' . $key, $ctx );
	}

	/**
	 * A file template's HTML, or render_body()'s fallback paragraph.
	 *
	 * @param array<string, mixed> $ctx Filtered context.
	 */
	private static function file_body( string $key, array $ctx ): string {
		$reg  = self::registry();
		$slug = $reg[ $key ]['file'] ?? $key;
		$path = self::locate_template( $slug );
		if ( $path ) {
			ob_start();
			$data = $ctx; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- read by the included template.
			include $path;

			return (string) ob_get_clean();
		}

		return '<p>' . esc_html__( 'No content available for this email.', 'mhm-rentiva' ) . '</p>';
	}

	/**
	 * The content of a document's <body>, or the HTML itself when it has none.
	 */
	private static function inner_html( string $html ): string {
		if ( preg_match( '#<body\b[^>]*>(.*)</body>#is', $html, $m ) ) {
			return trim( $m[1] );
		}

		return $html;
	}

	/**
	 * Wrap inner HTML with the standard modern email layout
	 */
	public static function wrapWithLayout( array $context, string $subject, string $innerHtml ): string {
		$siteName = (string) ( $context['site']['name'] ?? get_bloginfo( 'name' ) );
		$title    = esc_html( $subject );
		$brand    = esc_html( $siteName );
		// Branding settings
		// This value is interpolated into the <style> block below. A colour that
		// lands inside a stylesheet cannot be made safe by esc_attr(): that leaves
		// `;` and `}` intact, so a malformed value would close the declaration and
		// open a rule of its own -- the same mismatch that applies to AssetManager's
		// inline :root block. Validate it to a hex colour,
		// which is the only thing this setting is ever meant to hold, and fall back
		// to the default rather than emitting an empty declaration.
		$baseColor   = sanitize_hex_color( (string) \MHMRentiva\Admin\Settings\Groups\EmailSettings::get_base_color() ) ?: '#1e88e5';
		$headerImage = \MHMRentiva\Admin\Settings\Groups\EmailSettings::get_header_image();
		$footerText  = \MHMRentiva\Admin\Settings\Groups\EmailSettings::get_footer_text();

		// Ensure some contrast logic if needed, but for now just use base color

		// The template body is filtered with WordPress's post list: e-mail
		// templates are built from boxes (div), styled button links and small
		// print, which all need class and style. Scripts, event handlers and
		// script URLs are still removed, and style values pass core's safe-CSS
		// filter. Filter callbacks return e-mail body markup: never add script
		// tags or event-handler attributes.
		$allowed = (array) apply_filters( 'mhmrentiva_email_layout_allowed_html', wp_kses_allowed_html( 'post' ) );
		// Compute a darker gradient end-stop from the base color
		$gradientEnd = $baseColor;
		$hexVal      = ltrim( $baseColor, '#' );
		if ( ctype_xdigit( $hexVal ) ) {
			if ( strlen( $hexVal ) === 3 ) {
				$hexVal = $hexVal[0] . $hexVal[0] . $hexVal[1] . $hexVal[1] . $hexVal[2] . $hexVal[2];
			}
			if ( strlen( $hexVal ) === 6 ) {
				$r           = max( 0, hexdec( substr( $hexVal, 0, 2 ) ) - 38 );
				$g           = max( 0, hexdec( substr( $hexVal, 2, 2 ) ) - 38 );
				$b           = max( 0, hexdec( substr( $hexVal, 4, 2 ) ) - 38 );
				$gradientEnd = sprintf( '#%02x%02x%02x', $r, $g, $b );
			}
		}

		ob_start();
		?>
		<!DOCTYPE html>
		<html <?php language_attributes(); ?>>

		<head>
			<meta charset="UTF-8">
			<meta name="viewport" content="width=device-width, initial-scale=1.0">
			<title><?php echo esc_html( $title ); ?></title>
			<style>
				body {
					font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Arial, sans-serif;
					line-height: 1.6;
					color: #1a1a1a;
					margin: 0;
					padding: 24px 16px;
					background: #eef2f7;
				}

				.container {
					max-width: 600px;
					margin: 0 auto;
					background: #ffffff;
					border-radius: 10px;
					overflow: hidden;
					box-shadow: 0 4px 24px rgba(0, 0, 0, 0.10);
				}

				.header {
					background: <?php echo sanitize_hex_color( $baseColor ); ?>;
					background: linear-gradient(135deg, <?php echo sanitize_hex_color( $baseColor ); ?> 0%, <?php echo sanitize_hex_color( $gradientEnd ); ?> 100%);
					color: #ffffff;
					padding: 32px 36px;
					text-align: center;
				}

				.header h1 {
					margin: 0;
					font-size: 21px;
					font-weight: 700;
					letter-spacing: -0.2px;
					text-shadow: 0 1px 2px rgba(0,0,0,0.15);
				}

				.header-logo {
					max-height: 72px;
					max-width: 180px;
					margin-bottom: 14px;
					display: block;
					margin-left: auto;
					margin-right: auto;
				}

				.content {
					padding: 32px 36px;
					text-align: left;
				}

				.content p {
					margin: 0 0 16px 0;
					font-size: 15px;
					line-height: 1.7;
					color: #374151;
				}

				.content p:last-child {
					margin-bottom: 0;
				}

				.content strong {
					color: #111827;
				}

				.content table {
					width: 100%;
					border-collapse: collapse;
					margin: 16px 0;
					font-size: 14px;
				}

				.content table td {
					padding: 10px 12px;
					border: 1px solid #e5e7eb;
					vertical-align: top;
				}

				.content table tr:nth-child(even) td {
					background: #f9fafb;
				}

				.cta-button {
					display: inline-block;
					padding: 13px 28px;
					text-decoration: none;
					border-radius: 7px;
					font-weight: 700;
					font-size: 15px;
					letter-spacing: 0.2px;
					line-height: 1;
				}

				.cta-button:hover {
					opacity: 0.88;
				}

				.footer {
					background: #f3f4f6;
					padding: 20px 36px;
					text-align: center;
					font-size: 12px;
					color: #9ca3af;
					border-top: 1px solid #e5e7eb;
				}

				.footer p {
					margin: 4px 0;
					line-height: 1.5;
				}
			</style>
		</head>

		<body>
			<div class="container">
				<div class="header">
					<?php if ( ! empty( $headerImage ) ) : ?>
						<img src="<?php echo esc_url( $headerImage ); ?>" alt="<?php echo esc_attr( $brand ); ?>" class="header-logo">
					<?php endif; ?>
					<h1><?php echo esc_html( $title ); ?></h1>
				</div>
				<div class="content">
					<?php
					// Filtered on the line that prints it. This used to be assigned to
					// $content 150 lines up, which left the output site looking like a
					// raw echo to PHPCS and to anyone reading it.
					echo wp_kses( $innerHtml, $allowed );
					?>
				</div>
				<div class="footer">
					<p>&copy; <?php echo esc_html( gmdate( 'Y' ) ); ?> <?php echo esc_html( $brand ); ?>. <?php esc_html_e( 'All rights reserved.', 'mhm-rentiva' ); ?></p>
					<?php if ( ! empty( $footerText ) ) : ?>
						<p><?php echo wp_kses_post( $footerText ); ?></p>
					<?php endif; ?>
				</div>
			</div>
		</body>

		</html>
		<?php
		return ob_get_clean();
	}

	/**
	 * Try to pull a subject override from settings for the given key
	 */
	private static function getSubjectOverride( string $key, array $context ): ?string {
		// Special cases where option keys differ
		switch ( $key ) {

			case 'refund_customer':
				$opt = 'mhmrentiva_refund_customer_subject';
				break;
			case 'refund_admin':
				$opt = 'mhmrentiva_refund_admin_subject';
				break;
			case 'booking_created_admin':
				$opt = 'mhmrentiva_booking_admin_subject';
				break;
			case 'booking_created_customer':
				$opt = 'mhmrentiva_booking_created_subject';
				break;
			case 'booking_status_changed_customer':
				$opt = 'mhmrentiva_booking_status_subject';
				break;
			case 'booking_status_changed_admin':
				$opt = 'mhmrentiva_booking_status_admin_subject';
				break;
			case 'booking_reminder_customer':
				$opt = 'mhmrentiva_booking_reminder_subject';
				break;
			case 'welcome_customer':
				$opt = 'mhmrentiva_welcome_email_subject';
				break;
			case 'auto_cancel':
				$opt = 'mhmrentiva_auto_cancel_email_subject';
				break;
			case 'booking_cancelled':
				$opt = 'mhmrentiva_booking_cancelled_subject';
				break;
			case RequestMails::RECEIVED:
				$opt = 'mhmrentiva_request_received_subject';
				break;
			case RequestMails::APPROVED:
				$opt = 'mhmrentiva_request_approved_subject';
				break;
			case RequestMails::DECLINED:
				$opt = 'mhmrentiva_request_declined_subject';
				break;
			default:
				$opt = '';
		}
		if ( $opt === '' ) {
			return null;
		}
		$raw = get_option( $opt, '' );
		$raw = is_string( $raw ) ? trim( $raw ) : '';
		if ( $raw === '' || EmailSettings::is_legacy_default_value( $opt, $raw ) || EmailSettings::is_untouched_text( $opt, $raw ) ) {
			return null;
		}
		// $raw is an admin-entered value stored in a WP option (a custom subject
		// override typed into the settings UI) — dynamic content that was never
		// translatable via gettext. Use it as-is rather than wrapping it in __().
		return self::replace_placeholders( $raw, $context );
	}

	/**
	 * Try to pull a body override (HTML) from settings for the given key
	 */
	private static function getBodyOverride( string $key, array $context ): ?string {
		switch ( $key ) {

			case 'refund_customer':
				$opt = 'mhmrentiva_refund_customer_body';
				break;
			case 'refund_admin':
				$opt = 'mhmrentiva_refund_admin_body';
				break;
			case 'booking_created_admin':
				$opt = 'mhmrentiva_booking_admin_body';
				break;
			case 'booking_created_customer':
				$opt = 'mhmrentiva_booking_created_body';
				break;
			case 'booking_status_changed_customer':
				$opt = 'mhmrentiva_booking_status_body';
				break;
			case 'booking_status_changed_admin':
				$opt = 'mhmrentiva_booking_status_admin_body';
				break;
			case 'booking_reminder_customer':
				$opt = 'mhmrentiva_booking_reminder_body';
				break;
			case 'welcome_customer':
				$opt = 'mhmrentiva_welcome_email_body';
				break;
			case 'auto_cancel':
				$opt = 'mhmrentiva_auto_cancel_email_content';
				break;
			case 'booking_cancelled':
				$opt = 'mhmrentiva_booking_cancelled_body';
				break;
			case RequestMails::RECEIVED:
				$opt = 'mhmrentiva_request_received_body';
				break;
			case RequestMails::APPROVED:
				$opt = 'mhmrentiva_request_approved_body';
				break;
			case RequestMails::DECLINED:
				$opt = 'mhmrentiva_request_declined_body';
				break;
			default:
				$opt = '';
		}

		// First try DB value
		if ( $opt !== '' ) {
			$raw = get_option( $opt, '' );
			if ( is_string( $raw ) && trim( $raw ) !== '' && ! EmailSettings::is_untouched_text( $opt, $raw ) ) {
				$html = self::replace_placeholders( trim( $raw ), $context, true );
				return $html;
			}
		}

		// Fallback to EmailSettings centralized defaults
		$default = self::get_default_body_for_key( $key, self::kind_of( $key, $context ) );
		if ( $default !== null ) {
			$html = self::replace_placeholders( $default, $context, true );
			return $html;
		}

		return null;
	}

	/**
	 * Which of its default texts this e-mail takes: a transfer has its own in
	 * the e-mails of a request and in the reminder.
	 *
	 * @param array<string, mixed> $context
	 */
	private static function kind_of( string $key, array $context ): string {
		$is_transfer = in_array( $key, RequestMails::KEYS, true )
			? PickupWords::TRANSFER === ( $context['request']['kind'] ?? '' )
			: 'transfer' === ( $context['booking']['service_type'] ?? '' );

		return $is_transfer ? PickupWords::TRANSFER : PickupWords::RENTAL;
	}

	/**
	 * Get default body from EmailSettings for a given template key
	 *
	 * @param string $kind What the booking is (kind_of()).
	 */
	private static function get_default_body_for_key( string $key, string $kind ): ?string {
		switch ( $key ) {
			case 'booking_created_admin':
				return EmailSettings::get_default_admin_notification_body();
			case 'booking_created_customer':
				return EmailSettings::get_default_customer_confirmation_body();
			case 'auto_cancel':
				return EmailSettings::get_default_auto_cancel_body();
			case 'refund_customer':
				return EmailSettings::get_default_refund_customer_body();
			case 'refund_admin':
				return EmailSettings::get_default_refund_admin_body();
			case 'booking_cancelled':
				return EmailSettings::get_default_booking_cancelled_body();
			case RequestMails::RECEIVED:
			case RequestMails::APPROVED:
			case RequestMails::DECLINED:
				return EmailSettings::get_default_request_body( $key, $kind );
			// The body the Settings screen shows for the reminder; the sender
			// used to fall back to the .html.php file instead.
			case 'booking_reminder_customer':
				return EmailSettings::get_default_booking_reminder_body( $kind );
			case 'welcome_customer':
				return EmailSettings::get_default_welcome_email_body();
			default:
				return null;
		}
	}

	/**
	 * Fill a template's {{dot.path}} and {single_brace} tokens from the context.
	 *
	 * The values are data -- a customer's name, a vehicle title, a message --
	 * never markup. In an HTML body ($for_html) each one is escaped, and a token
	 * whose name ends in "url" is escaped as a URL, so a value typed by a
	 * customer cannot add a link, an image or a script to the e-mail. A
	 * subject is plain text and gets the value as it is.
	 *
	 * @param string               $tpl      The template.
	 * @param array<string, mixed> $context  The e-mail's context.
	 * @param bool                 $for_html The result goes into an HTML body.
	 */
	public static function replace_placeholders( string $tpl, array $context, bool $for_html = false ): string {
		// A greeting reads customer.salutation_name; a context that
		// does not carry it (Pro's message e-mails) greets by the name.
		if ( isset( $context['customer'] ) && is_array( $context['customer'] ) && ! isset( $context['customer']['salutation_name'] ) ) {
			$context['customer']['salutation_name'] = (string) ( $context['customer']['name'] ?? '' );
		}

		// Pass 1: {{dot.path}} format
		$out = preg_replace_callback(
			'/\{\{\s*([a-zA-Z0-9_\.\-]+)\s*\}\}/',
			function ( $m ) use ( $context, $for_html ) {
				$path = (string) $m[1];
				$val  = self::get_context_value( $context, $path );
				if ( self::is_money_path( $path ) && self::is_renderable_amount( $val ) ) {
					return self::placeholder_out( self::format_price( \MHMRentiva\Admin\Core\CurrencyHelper::to_amount( $val ) ), $path, $for_html );
				}

				return self::placeholder_out( self::placeholder_text( $val ), $path, $for_html );
			},
			$tpl
		);

		// Pass 2: {snake_case_or_dot} format (admin UI uses single braces)
		$map = array(
			'site_name'        => 'site.name',
			'site_url'         => 'site.url',
			'my_account_url'   => '_special.my_account_url', // Special handler
			'contact_name'     => 'customer.name',
			'contact_email'    => 'customer.email',
			'booking_id'       => 'booking.order_id', // Shows WooCommerce order ID (customer-facing)
			'order_id'         => 'booking.order_id', // WooCommerce order ID
			'vehicle_title'    => 'vehicle.title',
			'pickup_date'      => 'booking.pickup_date',
			'dropoff_date'     => 'booking.return_date',
			'return_date'      => 'booking.return_date',
			'pickup_time'      => 'booking.pickup_time',
			'return_time'      => 'booking.return_time',
			'dropoff_time'     => 'booking.return_time',
			'pickup_datetime'  => 'booking.pickup_datetime',
			'return_datetime'  => 'booking.return_datetime',
			'dropoff_datetime' => 'booking.return_datetime',
			'total_price'      => 'booking.total_price',
			'status'           => 'booking.status',
			'customer_name'    => 'customer.name',
			'salutation_name'  => 'customer.salutation_name',
			// Pro's default custom body for the message-reply e-mail. The
			// fallback below would read `reply.body`, which no context carries.
			'reply_body'       => 'message.reply',
			// Both context keys are flat (top-level), not nested -- the
			// fallback below (str_replace('_', '.', $token)) would rewrite
			// them to 'mode.text' / 'admin.mode.text' and silently resolve
			// to nothing, since $context['mode'] is a string, not an array.
			'mode_text'        => 'mode_text',
			'admin_mode_text'  => 'admin_mode_text',
		);
		// A rental request paid at pickup (PickupView::mail_context()): the
		// fallback below would split these names at every "_".
		foreach ( array( 'note_received', 'note_approved', 'note_declined', 'deadline', 'due_label', 'due', 'reference' ) as $part ) {
			$map[ 'request_' . $part ] = 'request.' . $part;
		}

		$out = preg_replace_callback(
			'/\{\s*([a-zA-Z0-9_\.\-]+)\s*\}/',
			function ( $m ) use ( $context, $map, $for_html ) {
				$token = (string) $m[1];
				$path  = $map[ $token ] ?? str_replace( '_', '.', $token );

				// Special handling for my_account_url
				if ( $token === 'my_account_url' ) {
					return self::placeholder_out( self::get_my_account_url(), $token, $for_html );
				}

				$val = self::get_context_value( $context, $path );

				// Special formatting for total_price - add currency.
				// `is_numeric()` alone used to be the whole gate here, so a
				// producer that handed over a already-formatted string ("1.500,00")
				// fell straight through and the email printed the amount with NO
				// currency symbol at all. Coerce instead of skipping.
				if ( $token === 'total_price' && self::is_renderable_amount( $val ) ) {
					return self::placeholder_out( self::format_price( \MHMRentiva\Admin\Core\CurrencyHelper::to_amount( $val ) ), $token, $for_html );
				}

				return self::placeholder_out( self::placeholder_text( $val ), $token, $for_html );
			},
			$out
		);

		return $out;
	}

	/**
	 * A context value as text; anything that is not text-like gives ''.
	 *
	 * @param mixed $val Raw context value.
	 */
	private static function placeholder_text( $val ): string {
		if ( is_scalar( $val ) ) {
			return (string) $val;
		}
		if ( is_object( $val ) && method_exists( $val, '__toString' ) ) {
			return (string) $val;
		}

		return '';
	}

	/**
	 * A filled-in value, escaped for an HTML body. A token named "...url"
	 * (my_account_url, vehicle.url, panel.profile_url) is escaped as a URL;
	 * esc_url() gives '' for a scheme WordPress does not allow.
	 *
	 * @param string $text     The value as text.
	 * @param string $token    The token or path it was read for.
	 * @param bool   $for_html The result goes into an HTML body.
	 */
	private static function placeholder_out( string $text, string $token, bool $for_html ): string {
		if ( ! $for_html ) {
			return $text;
		}
		if ( 1 === preg_match( '/url$/i', $token ) ) {
			return esc_url( $text );
		}

		return esc_html( $text );
	}

	/**
	 * Context paths whose value is money and must be rendered with a currency.
	 *
	 * @param string $path Dot path from the template token.
	 * @return bool
	 */
	private static function is_money_path( string $path ): bool {
		return in_array(
			$path,
			array( 'booking.total_price', 'booking.deposit_amount', 'booking.remaining_amount' ),
			true
		);
	}

	/**
	 * Is this context value an amount worth rendering as money?
	 *
	 * Accepts numbers AND strings a producer already formatted, so a formatted
	 * value is repaired rather than silently printed without a symbol. An absent
	 * or empty value stays empty — an email must not invent a `0,00`.
	 *
	 * @param mixed $val Raw context value.
	 * @return bool
	 */
	private static function is_renderable_amount( $val ): bool {
		if ( is_int( $val ) || is_float( $val ) ) {
			return true;
		}

		// A string only counts when it actually carries digits, so a non-amount
		// placeholder value ("N/A", "") is never turned into a bogus `0,00`.
		return is_string( $val ) && 1 === preg_match( '/\d/', $val );
	}

	/**
	 * Format price with currency symbol
	 */
	private static function format_price( float $amount ): string {
		// Canonical currency formatting. The old WooCommerce-inactive fallback
		// hardcoded both the symbol (`₺`) and a left placement, so an email could
		// contradict every other surface — and the plugin's own currency setting.
		// Precision comes from the store, not a literal 2, so a 0-decimal currency
		// (JPY, HUF) is not given cents it does not have.
		return \MHMRentiva\Admin\Core\CurrencyHelper::format_price(
			$amount,
			\MHMRentiva\Admin\Core\CurrencyHelper::get_price_decimals()
		);
	}

	/**
	 * Get WooCommerce My Account page URL
	 */
	private static function get_my_account_url(): string {
		// Try WooCommerce function first
		if ( function_exists( 'wc_get_page_permalink' ) ) {
			$url = \wc_get_page_permalink( 'myaccount' );
			if ( $url ) {
				return $url;
			}
		}

		// Fallback: Get from WooCommerce option
		$my_account_id = get_option( 'woocommerce_myaccount_page_id' );
		if ( $my_account_id && $my_account_id > 0 ) {
			$url = get_permalink( $my_account_id );
			if ( $url ) {
				return $url;
			}
		}

		// Final fallback: the plugin's own account page (or home), never a
		// guessed /my-account/ path that may not exist.
		return \MHMRentiva\Admin\Frontend\Account\AccountController::get_account_url();
	}



	private static function get_context_value( array $ctx, string $path ) {
		$parts = explode( '.', $path );
		$cur   = $ctx;
		foreach ( $parts as $p ) {
			if ( is_array( $cur ) && array_key_exists( $p, $cur ) ) {
				$cur = $cur[ $p ];
			} else {
				return null;
			}
		}
		return $cur;
	}
}
