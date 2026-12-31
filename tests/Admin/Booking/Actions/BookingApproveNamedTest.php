<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Actions;

use MHMRentiva\Admin\Booking\Actions\BookingApproveAjax;
use MHMRentiva\Admin\Booking\Resource\BookingResources;
use MHMRentiva\Tests\Support\FakeBookingResource;
use MHMRentiva\Tests\Support\RequestFixtures;

/**
 * "Approve" on a booking that takes no vehicle.
 *
 * @covers \MHMRentiva\Admin\Booking\Actions\BookingApproveAjax::approve
 */
final class BookingApproveNamedTest extends \WP_Ajax_UnitTestCase
{
	use RequestFixtures;

	/** @var string */
	protected $_last_response;

	private FakeBookingResource $resource;

	public function setUp(): void
	{
		parent::setUp();
		$this->set_up_requests();
		$this->as_administrator();
		BookingApproveAjax::register();
		$this->resource = new FakeBookingResource('run:7');
		add_filter('mhmrentiva_booking_resource', fn ($none, $key) => 'run:7' === $key ? $this->resource : $none, 10, 2);
	}

	public function tearDown(): void
	{
		$this->tear_down_requests();
		parent::tearDown();
	}

	private function named(): int
	{
		list( $id ) = $this->transfer();
		$this->let_lapse($id);
		delete_post_meta($id, '_mhmrentiva_vehicle_id');
		update_post_meta($id, BookingResources::META, 'run:7');

		return $id;
	}

	/** @return array{success: bool, data: array<string, string>} */
	private function approve(int $id): array
	{
		set_current_screen('dashboard');
		$_POST = array(
			'action'     => 'mhmrentiva_approve_booking',
			'booking_id' => (string) $id,
			'nonce'      => wp_create_nonce('mhmrentiva_approve_booking'),
		);
		$this->_last_response = '';
		try {
			$this->_handleAjax('mhmrentiva_approve_booking');
		} catch (\WPAjaxDieContinueException | \WPAjaxDieStopException $e) {
			unset($e);
		}

		return (array) json_decode($this->_last_response, true);
	}

	public function test_one_whose_places_went_is_refused_and_the_list_says_why(): void
	{
		$id                        = $this->named();
		$this->resource->conflicts = 1;

		$answer = $this->approve($id);

		$this->assertFalse($answer['success']);
		$this->assertStringContainsString('There is not enough room left on "Airport 10:00"', $answer['data']['message']);
		$this->assertSame('pending', get_post_meta($id, '_mhmrentiva_status', true));
	}

	public function test_one_that_still_fits_is_approved(): void
	{
		$id = $this->named();

		$this->assertTrue($this->approve($id)['success']);
		$this->assertSame('confirmed', get_post_meta($id, '_mhmrentiva_status', true));
	}
}
