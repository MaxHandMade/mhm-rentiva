<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Legal;

use MHMRentiva\Admin\Booking\Legal\LegalDelivery;
use MHMRentiva\Admin\Booking\Legal\LegalLock;
use MHMRentiva\Admin\Booking\Legal\LegalLockUnlock;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use WP_UnitTestCase;

/**
 * Lifting the lock: an administrator, a reason and the form's nonce; never
 * while the rental is running; and it stays lifted until a new document.
 *
 * @covers \MHMRentiva\Admin\Booking\Legal\LegalLockUnlock
 * @covers \MHMRentiva\Admin\Booking\Legal\LegalLock
 */
final class LegalLockUnlockTest extends WP_UnitTestCase
{
	private int $booking;

	public function setUp(): void
	{
		parent::setUp();
		update_option('mhmrentiva_settings', array( 'mhmrentiva_legal_retention_years' => 5 ));
		$this->booking = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($this->booking, '_mhmrentiva_status', 'completed');
		update_post_meta($this->booking, '_mhmrentiva_payment_status', 'paid');
		$doc = LegalRecord::seal($this->booking, 'handover_return', array( 'note' => 'x' ), 'req-r');
		LegalDelivery::record($this->booking, $doc['doc_id'], array( 'method' => 'printed', 'handed_by' => 1 ));
	}

	public function tearDown(): void
	{
		$_POST    = array();
		$_REQUEST = array();
		parent::tearDown();
	}

	private function as_role(string $role): void
	{
		wp_set_current_user(self::factory()->user->create(array( 'role' => $role )));
	}

	/**
	 * Run the handler; the status it stopped with (302 for the redirect back).
	 */
	private function submit(string $reason, ?string $nonce = null): int
	{
		$_POST    = array(
			'booking'  => (string) $this->booking,
			'reason'   => $reason,
			'_wpnonce' => $nonce ?? wp_create_nonce(LegalLockUnlock::nonce_action($this->booking)),
		);
		$_REQUEST = $_POST;

		try {
			LegalLockUnlock::process();
		} catch (\WPDieException $e) {
			return (int) $e->getCode();
		}

		return 302;
	}

	public function test_requires_manage_options_and_reason(): void
	{
		$this->as_role('editor');
		$this->assertSame(403, $this->submit('Court order'));
		$this->assertTrue(LegalLock::is_locked($this->booking));

		$this->as_role('administrator');
		$this->assertSame(400, $this->submit('   '));
		$this->assertTrue(LegalLock::is_locked($this->booking));

		$this->assertSame(302, $this->submit('Court order'));
		$this->assertFalse(LegalLock::is_locked($this->booking));
		$this->assertSame('', get_post_meta($this->booking, LegalLock::RETAIN_META, true));
	}

	public function test_missing_or_bad_nonce_is_refused(): void
	{
		$this->as_role('administrator');

		$this->assertSame(403, $this->submit('Court order', 'bad'));
		$this->assertSame(403, $this->submit('Court order', ''));
		$this->assertTrue(LegalLock::is_locked($this->booking));
	}

	public function test_unlock_writes_history(): void
	{
		$this->as_role('administrator');
		$this->submit('Court order 2027/12');

		$rows = get_post_meta($this->booking, LegalLock::UNLOCK_META, false);
		$this->assertCount(1, $rows);
		$row = json_decode((string) $rows[0], true);
		$this->assertSame('Court order 2027/12', $row['reason']);
		$this->assertSame(get_current_user_id(), $row['by']);

		$history = (array) get_post_meta($this->booking, '_mhmrentiva_booking_history', true);
		$this->assertStringContainsString('Court order 2027/12', implode(' ', array_column($history, 'note')));
	}

	/**
	 * The box can turn locked through AJAX on a page loaded unlocked; the
	 * lift controls it then brings need the footer form to be there.
	 */
	public function test_footer_form_is_printed_for_an_unlocked_booking_too(): void
	{
		$this->as_role('administrator');
		$free = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		$this->assertFalse(LegalLock::is_locked($free));
		$GLOBALS['post'] = get_post($free);

		ob_start();
		LegalLockUnlock::print_form();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString('id="' . LegalLockUnlock::FORM_ID . '"', $html);
		$this->assertStringContainsString('value="' . $free . '"', $html);

		$this->as_role('editor');
		ob_start();
		LegalLockUnlock::print_form();
		$this->assertSame('', (string) ob_get_clean());
		unset($GLOBALS['post']);
	}

	public function test_in_progress_booking_refuses_unlock(): void
	{
		update_post_meta($this->booking, '_mhmrentiva_status', 'in_progress');
		$this->as_role('administrator');

		$this->assertSame(409, $this->submit('Court order'));
		$this->assertTrue(LegalLock::is_locked($this->booking));
	}

	public function test_unlock_survives_recompute(): void
	{
		$this->as_role('administrator');
		$this->submit('Court order');

		LegalLock::refresh($this->booking);
		do_action('mhmrentiva_booking_status_changed', $this->booking, 'in_progress', 'completed');

		$this->assertFalse(LegalLock::is_locked($this->booking));
	}

	public function test_new_document_after_unlock_relocks(): void
	{
		$this->as_role('administrator');
		$this->submit('Court order');
		$this->assertFalse(LegalLock::is_locked($this->booking));

		// Sealed in the same second as the lift: the lift was made against
		// the earlier document, so the new one brings the lock back.
		LegalRecord::seal($this->booking, 'handover_return', array( 'note' => 'y' ), 'req-r2');
		$rows = get_post_meta($this->booking, LegalRecord::META, false);
		$this->assertCount(2, $rows);
		$new = json_decode((string) end($rows), true);
		$this->assertLessThanOrEqual(1, abs((int) $new['created_at'] - (int) json_decode((string) get_post_meta($this->booking, LegalLock::UNLOCK_META, true), true)['at']));

		$this->assertTrue(LegalLock::is_locked($this->booking));
	}
}
