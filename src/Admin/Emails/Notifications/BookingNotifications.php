<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Emails\Notifications;

if (!defined('ABSPATH')) {
    exit;
}

use MHMRentiva\Admin\Emails\Core\Mailer;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use MHMRentiva\Admin\Settings\Groups\EmailSettings;
use MHMRentiva\Admin\Core\Utilities\BookingQueryHelper;
use MHMRentiva\Admin\Core\Utilities\SiteLocaleString;
use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Payment\Pickup\RequestMails;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class BookingNotifications {

	/**
	 * Bookings whose cancellation notice to the customer is being sent by the
	 * caller that cancels them (see with_customer_cancel_notice_owned()).
	 *
	 * @var array<int, true>
	 */
	private static array $customer_cancel_notice_owned = array();

	/**
	 * Bookings whose cancellation notice to the admin is being sent by the
	 * caller that cancels them (see with_admin_cancel_notice_owned()).
	 *
	 * @var array<int, true>
	 */
	private static array $admin_cancel_notice_owned = array();

	/**
	 * Bookings whose status changes without a word to the customer (see
	 * without_customer_mail()).
	 *
	 * @var array<int, true>
	 */
	private static array $customer_not_told = array();

	public static function register(): void {
		add_action( 'mhmrentiva_booking_created', array( self::class, 'on_created' ) );
		add_action( 'mhmrentiva_booking_status_changed', array( self::class, 'on_status_changed' ), 10, 3 );
		add_action( 'woocommerce_created_customer', array( self::class, 'skip_welcome_for_woocommerce_account' ), 10, 1 );
	}

	/**
	 * An account WooCommerce just opened (checkout or My Account sign-up) is
	 * welcomed by WooCommerce's own "new account" e-mail, which carries the
	 * set-password link. Rentiva's welcome on top of it is a second welcome
	 * for the same account, so it is marked as already sent. When the shop
	 * has switched WooCommerce's new-account e-mail off, nothing is marked:
	 * Rentiva's welcome is then the only one the customer gets.
	 *
	 * @param int $customer_id The user WooCommerce created.
	 */
	public static function skip_welcome_for_woocommerce_account( $customer_id ): void {
		$customer_id = (int) $customer_id;
		if ( $customer_id <= 0 || ! function_exists( 'WC' ) ) {
			return;
		}

		$emails      = WC()->mailer()->get_emails();
		$new_account = $emails['WC_Email_Customer_New_Account'] ?? null;
		if ( ! $new_account instanceof \WC_Email_Customer_New_Account ) {
			return;
		}

		// Ask the question the way WooCommerce does when it sends: trigger() sets
		// the new customer on the e-mail, and send_notification() goes only when
		// the e-mail is enabled AND has a recipient. Both filters
		// (woocommerce_email_enabled_ / woocommerce_email_recipient_customer_new_account)
		// may decide per customer, so they are asked with that customer set. A
		// copy, so WooCommerce's own e-mail object is left as it was.
		$user = get_userdata( $customer_id );
		if ( ! $user ) {
			return;
		}
		$probe             = clone $new_account;
		$probe->object     = $user;
		$probe->user_login = stripslashes( $user->user_login );
		$probe->user_email = stripslashes( $user->user_email );
		$probe->recipient  = $probe->user_email;
		if ( ! $probe->is_enabled() || '' === (string) $probe->get_recipient() ) {
			return;
		}

		update_user_meta( $customer_id, '_mhmrentiva_welcome_sent', '1' );
	}

	/**
	 * Send email when new booking is created
	 *
	 * @param int $booking_id Booking ID
	 */
	public static function on_created( int $booking_id ): void {
		// Respect global auto-send setting
		if ( ! EmailSettings::is_auto_send_enabled() ) {
			return;
		}
		SiteLocaleString::in_site_locale(
			static function () use ( $booking_id ): void {
				self::send_new_booking_emails( $booking_id );
			}
		);
	}

	/**
	 * Send email when booking status changes
	 *
	 * @param int    $booking_id Booking ID
	 * @param string $old_status Old status
	 * @param string $new_status New status
	 */
	public static function on_status_changed( int $booking_id, string $old_status, string $new_status ): void {
		// Respect global auto-send setting
		if ( ! EmailSettings::is_auto_send_enabled() ) {
			return;
		}
		// The status labels in the context are translated here, before
		// Mailer renders; they belong to the e-mail, so to the site locale.
		SiteLocaleString::in_site_locale(
			static function () use ( $booking_id, $old_status, $new_status ): void {
				self::send_status_change_emails( $booking_id, $old_status, $new_status );
			}
		);
	}

	/**
	 * Run $cancel -- a call that moves $booking_id to CANCELLED -- with the
	 * customer's cancellation notice left to the caller.
	 *
	 * For a canceller that sends its own customer notice for the same event
	 * (AutoCancel's "Auto Cancel Email"), so the customer gets one e-mail, not
	 * that one plus `booking_cancelled`. Admin notices are not affected.
	 *
	 * @template T
	 * @param int          $booking_id Booking being cancelled.
	 * @param callable():T $cancel     The status change.
	 * @return T
	 */
	public static function with_customer_cancel_notice_owned( int $booking_id, callable $cancel ) {
		return self::owned( self::$customer_cancel_notice_owned, $booking_id, $cancel );
	}

	/**
	 * Run $cancel -- a call that moves $booking_id to CANCELLED -- with the
	 * admin's cancellation notice left to the caller.
	 *
	 * For CancellationHandler, which sends its own "[ADMIN] Booking Cancelled"
	 * copy after the commit: the admin gets that one, not it plus the generic
	 * `booking_status_changed_admin` (G11b, K2 PR 5). The caller owns the
	 * notice only when its copy will actually go out.
	 *
	 * @template T
	 * @param int          $booking_id Booking being cancelled.
	 * @param callable():T $cancel     The status change.
	 * @return T
	 */
	public static function with_admin_cancel_notice_owned( int $booking_id, callable $cancel ) {
		return self::owned( self::$admin_cancel_notice_owned, $booking_id, $cancel );
	}

	/**
	 * Run $change with no status e-mail to the customer of $booking_id: a
	 * correction of the business's own record, not news. Admin notices are not
	 * affected.
	 *
	 * @template T
	 * @param int          $booking_id Booking whose status changes.
	 * @param callable():T $change     The status change.
	 * @return T
	 */
	public static function without_customer_mail( int $booking_id, callable $change ) {
		return self::owned( self::$customer_not_told, $booking_id, $change );
	}

	/**
	 * @template T
	 * @param array<int, true> $owners     One of the maps above.
	 * @param int              $booking_id Booking whose status changes.
	 * @param callable():T     $cancel     The status change.
	 * @return T
	 */
	private static function owned( array &$owners, int $booking_id, callable $cancel ) {
		$owners[ $booking_id ] = true;

		try {
			return $cancel();
		} finally {
			unset( $owners[ $booking_id ] );
		}
	}

	/**
	 * Send new booking emails
	 *
	 * @param int $booking_id Booking ID
	 */
	private static function send_new_booking_emails( int $booking_id ): void {
		// Customer email (confirmation)
		$send_customer = SettingsCore::get( 'mhmrentiva_booking_send_confirmation_emails', '1' ) === '1';
		if ( $send_customer ) {
			$request_template = RequestMails::template_for( $booking_id, '', Status::get( $booking_id ) );
			Mailer::sendBookingEmail( '' !== $request_template ? $request_template : 'booking_created_customer', $booking_id, 'customer' );
		}

		// Welcome email (send once per user/email)
		self::send_welcome_if_applicable( $booking_id );

		// Admin email (notifications)
		$send_admin = SettingsCore::get( 'mhmrentiva_booking_admin_notifications', '1' ) === '1';
		if ( $send_admin ) {
			Mailer::sendBookingEmail( 'booking_created_admin', $booking_id, 'admin' );
		}
	}

	/**
	 * Send welcome email once per customer (based on WP user or email)
	 */
	private static function send_welcome_if_applicable( int $booking_id ): void {
		// Optional global toggle; default on
		$enabled = SettingsCore::get( 'mhmrentiva_customer_welcome_email', '1' ) === '1';
		if ( ! $enabled ) {
			return;
		}

		$customer = BookingQueryHelper::getBookingCustomerInfo( $booking_id );
		$email    = isset( $customer['email'] ) ? (string) $customer['email'] : '';
		if ( empty( $email ) || ! is_email( $email ) ) {
			return;
		}

		$user = get_user_by( 'email', $email );
		if ( $user ) {
			if ( get_user_meta( $user->ID, '_mhmrentiva_welcome_sent', true ) === '1' ) {
				return;
			}
			Mailer::sendBookingEmail( 'welcome_customer', $booking_id, 'customer' );
			update_user_meta( $user->ID, '_mhmrentiva_welcome_sent', '1' );
			return;
		}

		// Fallback: avoid duplicates for guests within 30 days
		$tkey = 'mhmrentiva_welcome_sent_' . md5( strtolower( $email ) );
		if ( get_transient( $tkey ) ) {
			return;
		}
		Mailer::sendBookingEmail( 'welcome_customer', $booking_id, 'customer' );
		set_transient( $tkey, 1, 30 * DAY_IN_SECONDS );
	}

	/**
	 * Send status change emails
	 *
	 * @param int    $booking_id Booking ID
	 * @param string $old_status Old status
	 * @param string $new_status New status
	 */
	private static function send_status_change_emails( int $booking_id, string $old_status, string $new_status ): void {
		$additional_context = self::status_change_context( $booking_id, $old_status, $new_status );

		$send_customer = SettingsCore::get( 'mhmrentiva_booking_send_confirmation_emails', '1' ) === '1';
		if ( $send_customer && ! isset( self::$customer_not_told[ $booking_id ] ) ) {
			// A rental request is told in its own words, also when that template
			// is switched off: then nothing goes out.
			$request_template = RequestMails::template_for( $booking_id, $old_status, $new_status );
			if ( $new_status === Status::CANCELLED ) {
				// A cancellation gets its own template INSTEAD of "status
				// updated" (product decision 2026-10-20): one e-mail, never
				// two. If that template is switched off the customer gets
				// nothing for this transition -- Mailer::send() refuses it and
				// there is deliberately no fallback to the generic one.
				if ( ! isset( self::$customer_cancel_notice_owned[ $booking_id ] ) ) {
					Mailer::sendBookingEmail( '' !== $request_template ? $request_template : 'booking_cancelled', $booking_id, 'customer', $additional_context );
				}
			} else {
				Mailer::sendBookingEmail( '' !== $request_template ? $request_template : 'booking_status_changed_customer', $booking_id, 'customer', $additional_context );
			}
		}

		$send_admin = SettingsCore::get( 'mhmrentiva_booking_admin_notifications', '1' ) === '1';
		// A canceller that sends the admin its own copy owns the notice (G11b).
		$admin_owned = $new_status === Status::CANCELLED && isset( self::$admin_cancel_notice_owned[ $booking_id ] );
		if ( $send_admin && ! $admin_owned ) {
			Mailer::sendBookingEmail( 'booking_status_changed_admin', $booking_id, 'admin', $additional_context );
		}
	}

	/**
	 * Get status label
	 *
	 * @param string $status Status
	 * @return string Status label
	 */
	/**
	 * What a status e-mail adds to the booking context: the change, and the
	 * cancellation reason for a cancellation. Public so the booking screen's
	 * e-mail box fills a cancellation e-mail exactly as the automatic one does.
	 *
	 * @return array<string, mixed>
	 */
	public static function status_change_context( int $booking_id, string $old_status, string $new_status ): array {
		$context = array(
			'status_change' => array(
				'old_status'       => $old_status,
				'new_status'       => $new_status,
				'old_status_label' => self::get_status_label( $old_status ),
				'new_status_label' => self::get_status_label( $new_status ),
			),
		);

		if ( $new_status === Status::CANCELLED ) {
			$cancellation_data              = get_post_meta( $booking_id, '_mhmrentiva_cancellation_data', true );
			$context['cancellation_reason'] = is_array( $cancellation_data ) ? ( $cancellation_data['cancellation_reason'] ?? '' ) : '';
		}

		return $context;
	}

	private static function get_status_label( string $status ): string {
		$labels = array(
			'pending'         => __( 'Pending', 'mhm-rentiva' ),
			'confirmed'       => __( 'Confirmed', 'mhm-rentiva' ),
			'in_progress'     => __( 'In Progress', 'mhm-rentiva' ),
			'completed'       => __( 'Completed', 'mhm-rentiva' ),
			'cancelled'       => __( 'Cancelled', 'mhm-rentiva' ),
			'pending_payment' => __( 'Pending Payment', 'mhm-rentiva' ),
		);

		return $labels[ $status ] ?? $status;
	}
}
