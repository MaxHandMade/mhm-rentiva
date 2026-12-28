<?php
/**
 * The vehicles of a rental request on the checkout, under each other, with one
 * total.
 *
 * The outer element is also the order-review fragment WooCommerce replaces
 * after update_checkout (CheckoutJourney::order_review_fragments()), so it is
 * one element with nothing around it.
 *
 * @var list<array<string, mixed>>                              $vehicles    title, image_id, dates, breakdown, remove_url ('' for none).
 * @var string                                                  $total_label The total's name.
 * @var array{html: string, suffix: string}                     $total       PriceDisplay::for_cart().
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

use MHMRentiva\Admin\Booking\Pricing\PriceDisplay;

if (! defined('ABSPATH')) {
	exit;
}

$mhmrentiva_rs_html = PriceDisplay::allowed_html();
?>
<div class="rvs-journey__summary rvs-journey__summary--request">
	<?php foreach ( (array) ( $vehicles ?? array() ) as $mhmrentiva_rs_vehicle) : ?>
		<div class="rvs-journey__item">
			<div class="rvs-journey__vehicle">
				<?php if ( (int) $mhmrentiva_rs_vehicle['image_id'] > 0) : ?>
					<div class="rvs-journey__media">
						<?php
						echo wp_get_attachment_image(
							(int) $mhmrentiva_rs_vehicle['image_id'],
							'medium',
							false,
							array(
								'class' => 'rvs-journey__img',
								'alt'   => '',
							)
						);
						?>
					</div>
				<?php endif; ?>
				<div class="rvs-journey__about">
					<h3 class="rvs-journey__vehicle-title"><?php echo esc_html( (string) $mhmrentiva_rs_vehicle['title']); ?></h3>
					<?php if ('' !== (string) $mhmrentiva_rs_vehicle['dates']) : ?>
						<p class="rvs-journey__dates"><?php echo esc_html( (string) $mhmrentiva_rs_vehicle['dates']); ?></p>
					<?php endif; ?>
				</div>
				<?php if ('' !== (string) $mhmrentiva_rs_vehicle['remove_url']) : ?>
					<?php /* translators: %s: the vehicle's name. */ ?>
					<a class="rvs-journey__remove" href="<?php echo esc_url( (string) $mhmrentiva_rs_vehicle['remove_url']); ?>" aria-label="<?php echo esc_attr(sprintf(__('Remove %s from the request', 'mhm-rentiva'), (string) $mhmrentiva_rs_vehicle['title'])); ?>"><?php echo esc_html_x('Remove', 'take this vehicle out of the rental request', 'mhm-rentiva'); ?></a>
				<?php endif; ?>
			</div>
			<dl class="rvs-breakdown__rows">
				<?php foreach ( (array) $mhmrentiva_rs_vehicle['breakdown']['rows'] as $mhmrentiva_rs_row) : ?>
					<div class="rvs-breakdown__row rvs-breakdown__row--<?php echo esc_attr( (string) $mhmrentiva_rs_row['kind']); ?>">
						<dt><?php echo esc_html( (string) $mhmrentiva_rs_row['label']); ?></dt>
						<dd><?php echo wp_kses( (string) $mhmrentiva_rs_row['html'], $mhmrentiva_rs_html); ?></dd>
					</div>
				<?php endforeach; ?>
			</dl>
		</div>
	<?php endforeach; ?>
	<div class="rvs-breakdown__total">
		<span class="rvs-breakdown__total-label"><?php echo esc_html( (string) ( $total_label ?? '' )); ?></span>
		<span class="rvs-breakdown__total-value">
			<span class="rvs-breakdown__amount"><?php echo wp_kses( (string) $total['html'], $mhmrentiva_rs_html); ?></span>
			<?php if ('' !== trim( (string) $total['suffix'])) : ?>
				<span class="rvs-breakdown__suffix"><?php echo wp_kses( (string) $total['suffix'], $mhmrentiva_rs_html); ?></span>
			<?php endif; ?>
		</span>
	</div>
</div>
