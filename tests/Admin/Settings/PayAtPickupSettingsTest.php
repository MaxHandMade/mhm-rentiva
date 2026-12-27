<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Settings;

use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use MHMRentiva\Admin\Settings\Core\SettingsSanitizer;
use WP_UnitTestCase;

/**
 * Entering and leaving "pay at pickup" on the Payment tab: vendor vehicles keep
 * the deposit type the site had, and the site gets its own values back.
 *
 * @covers \MHMRentiva\Admin\Settings\Core\SettingsSanitizer
 */
final class PayAtPickupSettingsTest extends WP_UnitTestCase
{
	private const TYPE  = 'mhmrentiva_rental_deposit_type';
	private const RATE  = 'mhmrentiva_rental_deposit_rate';
	private const BASE  = 'mhmrentiva_rental_deposit_type_base';
	private const HOURS = 'mhmrentiva_booking_approval_hours';

	public function setUp(): void
	{
		parent::setUp();
		PayAtPickup::release_for_tests(true);
	}

	public function tearDown(): void
	{
		PayAtPickup::release_for_tests(null);
		delete_option('mhmrentiva_settings');
		parent::tearDown();
	}

	/** The row as it stands, past the sanitizer. */
	private function stored(string $type, string $base = 'percentage', int $rate = 35, int $hours = 48): void
	{
		$row = array_merge(SettingsCore::get_defaults(), array( self::TYPE => $type, self::BASE => $base, self::RATE => $rate, self::HOURS => $hours ));
		remove_all_filters('sanitize_option_mhmrentiva_settings');
		update_option('mhmrentiva_settings', $row);
		add_filter('sanitize_option_mhmrentiva_settings', array( SettingsSanitizer::class, 'sanitize' ));
	}

	/** @param array<string, mixed> $fields */
	private function save_tab(array $fields, string $tab = 'payment'): void
	{
		update_option('mhmrentiva_settings', array( 'current_active_tab' => $tab ) + $fields);
	}

	/** @return array{0: mixed, 1: mixed, 2: int, 3: int} */
	private function four(): array
	{
		$row = (array) get_option('mhmrentiva_settings', array());

		return array( $row[ self::TYPE ], $row[ self::BASE ], (int) $row[ self::RATE ], (int) $row[ self::HOURS ] );
	}

	public function test_the_defaults_are_the_type_of_today_and_a_day_to_answer(): void
	{
		$defaults = SettingsCore::get_defaults();
		$this->assertSame('percentage', $defaults[ self::BASE ] ?? null);
		$this->assertSame(24, $defaults[ self::HOURS ] ?? null);
	}

	public function test_the_value_is_refused_while_the_switch_is_off(): void
	{
		PayAtPickup::release_for_tests(null);
		$this->stored('full_payment', 'percentage', 10, 24);

		$this->save_tab(array( self::TYPE => PayAtPickup::VALUE, self::RATE => '35' ));
		$this->assertSame('percentage', $this->four()[0]);

		$this->stored('full_payment', 'percentage', 10, 24);
		update_option('mhmrentiva_settings', array( self::TYPE => PayAtPickup::VALUE ) + (array) get_option('mhmrentiva_settings'));
		$this->assertSame('full_payment', $this->four()[0], 'A write from code: the site keeps what it charges today.');

		$this->stored('full_payment', 'percentage', 10, 24);
		update_option('mhmrentiva_settings', array( self::TYPE => PayAtPickup::VALUE, self::BASE => 'percentage' ) + (array) get_option('mhmrentiva_settings'));
		$this->assertSame('full_payment', $this->four()[0], 'Its own stored row, sent back.');

		$this->stored('percentage', 'percentage', 10, 24);
		update_option('mhmrentiva_settings', array( self::TYPE => PayAtPickup::VALUE, self::BASE => 'full_payment' ) + (array) get_option('mhmrentiva_settings'));
		$this->assertSame('full_payment', $this->four()[0], 'Settings brought from a site in the mode: what that site had before it.');
	}

	public function test_switch_off_saves_as_before(): void
	{
		PayAtPickup::release_for_tests(null);
		$this->stored('full_payment', 'percentage', 35, 48);

		$this->save_tab(array( 'mhmrentiva_classic_cart' => '1' ));
		$this->assertSame(array( 'percentage', 'percentage', 10, 48 ), $this->four(), '6.8.0: a form without the two fields writes their defaults.');

		$this->stored('full_payment', 'percentage', 35, 48);
		update_option('mhmrentiva_settings', array( self::TYPE => 'full_payment', self::RATE => '50' ));
		$this->assertSame('50', get_option('mhmrentiva_settings')[ self::RATE ], '6.8.0: a write from code is only cleaned as text.');
	}

	public function test_entering_the_mode_remembers_the_type_it_left(): void
	{
		foreach (array( 'full_payment' => 'percentage', 'percentage' => 'full_payment' ) as $left => $older) {
			$this->stored($left, $older);
			$this->save_tab(array( self::TYPE => PayAtPickup::VALUE, self::RATE => '35', self::HOURS => '48' ));
			$this->assertSame(array( PayAtPickup::VALUE, $left, 35, 48 ), $this->four());
		}
	}

