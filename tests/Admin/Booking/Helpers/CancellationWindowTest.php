<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Helpers;

use MHMRentiva\Admin\Booking\Helpers\CancellationWindow;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use WP_UnitTestCase;

/**
 * One function answers "when does free cancellation end", for every caller.
 *
 * @covers \MHMRentiva\Admin\Booking\Helpers\CancellationWindow
 */
final class CancellationWindowTest extends WP_UnitTestCase
{
	public function setUp(): void
	{
		parent::setUp();
		update_option('timezone_string', 'Europe/Istanbul');
		$this->set_hours(24);
	}

	public function tearDown(): void
	{
		update_option('timezone_string', '');
		parent::tearDown();
	}

	private function set_hours(int $hours): void
	{
		$settings = (array) get_option(SettingsCore::OPTION_NAME, array());
		$settings['mhmrentiva_booking_cancellation_deadline_hours'] = $hours;
		update_option(SettingsCore::OPTION_NAME, $settings);
	}

	private function booking(string $date, string $time, array $extra = array()): int
	{
		$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($id, '_mhmrentiva_pickup_date', $date);
		update_post_meta($id, '_mhmrentiva_start_time', $time);
		foreach ($extra as $key => $value) {
			update_post_meta($id, $key, $value);
		}
		return $id;
	}

	public function test_same_deadline_as_before_on_a_normal_day(): void
	{
		$id     = $this->booking('2030-06-15', '10:00');
		$pickup = new \DateTime('2030-06-15 10:00', new \DateTimeZone('Europe/Istanbul'));
		$moment = CancellationWindow::for_booking($id);

		$this->assertSame($pickup->getTimestamp(), $moment['pickup']);
		$this->assertSame($pickup->getTimestamp() - 24 * 3600, $moment['deadline']);
		$this->assertSame(24, $moment['hours']);
	}

	public function test_dst_day_matches_todays_behaviour(): void
	{
		update_option('timezone_string', 'Europe/Berlin');
		// Clocks go forward on 2030-03-31; pickup is the morning after.
		$id     = $this->booking('2030-03-31', '10:00');
		$pickup = new \DateTime('2030-03-31 10:00', wp_timezone());
		$expect = clone $pickup;
		$expect->modify('-24 hours');

		$moment = CancellationWindow::for_booking($id);
		$this->assertSame($expect->getTimestamp(), $moment['deadline']);
		$this->assertSame($pickup->getTimestamp(), $moment['pickup']);
	}

	public function test_hours_zero_deadline_equals_pickup(): void
	{
		$id     = $this->booking('2030-06-15', '10:00');
		$moment = CancellationWindow::moment($id, 0);

		$this->assertSame($moment['pickup'], $moment['deadline']);
		$this->assertSame(0, $moment['hours']);
	}

	public function test_online_booking_uses_frozen_hours_after_setting_change(): void
	{
		$id = $this->booking('2030-06-15', '10:00', array(
			'_mhmrentiva_remaining_policy'       => 'online',
			'_mhmrentiva_remaining_window_hours' => 48,
		));
		$this->set_hours(12);

		$moment = CancellationWindow::for_booking($id);
		$this->assertSame(48, $moment['hours']);
		$this->assertSame($moment['pickup'] - 48 * 3600, $moment['deadline']);
	}

	public function test_online_booking_without_frozen_hours_uses_live_setting(): void
	{
		$id = $this->booking('2030-06-15', '10:00', array( '_mhmrentiva_remaining_policy' => 'online' ));
		$this->set_hours(12);

		$this->assertSame(12, CancellationWindow::for_booking($id)['hours']);
	}

	public function test_pickup_booking_uses_live_setting(): void
	{
		$id = $this->booking('2030-06-15', '10:00', array(
			'_mhmrentiva_remaining_policy'       => 'pickup',
			'_mhmrentiva_remaining_window_hours' => 48,
		));
		$this->set_hours(12);

		$this->assertSame(12, CancellationWindow::for_booking($id)['hours']);
	}

	public function test_from_start_matches_moment(): void
	{
		$id     = $this->booking('2030-06-15', '14:30');
		$moment = CancellationWindow::moment($id, 36);

		$this->assertSame($moment['deadline'], CancellationWindow::from_start($moment['pickup'], 36));
	}

	public function test_missing_pickup_date_is_an_error(): void
	{
		$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking' ));
		$this->assertWPError(CancellationWindow::for_booking($id));
	}
}
