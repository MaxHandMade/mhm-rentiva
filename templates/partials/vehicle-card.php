<?php

declare(strict_types=1);
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Template-scope variables are local render context.

/**
 * Vehicle Card Partial Template
 *
 * @var array  $vehicle  Standardized vehicle data.
 * @var string $layout   'grid' or 'list'.
 * @var array  $atts     Shortcode/Block attributes.
 */

use MHMRentiva\Frontend\RenderContext;
use MHMRentiva\Helpers\Icons;

if (! defined('ABSPATH')) {
    exit;
}

// Logic Layer (SSOT)
require 'vehicle-card-base.php';

// Context-Specific Defaults
$layout     = $layout ?? 'grid';
$card_class = 'mhm-vehicle-card mhm-card--' . esc_attr($layout);
$is_grid    = ( $layout === 'grid' );
$btn_class  = 'mhm-btn-booking';

if ($is_grid) {
    $show_description = false;
}

if (! $is_available) {
    $btn_class .= ' is-disabled';
}
?>

<div class="<?php echo esc_attr($card_class); ?>" data-id="<?php echo esc_attr($vehicle_id); ?>" data-testid="vehicle-card">
    <?php if ($show_image) : ?>
        <div class="mhm-card-image">
            <a href="<?php echo esc_url($permalink); ?>" class="mhm-card-link" aria-hidden="true" tabindex="-1">
                <?php if ($image_url) : ?>
                    <?php
                    // Use 'large' (1024w) as the srcset base so retina and wide
                    // cards (search results ~440px, grid ~350px) can pick a
                    // sharp variant. The old sizes attribute claimed 220px which
                    // forced every browser to the 300w thumbnail → visibly blurry.
                    $srcset = $image_id ? wp_get_attachment_image_srcset($image_id, 'large') : '';
                    $sizes  = $image_id ? '(max-width: 782px) 100vw, 500px' : '';
                    ?>
                    <img src="<?php echo esc_url($image_url); ?>"
                        alt="<?php echo esc_attr($image_alt); ?>"
                        loading="lazy"
                        <?php
                        if ($srcset) :
							?>
                            srcset="<?php echo esc_attr($srcset); ?>" sizes="<?php echo esc_attr($sizes); ?>"<?php endif; ?>>
                <?php else : ?>
                    <div class="mhm-placeholder-image">
                        <div class="mhm-card-image-placeholder">
                            <?php
                            Icons::render('car', [
                                'class'  => 'mhm-placeholder-svg',
                                'width'  => '48',
                                'height' => '48',
                                'style'  => 'opacity: 0.3;',
                            ]);
                            ?>
                        </div>
                    <?php endif; ?>
            </a>

            <div class="mhm-card-actions-overlay">
                <?php if ($show_fav) : ?>
                    <button class="mhm-card-favorite mhm-vehicle-favorite-btn <?php echo esc_attr($is_favorite ? 'is-active' : ''); ?>"
                        data-vehicle-id="<?php echo esc_attr($vehicle_id); ?>"
                        <?php RenderContext::the_nonce_attr_line('mhmrentiva_toggle_favorite'); ?>
                        data-testid="vehicle-favorite-btn"
                        title="<?php echo $is_favorite ? esc_attr__('Remove from Favorites', 'mhm-rentiva') : esc_attr__('Add to Favorites', 'mhm-rentiva'); ?>"
                        aria-label="<?php echo $is_favorite ? esc_attr__('Remove from Favorites', 'mhm-rentiva') : esc_attr__('Add to Favorites', 'mhm-rentiva'); ?>"
                        aria-pressed="<?php echo $is_favorite ? 'true' : 'false'; ?>"<?php echo RenderContext::current()->is_preview() ? ' disabled' : ''; ?>>
                        <?php
						// Icons::get() writes an inline style="width:..;height:.."
						// on every SVG and defaults it to 20px. The heart's CSS
						// beat that default with !important (at 18px) and the
						// compare icon's CSS did not, so the two badges rendered
						// at different sizes inside identical 32px circles. Both
						// call sites now state the design's 16px here, where the
						// markup is, and win on inline specificity without
						// another !important. Icons::get()'s own 20px default is
						// left alone -- 100+ call sites depend on it.
						Icons::render(
							'heart',
							[
								'class'  => 'mhm-heart-icon',
								'width'  => '16px',
								'height' => '16px',
							]
						);
						?>
                        <span class="text-label sr-only"><?php echo $is_favorite ? esc_html__('Remove from Favorites', 'mhm-rentiva') : esc_html__('Add to Favorites', 'mhm-rentiva'); ?></span>
                    </button>
                <?php endif; ?>

                <?php if ($show_compare) : ?>
                    <button class="mhm-card-compare mhm-vehicle-compare-btn <?php echo esc_attr($is_in_compare ? 'is-active active' : ''); ?>"
                        data-vehicle-id="<?php echo esc_attr($vehicle_id); ?>"
                        <?php RenderContext::the_nonce_attr_line('mhmrentiva_toggle_compare'); ?>
                        data-testid="vehicle-compare-btn"
                        title="<?php echo $is_in_compare ? esc_attr__('Remove Compare', 'mhm-rentiva') : esc_attr__('Compare', 'mhm-rentiva'); ?>"
                        aria-label="<?php echo $is_in_compare ? esc_attr__('Remove Compare', 'mhm-rentiva') : esc_attr__('Compare', 'mhm-rentiva'); ?>"
                        aria-pressed="<?php echo $is_in_compare ? 'true' : 'false'; ?>"<?php echo RenderContext::current()->is_preview() ? ' disabled' : ''; ?>>
                        <?php
                        Icons::render(
                            'compare',
                            [
                                'class'  => 'mhm-compare-icon',
                                'width'  => '16px',
                                'height' => '16px',
                            ]
                        );
                        ?>
                        <span class="text-label sr-only"><?php echo $is_in_compare ? esc_html__('Remove Compare', 'mhm-rentiva') : esc_html__('Compare', 'mhm-rentiva'); ?></span>
                    </button>
                <?php endif; ?>

            </div>
        </div>
    <?php endif; ?>

    <div class="mhm-card-content">

        <div class="mhm-content-main">
            <div class="mhm-card-meta-top">
                <?php if ($show_category && $category_name) : ?>
                    <div class="mhm-card-category" data-testid="mhm-category">
                        <?php echo esc_html($category_name); ?>
                    </div>
                <?php endif; ?>

                <?php if ($show_brand && $brand_name) : ?>
                    <div class="mhm-card-brand" data-testid="mhm-brand">
                        <?php echo esc_html($brand_name); ?>
                    </div>
                <?php endif; ?>

                <?php if ($show_availability_status && $status_text !== '') : ?>
                    <span class="mhm-card-availability <?php echo esc_attr($is_available ? 'is-available' : 'is-unavailable'); ?>" data-testid="mhm-availability">
                        <?php echo esc_html($status_text); ?>
                    </span>
                <?php endif; ?>
            </div>

            <div class="mhm-card-title-row">
                <h3 class="mhm-card-title">
                    <?php if ($show_title) : ?>
                        <a href="<?php echo esc_url($permalink); ?>"><?php echo esc_html($vehicle_title); ?></a>
                    <?php endif; ?>
                </h3>
                <?php
                // Compact rating beside the title ("★ 4,5"), as designed.
                // A vehicle nobody has rated shows nothing:
                // five empty stars and "(0)" read as a bad score.
                if ($show_rating && ! empty($vehicle['rating']['count'])) :
                    $rating_average = (float) ( $vehicle['rating']['average'] ?? 0 );
                    ?>
                    <div class="mhm-card-rating" data-testid="mhm-rating" title="
                    <?php
                    /* translators: %s: average vehicle rating. */
                    echo esc_attr(sprintf(esc_html__('Rated %s out of 5', 'mhm-rentiva'), number_format_i18n($rating_average, 1)));
                    ?>
                    ">
                        <span class="mhm-rating-star" aria-hidden="true">&#9733;</span>
                        <span class="mhm-rating-average"><?php echo esc_html(number_format_i18n($rating_average, 1)); ?></span>
                        <?php if ($show_rating_count) : ?>
                            <span class="mhm-rating-count">(<?php echo esc_html(number_format_i18n($rating_count)); ?>)</span>
                        <?php endif; ?>
                        <?php if (! empty($vehicle['rating']['confidence_label'])) : ?>
                            <span class="mhm-rating-confidence mhm-confidence--<?php echo esc_attr($vehicle['rating']['confidence_key']); ?>"
                                title="<?php echo esc_attr($vehicle['rating']['confidence_tooltip'] ?? ''); ?>">
                                <?php echo esc_html($vehicle['rating']['confidence_label']); ?>
                            </span>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>

            <?php
            /**
             * The "who provides this car" line under the title. Lite has no dealer
             * data and prints nothing; an add-on fills it. Same contract as the
             * vehicle details page's mhmrentiva_vehicle_details_dealer_line, except
             * the value is markup (a name with a link or a badge), run through
             * wp_kses_post() here, so the callback escapes what it puts in.
             *
             * @param string $line       Already-escaped markup; empty draws nothing.
             * @param int    $vehicle_id The vehicle.
             */
            $dealer_line = (string) apply_filters('mhmrentiva_vehicle_card_dealer_line', '', (int) $vehicle_id);
            if ('' !== $dealer_line) :
                ?>
                <div class="mhm-card-dealer" data-testid="vehicle-card-dealer"><?php echo wp_kses_post($dealer_line); ?></div>
            <?php endif; ?>

            <?php if ($show_description && ! empty($excerpt)) : ?>
                <div class="mhm-card-description">
                    <?php echo esc_html($excerpt); ?>
                </div>
            <?php endif; ?>

            <?php if ($show_location && $location_name !== '') : ?>
                <div class="mhm-card-location" data-testid="mhm-vehicle-location">
                    <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"></path><circle cx="12" cy="10" r="3"></circle></svg>
                    <span><?php echo esc_html($location_name); ?></span>
                </div>
            <?php endif; ?>
            <?php
            // Vehicle details (seats, transmission, fuel …) read as a compact
            // spec line — the at-a-glance row directly under the title.
            if ($show_specs && ! empty($spec_items)) :
                ?>
                <div class="mhm-card-specs" data-testid="mhm-vehicle-specs">
                    <?php
                    $spec_limit = 4;
                    $spec_count = 0;
                    foreach ($spec_items as $spec) :
                        if ($spec_count >= $spec_limit) {
                            break;
                        }
                        $spec_label = (string) ( $spec['text'] ?? $spec['value'] ?? '' );
                        if ($spec_label === '') {
                            continue;
                        }
                        $spec_svg = isset($spec['svg']) ? (string) $spec['svg'] : '';
                        if ($spec_svg !== '') {
                            $replaced_spec_svg = preg_replace('/<svg\b/', '<svg aria-hidden="true" focusable="false"', $spec_svg, 1);
                            $spec_svg          = $replaced_spec_svg ? $replaced_spec_svg : $spec_svg;
                        }
                        ?>
                        <span class="mhm-spec-item">
                            <?php
                            if ($spec_svg !== '') {
                                echo wp_kses($spec_svg, $allowed_svg);
                            }
                            ?>
                            <?php echo esc_html($spec_label); ?>
                        </span>
                        <?php
                        ++$spec_count;
                    endforeach;
                    ?>
                </div>
            <?php endif; ?>

            <?php
            // Features / equipment / taxonomy terms read as chips. Off by
            // default so the card leads with price and specs; switch on per
            // instance with show_features="1".
            ?>
            <?php if ($show_features && ! empty($chip_items)) : ?>
                <div class="mhm-card-features">
                    <?php
                    $limit = 6;
                    $count = 0;
                    foreach ($chip_items as $feature) :
                        if ($count >= $limit) {
                            break;
                        }
                        $feature_label = (string) ( $feature['text'] ?? $feature['value'] ?? '' );
                        $feature_svg   = isset($feature['svg']) ? (string) $feature['svg'] : '';
                        if ($feature_svg !== '') {
                            $replaced_svg = preg_replace('/<svg\b/', '<svg aria-hidden="true" focusable="false"', $feature_svg, 1);
                            $feature_svg  = $replaced_svg ? $replaced_svg : $feature_svg;
                        }
						?>
                        <span class="mhm-feature-chip" title="<?php echo esc_attr($feature_label); ?>" aria-label="<?php echo esc_attr($feature_label); ?>">
                            <?php
                            if ($feature_svg !== '') {
                                echo wp_kses($feature_svg, $allowed_svg);
                            }
                            ?>
                            <?php echo esc_html($feature_label); ?>
                        </span>
						<?php
                        ++$count;
                    endforeach;
                    ?>
                </div>
            <?php endif; ?>
        </div>

        <div class="mhm-card-footer">
            <?php if ($show_price) : ?>
                <div class="mhm-card-price" data-testid="mhm-price">
                    <span class="mhm-price-amount"><?php echo esc_html($price_fmt); ?></span>
                    <span class="mhm-price-period"><?php esc_html_e('/day', 'mhm-rentiva'); ?></span>
                </div>
            <?php endif; ?>

            <?php if ($show_booking) : ?>
                <a href="<?php echo esc_url($btn_url); ?>" class="<?php echo esc_attr($btn_class); ?>" data-testid="vehicle-book-btn">
                    <?php echo esc_html($booking_text); ?>
                </a>
            <?php endif; ?>
        </div>

    </div>
</div>
