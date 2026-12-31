<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Template-scope variables are local render context.

/**
 * Booking form (front-end standard).
 *
 * Root `.rvs-booking`; the outer `.rvs-shell` comes from AbstractShortcode.
 * Heading, journey steps (step 1 of 3), then two columns: the form and the
 * summary `aside`. On a phone the aside is a bottom band -- total, deposit and
 * the submit button, the full summary behind a toggle.
 *
 * booking-form.js binds to the data-rvs-* hooks below, from each instance's
 * root, so two forms on one page never touch each other. Every id carries the
 * instance prefix ($uid, wp_unique_id()).
 *
 * The data comes ready from BookingForm::prepare_template_data().
 */

if (! defined('ABSPATH')) {
	exit;
}

use MHMRentiva\Admin\Core\Utilities\Templates;
use MHMRentiva\Frontend\RenderContext;

$atts             = $atts ?? array();
$vehicles         = $vehicles ?? array();
$selected_vehicle = $selected_vehicle ?? null;
$time_options     = $time_options ?? array();

if (isset($validation_error) && ! empty($validation_error)) {
	echo '<div class="rvs-booking rvs-booking--error"><p class="rvs-error" role="alert">' . esc_html($validation_error) . '</p></div>';
	return;
}

$uid                   = (string) ( $uid ?? wp_unique_id('rvs-bf-') );
$show_vehicle_selector = $show_vehicle_selector ?? true;
$show_time_select      = $show_time_select ?? true;
$enable_deposit        = $enable_deposit ?? true;
$agreement             = $agreement ?? array(
	'enabled' => false,
	'html'    => '',
	'version' => '',
);
$default_days          = (int) ( $default_days ?? 0 );
$heading               = (string) ( $heading ?? '' );
$heading_tag           = ! empty($is_booking_page) ? 'h1' : 'h2';
$section_tag           = ! empty($is_booking_page) ? 'h2' : 'h3';
$steps                 = (array) ( $steps ?? array() );
$summary               = (array) ( $summary ?? array() );
$addon_options         = (array) ( $addon_options ?? array() );
$class                 = (string) ( $atts['class'] ?? '' );
$redirect_url          = (string) ( $atts['redirect_url'] ?? '' );
$prefill_pickup_time   = (string) ( $prefill_pickup_time ?? '' );
$dates_refusal         = (string) ( $dates_refusal ?? '' );
$user_data             = (array) ( $user_data ?? array() );

