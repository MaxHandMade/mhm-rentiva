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
		$_GET = array();
		$_REQUEST = array();
		parent::tearDown();
	}

	private function as_admin(): void
	{
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));
	}

	private function page(): string
	{
		ob_start();
		LegalPrintEndpoint::render_page($this->booking, $this->doc);

		return (string) ob_get_clean();
	}

	/**
	 * Run the handler; the status it stopped with.
	 */
	private function handle(int $booking, string $doc_id, string $nonce): int
	{
		$_GET     = array(
			'booking'  => (string) $booking,
			'doc'      => $doc_id,
			'_wpnonce' => $nonce,
		);
		$_REQUEST = $_GET;

		try {
			LegalPrintEndpoint::handle();
		} catch (\WPDieException $e) {
			return (int) $e->getCode();
		}
		$this->fail('The handler did not stop.');
	}

	public function test_requires_nonce_and_edit_post(): void
	{
		$this->as_admin();
		$this->assertSame(403, $this->handle($this->booking, $this->doc['doc_id'], 'wrong'), 'A bad nonce is refused.');
		$other_nonce = wp_create_nonce(LegalPrintEndpoint::nonce_action($this->booking + 1));
		$this->assertSame(403, $this->handle($this->booking, $this->doc['doc_id'], $other_nonce), 'Another booking\'s nonce is refused.');

		wp_set_current_user(self::factory()->user->create(array( 'role' => 'subscriber' )));
		$nonce = wp_create_nonce(LegalPrintEndpoint::nonce_action($this->booking));
		$this->assertSame(403, $this->handle($this->booking, $this->doc['doc_id'], $nonce), 'A subscriber with a valid nonce is refused.');

		$this->as_admin();
		$this->assertSame($this->doc, LegalPrintEndpoint::resolve($this->booking, $this->doc['doc_id']));

		$page = $this->page();
		$this->assertStringContainsString($this->doc['hash'], $page, 'The printed copy carries the full hash.');
		$this->assertStringContainsString('Received by (signature)', $page);
		$this->assertStringContainsString('Handed over by (signature)', $page);
		$this->assertStringNotContainsString('<script>alert(1)</script>', $page);
		$this->assertStringContainsString('&lt;script&gt;', $page, 'Payload values are escaped.');
	}

	public function test_doc_of_another_booking_is_404(): void
	{
		$other   = self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		$foreign = LegalRecord::seal($other, 'handover_pickup', array( 'note' => 'başka' ), 'req-o');
		$this->as_admin();

		$result = LegalPrintEndpoint::resolve($this->booking, $foreign['doc_id']);
		$this->assertWPError($result);
		$this->assertSame(404, $result->get_error_data()['status']);

		$nonce = wp_create_nonce(LegalPrintEndpoint::nonce_action($this->booking));
		$this->assertSame(404, $this->handle($this->booking, $foreign['doc_id'], $nonce), 'Through the handler, with this booking\'s valid nonce.');
	}

	public function test_render_filter_output_is_kses_filtered(): void
	{
		add_filter('mhmrentiva_legal_doc_render', static fn (string $html): string => $html . '<script>bad()</script><p>extra</p>');

		$page = $this->page();

		$this->assertStringNotContainsString('<script>bad()', $page);
		$this->assertStringContainsString('<p>extra</p>', $page);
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
