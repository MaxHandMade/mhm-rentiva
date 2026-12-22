<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Pricing;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * The two one-shot admin notices of the pricing calendar migration.
 *
 * - Missing calendar (spec §6.7): raised by PricingCalendar when the done flag
 *   exists but the option does not, so standard prices apply.
 * - Month boundaries (spec §6.8): raised by PricingCalendarMigration when it
 *   ran under a PHP default timezone other than UTC.
 *
 * Each option holds '1' until a site manager has seen the notice, then
 * 'shown' (not deleted): the raisers write '1' only while the option is
 * absent, so a later rebuild does not bring a shown notice back.
 */
final class PricingCalendarNotices {

	public static function register(): void
	{
		add_action('admin_notices', array( self::class, 'render' ));
	}

	public static function render(): void
	{
		if (! current_user_can('manage_options')) {
			return;
		}

		if ('1' === get_option(PricingCalendar::MISSING_NOTICE)) {
			self::notice(__('The pricing calendar could not be found, so standard prices apply. Open Pricing calendar and save it again.', 'mhm-rentiva'));
			update_option(PricingCalendar::MISSING_NOTICE, 'shown', false);
		}

		if ('1' === get_option(PricingCalendarMigration::TZ_NOTICE)) {
			self::notice(__('Prices at month boundaries were corrected: the old pricing read the month in the server timezone, the pricing calendar uses the booking date itself.', 'mhm-rentiva'));
			update_option(PricingCalendarMigration::TZ_NOTICE, 'shown', false);
		}
	}

	private static function notice(string $message): void
	{
		echo '<div class="notice notice-warning"><p>' . esc_html($message) . '</p></div>';
	}
}
