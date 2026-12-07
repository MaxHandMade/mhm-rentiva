<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Legal;

use MHMRentiva\Admin\Booking\Helpers\BookingMutex;
use MHMRentiva\Admin\Booking\Legal\LegalClaim;
use WP_UnitTestCase;

/**
 * The persistent claim a request holds while it sends a document: one per
 * key while live, ignored and cleaned once stale.
 *
 * @covers \MHMRentiva\Admin\Booking\Legal\LegalClaim
 */
final class LegalClaimTest extends WP_UnitTestCase
{
	private int $booking;

	public function setUp(): void
	{
		parent::setUp();
		$this->booking = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
	}

	private function take(string $key): bool
	{
		return (bool) BookingMutex::run($this->booking, fn () => LegalClaim::take($this->booking, $key));
	}

	public function test_same_key_cannot_be_taken_twice_while_live(): void
	{
		$this->assertTrue($this->take('copy:k1'));
		$this->assertFalse($this->take('copy:k1'));
		$this->assertTrue($this->take('copy:k2'), 'another key is another request');
	}

	public function test_stale_claim_is_ignored_and_cleaned(): void
	{
		add_post_meta($this->booking, LegalClaim::META, wp_json_encode(array( 'key' => 'copy:k1', 'at' => time() - LegalClaim::LIVE_SECONDS - 1 )));
		$this->assertFalse(LegalClaim::has_live($this->booking));

		$this->assertTrue($this->take('copy:k1'));

		$rows = get_post_meta($this->booking, LegalClaim::META, false);
		$this->assertCount(1, $rows, 'the stale row was removed');
		$this->assertGreaterThan(time() - 60, json_decode($rows[0], true)['at']);
	}

	public function test_release_removes_only_that_key(): void
	{
		$this->take('copy:k1');
		$this->take('mail:doc-1');

		LegalClaim::release($this->booking, 'copy:k1');

		$rows = array_map(static fn ($r) => json_decode($r, true)['key'], get_post_meta($this->booking, LegalClaim::META, false));
		$this->assertSame(array( 'mail:doc-1' ), array_values($rows));
	}

	public function test_has_live(): void
	{
		$this->assertFalse(LegalClaim::has_live($this->booking));
		$this->take('copy:k1');
		$this->assertTrue(LegalClaim::has_live($this->booking));

		LegalClaim::clear($this->booking);
		$this->assertFalse(LegalClaim::has_live($this->booking));
		$this->assertSame(array(), get_post_meta($this->booking, LegalClaim::META, false));
	}

	public function test_key_with_backslash_and_quote_is_released(): void
	{
		$this->take('copy:a\\b"c');
		LegalClaim::release($this->booking, 'copy:a\\b"c');

		$this->assertSame(array(), get_post_meta($this->booking, LegalClaim::META, false));
	}
}
