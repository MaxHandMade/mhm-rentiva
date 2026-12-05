<?php
/**
 * The renter's copy of the rental agreement they accepted, sent by staff
 * from the booking screen. The sealed document (and the changes after
 * acceptance, when there are any) arrives already rendered and escaped.
 *
 * @package MHMRentiva
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="rental-agreement-copy-email">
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
			esc_html__( 'Here is your copy of the rental agreement for booking #%s, as you accepted it. Please keep it.', 'mhm-rentiva' ),
			esc_html( (string) ( $data['booking']['order_id'] ?? $data['booking']['id'] ?? '' ) )
		);
		?>
	</p>

	<?php echo wp_kses_post( (string) ( $data['legal_document']['html'] ?? '' ) ); ?>

	<?php if ( '' !== (string) ( $data['legal_document']['attachments_html'] ?? '' ) ) : ?>
	<p><strong><?php esc_html_e( 'Some details of your booking changed after you accepted the agreement. The changes are listed below.', 'mhm-rentiva' ); ?></strong></p>
		<?php echo wp_kses_post( (string) $data['legal_document']['attachments_html'] ); ?>
	<?php endif; ?>
</div>
