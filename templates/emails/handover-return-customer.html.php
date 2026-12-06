<?php
/**
 * The renter's copy of the vehicle return record, sent by staff from the
 * booking screen. The sealed record arrives already rendered and escaped.
 *
 * @package MHMRentiva
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="handover-return-email">
	<p>
		<?php
		printf(
			/* translators: %s: customer name. */
			esc_html__( 'Dear %s,', 'mhm-rentiva' ),
			esc_html( $data['customer']['salutation_name'] ?? ( $data['customer']['name'] ?? '' ) )
		);
		?>
	</p>
	<p>
		<?php
		printf(
			/* translators: %s: booking number. */
			esc_html__( 'Here is the record of the vehicle as it was returned for booking #%s. Please check it and keep it.', 'mhm-rentiva' ),
			esc_html( (string) ( $data['booking']['order_id'] ?? $data['booking']['id'] ?? '' ) )
		);
		?>
	</p>

	<?php echo wp_kses_post( (string) ( $data['legal_document']['html'] ?? '' ) ); ?>
</div>
