<?php if ( ! defined( 'ABSPATH' ) ) {
	exit;
} ?>
<div class="remaining-late-payment-email">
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
			esc_html__( 'Your payment for booking #%s arrived after the booking was cancelled. Our team is reviewing it and will get back to you.', 'mhm-rentiva' ),
			esc_html( (string) ( $data['booking']['order_id'] ?? $data['booking']['display_id'] ?? $data['booking']['id'] ?? '' ) )
		);
		?>
	</p>

	<div class="booking-details" style="background: #f8f9fa; padding: 20px; border-radius: 8px; margin: 20px 0;">
		<div class="detail-row" style="display: flex; justify-content: space-between; margin: 10px 0; padding: 8px 0; border-bottom: 1px solid #eee;">
			<span class="detail-label" style="font-weight: bold; color: #555;"><?php esc_html_e( 'Reservation No:', 'mhm-rentiva' ); ?></span>
			<span class="detail-value" style="color: #333;">#<?php echo esc_html( $data['booking']['order_id'] ?? $data['booking']['display_id'] ?? $data['booking']['id'] ?? '' ); ?></span>
		</div>
		<div class="detail-row" style="display: flex; justify-content: space-between; margin: 10px 0; padding: 8px 0; border-bottom: 1px solid #eee;">
			<span class="detail-label" style="font-weight: bold; color: #555;"><?php esc_html_e( 'Vehicle:', 'mhm-rentiva' ); ?></span>
			<span class="detail-value" style="color: #333;"><?php echo esc_html( $data['vehicle']['title'] ?? '' ); ?></span>
		</div>
	</div>
</div>