	public function test_saving_again_inside_the_mode_keeps_the_remembered_type(): void
	{
		$this->stored(PayAtPickup::VALUE, 'full_payment');
		$this->save_tab(array( self::TYPE => PayAtPickup::VALUE, self::HOURS => '12' ));
		$this->assertSame(array( PayAtPickup::VALUE, 'full_payment', 35, 12 ), $this->four(), 'A rate the form does not send stays.');
	}

	public function test_a_posted_base_is_ignored_on_the_form(): void
	{
		$this->stored(PayAtPickup::VALUE, 'full_payment');
		$this->save_tab(array( self::TYPE => PayAtPickup::VALUE, self::BASE => 'percentage' ));
		$this->assertSame('full_payment', $this->four()[1]);
	}

	public function test_a_save_without_the_type_field_changes_none_of_the_four_values(): void
	{
		$this->stored(PayAtPickup::VALUE, 'full_payment');
		$this->save_tab(array( 'mhmrentiva_classic_cart' => '1', self::RATE => '90', self::HOURS => '3' ));
		$this->assertSame(array( PayAtPickup::VALUE, 'full_payment', 35, 48 ), $this->four());
		$this->assertSame('1', get_option('mhmrentiva_settings')['mhmrentiva_classic_cart']);
	}

	public function test_other_tabs_and_a_whole_array_write_keep_the_four_values(): void
	{
		$this->stored(PayAtPickup::VALUE, 'full_payment');
		$this->save_tab(array( 'mhmrentiva_currency' => 'EUR' ), 'general');
		$this->assertSame(array( PayAtPickup::VALUE, 'full_payment', 35, 48 ), $this->four());

		$row                         = (array) get_option('mhmrentiva_settings');
		$row['mhmrentiva_dark_mode'] = 'dark';
		update_option('mhmrentiva_settings', $row);
		$this->assertSame(array( PayAtPickup::VALUE, 'full_payment', 35, 48 ), $this->four());
		$this->assertSame('dark', get_option('mhmrentiva_settings')['mhmrentiva_dark_mode']);
	}

	/** update_option() on a row that does not exist hands the sanitized value to add_option(), which sanitizes it again. */
	public function test_a_first_save_that_runs_the_sanitizer_twice_gives_the_same_row(): void
	{
		$this->stored('percentage');
		delete_option('mhmrentiva_settings');
		$runs = 0;
		add_filter('sanitize_option_mhmrentiva_settings', static function ($value) use (&$runs) {
			++$runs;
			return $value;
		}, 20);

		$this->save_tab(array( self::TYPE => PayAtPickup::VALUE, self::RATE => '35', self::HOURS => '48' ));

		$this->assertSame(2, $runs, 'Sanity: WordPress ran it twice.');
		$this->assertSame(array( PayAtPickup::VALUE, 'percentage', 35, 48 ), $this->four());
	}

	public function test_an_imported_array_brings_its_own_base(): void
	{
		$this->stored('percentage', 'percentage', 10, 24);
		update_option('mhmrentiva_settings', array( self::TYPE => PayAtPickup::VALUE, self::BASE => 'full_payment', self::RATE => 40, self::HOURS => 9999 ) + (array) get_option('mhmrentiva_settings'));
		$this->assertSame(array( PayAtPickup::VALUE, 'full_payment', 40, 720 ), $this->four());
	}

	public function test_a_base_that_is_no_deposit_type_is_not_taken(): void
	{
		$this->stored(PayAtPickup::VALUE, 'full_payment');
		update_option('mhmrentiva_settings', array( self::BASE => PayAtPickup::VALUE ) + (array) get_option('mhmrentiva_settings'));
		$this->assertSame('full_payment', $this->four()[1]);
	}

	public function test_hours_are_clamped_to_1_and_720_and_default_to_24(): void
	{
		foreach (array( '0' => 1, '-5' => 1, '9999' => 720, '36' => 36, 'x' => 24 ) as $posted => $kept) {
			$this->stored('percentage', 'percentage', 10, 24);
			$this->save_tab(array( self::TYPE => PayAtPickup::VALUE, self::HOURS => (string) $posted ));
			$this->assertSame($kept, get_option('mhmrentiva_settings')[ self::HOURS ], (string) $posted);
		}
	}

	public function test_leaving_the_mode_brings_the_rate_back(): void
	{
		$this->stored('percentage', 'percentage', 35);
		$this->save_tab(array( self::TYPE => PayAtPickup::VALUE ));
		$this->save_tab(array( self::TYPE => 'percentage' ));
		$this->assertSame(array( 'percentage', 'percentage', 35, 48 ), $this->four());
	}

	public function test_an_unknown_type_is_still_a_percentage(): void
	{
		$this->stored(PayAtPickup::VALUE, 'full_payment');
		$this->save_tab(array( self::TYPE => 'fixed' ));
		$this->assertSame('percentage', $this->four()[0]);
	}
}
