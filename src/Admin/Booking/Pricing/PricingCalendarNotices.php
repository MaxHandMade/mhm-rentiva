<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Pricing;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * The admin notices of the pricing calendar: one that stays while the
 * calendar cannot be read, and the two one-shot ones of the migration.
 *
 * - Missing calendar (spec §6.7): raised by PricingCalendar when the done flag
 *   exists but the option does not, so standard prices apply.
 * - Month boundaries (spec §6.8): raised by PricingCalendarMigration when it
 *   ran under a PHP default timezone other than UTC.
 *
 * Each of these two options holds '1' until a site manager has seen the notice, then
 * 'shown' (not deleted): the raisers write '1' only while the option is
 * absent, so a later rebuild does not bring a shown notice back.
 */
final class PricingCalendarNotices {

	/** The admin page that shows and repairs the calendar. */
	public const PAGE_SLUG = 'mhm-rentiva-pricing-calendar';

	public static function register(): void
	{
		add_action('admin_notices', array( self::class, 'render' ));
	}

	public static function render(): void
	{
		if (! current_user_can('manage_options')) {
			return;
		}

		// Every price needs this read, so its result is what bookings meet. At
		// most one query: a good answer is kept for the request.
		try {
			PricingCalendarStore::read();
		} catch (\Throwable $e) {
			self::unreadable();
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

	private static function unreadable(): void
	{
		printf(
			'<div class="notice notice-error"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html__('The pricing calendar cannot be read, so prices cannot be calculated and bookings are stopped.', 'mhm-rentiva'),
			esc_url(admin_url('admin.php?page=' . self::PAGE_SLUG)),
			esc_html__('Open the pricing calendar', 'mhm-rentiva')
		);
	}

	private static function notice(string $message): void
	{
		echo '<div class="notice notice-warning"><p>' . esc_html($message) . '</p></div>';
	}
}
