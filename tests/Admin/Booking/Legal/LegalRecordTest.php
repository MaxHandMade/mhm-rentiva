<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Legal;

use MHMRentiva\Admin\Booking\Helpers\BookingMutex;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use WP_UnitTestCase;

/**
 * Sealed document rows: canonical, slash-safe, one row per request key,
 * corrections as new versions.
 *
 * @covers \MHMRentiva\Admin\Booking\Legal\LegalRecord
 */
final class LegalRecordTest extends WP_UnitTestCase
{
	private int $booking;

	public function setUp(): void
	{
		parent::setUp();
		$this->booking = self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
	}

	public function tearDown(): void
	{
		delete_option('mhmrentiva_settings');
		parent::tearDown();
	}

	public function test_seal_is_canonical_and_slashed(): void
	{
		$payload = array(
			'zeta'    => 'C:\\dosyalar\\tutanak',
			'alpha'   => 'Şükrü Öztürk — ığüşöç İĞÜŞÖÇ',
			'nested'  => array( 'b' => 2, 'a' => '"tırnak" \\n' ),
			'list'    => array( 'üç', 'bir', 'iki' ),
			'url'     => 'https://example.com/a/b',
		);

		$doc = LegalRecord::seal($this->booking, 'handover_pickup', $payload, 'req-1');
		$this->assertIsArray($doc);

		$stored = get_post_meta($this->booking, LegalRecord::META, false);
		$this->assertCount(1, $stored);
		$this->assertSame(LegalRecord::canonical_json($doc), $stored[0], 'The row is the canonical JSON of what seal() returned.');
		$this->assertStringContainsString('Şükrü', $stored[0], 'Unicode is not escaped.');
		$this->assertStringContainsString('https://example.com/a/b', $stored[0], 'Slashes are not escaped.');

		$read = LegalRecord::latest($this->booking, 'handover_pickup');
		$this->assertSame($doc, $read);
		$this->assertSame('C:\\dosyalar\\tutanak', $read['payload']['zeta'], 'Backslashes survive the meta API.');
		$this->assertSame('"tırnak" \\n', $read['payload']['nested']['a']);
		$this->assertSame(array( 'üç', 'bir', 'iki' ), $read['payload']['list'], 'Lists keep their order.');
		$this->assertSame(array( 'alpha', 'list', 'nested', 'url', 'zeta' ), array_keys($read['payload']), 'Keys are sorted.');
		$this->assertSame('sha256', $read['hash_alg']);
		$this->assertSame(1, $read['version']);
		$this->assertNull($read['supersedes']);
		$this->assertNull($read['retain_until'], 'No retention period set.');
		$this->assertArrayNotHasKey('delivery', $read);
		$this->assertTrue(LegalRecord::verify($read));

		$tampered                    = $read;
		$tampered['payload']['zeta'] = 'C:\\başka';
		$this->assertFalse(LegalRecord::verify($tampered));
	}

	public function test_retention_years_set_retain_until(): void
	{
		update_option('mhmrentiva_settings', array( 'mhmrentiva_legal_retention_years' => 5 ));

		$doc = LegalRecord::seal($this->booking, 'handover_pickup', array( 'a' => 1 ), 'req-r');

		$expected = ( new \DateTimeImmutable('@' . $doc['created_at']) )->setTimezone(wp_timezone())->modify('+5 years')->modify('+1 day')->format('Y-m-d');
		$this->assertSame($expected, $doc['retain_until']);
	}

	public function test_same_request_key_returns_existing(): void
	{
		$first  = LegalRecord::seal($this->booking, 'handover_pickup', array( 'km' => 1200 ), 'req-same');
		$second = LegalRecord::seal($this->booking, 'handover_pickup', array( 'km' => 1200 ), 'req-same');

		$this->assertSame($first, $second);
		$this->assertCount(1, get_post_meta($this->booking, LegalRecord::META, false));
	}

