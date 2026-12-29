<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Frontend;

use MHMRentiva\Tests\Support\PricingCalendarFixture;
use MHMRentiva\Tests\Support\VehiclePassword;
use WP_Ajax_UnitTestCase;

/**
 * The endpoints behind a password-protected vehicle's page: refused without
 * the password, answered with it.
 *
 * @group ajax
 */
final class PasswordProtectedVehicleAjaxTest extends WP_Ajax_UnitTestCase
{
	use VehiclePassword;

	private int $vehicle;

	public function setUp(): void
	{
		parent::setUp();
		$this->vehicle = (int) self::factory()->post->create(array(
			'post_type'     => 'mhmrentiva_vehicle',
			'post_status'   => 'publish',
			'post_title'    => 'Lamborghini Reventon',
			'post_password' => 'vitrin',
		));
		update_post_meta($this->vehicle, '_mhmrentiva_price_per_day', '1000');
		update_post_meta($this->vehicle, '_mhmrentiva_vehicle_status', 'active');
		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		wp_set_current_user(0);
	}

	public function tearDown(): void
	{
		$this->forget_password();
		$_POST = array();
		parent::tearDown();
	}

	/**
	 * @return array<string, mixed>
	 */
	private function call(string $action, array $post): array
	{
		$_POST = $post;
		try {
			$this->_handleAjax($action);
		} catch (\WPAjaxDieContinueException | \WPAjaxDieStopException $e) {
			unset($e);
		}
		$decoded              = json_decode( (string) $this->_last_response, true);
		$this->_last_response = '';
		return is_array($decoded) ? $decoded : array();
	}

	public function test_the_vehicle_page_quote_needs_the_password(): void
	{
		$post = array(
			'nonce'       => wp_create_nonce('mhmrentiva_vd_nonce'),
			'vehicle_id'  => (string) $this->vehicle,
			'pickup_date' => gmdate('Y-m-d', strtotime('+20 days')),
			'pickup_time' => '10:00',
			'return_date' => gmdate('Y-m-d', strtotime('+22 days')),
			'return_time' => '10:00',
		);

		$this->assertFalse($this->call('mhmrentiva_vd_quote', $post)['success'] ?? null);

		$this->enter_password('vitrin');
		$this->assertTrue($this->call('mhmrentiva_vd_quote', $post)['success'] ?? null);
	}

	public function test_a_review_needs_the_password(): void
	{
		wp_set_current_user( (int) self::factory()->user->create());
		$post = array(
			'nonce'      => wp_create_nonce('mhmrentiva_rating_nonce'),
			'vehicle_id' => (string) $this->vehicle,
			'rating'     => '5',
			'comment'    => 'Very clean, very fast.',
		);

		$this->assertFalse($this->call('mhmrentiva_submit_rating', $post)['success'] ?? null);
		$this->assertSame(0, (int) get_comments(array( 'post_id' => $this->vehicle, 'count' => true, 'status' => 'all' )));
	}
}
