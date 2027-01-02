<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Core;

use MHMRentiva\Admin\Payment\Core\PaymentDeadline;
use MHMRentiva\Admin\Payment\Core\TransferWindowNotice;
use MHMRentiva\Admin\Payment\WooCommerce\OnePageBooking;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use MHMRentiva\Admin\Settings\Core\SettingsSanitizer;
use MHMRentiva\Admin\Vehicle\PostType\Vehicle;
use MHMRentiva\Admin\Vehicle\Taxonomies\VehicleCategory;
use MHMRentiva\Tests\Support\ForgetsMigrationLock;
use WP_UnitTestCase;

/**
 * A new site gives a bank transfer 24 hours; a site that already ran the
 * plugin keeps its window and is asked.
 *
 * @covers \MHMRentiva\Admin\Payment\Core\TransferWindowNotice
 */
final class TransferWindowNoticeTest extends WP_UnitTestCase
{
	use ForgetsMigrationLock;

	public function setUp(): void
	{
		parent::setUp();
		foreach (array( 'mhmrentiva_plugin_version', 'mhmrentiva_db_version', 'mhmrentiva_settings', 'mhmrentiva_first_installation', TransferWindowNotice::KEPT_OPTION ) as $option) {
			delete_option($option);
		}
		update_option('woocommerce_bacs_settings', array( 'enabled' => 'yes' ));
		self::forget_migration_lock();
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));
	}

	public function tearDown(): void
	{
		$_GET     = array();
		$_REQUEST = array();
		remove_all_filters('wp_redirect');
		set_current_screen('front');
		parent::tearDown();
		self::forget_migration_lock();
	}

	public function test_a_new_site_gives_transfers_a_day_and_card_its_half_hour(): void
	{
		add_filter('sanitize_option_mhmrentiva_settings', array( SettingsSanitizer::class, 'sanitize' ));
		$this->activate();

		$this->assertSame(1440, PaymentDeadline::minutes_for('bacs'));
		$this->assertSame(30, PaymentDeadline::minutes_for('stripe'));
		$this->assertSame('', $this->shown(), 'Nothing to ask.');
	}

	public function test_a_new_site_of_a_network_starts_with_the_day_too(): void
	{
		// Made on an admin screen: the settings are registered there, with their
		// defaults, and the new site has no row yet.
		register_setting(SettingsCore::GROUP, SettingsCore::OPTION_NAME, array( 'type' => 'array', 'sanitize_callback' => array( SettingsSanitizer::class, 'sanitize' ), 'default' => SettingsCore::get_defaults() ));
		try {
			$this->assertIsArray(get_option('mhmrentiva_settings'));
			$this->activate();

			$this->assertSame(1440, PaymentDeadline::minutes_for('bacs'));
		} finally {
			unregister_setting(SettingsCore::GROUP, SettingsCore::OPTION_NAME);
		}
	}

	/**
	 * On a single site the owner activates again; on a new site of a network the
	 * plugin is active already and the next admin request finishes the set-up.
	 *
	 * @dataProvider finishers
	 */
	public function test_a_first_installation_that_stopped_half_way_still_starts_with_the_day(bool $active): void
	{
		$stop = static fn(): callable => static function (): void {
			throw new \RuntimeException('stopped');
		};
		add_filter('wp_die_handler', $stop);
		try {
			\mhmrentiva_single_site_activation(
				static fn(): bool => update_option('mhmrentiva_db_version', '4.11.0'),
				static fn(string $table): bool => false
			);
			$this->fail('The activation went on without its tables.');
		} catch (\RuntimeException $e) {
			$this->assertSame('stopped', $e->getMessage());
		} finally {
			remove_filter('wp_die_handler', $stop);
		}

		if ($active) {
			set_current_screen('dashboard');
			\mhmrentiva_run_version_drift_lane();
			$this->assertSame(MHMRENTIVA_VERSION, get_option('mhmrentiva_plugin_version'));
		} else {
			$this->activate();
		}
		$this->assertSame(1440, PaymentDeadline::minutes_for('bacs'));
		$this->assertTrue(OnePageBooking::enabled());
		$this->assertFalse(get_option('mhmrentiva_first_installation'));
	}

	/** @return array<string, array{bool}> */
	public static function finishers(): array
	{
		return array(
			'activated again'     => array( false ),
			'active in a network' => array( true ),
		);
	}

	public function test_an_upgrade_keeps_the_window(): void
	{
		update_option('mhmrentiva_plugin_version', '6.8.0');
		update_option('mhmrentiva_first_installation', '1');
		set_current_screen('dashboard');
		\mhmrentiva_run_version_drift_lane();

		$this->assertSame(MHMRENTIVA_VERSION, get_option('mhmrentiva_plugin_version'));
		$this->assertSame(30, PaymentDeadline::minutes_for('bacs'));
	}

	public function test_a_write_without_a_tab_does_not_bring_back_a_key_the_filter_took_out(): void
	{
		add_filter('sanitize_option_mhmrentiva_settings', array( SettingsSanitizer::class, 'sanitize' ));
		add_filter('mhmrentiva_settings_programmatic_keys', static fn(array $keys): array => array_diff($keys, array( PaymentDeadline::TRANSFER_SETTING )));
		SettingsCore::set(PaymentDeadline::TRANSFER_SETTING, '1440');

		$this->assertFalse(SettingsCore::has(PaymentDeadline::TRANSFER_SETTING));
	}

	public function test_a_leftover_mark_does_not_make_a_running_site_new(): void
	{
		update_option('mhmrentiva_first_installation', '1');
		update_option('mhmrentiva_plugin_version', '6.9.0');
		$this->activate();

		$this->assertSame(30, PaymentDeadline::minutes_for('bacs'));
	}

	/**
	 * @dataProvider written
	 */
	public function test_a_write_without_a_tab_is_held_to_the_same_bounds(mixed $value, string $stored): void
	{
		add_filter('sanitize_option_mhmrentiva_settings', array( SettingsSanitizer::class, 'sanitize' ));
		SettingsCore::set(PaymentDeadline::TRANSFER_SETTING, $value);

		$this->assertSame($stored, (string) SettingsCore::get(PaymentDeadline::TRANSFER_SETTING));
	}

	/** @return array<string, array{mixed, string}> */
	public static function written(): array
	{
		return array(
			'a day'          => array( '1440', '1440' ),
			'above the most' => array( '99999', '10080' ),
			'below the least' => array( '1', '5' ),
			'a word'         => array( 'bad', '' ),
			'an array'       => array( array( '45' ), '' ),
			'empty'          => array( '', '' ),
		);
	}

	public function test_a_site_that_already_ran_the_plugin_keeps_its_window_and_is_asked(): void
	{
		update_option('mhmrentiva_plugin_version', '6.9.0');
		$this->activate();

		$this->assertSame(30, PaymentDeadline::minutes_for('bacs'));
		$this->assertStringContainsString('have 30 minutes until you confirm', $this->shown());
		$this->assertStringContainsString('the time ends at the pickup', $this->shown());
	}

	public function test_activating_again_keeps_the_owners_window(): void
	{
		$this->activate();
		SettingsCore::set(PaymentDeadline::TRANSFER_SETTING, '120');
		$this->activate();

		$this->assertSame(120, PaymentDeadline::minutes_for('bacs'));
	}

	public function test_it_names_the_general_window_the_transfer_follows(): void
	{
		SettingsCore::set('mhmrentiva_booking_payment_deadline_minutes', 60);

		$this->assertStringContainsString('have 60 minutes until you confirm', $this->shown());
	}

	/**
	 * @dataProvider silent
	 * @param callable():void $make
	 */
	public function test_it_stays_silent(callable $make): void
	{
		$make();

		$this->assertSame('', $this->shown());
	}

	/** @return array<string, array{callable():void}> */
	public static function silent(): array
	{
		return array(
			'transfers have a window of their own' => array( static fn() => SettingsCore::set(PaymentDeadline::TRANSFER_SETTING, '45') ),
			'the general window is a day'          => array( static fn() => SettingsCore::set('mhmrentiva_booking_payment_deadline_minutes', 1440) ),
			'bank transfer is off'                 => array( static fn() => update_option('woocommerce_bacs_settings', array( 'enabled' => 'no' )) ),
			'bank transfer was never set up'       => array( static fn() => delete_option('woocommerce_bacs_settings') ),
			'its gateway is no longer there'       => array(
				static function (): void {
					update_option('woocommerce_bacs_settings', array( 'enabled' => 'no' ));
					update_option('woocommerce_gone_transfer_settings', array( 'enabled' => 'yes' ));
					add_filter('mhmrentiva_transfer_payment_methods', static fn(): array => array( 'bacs', 'gone_transfer' ));
				},
			),
			'the owner kept the window'            => array( static fn() => update_option(TransferWindowNotice::KEPT_OPTION, '1') ),
			'another screen'                       => array( static fn() => set_current_screen('dashboard') ),
			'somebody who cannot set it'           => array( static fn() => wp_set_current_user(self::factory()->user->create(array( 'role' => 'editor' ))) ),
		);
	}

	public function test_taking_the_day_sets_it_through_the_sanitizer(): void
	{
		add_filter('sanitize_option_mhmrentiva_settings', array( SettingsSanitizer::class, 'sanitize' ));
		SettingsCore::set('mhmrentiva_booking_payment_deadline_minutes', 45);

		$this->assertStringContainsString('page=mhm-rentiva-settings&tab=booking', $this->answer('day'));
		$this->assertSame(1440, PaymentDeadline::minutes_for('bacs'));
		$this->assertSame(45, PaymentDeadline::minutes_for('stripe'));
		$this->assertSame('', $this->shown());
	}

	public function test_an_old_notice_does_not_overwrite_a_window_filled_in_since(): void
	{
		SettingsCore::set(PaymentDeadline::TRANSFER_SETTING, '2880');
		$this->answer('day');

		$this->assertSame(2880, PaymentDeadline::minutes_for('bacs'));
	}

	public function test_keeping_it_changes_nothing_and_asks_no_more(): void
	{
		$this->answer('keep');

		$this->assertSame(30, PaymentDeadline::minutes_for('bacs'));
		$this->assertSame('', $this->shown());
	}

	/**
	 * @testWith [""]
	 *           ["ke!ep"]
	 *           ["KEEP"]
	 *           ["d.a.y"]
	 */
	public function test_anything_but_an_answer_changes_nothing(string $answer): void
	{
		$this->answer($answer);

		$this->assertFalse(get_option(TransferWindowNotice::KEPT_OPTION));
		$this->assertStringContainsString('have 30 minutes until you confirm', $this->shown());
	}

	/**
	 * @dataProvider refused
	 */
	public function test_an_answer_needs_the_nonce_and_the_right(string $role, bool $nonce): void
	{
		wp_set_current_user(self::factory()->user->create(array( 'role' => $role )));
		$this->expectException(\WPDieException::class);
		$this->answer('day', $nonce);
	}

	/** @return array<string, array{string, bool}> */
	public static function refused(): array
	{
		return array(
			'no nonce' => array( 'administrator', false ),
			'no right' => array( 'editor', true ),
		);
	}

	private function answer(string $answer, bool $nonce = true): string
	{
		$_GET     = array( 'answer' => $answer ) + ( $nonce ? array( '_wpnonce' => wp_create_nonce('mhmrentiva_transfer_window') ) : array() );
		$_REQUEST = $_GET;
		add_filter(
			'wp_redirect',
			static function (string $to): string {
				throw new \RuntimeException(esc_url_raw($to));
			}
		);
		try {
			TransferWindowNotice::handle();
		} catch (\RuntimeException $e) {
			return $e->getMessage();
		}
	}

	private function shown(): string
	{
		// Not in setUp(): post types and taxonomies registered on an admin screen
		// keep their pretty links for every test that follows.
		if (! is_admin()) {
			set_current_screen('mhm-rentiva_page_mhm-rentiva-dashboard');
		}
		ob_start();
		TransferWindowNotice::render();

		return (string) ob_get_clean();
	}

	private function activate(): void
	{
		// WordPress includes a plugin after init: its post types are not registered yet.
		unregister_post_type('mhmrentiva_vehicle');
		\mhmrentiva_single_site_activation(static fn(): bool => true, static fn(string $table): bool => true);
		Vehicle::register_post_type();
		VehicleCategory::register_now();
	}
}
