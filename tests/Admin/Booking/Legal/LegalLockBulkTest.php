<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Legal;

use MHMRentiva\Admin\Booking\Legal\LegalLock;
use MHMRentiva\Admin\Booking\Legal\LegalLockBulk;
use WP_UnitTestCase;

/**
 * Bulk trash, bulk delete and "Empty Trash" on the bookings list: locked
 * bookings are taken out of the request before core acts on it, the rest
 * go through core as usual, and the list says how many were kept.
 *
 * Tested at the request core reads (edit.php's loop is not run here); the
 * whole path is checked in the browser.
 *
 * @covers \MHMRentiva\Admin\Booking\Legal\LegalLockBulk
 */
final class LegalLockBulkTest extends WP_UnitTestCase
{
	private int $admin;

	public function setUp(): void
	{
		parent::setUp();
		update_option('mhmrentiva_settings', array( 'mhmrentiva_legal_retention_years' => 5 ));
		$this->admin = (int) self::factory()->user->create(array( 'role' => 'administrator' ));
		wp_set_current_user($this->admin);
		$GLOBALS['typenow'] = 'mhmrentiva_booking';
		$_GET               = array();
		$_POST              = array();
		$_REQUEST           = array();
	}

	public function tearDown(): void
	{
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		unset($GLOBALS['typenow'], $GLOBALS['current_screen']);
		delete_transient(LegalLockBulk::NOTICE_PREFIX . $this->admin);
		delete_option('mhmrentiva_settings');
		parent::tearDown();
	}

