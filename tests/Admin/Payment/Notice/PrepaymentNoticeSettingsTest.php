<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Notice;

use MHMRentiva\Admin\Payment\Notice\PrepaymentNotice;
use MHMRentiva\Admin\Settings\Core\SettingsSanitizer;
use MHMRentiva\Admin\Settings\Groups\BookingSettings;
use WP_UnitTestCase;

/**
 * The three settings of the prepayment notice on the Booking tab: off, text
 * mode and the built-in sentence by default.
 *
 * @covers \MHMRentiva\Admin\Settings\Groups\BookingSettings
 * @covers \MHMRentiva\Admin\Settings\Core\SettingsSanitizer
 */
final class PrepaymentNoticeSettingsTest extends WP_UnitTestCase
{
	public function tearDown(): void
	{
		delete_option('mhmrentiva_settings');
		unset($GLOBALS['wp_settings_fields'], $GLOBALS['wp_settings_sections']);
		parent::tearDown();
	}

	public function test_defaults_are_off_text_mode_and_the_built_in_sentence(): void
	{
		$defaults = BookingSettings::get_default_settings();

		$this->assertSame('0', $defaults['mhmrentiva_prepayment_notice_enabled']);
		$this->assertSame('text', $defaults['mhmrentiva_prepayment_notice_mode']);
		$this->assertSame('', $defaults['mhmrentiva_prepayment_notice_text']);
		$this->assertFalse(PrepaymentNotice::enabled());
		$this->assertSame('text', PrepaymentNotice::mode());
		$this->assertSame(PrepaymentNotice::default_text(), PrepaymentNotice::template());
	}

	public function test_the_booking_tab_save_keeps_the_three_settings(): void
	{
		$out = SettingsSanitizer::sanitize(array(
			'current_active_tab'                   => 'booking',
			'mhmrentiva_prepayment_notice_enabled' => '1',
			'mhmrentiva_prepayment_notice_mode'    => 'checkbox',
			'mhmrentiva_prepayment_notice_text'    => 'Prepay <b>{prepayment_amount}</b> today.',
		));

		$this->assertSame('1', $out['mhmrentiva_prepayment_notice_enabled']);
		$this->assertSame('checkbox', $out['mhmrentiva_prepayment_notice_mode']);
		$this->assertSame('Prepay {prepayment_amount} today.', $out['mhmrentiva_prepayment_notice_text']);

		$bad = SettingsSanitizer::sanitize(array(
			'current_active_tab'                => 'booking',
			'mhmrentiva_prepayment_notice_mode' => 'popup',
		));
		$this->assertSame('0', $bad['mhmrentiva_prepayment_notice_enabled']);
		$this->assertSame('text', $bad['mhmrentiva_prepayment_notice_mode']);
		$this->assertSame('', $bad['mhmrentiva_prepayment_notice_text']);
	}

	public function test_a_text_without_the_amount_placeholder_is_kept_as_written(): void
	{
		$out = SettingsSanitizer::sanitize(array(
			'current_active_tab'                => 'booking',
			'mhmrentiva_prepayment_notice_text' => 'A prepayment is taken when you confirm.',
		));

		$this->assertSame('A prepayment is taken when you confirm.', $out['mhmrentiva_prepayment_notice_text']);
	}

	public function test_the_booking_tab_renders_the_three_fields(): void
	{
		set_current_screen('dashboard');
		BookingSettings::register();

		ob_start();
		BookingSettings::render_settings_section();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString('name="mhmrentiva_settings[mhmrentiva_prepayment_notice_enabled]"', $html);
		$this->assertStringContainsString('name="mhmrentiva_settings[mhmrentiva_prepayment_notice_mode]"', $html);
		$this->assertStringContainsString('name="mhmrentiva_settings[mhmrentiva_prepayment_notice_text]"', $html);
		$this->assertStringContainsString('{prepayment_amount}', $html, 'The description names the placeholder.');
	}
}
