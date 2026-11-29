<?php if ( ! defined( 'ABSPATH' ) ) {
	exit;
} ?>
<div class="remaining-reminder-email">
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
			/* translators: 1: vehicle or service name, 2: date and time. */
			esc_html__( 'The remaining payment for your booking of %1$s is due by %2$s.', 'mhm-rentiva' ),
			esc_html( $data['vehicle']['title'] ?? '' ),
			esc_html( $data['remaining']['deadline'] ?? '' )
		);
		?>
	</p>

	<div class="booking-details" style="background: #f8f9fa; padding: 20px; border-radius: 8px; margin: 20px 0;">
		<div class="detail-row" style="display: flex; justify-content: space-between; margin: 10px 0; padding: 8px 0; border-bottom: 1px solid #eee;">
			<span class="detail-label" style="font-weight: bold; color: #555;"><?php esc_html_e( 'Reservation No:', 'mhm-rentiva' ); ?></span>
			<span class="detail-value" style="color: #333;">#<?php echo esc_html( $data['booking']['order_id'] ?? $data['booking']['display_id'] ?? $data['booking']['id'] ?? '' ); ?></span>
		</div>
		<div class="detail-row" style="display: flex; justify-content: space-between; margin: 10px 0; padding: 8px 0; border-bottom: 1px solid #eee;">
			<span class="detail-label" style="font-weight: bold; color: #555;"><?php esc_html_e( 'Remaining Amount:', 'mhm-rentiva' ); ?></span>
			<span class="detail-value" style="color: #333;"><?php echo esc_html( \MHMRentiva\Admin\Core\CurrencyHelper::format_price( \MHMRentiva\Admin\Core\CurrencyHelper::to_amount( ( $data['remaining']['amount'] ?? 0 ) ), 2 ) ); ?></span>
		</div>
		<div class="detail-row" style="display: flex; justify-content: space-between; margin: 10px 0; padding: 8px 0; border-bottom: 1px solid #eee;">
			<span class="detail-label" style="font-weight: bold; color: #555;"><?php esc_html_e( 'Pay by:', 'mhm-rentiva' ); ?></span>
			<span class="detail-value" style="color: #333;"><?php echo esc_html( $data['remaining']['deadline'] ?? '' ); ?></span>
		</div>
	</div>

	<?php if ( '' !== (string) ( $data['payment']['url'] ?? '' ) ) : ?>
	<div style="text-align: center; margin: 20px 0;">
		<a href="<?php echo esc_url( $data['payment']['url'] ); ?>" class="cta-button" style="display: inline-block; background: #2196F3; color: white; padding: 15px 30px; text-decoration: none; border-radius: 6px; margin: 20px 0; font-weight: bold; font-size: 16px;">
			<?php esc_html_e( 'Complete Payment', 'mhm-rentiva' ); ?>
		</a>
	</div>
	<?php endif; ?>

	<p><?php esc_html_e( 'If it is not paid by then, the booking is cancelled and the deposit is not refunded.', 'mhm-rentiva' ); ?></p>
</div>
