<?php
/**
 * One-page booking: the rental in the summary box. One element, replaced after
 * each refresh. A phone shows the short row, which opens onto the breakdown; a
 * wide screen the booking form's card. The stylesheet hides the other one.
 *
 * @var array<string, mixed> $view OnePageCheckout::box_view().
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

use MHMRentiva\Admin\Booking\Pricing\PriceDisplay;
use MHMRentiva\Admin\Core\Utilities\Templates;

if (! defined('ABSPATH')) {
	exit;
}
$mhmrentiva_op_card  = (array) ( $view['summary'] ?? array() );
$mhmrentiva_op_car   = (array) ( $mhmrentiva_op_card['vehicle'] ?? array() );
$mhmrentiva_op_image = (int) ( $mhmrentiva_op_car['image']['id'] ?? 0 );
$mhmrentiva_op_rows  = (array) ( $mhmrentiva_op_card['breakdown'] ?? array() );
?>
<div class="rvs-op-summary">
	<details class="rvs-op-car">
		<summary class="rvs-op-car__row">
			<?php
			if ($mhmrentiva_op_image > 0) {
				echo wp_get_attachment_image(
					$mhmrentiva_op_image,
					'medium',
					false,
					array(
						'class' => 'rvs-op-car__img',
						'alt'   => '',
					)
				);
			}
			?>
			<span class="rvs-op-car__about">
				<strong><?php echo esc_html( (string) ( $mhmrentiva_op_car['title'] ?? '' )); ?></strong>
				<span class="rvs-op-car__dates"><?php echo esc_html( (string) ( $mhmrentiva_op_card['dates'] ?? '' )); ?></span>
				<span><?php esc_html_e('Total', 'mhm-rentiva'); ?> <?php echo wp_kses( (string) ( $mhmrentiva_op_rows['total']['html'] ?? '' ), PriceDisplay::allowed_html()); ?></span>
			</span>
		</summary>
		<?php
		Templates::render('partials/rvs/breakdown', array(
			'breakdown'   => $mhmrentiva_op_rows,
			'collapsible' => false,
		));
		?>
	</details>
	<?php
	Templates::render('partials/selected-vehicle-summary', array(
		'summary' => $mhmrentiva_op_card,
		'uid'     => (string) $view['uid'],
	));
	?>
</div>
