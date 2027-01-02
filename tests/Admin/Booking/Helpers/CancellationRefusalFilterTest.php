<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Helpers;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Helpers\CancellationHandler;
use MHMRentiva\Admin\Payment\Core\RefundStatus;
use WP_UnitTestCase;

/**
 * An extension has the last word on a cancellation, on what the booking's lock
 * shows, and before anything is written.
 *
 * @covers \MHMRentiva\Admin\Booking\Helpers\CancellationHandler
 */
final class CancellationRefusalFilterTest extends WP_UnitTestCase
{
	private int $admin_id = 0;

	private int $booking_id = 0;

	public function setUp(): void
	{
		parent::setUp();
		$this->admin_id   = (int) self::factory()->user->create(array( 'role' => 'administrator' ));
		$this->booking_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking' ));
		update_post_meta($this->booking_id, '_mhmrentiva_status', Status::CONFIRMED);
		wp_set_current_user($this->admin_id);
	}

	/** @return array<string, mixed>|\WP_Error */
	private function cancel()
	{
		return CancellationHandler::cancel_booking($this->booking_id, $this->admin_id, 'The trip does not run', true, false, 'shuttle_trip');
	}

	public function test_a_refusal_leaves_the_booking_as_it_was(): void
	{
		$asked  = array();
		$events = did_action('mhmrentiva_booking_cancelled') + did_action('mhmrentiva_booking_status_changed');
		add_filter('mhmrentiva_cancellation_refusal', static function ($refusal, $booking_id, $surface) use (&$asked) {
			$asked[] = array( $refusal, $booking_id, $surface );

			return new \WP_Error('moved', 'They travel on another trip now.');
		}, 10, 3);

		$result = $this->cancel();

		$this->assertWPError($result);
		$this->assertSame('moved', $result->get_error_code());
		$this->assertSame(array( array( null, $this->booking_id, 'shuttle_trip' ) ), $asked);
		wp_cache_flush();
		$this->assertSame(Status::CONFIRMED, get_post_meta($this->booking_id, '_mhmrentiva_status', true));
		$this->assertSame('', get_post_meta($this->booking_id, '_mhmrentiva_cancellation_data', true));
		$this->assertSame($events, did_action('mhmrentiva_booking_cancelled') + did_action('mhmrentiva_booking_status_changed'));
	}

	/** It is asked about a booking nobody else can change: a change after the first look is refused before it. */
	public function test_it_is_asked_with_the_booking_locked(): void
	{
		$held = null;
		add_filter('mhmrentiva_cancellation_refusal', function ($refusal) use (&$held) {
			$held = \MHMRentiva\Admin\Booking\Helpers\BookingMutex::isHeld($this->booking_id);

			return $refusal;
		});

		$this->assertIsArray($this->cancel());
		$this->assertTrue($held);
		$this->assertSame(Status::CANCELLED, get_post_meta($this->booking_id, '_mhmrentiva_status', true));
	}

	/** A broken extension must not leave the transaction open, nor cancel. */
	public function test_an_extension_that_throws_cancels_nothing(): void
	{
		add_filter('mhmrentiva_cancellation_refusal', static function () {
			throw new \TypeError('broken');
		});

		$result = $this->cancel();

		$this->assertWPError($result);
		$this->assertSame('cancellation_failed', $result->get_error_code());
		wp_cache_flush();
		$this->assertSame(Status::CONFIRMED, get_post_meta($this->booking_id, '_mhmrentiva_status', true));
	}

	/** The trip's cancellation is named in what the refund tells its listeners. */
	public function test_the_trip_is_a_known_surface(): void
	{
		$this->assertContains('shuttle_trip', RefundStatus::SURFACES);
	}
}
