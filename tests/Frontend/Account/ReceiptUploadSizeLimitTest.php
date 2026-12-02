<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Frontend\Account;

use MHMRentiva\Admin\Frontend\Account\AccountController;
use WP_Ajax_UnitTestCase;

/**
 * A bank receipt is at most 5 MB (filterable, never above WordPress's own
 * upload limit), as a contact form attachment. Without it the only cap was
 * the server's, which on some hosts is gigabytes.
 *
 * @covers \MHMRentiva\Admin\Frontend\Account\AccountController::ajax_upload_receipt
 * @covers \MHMRentiva\Admin\Frontend\Account\AccountController::max_receipt_bytes
 */
final class ReceiptUploadSizeLimitTest extends WP_Ajax_UnitTestCase
{
	private int $customer_id;

	private string $tmp = '';

	public function setUp(): void
	{
		parent::setUp();
		$this->customer_id = (int) self::factory()->user->create(array( 'role' => 'customer' ));
		wp_set_current_user($this->customer_id);
		AccountController::register();
		$this->tmp = (string) wp_tempnam('receipt');
		file_put_contents($this->tmp, '%PDF-1.4 test');
	}

	public function tearDown(): void
	{
		$_POST  = array();
		$_FILES = array();
		if ('' !== $this->tmp && file_exists($this->tmp)) {
			wp_delete_file($this->tmp);
		}
		remove_all_filters('mhmrentiva_receipt_max_bytes');
		parent::tearDown();
	}

	/**
	 * @return array<string,mixed>
	 */
	private function upload(int $size): array
	{
		$booking = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_booking',
			'post_status' => 'publish',
		));
		update_post_meta($booking, '_mhmrentiva_customer_user_id', $this->customer_id);
		update_post_meta($booking, '_mhmrentiva_status', 'pending');

		$_POST  = array(
			'nonce'      => wp_create_nonce('mhmrentiva_upload_receipt'),
			'booking_id' => $booking,
		);
		$_FILES = array(
			'receipt' => array(
				'name'     => 'dekont.pdf',
				'type'     => 'application/pdf',
				'tmp_name' => $this->tmp,
				'error'    => UPLOAD_ERR_OK,
				'size'     => $size,
			),
		);

		try {
			$this->_handleAjax('mhmrentiva_upload_receipt');
		} catch (\WPAjaxDieContinueException | \WPAjaxDieStopException $e) {
			// The response is read below.
		}

		$decoded = json_decode($this->_last_response, true);
		return is_array($decoded) ? $decoded : array();
	}

	private function too_large(): string
	{
		return sprintf('The receipt is too large. The maximum size is %s.', size_format(AccountController::max_receipt_bytes()));
	}

	public function test_the_limit_is_five_megabytes_or_the_sites_upload_limit(): void
	{
		$this->assertSame(min(5 * MB_IN_BYTES, (int) wp_max_upload_size()), AccountController::max_receipt_bytes());
	}

	public function test_a_receipt_over_the_limit_is_refused_with_the_limit_named(): void
	{
		$res = $this->upload(AccountController::max_receipt_bytes() + 1);

		$this->assertFalse((bool) ( $res['success'] ?? true ));
		$this->assertSame($this->too_large(), $res['data']['message'] ?? null);
	}

	public function test_a_receipt_within_the_limit_goes_on_to_the_upload(): void
	{
		$res = $this->upload(AccountController::max_receipt_bytes());

		// Past the size check core's own upload test refuses the fake file:
		// a different message, so the limit did not stop it.
		$this->assertNotSame($this->too_large(), $res['data']['message'] ?? null);
	}

	public function test_a_site_can_lower_the_limit(): void
	{
		add_filter('mhmrentiva_receipt_max_bytes', static fn(): int => 1000);

		$this->assertSame(1000, AccountController::max_receipt_bytes());
		$this->assertSame($this->too_large(), $this->upload(1001)['data']['message'] ?? null);
	}

	public function test_the_check_does_not_stay_on_other_uploads(): void
	{
		$before = count( (array) ( $GLOBALS['wp_filter']['wp_handle_upload_prefilter']->callbacks ?? array() ), COUNT_RECURSIVE );

		$this->upload(10);

		$after = count( (array) ( $GLOBALS['wp_filter']['wp_handle_upload_prefilter']->callbacks ?? array() ), COUNT_RECURSIVE );
		$this->assertSame($before, $after, 'The size check is removed after the receipt upload.');
	}
}
