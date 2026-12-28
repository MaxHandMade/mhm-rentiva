<?php
/**
 * "We have received your request": the page after a rental request was sent.
 *
 * One vehicle is one list of facts; several get a card each and a total.
 *
 * @var array<string, mixed> $received RequestPages::received().
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
	exit;
}

$mhmrentiva_rr         = (array) ( $received ?? array() );
$mhmrentiva_rr_several = count( (array) $mhmrentiva_rr['vehicles']) > 1;
?>
<h2 class="rvs-journey__headline"><?php esc_html_e('We have received your request', 'mhm-rentiva'); ?></h2>
<p class="rvs-received__intro">
	<?php
	echo esc_html($mhmrentiva_rr['sentences'][0]) . ' ';
	if ('' !== $mhmrentiva_rr['deadline']) {
		/* translators: %s: date and time. */
		echo wp_kses(sprintf(esc_html__('You will have our answer by %s.', 'mhm-rentiva'), '<strong>' . esc_html($mhmrentiva_rr['deadline']) . '</strong>'), array( 'strong' => array() )) . ' ';
	}
	echo esc_html($mhmrentiva_rr['sentences'][1]);
	?>
</p>
<div class="rvs-received__cards<?php echo $mhmrentiva_rr_several ? ' rvs-received__cards--several' : ''; ?>">
	<?php foreach ($mhmrentiva_rr['vehicles'] as $mhmrentiva_rr_vehicle) : ?>
		<section class="rvs-received__card">
			<?php if ('' !== $mhmrentiva_rr_vehicle['title']) : ?>
				<h3 class="rvs-received__vehicle"><?php echo esc_html($mhmrentiva_rr_vehicle['title']); ?></h3>
			<?php endif; ?>
			<dl class="rvs-received__facts">
				<?php foreach ($mhmrentiva_rr_vehicle['rows'] as $mhmrentiva_rr_row) : ?>
					<div>
						<dt><?php echo esc_html($mhmrentiva_rr_row['label']); ?></dt>
						<dd><?php echo esc_html($mhmrentiva_rr_row['value']); ?></dd>
					</div>
				<?php endforeach; ?>
			</dl>
		</section>
	<?php endforeach; ?>
</div>
<?php if ($mhmrentiva_rr_several) : ?>
	<div class="rvs-received__total">
		<span><?php echo esc_html($mhmrentiva_rr['total_label']); ?></span>
		<strong><?php echo esc_html($mhmrentiva_rr['total']); ?></strong>
	</div>
<?php endif; ?>
<p class="rvs-received__note"><?php echo esc_html($mhmrentiva_rr['note']); ?></p>
<?php if ('' !== $mhmrentiva_rr['link']) : ?>
	<a class="rvs-btn rvs-btn--primary rvs-received__link" href="<?php echo esc_url($mhmrentiva_rr['link']); ?>"><?php esc_html_e('See my bookings', 'mhm-rentiva'); ?></a>
<?php endif; ?>
