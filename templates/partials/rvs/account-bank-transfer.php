<?php
/**
 * In the payment box of a booking whose bank transfer has not arrived: the
 * amount, the reference to write, the shop's accounts and the last moment.
 *
 * @var array{reference: string, to_send: array{label: string, html: string}|null, send_by: string, accounts: list<array{name: string, rows: list<array{label: string, value: string}>}>} $transfer BankTransfer::awaited().
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

use MHMRentiva\Admin\Booking\Pricing\PriceDisplay;

if (! defined('ABSPATH')) {
	exit;
}

$mhmrentiva_abt = (array) ( $transfer ?? array() );
$mhmrentiva_by  = (string) ( $mhmrentiva_abt['send_by'] ?? '' );
?>
<div class="rvs-account-transfer">
	<div class="rvs-account-transfer__group">
		<h3 class="rvs-account-transfer__title"><?php esc_html_e('Bank Transfer', 'mhm-rentiva'); ?></h3>
		<dl class="rvs-account-transfer__rows">
			<?php if (! empty($mhmrentiva_abt['to_send'])) : ?>
				<div>
					<dt><?php echo esc_html( (string) $mhmrentiva_abt['to_send']['label']); ?></dt>
					<dd><strong><?php echo wp_kses( (string) $mhmrentiva_abt['to_send']['html'], PriceDisplay::allowed_html()); ?></strong></dd>
				</div>
			<?php endif; ?>
			<div>
				<dt><?php esc_html_e('Reference', 'mhm-rentiva'); ?></dt>
				<dd><strong><?php echo esc_html( (string) ( $mhmrentiva_abt['reference'] ?? '' )); ?></strong></dd>
			</div>
			<?php if ('' !== $mhmrentiva_by) : ?>
				<div>
					<dt><?php esc_html_e('Send by', 'mhm-rentiva'); ?></dt>
					<dd><strong><?php echo esc_html($mhmrentiva_by); ?></strong></dd>
				</div>
			<?php endif; ?>
		</dl>
		<?php if ('' !== $mhmrentiva_by) : ?>
			<p class="rvs-help"><?php esc_html_e('If the payment is not approved by then, the booking is cancelled automatically.', 'mhm-rentiva'); ?></p>
		<?php endif; ?>
	</div>
	<?php foreach ( (array) ( $mhmrentiva_abt['accounts'] ?? array() ) as $mhmrentiva_account) : ?>
		<div class="rvs-account-transfer__group">
			<?php if ('' !== (string) $mhmrentiva_account['name']) : ?>
				<p class="rvs-account-transfer__name"><?php echo esc_html( (string) $mhmrentiva_account['name']); ?></p>
			<?php endif; ?>
			<dl class="rvs-account-transfer__rows">
				<?php foreach ( (array) $mhmrentiva_account['rows'] as $mhmrentiva_row) : ?>
					<div>
						<dt><?php echo esc_html( (string) $mhmrentiva_row['label']); ?></dt>
						<dd><?php echo esc_html( (string) $mhmrentiva_row['value']); ?></dd>
					</div>
				<?php endforeach; ?>
			</dl>
		</div>
	<?php endforeach; ?>
</div>