	public function test_same_key_different_payload_is_409(): void
	{
		LegalRecord::seal($this->booking, 'handover_pickup', array( 'km' => 1200 ), 'req-c');

		$other_payload = LegalRecord::seal($this->booking, 'handover_pickup', array( 'km' => 1300 ), 'req-c');
		$other_type    = LegalRecord::seal($this->booking, 'handover_return', array( 'km' => 1200 ), 'req-c');

		foreach (array( $other_payload, $other_type ) as $result) {
			$this->assertWPError($result);
			$this->assertSame('mhmrentiva_request_key_conflict', $result->get_error_code());
			$this->assertSame(409, $result->get_error_data()['status']);
		}
		$this->assertCount(1, get_post_meta($this->booking, LegalRecord::META, false));
	}

	public function test_correction_opens_new_version(): void
	{
		$first  = LegalRecord::seal($this->booking, 'handover_pickup', array( 'km' => 1200 ), 'req-a');
		$second = LegalRecord::seal($this->booking, 'handover_pickup', array( 'km' => 1210 ), 'req-b', $first['doc_id']);

		$this->assertSame(2, $second['version']);
		$this->assertSame($first['doc_id'], $second['supersedes']);
		$this->assertCount(2, LegalRecord::all($this->booking, 'handover_pickup'));
		$this->assertSame($first, LegalRecord::find($this->booking, $first['doc_id']), 'The corrected row stays as it was.');
		$this->assertSame($second, LegalRecord::latest($this->booking, 'handover_pickup'));

		// Versions count per type.
		$return = LegalRecord::seal($this->booking, 'handover_return', array( 'km' => 1500 ), 'req-ret');
		$this->assertSame(1, $return['version']);
	}

	public function test_supersedes_must_be_a_doc_of_this_booking(): void
	{
		$other_booking = self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		$foreign       = LegalRecord::seal($other_booking, 'handover_pickup', array( 'km' => 1 ), 'req-f');

		$result = LegalRecord::seal($this->booking, 'handover_pickup', array( 'km' => 2 ), 'req-g', $foreign['doc_id']);

		$this->assertWPError($result);
		$this->assertSame(404, $result->get_error_data()['status']);
		$this->assertNull(LegalRecord::find($this->booking, $foreign['doc_id']));
	}

	public function test_not_a_booking_is_refused(): void
	{
		$page   = self::factory()->post->create(array( 'post_type' => 'page' ));
		$result = LegalRecord::seal($page, 'handover_pickup', array(), 'req-p');

		$this->assertWPError($result);
		$this->assertSame(array(), get_post_meta($page, LegalRecord::META, false));
	}

	/**
	 * Another request sealed a version after this request filled its meta
	 * cache: the version is read from the database under the lock, not from
	 * the stale cache.
	 */
	public function test_concurrent_seals_get_distinct_versions(): void
	{
		$first = LegalRecord::seal($this->booking, 'handover_pickup', array( 'km' => 1 ), 'req-1');
		get_post_meta($this->booking, LegalRecord::META, false); // Fill the cache.

		// The other request's row, written behind this request's cache.
		global $wpdb;
		$other            = $first;
		$other['doc_id']  = wp_generate_uuid4();
		$other['version'] = 2;
		$other['request_key'] = 'req-other';
		unset($other['hash']);
		$other['hash'] = hash('sha256', (string) LegalRecord::canonical_json($other));
		$wpdb->insert($wpdb->postmeta, array( 'post_id' => $this->booking, 'meta_key' => LegalRecord::META, 'meta_value' => LegalRecord::canonical_json($other) ));

		$this->assertCount(1, get_post_meta($this->booking, LegalRecord::META, false), 'The cache is stale.');

		$third = LegalRecord::seal($this->booking, 'handover_pickup', array( 'km' => 3 ), 'req-3');
		$this->assertSame(3, $third['version']);
	}

	public function test_seal_inside_a_held_lock_does_not_block(): void
	{
		$doc = BookingMutex::run(
			$this->booking,
			fn () => LegalRecord::seal($this->booking, 'handover_pickup', array( 'km' => 1 ), 'req-l'),
			0
		);

		$this->assertIsArray($doc);
		$this->assertFalse(BookingMutex::isHeld($this->booking));
	}
}
