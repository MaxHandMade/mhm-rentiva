<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Settings;

use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use MHMRentiva\Admin\Settings\Core\SettingsSanitizer;
use WP_UnitTestCase;

/**
 * "Pay in the vehicle" on the Transfer tab: vendor transfers keep the type the
 * site had, and the site gets its own values back.
 *
 * @covers \MHMRentiva\Admin\Settings\Core\SettingsSanitizer
 */
final class TransferPaySettingsTest extends WP_UnitTestCase
{
	private const TYPE = PayAtPickup::TRANSFER_TYPE_OPTION_KEY;
	private const BASE = PayAtPickup::TRANSFER_BASE_OPTION_KEY;
	private const RATE = 'mhmrentiva_transfer_deposit_rate';

	public function setUp(): void
	{
		parent::setUp();
		add_filter('mhmrentiva_settings_tabs', static fn (array $tabs): array => $tabs + array( 'transfer' => array( 'label' => 'Transfer' ) ));
	}

	public function tearDown(): void
	{
		delete_option('mhmrentiva_settings');
		parent::tearDown();
	}

	/** The row as it stands, past the sanitizer. */
	private function stored(string $type, ?string $base = null, int $rate = 35): void
	{
		$row = array_merge(SettingsCore::get_defaults(), array( self::TYPE => $type, self::RATE => $rate ), null === $base ? array() : array( self::BASE => $base ));
		remove_all_filters('sanitize_option_mhmrentiva_settings');
		update_option('mhmrentiva_settings', $row);
		add_filter('sanitize_option_mhmrentiva_settings', array( SettingsSanitizer::class, 'sanitize' ));
	}

	/** @param array<string, mixed> $fields */
	private function save(array $fields, string $tab = 'transfer'): void
	{
		update_option('mhmrentiva_settings', array( 'current_active_tab' => $tab ) + $fields);
	}

	/** @return array{0: mixed, 1: mixed, 2: int} */
	private function three(): array
	{
		$row = (array) get_option('mhmrentiva_settings', array());

		return array( $row[ self::TYPE ] ?? null, $row[ self::BASE ] ?? null, (int) ( $row[ self::RATE ] ?? 0 ) );
	}

	public function test_entering_the_mode_remembers_the_type_and_leaving_brings_the_rate_back(): void
	{
		foreach (array( 'full_payment', 'percentage' ) as $left) {
			$this->stored($left);
			$this->save(array( self::TYPE => PayAtPickup::VALUE ));
			$this->assertSame(array( PayAtPickup::VALUE, $left, 35 ), $this->three(), 'A rate the form does not send stays.');

			$this->save(array( self::TYPE => PayAtPickup::VALUE, self::BASE => 'fixed', self::RATE => '40' ));
			$this->assertSame(array( PayAtPickup::VALUE, $left, 40 ), $this->three(), 'Saved again inside the mode.');

			$this->save(array( self::TYPE => 'percentage' ));
			$this->assertSame(array( 'percentage', 40 ), array( $this->three()[0], $this->three()[2] ));
		}
	}

	public function test_an_unknown_type_is_a_full_payment_as_before(): void
	{
		$this->stored('percentage');
		$this->save(array( self::TYPE => 'fixed', self::RATE => '20' ));
		$this->assertSame('full_payment', $this->three()[0]);
	}

	public function test_a_save_without_the_type_changes_none_of_the_three(): void
	{
		$this->stored(PayAtPickup::VALUE, 'percentage');
		$this->save(array());
		$this->assertSame(array( PayAtPickup::VALUE, 'percentage', 35 ), $this->three());
		$this->save(array( self::RATE => '40' ));
		$this->assertSame(array( PayAtPickup::VALUE, 'percentage', 40 ), $this->three(), 'A rate may come alone.');
	}

	public function test_other_tabs_and_a_whole_array_write_keep_them(): void
	{
		$this->stored(PayAtPickup::VALUE, 'percentage');
		$this->save(array( 'mhmrentiva_currency' => 'EUR' ), 'general');
		$this->save(array( PayAtPickup::TYPE_OPTION_KEY => PayAtPickup::VALUE ), 'payment');
		$this->assertSame(array( PayAtPickup::VALUE, 'percentage', 35 ), $this->three());

		$row                         = (array) get_option('mhmrentiva_settings');
		$row['mhmrentiva_dark_mode'] = 'dark';
		update_option('mhmrentiva_settings', $row);
		$this->assertSame(array( PayAtPickup::VALUE, 'percentage', 35 ), $this->three());
	}

	public function test_an_imported_array_brings_its_own_base_if_it_is_one(): void
	{
		$this->stored('full_payment', 'full_payment', 10);
		update_option('mhmrentiva_settings', array( self::TYPE => PayAtPickup::VALUE, self::BASE => 'percentage', self::RATE => 400 ) + (array) get_option('mhmrentiva_settings'));
		$this->assertSame(array( PayAtPickup::VALUE, 'percentage', 100 ), $this->three());

		update_option('mhmrentiva_settings', array( self::BASE => PayAtPickup::VALUE ) + (array) get_option('mhmrentiva_settings'));
		$this->assertSame('percentage', $this->three()[1]);
	}

	/** The row of a site that was at this type for good, then a row with everything in it. */
	public function test_an_imported_base_counts_whatever_the_site_had(): void
	{
		foreach (array( 'full_payment', 'percentage' ) as $had) {
			foreach (array( 'full_payment', 'percentage' ) as $brought) {
				$this->stored('full_payment' === $had ? 'percentage' : 'full_payment', $brought);
				$this->save(array( self::TYPE => $had ));
				update_option('mhmrentiva_settings', array( self::TYPE => PayAtPickup::VALUE, self::BASE => $brought ) + (array) get_option('mhmrentiva_settings'));
				$this->assertSame($brought, $this->three()[1], $had . ' < ' . $brought);
			}
		}

		$this->stored('percentage');
		update_option('mhmrentiva_settings', array( self::TYPE => PayAtPickup::VALUE, self::BASE => 'full_payment' ) + (array) get_option('mhmrentiva_settings'));
		$this->assertSame('full_payment', $this->three()[1], 'A site that never stored one.');
	}

	public function test_code_that_changes_only_the_type_leaves_the_type_it_had(): void
	{
		foreach (array( null, 'full_payment', 'percentage' ) as $stale) {
			foreach (array( 'full_payment', 'percentage' ) as $had) {
				$this->stored($had, $stale);
				SettingsCore::set(self::TYPE, PayAtPickup::VALUE);
				$this->assertSame(array( PayAtPickup::VALUE, $had ), array_slice($this->three(), 0, 2), $had . ' / ' . var_export($stale, true));
			}
		}
	}

	public function test_without_the_add_on_its_tab_saves_nothing_and_the_value_stays(): void
	{
		$this->stored(PayAtPickup::VALUE, 'percentage');
		remove_all_filters('mhmrentiva_settings_tabs');
		$this->save(array( self::TYPE => 'full_payment' ));

		$this->assertSame(array( PayAtPickup::VALUE, 'percentage', 35 ), $this->three());
		$this->assertFalse(PayAtPickup::transfers_active(), 'The stored value alone turns nothing on.');
	}
}
