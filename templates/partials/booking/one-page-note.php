<?php
/**
 * One-page booking: what is left for later, under the button. One element,
 * replaced after each refresh; empty and hidden when nothing is left.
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
$mhmrentiva_op_note = (string) ( $view['note'] ?? '' );
?>
<p class="rvs-op-note"<?php echo '' === $mhmrentiva_op_note ? ' hidden' : ''; ?>><?php echo wp_kses($mhmrentiva_op_note, PriceDisplay::allowed_html()); ?></p>
