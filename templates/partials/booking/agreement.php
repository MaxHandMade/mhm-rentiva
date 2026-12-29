<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Template-scope variables are local render context.

/**
 * The rental agreement: its text, the consent box and the refusal under it. On
 * the booking form and on the one-page checkout.
 *
 * @var string $uid     Id prefix of the form instance; "<uid>-agreement-h" is the heading's id.
 * @var string $html    BookingForm::agreement_view().
 * @var string $version The text's version, posted back with the consent.
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
	exit;
}

$uid = (string) ( $uid ?? '' );
?>
<div class="rvs-agreement__text" tabindex="0" role="region" aria-labelledby="<?php echo esc_attr($uid . '-agreement-h'); ?>">
	<?php echo wp_kses( (string) ( $html ?? '' ), \MHMRentiva\Helpers\AgreementText::TAGS); ?>
</div>
<label class="rvs-agreement__consent">
	<input type="checkbox" name="terms_accepted" value="1" data-rvs-agreement-consent aria-describedby="<?php echo esc_attr($uid . '-agreement-e'); ?>">
	<input type="hidden" name="terms_version" value="<?php echo esc_attr( (string) ( $version ?? '' )); ?>" data-rvs-agreement-version>
	<span><?php esc_html_e('I have read and accept the rental agreement.', 'mhm-rentiva'); ?></span>
</label>
<p class="rvs-agreement__error" id="<?php echo esc_attr($uid . '-agreement-e'); ?>" data-rvs-agreement-error hidden><?php esc_html_e('To complete your booking, accept the rental agreement.', 'mhm-rentiva'); ?></p>
