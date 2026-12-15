<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Settings;

use MHMRentiva\Admin\Addons\AddonManager;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use MHMRentiva\Admin\Settings\Core\SettingsSanitizer;
use MHMRentiva\Admin\Settings\Groups\AddonSettings;
use WP_UnitTestCase;

/**
 * "Require Confirmation" (Settings > Additional Services) was saved and never read:
 * neither of its two readers had a caller, so ticking it changed nothing while the
 * screen promised manual confirmation. The setting is gone (product decision
 * 2026-12-15); the other two add-on settings stay.
 */
final class AddonRequireConfirmationRemovedTest extends WP_UnitTestCase
{
	private const KEY = 'mhmrentiva_addon_require_confirmation';

	public function test_the_setting_has_no_default_and_no_field(): void
	{
		$this->assertArrayNotHasKey(self::KEY, AddonSettings::get_default_settings());
		$this->assertArrayHasKey('mhmrentiva_addon_show_prices_in_calendar', AddonSettings::get_default_settings());

		global $wp_settings_fields;
		$wp_settings_fields = array();
		AddonSettings::register();

		$fields = $wp_settings_fields[ SettingsCore::PAGE ][ AddonSettings::SECTION_ID ] ?? array();
		$this->assertArrayHasKey('mhmrentiva_addon_show_prices_in_calendar', $fields, 'The section still registers its other fields.');
		$this->assertArrayNotHasKey(self::KEY, $fields);
	}

	public function test_a_posted_value_is_not_saved(): void
	{
		delete_option('mhmrentiva_settings');

		$out = SettingsSanitizer::sanitize(
			array(
				'current_active_tab'                       => 'addons',
				self::KEY                                  => '1',
				'mhmrentiva_addon_show_prices_in_calendar' => '1',
			)
		);

		$this->assertArrayNotHasKey(self::KEY, $out);
		$this->assertSame('1', $out['mhmrentiva_addon_show_prices_in_calendar']);
	}

	public function test_the_readers_are_gone(): void
	{
		$this->assertFalse(method_exists(AddonSettings::class, 'require_confirmation'));
		$this->assertFalse(method_exists(AddonManager::class, 'require_confirmation_for_addons'));
	}
}