$make_booking_text = (string) \MHMRentiva\Admin\Settings\Core\SettingsCore::get('mhmrentiva_text_make_booking', '');
$make_booking_text = '' !== $make_booking_text ? $make_booking_text : __('Make Booking', 'mhm-rentiva');
$one_page          = ! empty($one_page);
if ($one_page) {
	$make_booking_text = __('Continue', 'mhm-rentiva');
}
$is_preview = RenderContext::current()->is_preview();
?>
<div class="rvs-booking<?php echo '' !== $class ? ' ' . esc_attr($class) : ''; ?>" data-rvs-booking-form data-rvs-deposit="<?php echo $enable_deposit ? '1' : '0'; ?>" data-testid="booking-form-wrapper" data-redirect-url="<?php echo esc_url($redirect_url); ?>"<?php echo $default_days > 0 ? ' data-default-days="' . esc_attr( (string) $default_days) . '"' : ''; ?><?php echo ! empty($selected_vehicle['id']) ? ' data-vehicle-id="' . esc_attr( (string) $selected_vehicle['id']) . '"' : ''; ?>>
	<div class="rvs-booking__head">
		<<?php echo tag_escape($heading_tag); ?> class="rvs-booking__title" id="<?php echo esc_attr($uid . '-title'); ?>"><?php echo esc_html($heading); ?></<?php echo tag_escape($heading_tag); ?>>
		<?php Templates::render('partials/rvs/steps', array( 'items' => $steps )); ?>
	</div>
	<noscript><p class="rvs-notice rvs-notice--alert"><?php esc_html_e('Online booking needs JavaScript. Turn it on in your browser and reload the page, or contact us to book.', 'mhm-rentiva'); ?></p></noscript>

	<?php
	// No inline handlers: the late wp_kses() strips every on* attribute, and the
	// only submit path is booking-form.js (it prevents the native submit).
	?>
	<form class="rvs-booking__form" id="<?php echo esc_attr($uid . '-form'); ?>" method="post" aria-labelledby="<?php echo esc_attr($uid . '-title'); ?>">
		<div class="rvs-booking__layout">
			<div class="rvs-booking__main">
				<?php if (! empty($vehicle_refused)) : ?>
					<div class="rvs-booking__availability" data-rvs-vehicle-refusal data-state="error" role="status"><p class="rvs-booking__status-text"><?php esc_html_e('This vehicle is not available for rental. Please select another vehicle.', 'mhm-rentiva'); ?></p></div>
				<?php endif; ?>
				<?php if ($show_vehicle_selector && empty($selected_vehicle)) : ?>
					<section class="rvs-booking__section" aria-labelledby="<?php echo esc_attr($uid . '-vehicle-h'); ?>">
						<<?php echo tag_escape($section_tag); ?> class="rvs-booking__section-title" id="<?php echo esc_attr($uid . '-vehicle-h'); ?>"><?php esc_html_e('Vehicle Selection', 'mhm-rentiva'); ?></<?php echo tag_escape($section_tag); ?>>
						<div class="rvs-field">
							<label for="<?php echo esc_attr($uid . '-vehicle'); ?>"><?php esc_html_e('Select Vehicle', 'mhm-rentiva'); ?></label>
							<select name="vehicle_id" id="<?php echo esc_attr($uid . '-vehicle'); ?>" class="rvs-input" data-rvs-vehicle-select required>
								<option value=""><?php esc_html_e('Select vehicle...', 'mhm-rentiva'); ?></option>
								<?php foreach ($vehicles as $vehicle) : ?>
									<option value="<?php echo esc_attr( (string) $vehicle['id']); ?>"
										data-price="<?php echo esc_attr( (string) $vehicle['price_per_day']); ?>"
										data-permalink="<?php echo esc_url( (string) ( $vehicle['permalink'] ?? '' )); ?>"
										data-category="<?php echo esc_attr( (string) ( $vehicle['category_name'] ?? '' )); ?>"
										data-image="<?php echo esc_url( (string) ( $vehicle['featured_image'] ?? '' )); ?>"
										data-features="<?php echo esc_attr( (string) wp_json_encode(array_values( (array) ( $vehicle['features'] ?? array() )))); ?>"
										data-rating="<?php echo esc_attr(number_format_i18n( (float) ( $vehicle['rating']['average'] ?? 0 ), 1)); ?>"
										data-rating-count="<?php echo esc_attr( (string) intval($vehicle['rating']['count'] ?? 0)); ?>"><?php echo esc_html( (string) $vehicle['title']); ?> (<?php echo esc_html(\MHMRentiva\Admin\Core\CurrencyHelper::format_price( (float) $vehicle['price_per_day'], 0)); ?><?php esc_html_e('/day', 'mhm-rentiva'); ?>)</option>
								<?php endforeach; ?>
							</select>
						</div>
					</section>
				<?php elseif (! empty($selected_vehicle['id'])) : ?>
					<input type="hidden" name="vehicle_id" value="<?php echo esc_attr( (string) $selected_vehicle['id']); ?>">
				<?php endif; ?>

				<section class="rvs-booking__section" aria-labelledby="<?php echo esc_attr($uid . '-dates-h'); ?>">
					<<?php echo tag_escape($section_tag); ?> class="rvs-booking__section-title" id="<?php echo esc_attr($uid . '-dates-h'); ?>"><?php esc_html_e('Date & Time Selection', 'mhm-rentiva'); ?></<?php echo tag_escape($section_tag); ?>>
					<?php
					Templates::render('partials/booking/window', array(
						'uid'              => $uid,
						'pickup_date'      => (string) ( $atts['start_date'] ?? '' ),
						'return_date'      => (string) ( $atts['end_date'] ?? '' ),
						'pickup_time'      => $prefill_pickup_time,
						'time_options'     => $time_options,
						'show_time_select' => $show_time_select,
					));
					?>
					<?php // Why the dates of the link were not taken over; the script clears it with the first date picked. ?>
					<?php if ('' !== $dates_refusal) : ?>
						<div class="rvs-booking__availability" data-rvs-availability role="status" aria-live="polite" data-state="error"><p class="rvs-booking__status-text"><?php echo esc_html($dates_refusal); ?></p></div>
					<?php else : ?>
						<div class="rvs-booking__availability" data-rvs-availability role="status" aria-live="polite" hidden></div>
					<?php endif; ?>
				</section>

				<?php // One-page booking: the extras and the agreement are on the checkout; what every rental carries is priced here already. ?>
				<?php if ($one_page) : ?>
					<input type="hidden" name="one_page" value="1">
					<?php foreach ( (array) ( $required_addons ?? array() ) as $required_addon) : ?>
						<input type="hidden" name="addons[]" value="<?php echo esc_attr( (string) $required_addon); ?>">
					<?php endforeach; ?>
				<?php endif; ?>

				<?php if (array() !== $addon_options) : ?>
					<section class="rvs-booking__section" aria-labelledby="<?php echo esc_attr($uid . '-addons-h'); ?>">
						<<?php echo tag_escape($section_tag); ?> class="rvs-booking__section-title" id="<?php echo esc_attr($uid . '-addons-h'); ?>"><?php esc_html_e('Additional Services', 'mhm-rentiva'); ?></<?php echo tag_escape($section_tag); ?>>
						<?php
						Templates::render('partials/booking/addon-options', array(
							'uid'     => $uid,
							'options' => $addon_options,
						));
						?>
					</section>
				<?php endif; ?>

				<?php if (! empty($agreement['enabled'])) : ?>
					<section class="rvs-booking__section rvs-agreement" data-rvs-agreement aria-labelledby="<?php echo esc_attr($uid . '-agreement-h'); ?>">
						<<?php echo tag_escape($section_tag); ?> class="rvs-booking__section-title" id="<?php echo esc_attr($uid . '-agreement-h'); ?>"><?php esc_html_e('Rental agreement', 'mhm-rentiva'); ?></<?php echo tag_escape($section_tag); ?>>
						<?php
						Templates::render('partials/booking/agreement', array(
							'uid'     => $uid,
							'html'    => (string) $agreement['html'],
							'version' => (string) $agreement['version'],
						));
						?>
					</section>
				<?php endif; ?>

				<div class="rvs-booking__messages" data-rvs-messages role="alert" hidden></div>
			</div>

			<aside class="rvs-booking__aside" aria-label="<?php esc_attr_e('Booking summary', 'mhm-rentiva'); ?>">
				<?php
				Templates::render('partials/selected-vehicle-summary', array(
					'summary' => $summary,
					'uid'     => $uid,
				));
				?>
				<div class="rvs-booking__bar">
					<button type="button" class="rvs-booking__toggle" data-rvs-summary-toggle aria-expanded="false" aria-controls="<?php echo esc_attr($uid . '-summary'); ?>">
						<span class="rvs-booking__bar-total">
							<strong data-rvs-total>-</strong>
							<span class="rvs-booking__bar-note"><?php esc_html_e('total', 'mhm-rentiva'); ?><span data-rvs-bar-deposit hidden></span></span>
						</span>
						<span class="rvs-sr-only" data-rvs-summary-toggle-label><?php esc_html_e('Show summary', 'mhm-rentiva'); ?></span>
					</button>
					<?php
					// Logged-in visitors: their name and contact ride along for the
					// cart; WooCommerce collects them from guests at checkout.
					if (! empty($user_data['is_logged_in'])) :
						$first_name = (string) ( $user_data['first_name'] ?? '' );
						$last_name  = (string) ( $user_data['last_name'] ?? '' );
						$user_name  = (string) ( $user_data['user_name'] ?? '' );
						if ('' === $first_name && '' !== $user_name) {
							$name_parts = explode(' ', $user_name);
							$first_name = (string) array_shift($name_parts);
							$last_name  = implode(' ', $name_parts);
						}
						?>
						<input type="hidden" name="customer_first_name" value="<?php echo esc_attr($first_name); ?>">
						<input type="hidden" name="customer_last_name" value="<?php echo esc_attr($last_name); ?>">
						<input type="hidden" name="customer_email" value="<?php echo esc_attr( (string) ( $user_data['user_email'] ?? '' )); ?>">
						<input type="hidden" name="customer_phone" value="<?php echo esc_attr( (string) ( $user_data['user_phone'] ?? '' )); ?>">
					<?php endif; ?>
					<?php // The payment type is chosen at the WooCommerce checkout (step 2). ?>
					<input type="hidden" name="payment_type" value="deposit">
					<input type="hidden" name="redirect_url" value="<?php echo esc_url($redirect_url); ?>">
					<button type="button" class="rvs-btn rvs-btn--primary rvs-btn--lg rvs-booking__submit" data-rvs-submit data-testid="booking-submit-btn"<?php echo $is_preview ? ' disabled' : ''; ?>><?php echo esc_html($make_booking_text); ?></button>
				</div>
			</aside>
		</div>
	</form>
</div>
