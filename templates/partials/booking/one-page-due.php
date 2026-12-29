<?php
/**
 * One-page booking: the amount this order charges now. One element, replaced
 * after each refresh. `data-plain`: it is the rental's own charge and the
 * breakdown above already names it.
 *
 * @var array<string, mixed> $view OnePageCheckout::box_view().
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

use MHMRentiva\Admin\Booking\Pricing\PriceDisplay;

if (! defined('ABSPATH')) {
	exit;
}
?>
<div class="rvs-op-due" data-plain="<?php echo ! empty($view['plain']) ? '1' : '0'; ?>">
	<span><?php esc_html_e('Due now', 'mhm-rentiva'); ?></span>
	<strong><?php echo wp_kses( (string) $view['due'], PriceDisplay::allowed_html()); ?></strong>
</div>
