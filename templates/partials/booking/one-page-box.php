<?php
/**
 * One-page booking: the summary box beside the checkout's sections. On a phone
 * its parts part: the vehicle first, the amount and the button last.
 *
 * @var array<string, mixed> $view OnePageCheckout::box_view().
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

use MHMRentiva\Admin\Core\Utilities\Templates;

if (! defined('ABSPATH')) {
	exit;
}
?>
<aside class="rvs-shell rvs-op-box" aria-label="<?php esc_attr_e('Booking summary', 'mhm-rentiva'); ?>">
	<?php Templates::render('partials/booking/one-page-summary', array( 'view' => $view )); ?>
	<div class="rvs-op-bar">
		<?php Templates::render('partials/booking/one-page-due', array( 'view' => $view )); ?>
		<?php // Stands for WooCommerce's own button (checkout-one-page.js); without the script that one is there. ?>
		<button type="button" class="rvs-btn rvs-btn--primary rvs-btn--lg rvs-op-submit" data-rvs-op-submit hidden></button>
		<?php Templates::render('partials/booking/one-page-note', array( 'view' => $view )); ?>
	</div>
</aside>
