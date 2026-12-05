<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Meta;

if (!defined('ABSPATH')) {
    exit;
}

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Customer Account Meta Box
 *
 * Shows customer account information linked to booking
 *
 * @since 4.0.0 - Token system removed, WP user system added
 */
final class BookingPortalMetaBox {


	public static function register(): void {
		add_action( 'add_meta_boxes', array( self::class, 'add' ) );
		add_action( 'wp_ajax_mhmrentiva_create_customer_account_manual', array( self::class, 'ajax_create_customer_account' ) );
	}

	public static function add(): void {
		add_meta_box(
			'mhmrentiva_booking_customer_account',
			__( 'Customer Account', 'mhm-rentiva' ),
			array( self::class, 'render' ),
			'mhmrentiva_booking',
			'side',
			'default'
		);
	}

	public static function render( \WP_Post $post ): void {
		$booking_id       = (int) $post->ID;
		$customer_email   = get_post_meta( $booking_id, '_mhmrentiva_customer_email', true );
		$customer_name    = get_post_meta( $booking_id, '_mhmrentiva_customer_name', true );
		$customer_user_id = (int) get_post_meta( $booking_id, '_mhmrentiva_customer_user_id', true );

		echo '<div class="mhm-customer-account-info">';

		if ( $customer_user_id > 0 ) {
			$user = get_user_by( 'id', $customer_user_id );

			if ( $user ) {
				echo '<p><strong>' . esc_html__( 'Customer:', 'mhm-rentiva' ) . '</strong><br>';
				echo esc_html( $user->display_name ) . '</p>';

				echo '<p><strong>' . esc_html__( 'Email:', 'mhm-rentiva' ) . '</strong><br>';
				echo '<a href="mailto:' . esc_attr( $user->user_email ) . '">' . esc_html( $user->user_email ) . '</a></p>';

				$location = \MHMRentiva\Admin\Customers\CustomerContact::location( $customer_user_id );
				if ( '' !== $location ) {
					echo '<p><strong>' . esc_html__( 'Country / state', 'mhm-rentiva' ) . '</strong><br>';
					echo esc_html( $location ) . '</p>';
				}

				echo '<p><strong>' . esc_html__( 'Account Status:', 'mhm-rentiva' ) . '</strong><br>';
				echo '<span class="mhm-portal-status-active">';
				echo '<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>';
				echo esc_html__( 'Active', 'mhm-rentiva' );
				echo '</span></p>';

				echo '<p><a href="' . esc_url( admin_url( 'user-edit.php?user_id=' . $customer_user_id ) ) . '" class="button button-secondary mhm-portal-action-btn">';
				echo '<span class="dashicons dashicons-admin-users" aria-hidden="true"></span> ';
				echo esc_html__( 'View customer profile', 'mhm-rentiva' ) . '</a></p>';

				echo '<hr class="mhm-portal-divider">';

				echo '<p class="mhm-portal-info-text">';
				echo '<span class="dashicons dashicons-info" aria-hidden="true"></span> ';
				echo esc_html__( 'Customer can login with their email and password to view this booking.', 'mhm-rentiva' );
				echo '</p>';
			} else {
				echo '<p class="mhm-portal-status-error">';
				echo '<span class="dashicons dashicons-warning" aria-hidden="true"></span> ';
				echo esc_html__( 'User account not found', 'mhm-rentiva' );
				echo '</p>';
			}
		} else {
			echo '<p class="mhm-portal-status-warning">';
			echo '<span class="dashicons dashicons-warning" aria-hidden="true"></span> ';
			echo esc_html__( 'No customer account linked', 'mhm-rentiva' );
			echo '</p>';

			if ( $customer_email ) {
				echo '<p><strong>' . esc_html__( 'Email:', 'mhm-rentiva' ) . '</strong><br>';
				echo esc_html( $customer_email ) . '</p>';

				$nonce = wp_create_nonce( 'mhmrentiva_create_customer_account' );

				echo '<p><button type="button" class="button button-primary mhm-portal-action-btn mhm-create-customer-account-btn"';
				echo ' data-booking-id="' . esc_attr( (string) $booking_id ) . '"';
				echo ' data-email="' . esc_attr( $customer_email ) . '"';
				echo ' data-name="' . esc_attr( $customer_name ) . '"';
				echo ' data-nonce="' . esc_attr( $nonce ) . '">';
				echo '<span class="dashicons dashicons-plus-alt" aria-hidden="true"></span> ';
				echo esc_html__( 'Create Customer Account', 'mhm-rentiva' ) . '</button></p>';
				echo '<p class="description mhm-portal-create-hint">' . esc_html__( 'The customer receives an e-mail to set their password.', 'mhm-rentiva' ) . '</p>';
			}
		}

		self::render_agreement( $booking_id );

		echo '</div>';
	}

