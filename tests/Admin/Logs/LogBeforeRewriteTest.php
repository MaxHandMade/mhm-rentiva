<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Logs;

use MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger;
use WP_UnitTestCase;

/**
 * The upgrade runs on plugins_loaded, before wp-settings.php creates
 * $wp_rewrite. WordPress 7.2 calls it for every inserted post, so a log entry
 * written there ended the request with a fatal error.
 */
final class LogBeforeRewriteTest extends WP_UnitTestCase {

	/** @var mixed */
	private $rewrite;

	public function setUp(): void {
		parent::setUp();
		$this->rewrite = $GLOBALS['wp_rewrite'];
	}

	public function tearDown(): void {
		$GLOBALS['wp_rewrite'] = $this->rewrite; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Put back what the test took away.
		parent::tearDown();
	}

	public function test_an_entry_logged_before_wp_rewrite_exists_is_written_on_init(): void {
		$booking_id = self::factory()->post->create( array( 'post_type' => 'mhmrentiva_booking' ) );
		$before     = $GLOBALS['wp_filter']['init']->callbacks[99] ?? array();

		$GLOBALS['wp_rewrite'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The state on plugins_loaded.
		$log_id                = AdvancedLogger::error_linked( 'Entry of the upgrade', $booking_id );

		$this->assertSame( 0, $log_id );
		$this->assertSame( array(), $this->entries( $booking_id ), 'Nothing is written while $wp_rewrite is missing.' );

		$GLOBALS['wp_rewrite'] = $this->rewrite; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- wp-settings.php has run on.
		$deferred              = array_diff_key( $GLOBALS['wp_filter']['init']->callbacks[99] ?? array(), $before );
		$this->assertCount( 1, $deferred );
		foreach ( $deferred as $callback ) {
			call_user_func( $callback['function'] );
		}

		$entries = $this->entries( $booking_id );
		$this->assertCount( 1, $entries );
		$this->assertStringContainsString( 'Entry of the upgrade', get_post( $entries[0] )->post_title );
		$this->assertSame( 'error', get_post_meta( $entries[0], '_mhmrentiva_log_level', true ) );
	}

	public function test_an_entry_logged_later_is_written_at_once(): void {
		$this->assertGreaterThan( 0, AdvancedLogger::error_linked( 'Entry of a normal request' ) );
	}

	/** @return int[] */
	private function entries( int $booking_id ): array {
		global $wpdb;
		return array_map(
			'intval',
			$wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_mhmrentiva_log_booking_id' AND meta_value = %s", (string) $booking_id ) )
		);
	}
}
