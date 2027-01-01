<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Core;

use MHMRentiva\Admin\Payment\Core\PaymentDeadline;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use MHMRentiva\Admin\Settings\Core\SettingsSanitizer;
use MHMRentiva\Admin\Settings\Groups\BookingSettings;
use WP_UnitTestCase;

/**
 * One payment deadline calculator: a bank transfer gets its own window,
 * which follows the general deadline while it is left empty.
 *
 * @covers \MHMRentiva\Admin\Payment\Core\PaymentDeadline
 */
final class PaymentDeadlineTest extends WP_UnitTestCase
{
	public function tearDown(): void
	{
		delete_option('mhmrentiva_settings');
		remove_all_filters('mhmrentiva_transfer_payment_methods');
		remove_all_filters('mhmrentiva_min_payment_deadline');

		parent::tearDown();
	}

	public function test_defaults_give_thirty_for_card_and_transfer(): void
	{
		delete_option('mhmrentiva_settings');

		$this->assertSame(30, PaymentDeadline::minutes_for('bacs'));
		$this->assertSame(30, PaymentDeadline::minutes_for('stripe'));
	}

	public function test_empty_transfer_follows_general_sixty_and_five(): void
	{
		SettingsCore::set('mhmrentiva_booking_payment_deadline_minutes', 60);
		$this->assertSame(60, PaymentDeadline::minutes_for('bacs'));

		SettingsCore::set('mhmrentiva_booking_payment_deadline_minutes', 5);
		$this->assertSame(5, PaymentDeadline::minutes_for('bacs'));
	}

	public function test_transfer_setting_overrides_for_transfer_only(): void
	{
		SettingsCore::set(PaymentDeadline::TRANSFER_SETTING, '1440');

		$this->assertSame(1440, PaymentDeadline::minutes_for('bacs'));
		$this->assertSame(30, PaymentDeadline::minutes_for('stripe'));
		$this->assertSame(30, PaymentDeadline::minutes_for(''));
	}

	public function test_stored_zero_general_reads_as_five(): void
	{
		SettingsCore::set('mhmrentiva_booking_payment_deadline_minutes', 0);

		$this->assertSame(5, PaymentDeadline::general_minutes());
		$this->assertSame(5, PaymentDeadline::minutes_for('bacs'), 'An empty transfer window follows the floored general one.');
	}

	public function test_transfer_clamped(): void
	{
		SettingsCore::set(PaymentDeadline::TRANSFER_SETTING, '3');
		$this->assertSame(5, PaymentDeadline::transfer_minutes());

		SettingsCore::set(PaymentDeadline::TRANSFER_SETTING, '99999');
		$this->assertSame(10080, PaymentDeadline::transfer_minutes());
	}

	public function test_filter_adds_cheque(): void
	{
		add_filter('mhmrentiva_transfer_payment_methods', static fn(array $m): array => array_merge($m, array( 'cheque' )));
		SettingsCore::set(PaymentDeadline::TRANSFER_SETTING, '600');

		$this->assertTrue(PaymentDeadline::is_transfer('cheque'));
		$this->assertTrue(PaymentDeadline::is_transfer('bacs'));
		$this->assertSame(600, PaymentDeadline::minutes_for('cheque'));
		$this->assertFalse(PaymentDeadline::is_transfer(''));
	}

	public function test_min_deadline_filter_still_applies(): void
	{
		add_filter('mhmrentiva_min_payment_deadline', static fn(): int => 15);
		SettingsCore::set('mhmrentiva_booking_payment_deadline_minutes', 10);

		$this->assertSame(15, PaymentDeadline::general_minutes());
	}

	public function test_for_method_is_gmt_string(): void
	{
		$this->assertSame(gmdate('Y-m-d H:i:s', 1796600000 + 1800), PaymentDeadline::for_method(1796600000, 'bacs'));
	}

	public function test_write_stores_deadline_and_window_together(): void
	{
		SettingsCore::set(PaymentDeadline::TRANSFER_SETTING, '1440');
		$booking_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking' ));

		$written = PaymentDeadline::write($booking_id, 1796600000, 'bacs', 1796600000 + 3 * DAY_IN_SECONDS);

		$this->assertSame(gmdate('Y-m-d H:i:s', 1796600000 + 1440 * 60), $written);
		$this->assertSame($written, get_post_meta($booking_id, '_mhmrentiva_payment_deadline', true));
		$this->assertSame('1440', get_post_meta($booking_id, PaymentDeadline::WINDOW_META, true));
	}

	/**
	 * @dataProvider starts
	 */
	public function test_a_transfer_waits_no_longer_than_the_start(string $method, int $start_in, int $minutes): void
	{
		SettingsCore::set(PaymentDeadline::TRANSFER_SETTING, '1440');
		$base = 1796600000;

		$this->assertSame(
			array(
				'_mhmrentiva_payment_deadline' => gmdate('Y-m-d H:i:s', 0 === $minutes ? $base + $start_in : $base + $minutes * 60),
				PaymentDeadline::WINDOW_META   => (string) ( 0 === $minutes ? (int) ceil($start_in / 60) : $minutes ),
			),
			PaymentDeadline::values($base, $method, $base + $start_in)
		);
	}

	/** @return array<string, array{string, int, int}> Minutes 0: up to the start. */
	public static function starts(): array
	{
		return array(
			'in three days'          => array( 'bacs', 3 * DAY_IN_SECONDS, 1440 ),
			'in exactly a day'       => array( 'bacs', DAY_IN_SECONDS, 1440 ),
			'a second under a day'   => array( 'bacs', DAY_IN_SECONDS - 1, 0 ),
			'in five hours'          => array( 'bacs', 5 * HOUR_IN_SECONDS, 0 ),
			'in ten minutes'         => array( 'bacs', 600, 0 ),
			'an hour ago'            => array( 'bacs', -HOUR_IN_SECONDS, 30 ),
			'a card, in ten minutes' => array( 'stripe', 600, 30 ),
		);
	}

	public function test_a_booking_without_a_start_gets_the_whole_window(): void
	{
		SettingsCore::set(PaymentDeadline::TRANSFER_SETTING, '1440');

		$this->assertSame('1440', PaymentDeadline::values(1796600000, 'bacs', 0)[ PaymentDeadline::WINDOW_META ]);
	}

	public function test_sanitizer_keeps_empty_transfer_and_floors_general(): void
	{
		$out = SettingsSanitizer::sanitize(array(
			'current_active_tab'                          => 'booking',
			'mhmrentiva_booking_payment_deadline_minutes' => '0',
			PaymentDeadline::TRANSFER_SETTING             => '',
		));
		$this->assertSame(5, $out['mhmrentiva_booking_payment_deadline_minutes']);
		$this->assertSame('', $out[ PaymentDeadline::TRANSFER_SETTING ]);

		$out = SettingsSanitizer::sanitize(array(
			'current_active_tab'              => 'booking',
			PaymentDeadline::TRANSFER_SETTING => '2',
		));
		$this->assertSame('5', $out[ PaymentDeadline::TRANSFER_SETTING ]);
	}

	public function test_settings_field_shows_five_for_stored_zero_and_placeholder(): void
	{
		update_option('mhmrentiva_settings', array( 'mhmrentiva_booking_payment_deadline_minutes' => 0 ));

		ob_start();
		BookingSettings::render_payment_deadline_field();
		BookingSettings::render_transfer_deadline_field();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString('value="5"', $html);
		$this->assertStringContainsString('placeholder="Same as the payment deadline (5 min)"', $html);
		$this->assertStringNotContainsString('Set to 0 to disable', $html);
	}
}