	/**
	 * The rental agreement line: accepted (when and which text), or, on a
	 * booking an admin entered (type 'manual'), that the customer accepted
	 * nothing here. Any other booking without an acceptance -- a form booking
	 * made while the agreement was off, a transfer -- shows no line.
	 */
	private static function render_agreement( int $booking_id ): void {
		$line = \MHMRentiva\Helpers\AgreementText::acceptance_line(
			(string) get_post_meta( $booking_id, '_mhmrentiva_terms_accepted_at', true ),
			(string) get_post_meta( $booking_id, '_mhmrentiva_terms_version', true )
		);

		if ( '' !== $line ) {
			$status = __( 'Accepted', 'mhm-rentiva' );
		} elseif ( 'manual' === (string) get_post_meta( $booking_id, '_mhmrentiva_booking_type', true ) ) {
			$status = __( 'No acceptance (admin booking)', 'mhm-rentiva' );
		} else {
			return;
		}

		echo '<hr class="mhm-portal-divider">';
		echo '<p class="mhm-portal-agreement" data-mhm-agreement><strong>' . esc_html__( 'Rental agreement', 'mhm-rentiva' ) . '</strong><br>';
		echo esc_html( $status );
		if ( '' !== $line ) {
			echo '<br><span class="description">' . esc_html( $line ) . '</span>';
			echo '<br><span class="description" data-mhm-agreement-copy>' . esc_html(
				\MHMRentiva\Admin\Booking\Legal\AgreementSeal::COPY_KEPT === \MHMRentiva\Admin\Booking\Legal\AgreementSeal::text_copy( $booking_id )
					? __( 'Text copy: kept', 'mhm-rentiva' )
					: __( 'Text copy: none (older booking)', 'mhm-rentiva' )
			) . '</span>';
		}
		echo '</p>';
	}

	public static function ajax_create_customer_account(): void {
		// Capability check. This handler's sole purpose is creating a real WP
		// user (wp_create_user() below), so it must be gated on the WP
		// user-management capability, not the much more common edit_posts
		// (least-privilege for user creation).
		if ( ! current_user_can( 'create_users' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'mhm-rentiva' ) ) );
			return;
		}

		// Nonce check
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'mhmrentiva_create_customer_account' ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'mhm-rentiva' ) ) );
			return;
		}

		// Get and validate input
		$booking_id = isset( $_POST['booking_id'] ) ? (int) sanitize_text_field( wp_unslash( $_POST['booking_id'] ) ) : 0;
		$email      = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$name       = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';

		if ( ! $booking_id || ! is_email( $email ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid booking or email.', 'mhm-rentiva' ) ) );
			return;
		}

		// Verify booking exists and is the correct post type
		$booking = get_post( $booking_id );
		if ( ! $booking || 'mhmrentiva_booking' !== $booking->post_type ) {
			wp_send_json_error( array( 'message' => __( 'Booking not found.', 'mhm-rentiva' ) ) );
			return;
		}

		if ( ! current_user_can( 'edit_post', $booking_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'mhm-rentiva' ) ) );
			return;
		}

		// Check if user already exists with this email
		$existing_user = get_user_by( 'email', $email );
		if ( $existing_user ) {
			update_post_meta( $booking_id, '_mhmrentiva_customer_user_id', $existing_user->ID );
			wp_send_json_success( array(
				'message' => __( 'Existing account linked to booking.', 'mhm-rentiva' ),
			) );
			return;
		}

		// Build username from email
		$username = sanitize_user( $email, true );

		// Create the WP user
		$user_id = wp_create_user( $username, wp_generate_password(), $email );

		if ( is_wp_error( $user_id ) ) {
			wp_send_json_error( array( 'message' => $user_id->get_error_message() ) );
			return;
		}

		// Set display name, first/last name, and role
		$name_parts   = explode( ' ', trim( $name ), 2 );
		$first_name   = $name_parts[0];
		$last_name    = isset( $name_parts[1] ) ? $name_parts[1] : '';
		$display_name = trim( $name ) ?: $email;
		$role         = get_role( 'customer' ) ? 'customer' : 'subscriber';

		// Unslashed once on input; wp_update_user() unslashes again. The
		// role is added after: wp_insert_user() hands it to set_role() as is.
		$update_result = wp_update_user( wp_slash( array(
			'ID'           => $user_id,
			'first_name'   => $first_name,
			'last_name'    => $last_name,
			'display_name' => $display_name,
		) ) + array( 'role' => $role ) );

		if ( is_wp_error( $update_result ) ) {
			wp_send_json_error( array( 'message' => $update_result->get_error_message() ) );
			return;
		}

		// Link the new user to the booking
		update_post_meta( $booking_id, '_mhmrentiva_customer_user_id', $user_id );

		// The account has a random password nobody knows:
		// core's own set-password e-mail goes to the customer -- 'user' sends
		// that one only, no copy to the site admin.
		wp_new_user_notification( $user_id, null, 'user' );

		wp_send_json_success( array(
			'message' => __( 'Customer account created and linked to booking. The customer was sent an e-mail to set their password.', 'mhm-rentiva' ),
		) );
	}
}
