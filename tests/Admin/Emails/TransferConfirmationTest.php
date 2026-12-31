<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Emails;

use MHMRentiva\Admin\Emails\Core\Templates;
use MHMRentiva\Admin\Settings\Groups\EmailSettings;
use WP_UnitTestCase;

/**
 * A transfer passenger is told the journey: from where to where, where they
 * are met, when they arrive. A rental reads as before.
 *
 * @covers \MHMRentiva\Admin\Emails\Core\BookingMailDetails
 * @covers \MHMRentiva\Admin\Settings\Groups\EmailSettings
 */
final class TransferConfirmationTest extends WP_UnitTestCase
{
	private function booking(bool $transfer): int
	{
		$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($id, '_mhmrentiva_status', 'pending');
		update_post_meta($id, '_mhmrentiva_guests', '3');
		if ($transfer) {
			update_post_meta($id, '_mhmrentiva_service_type', 'transfer');
		}

		return $id;
	}

	private function mail(string $key, int $id, bool $transfer): string
	{
		return Templates::render_body($key, array(
			'booking'  => array( 'id' => $id, 'service_type' => $transfer ? 'transfer' : 'rental' ),
			'transfer' => array( 'route' => $transfer ? 'City Airport → Old Town' : '' ),
		));
	}

	/** @return array<string, array{0: string}> */
	public static function mails(): array
	{
		return array(
			'confirmation' => array( 'booking_created_customer' ),
			'cancellation' => array( 'booking_cancelled' ),
		);
	}

	/** @dataProvider mails */
	public function test_a_transfer_has_a_route_and_an_arrival(string $key): void
	{
		$html = $this->mail($key, $this->booking(true), true);

		$this->assertStringContainsString('City Airport → Old Town', html_entity_decode($html, ENT_QUOTES, 'UTF-8'));
		$this->assertStringContainsString('Estimated Arrival:', $html);
		$this->assertStringNotContainsString('Return Date:', $html);
	}

	/** @dataProvider mails */
	public function test_a_rental_has_a_return_and_no_route(string $key): void
	{
		$html = $this->mail($key, $this->booking(false), false);

		$this->assertStringContainsString('Return Date:', $html);
		$this->assertStringNotContainsString('Route:', $html);
		$this->assertStringNotContainsString('Estimated Arrival:', $html);
		$this->assertStringNotContainsString('Transfer Details', $html);
	}

	public function test_what_the_transfer_add_on_asked_is_in_the_confirmation(): void
	{
		$add = static function (array $rows): array {
			$rows['flight'] = array( 'label' => 'Flight number', 'value' => 'TK<1>923' );
			return $rows;
		};
		add_filter('mhmrentiva_request_received_rows', $add);
		$transfer = $this->mail('booking_created_customer', $this->booking(true), true);
		$rental   = $this->mail('booking_created_customer', $this->booking(false), false);
		remove_filter('mhmrentiva_request_received_rows', $add);

		$this->assertStringContainsString('Flight number', $transfer);
		$this->assertStringContainsString(esc_html('TK<1>923'), $transfer);
		$this->assertStringContainsString('3 people', $transfer);
		$this->assertStringNotContainsString('Flight number', $rental);
	}

	/** The settings screen stores the shown default once saved; a transfer must not get the rental's. */
	public function test_a_stored_default_is_not_an_edited_text(): void
	{
		$this->assertTrue(EmailSettings::is_untouched_text('mhmrentiva_booking_created_body', EmailSettings::get_default_customer_confirmation_body()));
		$this->assertTrue(EmailSettings::is_untouched_text('mhmrentiva_booking_cancelled_body', EmailSettings::get_default_booking_cancelled_body()));
		$this->assertFalse(EmailSettings::is_untouched_text('mhmrentiva_booking_created_body', '<p>Our own words.</p>'));
	}
}
