<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\Core;

if (! defined('ABSPATH')) {
	exit;
}

use MHMRentiva\Admin\Settings\Core\SettingsCore;

/**
 * Asks the owner of a site from before the 24-hour bank transfer window whether
 * to take it. Such a site keeps the window it has: a longer one holds vehicles
 * for longer, and that is the owner's to decide.
 *
 * Shown while bank transfer is on and has no window of its own, until the owner
 * answers here or fills in the setting.
 */
final class TransferWindowNotice {

	/** Option: the owner chose to keep the window as it is. */
	public const KEPT_OPTION = 'mhmrentiva_transfer_window_kept';

	private const ACTION = 'mhmrentiva_transfer_window';

	/** Screens the notice prints on. */
	private const SCREENS = array( 'edit-mhmrentiva_booking', 'toplevel_page_mhm-rentiva', 'mhm-rentiva_page_mhm-rentiva-dashboard' );

	public static function register(): void
	{
		add_action('admin_notices', array( self::class, 'render' ));
		add_action('admin_post_' . self::ACTION, array( self::class, 'handle' ));
	}

	public static function applies(): bool
	{
		$own = SettingsCore::get(PaymentDeadline::TRANSFER_SETTING, '');

		return ( null === $own || '' === $own || ! is_numeric($own) )
			&& PaymentDeadline::general_minutes() < PaymentDeadline::TRANSFER_SUGGESTED
			&& '1' !== get_option(self::KEPT_OPTION)
			&& self::takes_transfers();
	}

	private static function takes_transfers(): bool
	{
		$on = array_filter(
			PaymentDeadline::transfer_methods(),
			static function (string $method): bool {
				$gateway = get_option('woocommerce_' . $method . '_settings');

				return is_array($gateway) && 'yes' === ( $gateway['enabled'] ?? '' );
			}
		);

		// The settings row outlives the plugin a gateway came from.
		return array() !== $on && function_exists('WC')
			&& array() !== array_intersect_key(array_flip($on), WC()->payment_gateways()->payment_gateways());
	}

	public static function render(): void
	{
		$screen = function_exists('get_current_screen') ? get_current_screen() : null;
		if (! $screen instanceof \WP_Screen || ! in_array($screen->id, self::SCREENS, true) || ! current_user_can('manage_options') || ! self::applies()) {
			return;
		}

		$minutes = number_format_i18n(PaymentDeadline::general_minutes());
		printf(
			'<div class="notice notice-warning"><p>%1$s %6$s</p><p><a class="button button-primary" href="%2$s">%3$s</a> <a class="button" href="%4$s">%5$s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: %s: number of minutes. */
					__('Customers who pay by bank transfer have %s minutes until you confirm the payment. After that another customer can book the vehicle, so a transfer made in the evening may arrive too late. We suggest 24 hours; the vehicle is then held for that long.', 'mhm-rentiva'),
					$minutes
				)
			),
			esc_url(self::url('day')),
			esc_html__('Give bank transfers 24 hours', 'mhm-rentiva'),
			esc_url(self::url('keep')),
			esc_html(
				sprintf(
					/* translators: %s: number of minutes. */
					__('Keep %s minutes', 'mhm-rentiva'),
					$minutes
				)
			),
			esc_html__('When the pickup comes sooner, the time ends at the pickup.', 'mhm-rentiva')
		);
	}

	private static function url(string $answer): string
	{
		return wp_nonce_url(admin_url('admin-post.php?action=' . self::ACTION . '&answer=' . $answer), self::ACTION);
	}

	public static function handle(): void
	{
		if (! current_user_can('manage_options')) {
			wp_die(esc_html__('You are not allowed to perform this action.', 'mhm-rentiva'));
		}
		check_admin_referer(self::ACTION);

		// Not sanitize_key(): it would turn a garbled answer into one of the two.
		$answer = sanitize_text_field(wp_unslash($_GET['answer'] ?? ''));
		if ('day' === $answer) {
			// An answer to a notice that was open for a while does not overwrite a window filled in since.
			if (self::applies()) {
				SettingsCore::set(PaymentDeadline::TRANSFER_SETTING, (string) PaymentDeadline::TRANSFER_SUGGESTED);
			}
			wp_safe_redirect(admin_url('admin.php?page=mhm-rentiva-settings&tab=booking'));
			exit;
		}

		if ('keep' === $answer) {
			update_option(self::KEPT_OPTION, '1', false);
		}
		$back = wp_get_referer();
		wp_safe_redirect(false !== $back ? $back : admin_url('admin.php?page=mhm-rentiva'));
		exit;
	}
}
