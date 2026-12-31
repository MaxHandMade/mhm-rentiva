<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Template-scope variables are local render context.

/**
 * The add-on services of a rental: a box for one sold once, a stepper for one
 * sold more than once. On the booking form and on the one-page checkout.
 *
 * @var string                     $uid     Id prefix of the form instance.
 * @var list<array<string, mixed>> $options BookingForm::addon_options(); `quantity` is what is chosen, its `min` when left out.
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

use MHMRentiva\Admin\Booking\Pricing\PriceDisplay;

if (! defined('ABSPATH')) {
	exit;
}

$uid        = (string) ( $uid ?? '' );
$options    = (array) ( $options ?? array() );
$money_html = PriceDisplay::allowed_html();
?>
<div class="rvs-booking__options">
	<?php foreach ($options as $option) : ?>
		<?php
		$option_id   = (int) $option['id'];
		$option_key  = $uid . '-addon-' . $option_id;
		$option_desc = (string) $option['desc'];
		$option_min  = (int) $option['min'];
		$option_max  = (int) $option['max'];
		$option_qty  = (int) ( $option['quantity'] ?? $option_min );
		?>
		<?php if ('qty' === $option['kind'] || 'locked_qty' === $option['kind']) : ?>
			<div class="rvs-option rvs-option--qty<?php echo 'locked_qty' === $option['kind'] ? ' rvs-option--locked' : ''; ?>" data-rvs-addon="<?php echo esc_attr( (string) $option_id); ?>">
				<span class="rvs-option__body" id="<?php echo esc_attr($option_key); ?>">
					<span class="rvs-option__title"><?php echo esc_html( (string) $option['title']); ?></span>
					<?php if ('' !== $option_desc) : ?>
						<span class="rvs-option__desc"><?php echo esc_html($option_desc); ?></span>
					<?php endif; ?>
				</span>
				<span class="rvs-option__price"><?php echo wp_kses( (string) $option['price_html'], $money_html); ?><?php echo esc_html( (string) ( $option['unit'] ?? '' )); ?></span>
				<div class="rvs-stepper" role="group" aria-labelledby="<?php echo esc_attr($option_key); ?>" data-rvs-stepper="<?php echo esc_attr( (string) $option_id); ?>" data-min="<?php echo esc_attr( (string) $option_min); ?>" data-max="<?php echo esc_attr( (string) $option_max); ?>">
					<button type="button" data-rvs-step="-1" aria-label="<?php esc_attr_e('Decrease', 'mhm-rentiva'); ?>"<?php echo $option_qty <= $option_min ? ' disabled' : ''; ?>>&minus;</button>
					<output aria-live="polite"><?php echo esc_html( (string) $option_qty); ?></output>
					<button type="button" data-rvs-step="1" aria-label="<?php esc_attr_e('Increase', 'mhm-rentiva'); ?>"<?php echo $option_qty >= $option_max ? ' disabled' : ''; ?>>+</button>
					<input type="hidden" name="addons[]" value="<?php echo esc_attr( (string) $option_id); ?>"<?php echo 0 === $option_qty ? ' disabled' : ''; ?>>
					<input type="hidden" name="addon_qty[<?php echo esc_attr( (string) $option_id); ?>]" value="<?php echo esc_attr( (string) $option_qty); ?>"<?php echo 0 === $option_qty ? ' disabled' : ''; ?>>
				</div>
			</div>
		<?php else : ?>
			<?php $option_locked = 'locked' === $option['kind']; ?>
			<label class="rvs-option<?php echo $option_locked ? ' rvs-option--locked' : ''; ?>" data-rvs-addon="<?php echo esc_attr( (string) $option_id); ?>">
				<?php if ($option_locked) : ?>
					<?php // A disabled box is not submitted: the hidden field below carries the id. ?>
					<input type="checkbox" value="<?php echo esc_attr( (string) $option_id); ?>" checked disabled>
				<?php else : ?>
					<input type="checkbox" name="addons[]" value="<?php echo esc_attr( (string) $option_id); ?>"<?php checked($option_qty > 0); ?>>
				<?php endif; ?>
				<span class="rvs-option__body">
					<span class="rvs-option__title"><?php echo esc_html( (string) $option['title']); ?></span>
					<?php if ('' !== $option_desc) : ?>
						<span class="rvs-option__desc"><?php echo esc_html($option_desc); ?></span>
					<?php endif; ?>
				</span>
				<span class="rvs-option__price"><?php echo wp_kses( (string) $option['price_html'], $money_html); ?><?php echo esc_html( (string) ( $option['unit'] ?? '' )); ?></span>
				<?php if ($option_locked) : ?>
					<input type="hidden" name="addons[]" value="<?php echo esc_attr( (string) $option_id); ?>">
				<?php endif; ?>
			</label>
		<?php endif; ?>
	<?php endforeach; ?>
</div>
