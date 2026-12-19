<?php
/**
 * The operator's explicit "save outside the rental rules" override.
 *
 * @package MHM_Rentiva
 */

declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Rules;

use MHMRentiva\Admin\Booking\Meta\BookingMeta;
use MHMRentiva\Admin\Core\Security\VerifiedRequest;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * An admin path (manual booking, booking edit) refuses a rental shorter than
 * the minimum or longer than the maximum days unless the operator ticks this
 * box. The box travels with the form's own nonce; it grants nothing the
 * operator could not already do. A save that used it is written to the
 * booking history with the rule it broke and who saved it.
 */
final class RuleOverride {

	public const FIELD = 'mhmrentiva_rules_override';

	/**
	 * Did the operator tick the box? Only the exact value the box sends counts.
	 *
	 * @param array<string, mixed> $post Request data (already nonce-checked by the caller).
	 */
	public static function posted( array $post ): bool {
		if ( ! isset( $post[ self::FIELD ] ) || ! is_string( $post[ self::FIELD ] ) ) {
			return false;
		}

		return '1' === wp_unslash( $post[ self::FIELD ] );
	}

	/**
	 * The same answer for a save that reads its input through VerifiedRequest.
	 */
	public static function from_request( VerifiedRequest $request ): bool {
		return self::posted( array( self::FIELD => $request->text( self::FIELD ) ) );
	}

	/**
	 * The translated label of the override checkbox, the one source every
	 * notice that points at the box quotes.
	 */
	public static function label(): string {
		return __( 'Save outside the rental rules', 'mhm-rentiva' );
	}

	/**
	 * The box, below the date fields of every admin booking form.
	 */
	public static function render_checkbox(): void {
		echo '<div class="mhm-field-group mhm-rules-override">';
		echo '<label for="' . esc_attr( self::FIELD ) . '" class="mhm-field-label">';
		echo '<input type="checkbox" id="' . esc_attr( self::FIELD ) . '" name="' . esc_attr( self::FIELD ) . '" value="1"> ';
		echo esc_html( self::label() );
		echo '</label>';
		echo '<p class="description">' . esc_html__( 'Use only when the customer agreed to a rental outside the minimum or maximum days. The override is noted in the booking history.', 'mhm-rentiva' ) . '</p>';
		echo '</div>';
	}

	/**
	 * The refusal an admin path sends when the box was not ticked: the rule's
	 * own message, then how to save anyway.
	 */
	public static function refusal_message( \WP_Error $error ): string {
		return sprintf(
			/* translators: 1: the rental rule that was broken ("Minimum rental period is 3 days."), 2: the label of the override checkbox. */
			__( '%1$s To save it anyway, tick "%2$s".', 'mhm-rentiva' ),
			$error->get_error_message(),
			self::label()
		);
	}

	/**
	 * Note a save the override let through, with the rule and the operator.
	 */
	public static function record( int $booking_id, \WP_Error $error ): void {
		$user_id = get_current_user_id();
		$user    = get_userdata( $user_id );
		$name    = $user ? $user->display_name : '';

		BookingMeta::add_history_note(
			$booking_id,
			sprintf(
				/* translators: 1: the rental rule that was broken ("Minimum rental period is 3 days."), 2: name of the user who saved the booking. */
				__( 'Saved outside the rental rules by %2$s. %1$s', 'mhm-rentiva' ),
				$error->get_error_message(),
				'' !== $name ? $name : __( 'Unknown user', 'mhm-rentiva' )
			),
			'rule_override',
			$user_id
		);
	}
}