	private function booking(bool $locked, string $status = 'publish'): int
	{
		$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => $status ));
		update_post_meta($id, '_mhmrentiva_status', $locked ? 'confirmed' : 'pending');
		update_post_meta($id, '_mhmrentiva_payment_status', $locked ? 'paid' : 'unpaid');
		$this->assertSame($locked, LegalLock::is_locked($id));

		return $id;
	}

	private function request(array $args, bool $nonce = true): void
	{
		if ($nonce) {
			$args['_wpnonce'] = wp_create_nonce('bulk-posts');
		}
		$_GET     = $args;
		$_REQUEST = $args;
	}

	public function test_locked_ids_are_removed_from_post_and_ids(): void
	{
		$locked   = $this->booking(true);
		$unlocked = $this->booking(false);
		$this->request(array( 'action' => 'trash', 'post' => array( $locked, $unlocked ), 'ids' => $locked . ',' . $unlocked ));

		LegalLockBulk::on_load_edit();

		$this->assertSame(array( $unlocked ), array_map('intval', $_REQUEST['post']));
		$this->assertSame((string) $unlocked, $_REQUEST['ids']);
		$this->assertSame((string) $unlocked, $_GET['ids']);
	}

	public function test_empty_trash_becomes_an_explicit_delete_of_the_unlocked(): void
	{
		$locked   = $this->booking(true, 'trash');
		$unlocked = $this->booking(false, 'trash');
		$this->booking(false, 'publish');
		$this->request(array( 'delete_all' => 'Empty Trash', 'delete_all2' => 'Empty Trash', 'post_status' => 'trash' ));

		LegalLockBulk::on_load_edit();

		$this->assertArrayNotHasKey('delete_all', $_REQUEST);
		$this->assertArrayNotHasKey('delete_all2', $_REQUEST);
		$this->assertSame('delete', $_REQUEST['action']);
		$this->assertSame(array( $unlocked ), array_map('intval', $_REQUEST['post']));
		$this->assertArrayNotHasKey('ids', $_REQUEST);
		$this->assertNotContains($locked, array_map('intval', $_REQUEST['post']));
	}

	public function test_empty_trash_skips_locked_and_deletes_the_rest(): void
	{
		$locked = $this->booking(true, 'trash');
		$rest   = array( $this->booking(false, 'trash'), $this->booking(false, 'trash') );
		$this->request(array( 'delete_all' => 'Empty Trash', 'post_status' => 'trash' ));

		LegalLockBulk::on_load_edit();

		// What core's loop will act on: every unlocked booking in the trash,
		// no locked one.
		$list = array_map('intval', $_REQUEST['post']);
		sort($list);
		$this->assertSame($rest, $list);
		$this->assertNotContains($locked, $list);
	}

	public function test_only_locked_leaves_an_empty_list(): void
	{
		$locked = $this->booking(true);
		$this->request(array( 'action' => 'trash', 'post' => array( $locked ), 'ids' => (string) $locked ));

		LegalLockBulk::on_load_edit();

		// Core sees an empty list and redirects; an empty `ids` would
		// become [''] in core and stop the page.
		$this->assertEmpty($_REQUEST['post']);
		$this->assertArrayNotHasKey('ids', $_REQUEST);
	}

	public function test_locked_booking_has_no_row_delete_capability(): void
	{
		$locked = $this->booking(true);

		$this->assertFalse(current_user_can('delete_post', $locked));
		$this->assertTrue(current_user_can('delete_post', $this->booking(false)));
	}

	public function test_undo_ids_after_trash_hold_only_the_unlocked(): void
	{
		$locked = $this->booking(true);
		$a      = $this->booking(false);
		$b      = $this->booking(false);
		$this->request(array( 'action' => 'trash', 'post' => array( $a, $locked, $b ) ));

		LegalLockBulk::on_load_edit();

		// Core builds the Undo link from the list it trashed.
		$this->assertSame(array( $a, $b ), array_map('intval', $_REQUEST['post']));
	}

	public function test_notice_counts_and_earliest_date_then_disappears(): void
	{
		$first  = $this->booking(true);
		$second = $this->booking(true);
		update_post_meta($second, LegalLock::RETAIN_META, '2099-01-01');
		$this->request(array( 'action' => 'trash', 'post' => array( $first, $second, $this->booking(false) ) ));
		LegalLockBulk::on_load_edit();
		set_current_screen('edit-mhmrentiva_booking');

		ob_start();
		LegalLockBulk::notice();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString('2 bookings kept until the retention period you set ends', $html);
		$this->assertStringContainsString(\MHMRentiva\Admin\Booking\Legal\LegalLockGuard::date((string) LegalLock::retain_until($first)), $html);

		ob_start();
		LegalLockBulk::notice();
		$this->assertSame('', (string) ob_get_clean(), 'shown once');
	}

	public function test_without_a_valid_nonce_nothing_is_touched(): void
	{
		$locked = $this->booking(true);
		$this->request(array( 'action' => 'trash', 'post' => array( $locked ), '_wpnonce' => 'bad' ), false);

		LegalLockBulk::on_load_edit();

		$this->assertSame(array( $locked ), $_REQUEST['post']);
		$this->assertFalse(get_transient(LegalLockBulk::NOTICE_PREFIX . $this->admin));
	}

	public function test_other_post_types_are_left_alone(): void
	{
		$GLOBALS['typenow'] = 'post';
		$locked             = $this->booking(true);
		$this->request(array( 'action' => 'trash', 'post' => array( $locked ) ));

		LegalLockBulk::on_load_edit();

		$this->assertSame(array( $locked ), $_REQUEST['post']);
	}

	public function test_untrash_is_left_alone(): void
	{
		$locked = $this->booking(true, 'trash');
		$this->request(array( 'action' => 'untrash', 'post' => array( $locked ), 'ids' => (string) $locked ));

		LegalLockBulk::on_load_edit();

		$this->assertSame(array( $locked ), $_REQUEST['post']);
		$this->assertSame((string) $locked, $_REQUEST['ids']);
	}

	public function test_only_the_action_core_reads_counts(): void
	{
		// Core (7.0+) reads `action` only; the screen's script copies the
		// bottom selector into it. A request core ignores gets no notice.
		$locked = $this->booking(true);
		$this->request(array( 'action' => '-1', 'action2' => 'delete', 'post' => array( $locked ) ));

		LegalLockBulk::on_load_edit();

		$this->assertSame(array( $locked ), $_REQUEST['post']);
		$this->assertFalse(get_transient(LegalLockBulk::NOTICE_PREFIX . $this->admin));
	}

	public function test_status_is_read_as_core_reads_it(): void
	{
		$locked   = $this->booking(true, 'trash');
		$unlocked = $this->booking(false, 'trash');
		$this->request(array( 'delete_all' => 'Empty Trash', 'post_status' => '<trash>' ));

		LegalLockBulk::on_load_edit();

		$this->assertSame('delete', $_REQUEST['action']);
		$this->assertSame(array( $unlocked ), array_map('intval', $_REQUEST['post']));
		$this->assertNotContains($locked, array_map('intval', $_REQUEST['post']));
	}

	public function test_empty_trash_with_an_unknown_status_deletes_nothing(): void
	{
		$this->booking(true, 'trash');
		$this->booking(false, 'trash');
		$this->request(array( 'delete_all' => 'Empty Trash', 'post_status' => 'no-such-status' ));

		LegalLockBulk::on_load_edit();

		$this->assertArrayNotHasKey('delete_all', $_REQUEST);
		$this->assertSame('delete', $_REQUEST['action']);
		$this->assertSame(array(), $_REQUEST['post']);
	}

	public function test_ids_are_read_as_core_casts_them(): void
	{
		$locked   = $this->booking(true);
		$unlocked = $this->booking(false);
		$this->request(array( 'action' => 'delete', 'ids' => $locked . '<x>,' . $unlocked ));

		LegalLockBulk::on_load_edit();

		$this->assertSame((string) $unlocked, $_REQUEST['ids']);
	}

	public function test_media_list_is_filtered_too(): void
	{
		$locked   = $this->booking(true);
		$unlocked = $this->booking(false);
		$this->request(array( 'action' => 'delete', 'media' => array( $locked, $unlocked ) ));

		LegalLockBulk::on_load_edit();

		// Core reads `media` before `ids` and `post`.
		$this->assertSame(array( $unlocked ), array_map('intval', $_REQUEST['media']));
	}
}
