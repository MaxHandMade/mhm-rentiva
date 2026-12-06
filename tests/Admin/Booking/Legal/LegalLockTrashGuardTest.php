<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Legal;

use MHMRentiva\Admin\Booking\Legal\LegalDelivery;
use MHMRentiva\Admin\Booking\Legal\LegalLock;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use WP_UnitTestCase;

/**
 * A locked booking cannot be trashed or deleted by any path through the
 * post API; an unlocked one still can.
 *
 * @covers \MHMRentiva\Admin\Booking\Legal\LegalLockGuard
 */
final class LegalLockTrashGuardTest extends WP_UnitTestCase
{
	public function setUp(): void
	{
		parent::setUp();
		update_option('mhmrentiva_settings', array( 'mhmrentiva_legal_retention_years' => 5 ));
	}

	private function locked_booking(): int
	{
		$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($id, '_mhmrentiva_status', 'completed');
		$doc = LegalRecord::seal($id, 'handover_return', array( 'note' => 'x' ), 'req-' . $id);
		LegalDelivery::record($id, $doc['doc_id'], array( 'method' => 'printed', 'handed_by' => 1 ));

		return $id;
	}

	public function test_trash_and_empty_trash_refused(): void
	{
		$id = $this->locked_booking();
		$this->assertTrue(LegalLock::is_locked($id));

		$this->assertFalse((bool) wp_trash_post($id));
		$this->assertSame('publish', get_post_status($id));

		$this->assertFalse((bool) wp_delete_post($id, true));
		$this->assertInstanceOf(\WP_Post::class, get_post($id));
		$this->assertNotSame(array(), get_post_meta($id, LegalRecord::META, false));

		// A booking already in the trash (trashed before the lock) is not
		// removed when the trash is emptied.
		global $wpdb;
		$wpdb->update($wpdb->posts, array( 'post_status' => 'trash' ), array( 'ID' => $id ));
		clean_post_cache($id);
		$this->assertFalse((bool) wp_delete_post($id, true));
		$this->assertInstanceOf(\WP_Post::class, get_post($id));
	}

	public function test_screens_stop_offering_delete_on_a_locked_booking(): void
	{
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));
		$locked = $this->locked_booking();
		$free   = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));

		$this->assertFalse(current_user_can('delete_post', $locked));
		$this->assertTrue(current_user_can('delete_post', $free));
		// The type maps every post capability to manage_options: editing and
		// reading the locked booking must still be allowed.
		$this->assertTrue(current_user_can('edit_post', $locked));
		$this->assertTrue(current_user_can('read_post', $locked));
		$this->assertTrue(current_user_can('manage_options'));
	}

	public function test_deleting_the_user_keeps_a_locked_booking(): void
	{
		$user = self::factory()->user->create(array( 'role' => 'editor' ));
		$id   = $this->locked_booking();
		wp_update_post(array( 'ID' => $id, 'post_author' => $user ));

		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user($user);

		$this->assertInstanceOf(\WP_Post::class, get_post($id));
	}

	public function test_take_back_bookings_still_works(): void
	{
		// An unpaid booking taken back before payment carries no lock.
		$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($id, '_mhmrentiva_status', 'pending');
		update_post_meta($id, '_mhmrentiva_payment_status', 'unpaid');
		LegalRecord::seal($id, 'rental_agreement', array( 'a' => 1 ), 'agreement:online');

		$this->assertInstanceOf(\WP_Post::class, wp_delete_post($id, true));
		$this->assertNull(get_post($id));
	}

	public function test_other_post_types_are_untouched(): void
	{
		$id = (int) self::factory()->post->create();
		update_post_meta($id, LegalRecord::META, '{"x":1}');

		$this->assertInstanceOf(\WP_Post::class, wp_delete_post($id, true));
	}
}
