<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Template-scope variables are local render context.

/**
 * One-page booking, sections 1 and 2 of the checkout: dates and time, extras.
 * Inside WooCommerce's form.checkout, so the page's own request carries them.
 *
 * The date boxes show the site's date format and are not posted; the hidden
 * fields beside them carry the ISO dates (checkout-one-page.js keeps them).
 *
 * @var string                     $uid          Id prefix.
 * @var int                        $vehicle_id
 * @var string                     $pickup_date  In the site's date format.
 * @var string                     $return_date  In the site's date format.
 * @var string                     $pickup_time  H:i.
 * @var string                     $iso_pickup
 * @var string                     $iso_return
 * @var list<array<string, string>> $time_options
 * @var list<array<string, mixed>> $options      BookingForm::line_fields().
 * @var array<string, string>      $names        Field names (OnePageCheckout).
 * @var string                     $quote        The hidden field with what this page shows, escaped.
 * @var string                     $status       The line under the dates, escaped.
 * @var array{dates: string, extras: list<string>}|null $fixed A rental that can no longer be changed: text, no fields.
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

use MHMRentiva\Admin\Core\Utilities\Templates;

if (! defined('ABSPATH')) {
	exit;
}

$uid     = (string) ( $uid ?? '' );
$names   = (array) ( $names ?? array() );
$fixed   = $fixed ?? null;
$options = (array) ( $options ?? array() );
?>
<div class="rvs-shell rvs-op-fields" data-rvs-one-page data-vehicle-id="<?php echo esc_attr( (string) ( $vehicle_id ?? 0 )); ?>">
	<section class="rvs-op-section" aria-labelledby="<?php echo esc_attr($uid . '-dates-h'); ?>">
		<h3 class="rvs-op-h" id="<?php echo esc_attr($uid . '-dates-h'); ?>"><?php esc_html_e('Dates and time', 'mhm-rentiva'); ?></h3>
		<?php if (is_array($fixed)) : ?>
			<p class="rvs-op-fixed"><?php echo esc_html( (string) $fixed['dates']); ?></p>
		<?php else : ?>
			<input type="hidden" name="<?php echo esc_attr($names['marker']); ?>" value="<?php echo esc_attr( (string) ( $vehicle_id ?? 0 )); ?>">
			<?php
			echo wp_kses( (string) ( $quote ?? '' ), array(
				'input' => array(
					'type'  => true,
					'class' => true,
					'name'  => true,
					'value' => true,
				),
			));
			?>
			<input type="hidden" name="<?php echo esc_attr($names['pickup_date']); ?>" value="<?php echo esc_attr( (string) ( $iso_pickup ?? '' )); ?>" data-rvs-iso-pickup>
			<input type="hidden" name="<?php echo esc_attr($names['dropoff_date']); ?>" value="<?php echo esc_attr( (string) ( $iso_return ?? '' )); ?>" data-rvs-iso-dropoff>
			<?php
			Templates::render('partials/booking/window', array(
				'uid'          => $uid,
				'pickup_date'  => (string) ( $pickup_date ?? '' ),
				'return_date'  => (string) ( $return_date ?? '' ),
				'pickup_time'  => (string) ( $pickup_time ?? '' ),
				'time_options' => (array) ( $time_options ?? array() ),
				'names'        => array(
					'pickup_date'  => '',
					'pickup_time'  => $names['pickup_time'],
					'dropoff_date' => '',
					'dropoff_time' => '',
				),
			));
			?>
		<?php endif; ?>
		<?php // The live region stays; what it says is replaced after each refresh. ?>
		<div role="status" aria-live="polite"><?php echo wp_kses_post( (string) ( $status ?? '' )); ?></div>
	</section>

	<?php if (is_array($fixed) ? array() !== $fixed['extras'] : array() !== $options) : ?>
		<section class="rvs-op-section" aria-labelledby="<?php echo esc_attr($uid . '-addons-h'); ?>">
			<h3 class="rvs-op-h" id="<?php echo esc_attr($uid . '-addons-h'); ?>"><?php esc_html_e('Additional Services', 'mhm-rentiva'); ?></h3>
			<?php if (is_array($fixed)) : ?>
				<p class="rvs-op-fixed"><?php echo esc_html(implode(' · ', $fixed['extras'])); ?></p>
			<?php else : ?>
				<?php
				Templates::render('partials/booking/addon-options', array(
					'uid'     => $uid,
					'options' => $options,
				));
				?>
			<?php endif; ?>
		</section>
	<?php endif; ?>
</div>
