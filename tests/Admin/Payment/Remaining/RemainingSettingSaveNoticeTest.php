<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Remaining;

use MHMRentiva\Admin\Settings\Core\SettingsSanitizer;
use WP_UnitTestCase;

/**
 * Saving the booking settings with the remainder collected online tells the
 * administrator, in three lines, what that changes for their own fleet.
 *
 * @covers \MHMRentiva\Admin\Settings\Core\SettingsSanitizer
 */
final class RemainingSettingSaveNoticeTest extends WP_UnitTestCase
{
	/** @var array<string, mixed> */
	private array $stored = array();

	public function set_up(): void
	{
		parent::set_up();
		add_filter('pre_option_mhmrentiva_settings', fn () => $this->stored);
		$GLOBALS['wp_settings_errors'] = array();
	}

	public function tear_down(): void
	{
		$GLOBALS['wp_settings_errors'] = array();
		parent::tear_down();
	}

	/** @return list<array<string, mixed>> */
	private function save(string $policy): array
	{
		$this->stored = SettingsSanitizer::sanitize(
			array(
				'current_active_tab'                          => 'booking',
				'mhmrentiva_booking_remaining_payment_policy' => $policy,
			)
		);

		return array_values(array_filter(get_settings_errors('mhmrentiva_settings'), static fn($e) => 'mhmrentiva_remaining_online_saved' === $e['code']));
	}

	public function test_online_save_shows_the_three_consequences(): void
	{
		$notices = $this->save('online');

		$this->assertSame('online', $this->stored['mhmrentiva_booking_remaining_payment_policy']);
		$this->assertCount(1, $notices);
		$this->assertSame('warning', $notices[0]['type']);
		$lines = explode('<br />', (string) $notices[0]['message']);
		$this->assertCount(3, $lines, (string) $notices[0]['message']);
		$this->assertStringContainsString('cash', $lines[0]);
		$this->assertStringContainsString('payment link', $lines[1]);
		$this->assertStringContainsString('deposit', $lines[2]);
	}

	public function test_pickup_save_shows_nothing(): void
	{
		$this->assertSame(array(), $this->save('pickup'));
	}
}
