<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Legal;

use MHMRentiva\Admin\Booking\Legal\LegalPrintEndpoint;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use WP_UnitTestCase;

/**
 * The printed copy: the booking's nonce and edit_post, and only this
 * booking's own documents.
 *
 * @covers \MHMRentiva\Admin\Booking\Legal\LegalPrintEndpoint
 * @covers \MHMRentiva\Admin\Booking\Legal\LegalDocRenderer
 */
final class LegalPrintEndpointTest extends WP_UnitTestCase
{
	private int $booking;

	private array $doc;

	public function setUp(): void
	{
		parent::setUp();
		$this->booking = self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		$this->doc     = LegalRecord::seal($this->booking, 'handover_pickup', array( 'note' => '<script>alert(1)</script> & çizik' ), 'req-p');
	}

	public function tearDown(): void
	{
		remove_all_filters('mhmrentiva_legal_doc_render');
		parent::tearDown();
	}

	private function as_admin(): void
	{
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));
	}

	public function test_requires_nonce_and_edit_post(): void
	{
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'subscriber' )));
		$nonce = wp_create_nonce(LegalPrintEndpoint::nonce_action($this->booking));
		$this->assertSame(403, LegalPrintEndpoint::response($this->booking, $this->doc['doc_id'], $nonce)['status'], 'A subscriber with a valid nonce is refused.');

		$this->as_admin();
		$this->assertSame(403, LegalPrintEndpoint::response($this->booking, $this->doc['doc_id'], 'wrong')['status'], 'A bad nonce is refused.');
		$other_nonce = wp_create_nonce(LegalPrintEndpoint::nonce_action($this->booking + 1));
		$this->assertSame(403, LegalPrintEndpoint::response($this->booking, $this->doc['doc_id'], $other_nonce)['status'], 'Another booking\'s nonce is refused.');

		$response = LegalPrintEndpoint::response($this->booking, $this->doc['doc_id'], wp_create_nonce(LegalPrintEndpoint::nonce_action($this->booking)));
		$this->assertSame(200, $response['status']);
		$this->assertStringContainsString($this->doc['hash'], $response['body'], 'The printed copy carries the full hash.');
		$this->assertStringContainsString('Received by (signature)', $response['body']);
		$this->assertStringNotContainsString('<script>alert(1)</script>', $response['body']);
		$this->assertStringContainsString('&lt;script&gt;', $response['body'], 'Payload values are escaped.');
	}

	public function test_doc_of_another_booking_is_404(): void
	{
		$other   = self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		$foreign = LegalRecord::seal($other, 'handover_pickup', array( 'note' => 'başka' ), 'req-o');
		$this->as_admin();

		$response = LegalPrintEndpoint::response($this->booking, $foreign['doc_id'], wp_create_nonce(LegalPrintEndpoint::nonce_action($this->booking)));

		$this->assertSame(404, $response['status']);
		$this->assertStringNotContainsString('başka', $response['body']);
	}

	public function test_handler_dies_with_the_status(): void
	{
		$this->as_admin();
		$_GET = array(
			'booking'  => (string) $this->booking,
			'doc'      => $this->doc['doc_id'],
			'_wpnonce' => 'wrong',
		);

		try {
			LegalPrintEndpoint::handle();
			$this->fail('The handler did not stop.');
		} catch (\WPDieException $e) {
			$this->assertSame(403, $e->getCode());
		} finally {
			$_GET = array();
		}
	}

	public function test_render_filter_output_is_kses_filtered(): void
	{
		add_filter('mhmrentiva_legal_doc_render', static fn (string $html): string => $html . '<script>bad()</script><p>extra</p>');
		$this->as_admin();

		$response = LegalPrintEndpoint::response($this->booking, $this->doc['doc_id'], wp_create_nonce(LegalPrintEndpoint::nonce_action($this->booking)));

		$this->assertStringNotContainsString('<script>bad()', $response['body']);
		$this->assertStringContainsString('<p>extra</p>', $response['body']);
	}

	public function test_url_points_at_the_handler(): void
	{
		$url = LegalPrintEndpoint::url($this->booking, $this->doc['doc_id']);

		$this->assertStringContainsString('admin-post.php', $url);
		$this->assertStringContainsString('action=' . LegalPrintEndpoint::ACTION, $url);
		$this->assertStringContainsString('doc=' . $this->doc['doc_id'], $url);
		$this->assertStringContainsString('_wpnonce=', $url);
	}
}
