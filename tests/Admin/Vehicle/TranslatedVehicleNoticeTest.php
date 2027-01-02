<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Vehicle;

use MHMRentiva\Admin\Vehicle\Hooks\TranslatedVehicleNotice;
use MHMRentiva\Tests\Support\FakeLanguagePlugin;
use WP_UnitTestCase;

/**
 * @covers \MHMRentiva\Admin\Vehicle\Hooks\TranslatedVehicleNotice
 * @covers \MHMRentiva\Admin\Core\Utilities\SiteLanguages::translates
 */
final class TranslatedVehicleNoticeTest extends WP_UnitTestCase
{
	public function set_up(): void
	{
		parent::set_up();
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));
	}

	public function tear_down(): void
	{
		FakeLanguagePlugin::remove();
		set_current_screen('front');
		parent::tear_down();
	}

	private function shown(string $screen): string
	{
		set_current_screen($screen);
		ob_start();
		TranslatedVehicleNotice::render();

		return (string) ob_get_clean();
	}

	public function test_the_owner_is_told_that_copies_can_be_rented_twice(): void
	{
		new FakeLanguagePlugin('tr', array( 'page', 'mhmrentiva_vehicle' ));

		foreach (array( 'edit-mhmrentiva_vehicle', 'edit-mhmrentiva_booking', 'mhm-rentiva_page_mhm-rentiva-dashboard' ) as $screen) {
			$this->assertStringContainsString('rented twice', $this->shown($screen), $screen);
		}
		$this->assertSame('', $this->shown('edit-post'), 'another screen');

		wp_set_current_user(self::factory()->user->create(array( 'role' => 'editor' )));
		$this->assertSame('', $this->shown('edit-mhmrentiva_vehicle'), 'someone who cannot change it');
	}

	public function test_nothing_is_said_when_only_pages_are_translated(): void
	{
		new FakeLanguagePlugin();

		$this->assertSame('', $this->shown('edit-mhmrentiva_vehicle'));
	}

	public function test_nothing_is_said_without_a_language_plugin(): void
	{
		$this->assertSame('', $this->shown('edit-mhmrentiva_vehicle'));
	}
}
