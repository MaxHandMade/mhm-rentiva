<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Legal;

use MHMRentiva\Admin\Booking\Legal\LegalDelivery;
use MHMRentiva\Admin\Booking\Legal\LegalLock;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use MHMRentiva\Admin\Utilities\Uninstall\Uninstaller;
use WP_UnitTestCase;

/**
 * Removing the plugin with its data still leaves a locked booking and every
 * meta row of it in place.
 *
 * The run's DROP statements are turned into no-ops: a DROP commits, and this
 * test only needs the row-level steps, which the per-test rollback undoes.
 *
 * @covers \MHMRentiva\Admin\Utilities\Uninstall\Uninstaller
 */
final class UninstallerLegalLockTest extends WP_UnitTestCase
{
	public function test_opt_in_uninstall_leaves_locked_bookings_and_their_meta(): void
	{
		update_option('mhmrentiva_settings', array( 'mhmrentiva_legal_retention_years' => 5 ));

		$locked = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($locked, '_mhmrentiva_status', 'completed');
		update_post_meta($locked, '_mhmrentiva_customer_name', 'Ahmet Yılmaz');
		$doc = LegalRecord::seal($locked, 'handover_return', array( 'note' => 'x' ), 'req-u');
		LegalDelivery::record($locked, $doc['doc_id'], array( 'method' => 'printed', 'handed_by' => 1 ));
		$this->assertTrue(LegalLock::is_locked($locked));

		$free = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($free, '_mhmrentiva_status', 'pending');
		update_post_meta($free, '_mhmrentiva_customer_name', 'Ayşe Kaya');

		wp_cache_delete($locked, 'post_meta');
		$before = get_post_meta($locked);

		$no_ddl = static fn (string $query): string => preg_match('/^\s*(DROP|ALTER|TRUNCATE)\b/i', $query) ? 'SELECT 1' : $query;
		add_filter('query', $no_ddl, 9999);
		try {
			$out = Uninstaller::uninstall_direct(false);
		} finally {
			remove_filter('query', $no_ddl, 9999);
		}

		clean_post_cache($locked);
		clean_post_cache($free);
		wp_cache_delete($locked, 'post_meta');

		$this->assertInstanceOf(\WP_Post::class, get_post($locked));
		$this->assertSame($before, get_post_meta($locked));
		$this->assertNull(get_post($free), 'The sweep did not run, so sparing the locked booking proves nothing.');
		$this->assertSame(1, $out['results']['bookings_kept']);
	}
}
