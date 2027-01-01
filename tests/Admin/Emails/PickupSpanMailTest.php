<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Emails;

use MHMRentiva\Admin\Booking\Helpers\SiteTime;
use MHMRentiva\Admin\Emails\Core\Mailer;
use MHMRentiva\Admin\Emails\Core\Templates;
use MHMRentiva\Admin\Payment\Pickup\RequestMails;
use MHMRentiva\Tests\Support\TransferRequestFixtures;
use WP_UnitTestCase;

/**
 * An add-on may promise a pick-up between two moments (PickupSpan). The
 * booking e-mails print that span too; with nobody answering nothing moves.
 *
 * @covers \MHMRentiva\Admin\Emails\Core\Mailer
 */
final class PickupSpanMailTest extends WP_UnitTestCase
{
	use TransferRequestFixtures;

	private const FILTER = 'mhmrentiva_booking_pickup_span';

	public function setUp(): void
	{
		parent::setUp();
		$this->set_up_transfer_requests();
		add_filter('pre_option_date_format', static fn (): string => 'd/m/Y');
		add_filter('pre_option_time_format', static fn (): string => 'H:i');
	}

	public function tearDown(): void
	{
		$this->tear_down_requests();
		parent::tearDown();
	}

	/** Twelve o'clock is the booking's start; the passenger is met between 12:30 and 13:30. */
	private function promise(string $from = '2031-05-12 12:30', string $to = '2031-05-12 13:30'): void
	{
		$at = static fn (string $when): int => (int) SiteTime::instant(...explode(' ', $when));
		remove_all_filters(self::FILTER);
		add_filter(self::FILTER, static fn (): array => array( 'from' => $at($from), 'to' => $at($to) ));
	}

	/** @return array<string, string> The pick-up values of the e-mail context. */
	private function pickup(int $id): array
	{
		return array_filter( (array) Mailer::getBookingContext($id)['booking'], static fn ($key): bool => str_starts_with( (string) $key, 'pickup_'), ARRAY_FILTER_USE_KEY);
	}

	private function text(string $key, int $id): string
	{
		return trim( (string) preg_replace('/\s+/u', ' ', html_entity_decode(wp_strip_all_tags(str_replace('<', ' <', Templates::render_body($key, Mailer::getBookingContext($id)))), ENT_QUOTES)));
	}

	public function test_the_values_come_from_the_span(): void
	{
		list( $id ) = $this->transfer_request();
		$this->promise();

		$this->assertSame(
			array(
				'pickup_date'     => '12/05/2031',
				'pickup_date_raw' => '2031-05-12',
				'pickup_time'     => '12:30 – 13:30',
				'pickup_time_raw' => '12:30',
				'pickup_datetime' => '12/05/2031, 12:30 – 13:30',
			),
			$this->pickup($id)
		);
	}

	public function test_one_moment_is_printed_once_and_two_days_both(): void
	{
		list( $id ) = $this->transfer_request();
		$this->promise('2031-05-12 12:45', '2031-05-12 12:45');
		$this->assertSame('12:45', $this->pickup($id)['pickup_time']);
		$this->assertSame('12/05/2031, 12:45', $this->pickup($id)['pickup_datetime']);

		$this->promise('2031-05-12 23:30', '2031-05-13 00:30');
		$this->assertSame('12/05/2031', $this->pickup($id)['pickup_date']);
		$this->assertSame('23:30 – 00:30', $this->pickup($id)['pickup_time']);
		$this->assertSame('12/05/2031, 23:30 – 13/05/2031, 00:30', $this->pickup($id)['pickup_datetime']);

		// It lands before midnight, and nobody is met until after it.
		$this->promise('2031-05-13 00:15', '2031-05-13 01:00');
		$this->assertSame('13/05/2031', $this->pickup($id)['pickup_date']);
		$this->assertSame('2031-05-13', $this->pickup($id)['pickup_date_raw']);
	}

	/** @dataProvider mails */
	public function test_every_mail_that_tells_the_time_prints_the_span(string $key): void
	{
		list( $id ) = $this->transfer_request();
		$this->assertStringContainsString('12/05/2031, 12:00', $this->text($key, $id));

		$this->promise();
		$text = $this->text($key, $id);

		$this->assertStringContainsString('12/05/2031, 12:30 – 13:30', $text);
		$this->assertStringNotContainsString('12/05/2031, 12:00', $text);
	}

	/** @return array<string, array{0: string}> */
	public static function mails(): array
	{
		$keys = array(
			'booking_created_customer',
			'booking_created_admin',
			'booking_reminder_customer',
			'booking_cancelled',
			'booking_status_changed_customer',
			RequestMails::RECEIVED,
			RequestMails::APPROVED,
			RequestMails::DECLINED,
		);

		return array_combine($keys, array_map(static fn (string $key): array => array( $key ), $keys));
	}

	public function test_without_an_answer_the_start_stays(): void
	{
		list( $id ) = $this->transfer_request();
		$before     = $this->pickup($id);
		$this->assertSame('12/05/2031, 12:00', $before['pickup_datetime']);

		foreach (array( null, 'soon', array(), array( 'from' => 90, 'to' => 60 ) ) as $answer) {
			remove_all_filters(self::FILTER);
			add_filter(self::FILTER, static fn () => $answer);
			$this->assertSame($before, $this->pickup($id), (string) wp_json_encode($answer));
		}
	}
}
