<?php
/**
 * Lifting a booking's retention lock.
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Legal;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Meta\BookingMeta;
use MHMRentiva\Admin\Core\Security\VerifiedRequest;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `admin-post.php?action=mhmrentiva_legal_unlock` (POST).
 *
 * An administrator (`manage_options`) lifts the lock with a written reason;
 * never while the rental is running. The lift is kept as its own meta row
 * (who, when, why) and as a note in the booking's history, and the stored
 * retention date is removed.
 *
 * The form sits on the booking's edit screen, whose own form encloses the
 * meta boxes: its fields name a separate form printed in the page footer.
 *
 * @since 6.6.0
 */
final class LegalLockUnlock {

	public const ACTION = 'mhmrentiva_legal_unlock';

	public const FORM_ID = 'mhm-legal-unlock-form';

	private const REASON_MAX = 500;

	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
		add_action( 'admin_footer-post.php', array( self::class, 'print_form' ) );
	}

	public static function nonce_action( int $booking_id ): string {
		return self::ACTION . '_' . $booking_id;
	}

	/**
	 * The admin-post handler.
	 */
	public static function handle(): void {
		wp_safe_redirect( self::process() );
		exit;
	}

	/**
	 * Check and apply the request; the address to go back to. Stops the
	 * request (wp_die) when it may not go ahead.
	 */
	public static function process(): string {
		$booking_id = isset( $_POST['booking'] ) ? absint( wp_unslash( $_POST['booking'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce names the booking and is checked on the next line.
		check_admin_referer( self::nonce_action( $booking_id ) );

		if ( $booking_id <= 0 || 'mhmrentiva_booking' !== get_post_type( $booking_id ) ) {
			wp_die( esc_html__( 'Booking not found.', 'mhm-rentiva' ), '', array( 'response' => 404 ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission for this action.', 'mhm-rentiva' ), '', array( 'response' => 403 ) );
		}

		$reason = trim( mb_substr( VerifiedRequest::from( $_POST )->textarea( 'reason' ), 0, self::REASON_MAX ) );
		if ( '' === $reason ) {
			wp_die( esc_html__( 'Write why the retention lock is lifted.', 'mhm-rentiva' ), '', array(
				'response'  => 400,
				'back_link' => true,
			) );
		}

		if ( Status::IN_PROGRESS === Status::get( $booking_id ) ) {
			wp_die( esc_html__( 'The rental is in progress. The retention lock can be lifted after the vehicle is returned.', 'mhm-rentiva' ), '', array(
				'response'  => 409,
				'back_link' => true,
			) );
		}

		$back = (string) get_edit_post_link( $booking_id, 'raw' );
		if ( ! LegalLock::is_locked( $booking_id ) ) {
			return $back;
		}

		$user_id = get_current_user_id();
		if ( ! LegalLock::lift( $booking_id, $user_id, $reason ) ) {
			wp_die( esc_html__( 'The retention lock could not be lifted. Try again.', 'mhm-rentiva' ), '', array(
				'response'  => 500,
				'back_link' => true,
			) );
		}

		BookingMeta::add_history_note(
			$booking_id,
			sprintf(
				/* translators: %s: the administrator's reason */
				__( 'Retention lock lifted. Reason: %s', 'mhm-rentiva' ),
				$reason
			),
			'system',
			$user_id
		);

		return $back;
	}

	/**
	 * The booking box's part: the date, and the lift for an administrator.
	 */
	public static function box_html( int $booking_id ): string {
		$unlock = LegalLock::last_unlock( $booking_id );
		if ( LegalLock::is_locked( $booking_id ) ) {
			$html = '<p class="mhm-legal-docs__line">' . esc_html( LegalLockGuard::message( $booking_id ) ) . '</p>';
			if ( current_user_can( 'manage_options' ) ) {
				$html .= self::lift_controls( $booking_id );
			}

			return $html;
		}

		if ( null !== $unlock ) {
			$user = get_userdata( $unlock['by'] );

			return '<p class="mhm-legal-docs__small">' . esc_html(
				sprintf(
					/* translators: 1: date and time, 2: user name, 3: reason */
					__( 'Retention lock lifted %1$s by %2$s: %3$s', 'mhm-rentiva' ),
					wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), $unlock['at'] ),
					$user instanceof \WP_User ? $user->display_name : '#' . $unlock['by'],
					$unlock['reason']
				)
			) . '</p>';
		}

		return '';
	}

	/**
	 * The reason field and button; they post through the footer form.
	 */
	private static function lift_controls( int $booking_id ): string {
		if ( Status::IN_PROGRESS === Status::get( $booking_id ) ) {
			return '<p class="mhm-legal-docs__small">' . esc_html__( 'The retention lock can be lifted after the vehicle is returned.', 'mhm-rentiva' ) . '</p>';
		}

		$field = 'mhm-legal-unlock-reason-' . $booking_id;

		return '<details class="mhm-legal-docs__unlock"><summary>' . esc_html__( 'Lift the retention lock', 'mhm-rentiva' ) . '</summary>'
			. '<p class="mhm-legal-docs__small">' . esc_html__( 'Only when the documents no longer need to be kept, for example by a court or authority decision. The lift is recorded with your name and reason.', 'mhm-rentiva' ) . '</p>'
			. '<p><label for="' . esc_attr( $field ) . '">' . esc_html__( 'Reason', 'mhm-rentiva' ) . '</label>'
			. '<textarea id="' . esc_attr( $field ) . '" name="reason" rows="2" class="widefat" maxlength="' . (int) self::REASON_MAX . '" required form="' . esc_attr( self::FORM_ID ) . '"></textarea></p>'
			. '<p class="mhm-legal-docs__actions"><button type="submit" class="button" form="' . esc_attr( self::FORM_ID ) . '">' . esc_html__( 'Lift the lock', 'mhm-rentiva' ) . '</button></p>'
			. '</details>';
	}

	/**
	 * The form the box's fields post through, outside the editor's own form.
	 */
	public static function print_form(): void {
		$post = get_post();
		// Printed whether or not the booking is locked now: the Documents box
		// can turn locked through AJAX (a copy given) and bring the lift
		// controls, which need this form on the page.
		if ( ! $post instanceof \WP_Post || 'mhmrentiva_booking' !== $post->post_type || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		echo '<form id="' . esc_attr( self::FORM_ID ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" hidden>';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		echo '<input type="hidden" name="booking" value="' . (int) $post->ID . '">';
		wp_nonce_field( self::nonce_action( (int) $post->ID ) );
		echo '</form>';
	}
}
