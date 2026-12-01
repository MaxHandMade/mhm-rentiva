<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Emails;

use MHMRentiva\Admin\Booking\Helpers\CancellationHandler;
use WP_UnitTestCase;

/**
 * The admin copy of a cancellation is written for the person running the
 * site: it names who cancelled, the booking, the customer and a wp-admin
 * link, and never greets the customer.
 */
final class AdminCancellationCopyBodyTest extends WP_UnitTestCase
{
	/** @var array<int, array<string, mixed>> */
	private array $mails = array();

	public function setUp(): void
	{
		parent::setUp();
		delete_option('mhmrentiva_settings');
		$this->mails = array();
		add_filter(
			'pre_wp_mail',
			function ($short, array $atts) {
				$this->mails[] = $atts;
				return true;
			},
			10,
			2
		);
	}

	public function test_admin_copy_has_an_admin_facing_body(): void
	{
		$vehicle_id = (int) self::factory()->post->create(
			array(
				'post_type'  => 'mhmrentiva_vehicle',
				'post_title' => 'Test Roadster',
			)
		);
		$booking_id = (int) self::factory()->post->create(
			array(
				'post_type'   => 'mhmrentiva_booking',
				'post_status' => 'publish',
			)
		);
		update_post_meta($booking_id, '_mhmrentiva_customer_email', 'renter@example.test');
		update_post_meta($booking_id, '_mhmrentiva_customer_name', 'Ren Ter');
		update_post_meta($booking_id, '_mhmrentiva_vehicle_id', $vehicle_id);
		$staff = (int) self::factory()->user->create(array( 'display_name' => 'Desk Clerk' ));

		$method = new \ReflectionMethod(CancellationHandler::class, 'send_cancellation_email');
		$method->setAccessible(true);
		$this->assertTrue($method->invoke(null, $booking_id, 'changed plans', $staff));

		$this->assertCount(1, $this->mails);
		$body = (string) $this->mails[0]['message'];

		$this->assertStringNotContainsString('Hello Ren Ter', $body);
		$this->assertStringNotContainsString('Your booking has been cancelled', $body);
		$this->assertStringContainsString('Desk Clerk', $body);
		$this->assertStringContainsString('Ren Ter', $body);
		$this->assertStringContainsString('renter@example.test', $body);
		$this->assertStringContainsString('Test Roadster', $body);
		$this->assertStringContainsString('changed plans', $body);
		$this->assertStringContainsString('post=' . $booking_id, $body);
	}
}
