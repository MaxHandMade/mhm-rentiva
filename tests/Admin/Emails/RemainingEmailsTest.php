<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Emails;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Emails\Core\Mailer;
use MHMRentiva\Admin\Emails\Core\Templates;
use MHMRentiva\Admin\Emails\Templates\BookingNotifications;
use WP_UnitTestCase;

/**
 * The four remainder e-mails are real templates: registered, labelled, drawn on
 * the e-mail settings screen with an "Enabled" box, and stopped by that box at
 * the one door every automatic sender uses.
 */
final class RemainingEmailsTest extends WP_UnitTestCase
{
	private const OPTIONS = array(
		'remaining_reminder_customer'     => 'mhmrentiva_remaining_reminder_enabled',
		'remaining_expired_customer'      => 'mhmrentiva_remaining_expired_enabled',
		'remaining_hold_customer'         => 'mhmrentiva_remaining_hold_enabled',
		'remaining_late_payment_customer' => 'mhmrentiva_remaining_late_payment_enabled',
	);

	/** @var array<int, array<string, mixed>> */
	private array $mails = array();

	private int $booking_id;

	public function setUp(): void
	{
		parent::setUp();
		$this->mails = array();
		foreach (self::OPTIONS as $option) {
			delete_option($option);
		}
		add_filter(
			'pre_wp_mail',
			function ($short, array $atts) {
				$this->mails[] = $atts;
				return true;
			},
			10,
			2
		);

		$this->booking_id = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_booking',
			'post_status' => 'publish',
		));
		update_post_meta($this->booking_id, '_mhmrentiva_customer_email', 'renter@example.test');
		update_post_meta($this->booking_id, '_mhmrentiva_customer_first_name', 'Ren');
		update_post_meta($this->booking_id, '_mhmrentiva_customer_last_name', 'Ter');
		update_post_meta($this->booking_id, '_mhmrentiva_status', Status::PENDING);
	}

	public function tearDown(): void
	{
		foreach (self::OPTIONS as $option) {
			delete_option($option);
		}
		parent::tearDown();
	}

	/** @return array<string, array{0: string}> */
	public static function keys(): array
	{
		$out = array();
		foreach (array_keys(self::OPTIONS) as $key) {
			$out[ $key ] = array( $key );
		}
		return $out;
	}

	/** @dataProvider keys */
	public function test_registered_with_label_and_file(string $key): void
	{
		$reg = Templates::registry();
		$this->assertArrayHasKey($key, $reg);
		$this->assertNotNull(Templates::locate_template((string) $reg[ $key ]['file']));
		$this->assertNotSame('', trim((string) ( Templates::labels()[ $key ] ?? '' )));
	}

	/** @dataProvider keys */
	public function test_renders_the_deadline_and_pay_link(string $key): void
	{
		$ctx = (array) Mailer::getBookingContext($this->booking_id);
		$ctx['payment']   = array( 'url' => 'https://example.test/pay/?key=abc' );
		$ctx['remaining'] = array(
			'amount'        => 90.0,
			'deadline'      => '3 Dec 2026 10:00',
			'deadline_ts'   => 1796292000,
			'hold_until'    => '3 Dec 2026 10:00',
			'hold_until_ts' => 1796292000,
		);

		$html = Templates::render_body($key, $ctx);

		if ('remaining_late_payment_customer' === $key) {
			$this->assertStringContainsString('#' . $this->booking_id, wp_strip_all_tags($html));
			return;
		}
		if ('remaining_expired_customer' !== $key) {
			$this->assertStringContainsString('3 Dec 2026 10:00', $html);
		}
		if ('remaining_reminder_customer' === $key || 'remaining_hold_customer' === $key) {
			$this->assertStringContainsString('https://example.test/pay/?key=abc', $html);
		}
		$this->assertNotSame('', trim(wp_strip_all_tags($html)));
	}

	/** @dataProvider keys */
	public function test_the_settings_screen_lists_it_with_an_enabled_box(string $key): void
	{
		ob_start();
		BookingNotifications::render();
		$screen = (string) ob_get_clean();

		$this->assertStringContainsString(esc_html(Templates::labels()[ $key ]), $screen);
		$this->assertStringContainsString('name="' . self::OPTIONS[ $key ] . '"', $screen);
	}

	/** @dataProvider keys */
	public function test_a_never_saved_box_sends(string $key): void
	{
		$this->assertTrue(Mailer::is_template_enabled($key));
		$ctx = (array) Mailer::getBookingContext($this->booking_id);
		$this->assertTrue(Mailer::send($key, 'renter@example.test', $ctx));
		$this->assertCount(1, $this->mails);
	}

	/** @dataProvider keys */
	public function test_an_unticked_box_stops_it(string $key): void
	{
		update_option(self::OPTIONS[ $key ], '0');
		$ctx = (array) Mailer::getBookingContext($this->booking_id);

		$this->assertFalse(Mailer::is_template_enabled($key));
		$this->assertFalse(Mailer::send($key, 'renter@example.test', $ctx));
		$this->assertFalse(Mailer::sendBookingEmail($key, $this->booking_id, 'customer'));
		$this->assertSame(array(), $this->mails);
	}
}
