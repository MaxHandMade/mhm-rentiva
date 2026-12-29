<?php
/**
 * One-page booking, the last section of the checkout: the rental agreement,
 * above WooCommerce's order button.
 *
 * @var string                                               $uid       Id prefix.
 * @var array{enabled: bool, html: string, version: string} $agreement BookingForm::agreement_view().
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

use MHMRentiva\Admin\Core\Utilities\Templates;

if (! defined('ABSPATH')) {
	exit;
}
?>
<section class="rvs-shell rvs-agreement rvs-op-section rvs-op-agreement" data-rvs-agreement aria-labelledby="<?php echo esc_attr($uid . '-agreement-h'); ?>">
	<h3 class="rvs-op-h" id="<?php echo esc_attr($uid . '-agreement-h'); ?>"><?php esc_html_e('Rental agreement', 'mhm-rentiva'); ?></h3>
	<?php
	Templates::render('partials/booking/agreement', array(
		'uid'     => $uid,
		'html'    => $agreement['html'],
		'version' => $agreement['version'],
	));
	?>
</section>
