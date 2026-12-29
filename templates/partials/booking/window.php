<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Template-scope variables are local render context.

/**
 * The rental window: pickup and return date, pickup time and the return time
 * that follows it. On the booking form and on the one-page checkout;
 * booking-form.js finds the fields by their data-rvs-* hooks.
 *
 * @var string                                     $uid              Id prefix of the form instance.
 * @var string                                     $pickup_date      In the site's date format.
 * @var string                                     $return_date      In the site's date format.
 * @var string                                     $pickup_time      H:i.
 * @var list<array{value: string, label: string}>  $time_options
 * @var bool                                       $show_time_select False: 12:00 both ways, not shown.
 * @var array<string, string>                      $names            The fields' names where they are not the form's own; '' for a field that is not posted.
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
	exit;
}

$uid              = (string) ( $uid ?? '' );
$pickup_date      = (string) ( $pickup_date ?? '' );
$return_date      = (string) ( $return_date ?? '' );
$pickup_time      = (string) ( $pickup_time ?? '' );
$time_options     = (array) ( $time_options ?? array() );
$show_time_select = (bool) ( $show_time_select ?? true );
$names            = (array) ( $names ?? array() ) + array(
	'pickup_date'  => 'pickup_date',
	'pickup_time'  => 'pickup_time',
	'dropoff_date' => 'dropoff_date',
	'dropoff_time' => 'dropoff_time',
);
?>
<div class="rvs-booking__window">
	<div class="rvs-field">
		<label for="<?php echo esc_attr($uid . '-pickup-date'); ?>"><?php esc_html_e('Pickup Date', 'mhm-rentiva'); ?></label>
		<input type="text" id="<?php echo esc_attr($uid . '-pickup-date'); ?>"<?php echo '' !== $names['pickup_date'] ? ' name="' . esc_attr($names['pickup_date']) . '"' : ''; ?> class="rvs-input rvs-booking__date" data-rvs-pickup-date data-testid="booking-pickup-date" placeholder="<?php esc_attr_e('Select date', 'mhm-rentiva'); ?>" value="<?php echo esc_attr($pickup_date); ?>" autocomplete="off" readonly required>
	</div>
	<?php if ($show_time_select) : ?>
		<div class="rvs-field">
			<label for="<?php echo esc_attr($uid . '-pickup-time'); ?>"><?php esc_html_e('Pickup Time', 'mhm-rentiva'); ?></label>
			<select id="<?php echo esc_attr($uid . '-pickup-time'); ?>"<?php echo '' !== $names['pickup_time'] ? ' name="' . esc_attr($names['pickup_time']) . '"' : ''; ?> class="rvs-input" data-rvs-pickup-time required>
				<option value=""><?php esc_html_e('Time', 'mhm-rentiva'); ?></option>
				<?php foreach ($time_options as $option) : ?>
					<option value="<?php echo esc_attr( (string) $option['value']); ?>"<?php selected( (string) $option['value'], $pickup_time); ?>><?php echo esc_html( (string) $option['label']); ?></option>
				<?php endforeach; ?>
			</select>
		</div>
	<?php else : ?>
		<input type="hidden"<?php echo '' !== $names['pickup_time'] ? ' name="' . esc_attr($names['pickup_time']) . '"' : ''; ?> value="12:00" data-rvs-pickup-time>
	<?php endif; ?>
	<div class="rvs-field">
		<label for="<?php echo esc_attr($uid . '-dropoff-date'); ?>"><?php esc_html_e('Return Date', 'mhm-rentiva'); ?></label>
		<input type="text" id="<?php echo esc_attr($uid . '-dropoff-date'); ?>"<?php echo '' !== $names['dropoff_date'] ? ' name="' . esc_attr($names['dropoff_date']) . '"' : ''; ?> class="rvs-input rvs-booking__date" data-rvs-dropoff-date placeholder="<?php esc_attr_e('Select date', 'mhm-rentiva'); ?>" value="<?php echo esc_attr($return_date); ?>" autocomplete="off" readonly required>
	</div>
	<?php if ($show_time_select) : ?>
		<div class="rvs-field">
			<label for="<?php echo esc_attr($uid . '-dropoff-time'); ?>"><?php esc_html_e('Return Time', 'mhm-rentiva'); ?></label>
			<?php // Shows the return time the server applies (= pickup time); the hidden copy is what is posted. ?>
			<select id="<?php echo esc_attr($uid . '-dropoff-time'); ?>" class="rvs-input rvs-booking__time--locked" data-rvs-dropoff-time-display aria-describedby="<?php echo esc_attr($uid . '-time-hint'); ?>" disabled>
				<option value=""><?php esc_html_e('Time', 'mhm-rentiva'); ?></option>
				<?php foreach ($time_options as $option) : ?>
					<option value="<?php echo esc_attr( (string) $option['value']); ?>"<?php selected( (string) $option['value'], $pickup_time); ?>><?php echo esc_html( (string) $option['label']); ?></option>
				<?php endforeach; ?>
			</select>
			<input type="hidden"<?php echo '' !== $names['dropoff_time'] ? ' name="' . esc_attr($names['dropoff_time']) . '"' : ''; ?> value="<?php echo esc_attr($pickup_time); ?>" data-rvs-dropoff-time>
		</div>
	<?php else : ?>
		<input type="hidden"<?php echo '' !== $names['dropoff_time'] ? ' name="' . esc_attr($names['dropoff_time']) . '"' : ''; ?> value="12:00" data-rvs-dropoff-time>
	<?php endif; ?>
</div>
<p class="rvs-help" id="<?php echo esc_attr($uid . '-time-hint'); ?>"><?php esc_html_e('Return time is automatically set to match pickup time.', 'mhm-rentiva'); ?></p>
