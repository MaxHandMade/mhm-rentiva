<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Emails;

use MHMRentiva\Admin\Emails\Core\EmailTemplates;
use MHMRentiva\Admin\Emails\Core\Templates;
use MHMRentiva\Admin\Emails\Templates\BookingNotifications;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\RequestMails;
use MHMRentiva\Admin\Settings\Groups\EmailSettings;
use WP_UnitTestCase;

/**
 * The template screen posts every field as it shows it. A site that saved it
 * once must not send a transfer passenger the rental text nobody there wrote.
 *
 * @covers \MHMRentiva\Admin\Settings\Groups\EmailSettings::is_untouched_text
 * @covers \MHMRentiva\Admin\Emails\Core\EmailTemplates
 */
final class UntouchedMailTextsTest extends WP_UnitTestCase
{
	private const FIELDS = array(
		'mhmrentiva_request_received_subject',
		'mhmrentiva_request_received_body',
		'mhmrentiva_request_approved_subject',
		'mhmrentiva_request_approved_body',
		'mhmrentiva_request_declined_subject',
		'mhmrentiva_request_declined_body',
		'mhmrentiva_booking_reminder_body',
	);

	private bool $transfers = false;

	public function setUp(): void
	{
		parent::setUp();
		wp_set_current_user( (int) self::factory()->user->create(array( 'role' => 'administrator' )));
		add_filter('mhmrentiva_transfer_pay_at_pickup', fn (): bool => $this->transfers);
	}

	public function tearDown(): void
	{
		$_POST = array();
		foreach (self::FIELDS as $option) {
			delete_option($option);
		}
		delete_option('mhmrentiva_settings');
		parent::tearDown();
	}

	private function mode(bool $rentals, bool $transfers): void
	{
		remove_all_filters('sanitize_option_mhmrentiva_settings');
		update_option('mhmrentiva_settings', array( PayAtPickup::TYPE_OPTION_KEY => $rentals ? PayAtPickup::VALUE : 'percentage' ));
		$this->transfers = $transfers;
	}

	/** @return array<string, string> The seven fields as the screen shows them. */
	private function screen(): array
	{
		ob_start();
		BookingNotifications::render();
		$dom = new \DOMDocument();
		libxml_use_internal_errors(true);
		$dom->loadHTML('<?xml encoding="utf-8"?><body>' . (string) ob_get_clean() . '</body>');
		libxml_clear_errors();
		$shown = array();
		foreach (( new \DOMXPath($dom) )->query('//input[@name] | //textarea[@name]') as $field) {
			$name = $field->getAttribute('name');
			if (in_array($name, self::FIELDS, true)) {
				// A browser sends the line ends of a text area as CR LF.
				$shown[ $name ] = 'textarea' === $field->nodeName ? str_replace("\n", "\r\n", $field->textContent) : $field->getAttribute('value');
			}
		}

		return $shown;
	}

	/** @param array<string, string> $fields */
	private function save(array $fields): void
	{
		$_POST = wp_slash(
			array(
				'mhmrentiva_email_templates_nonce' => wp_create_nonce('mhmrentiva_save_email_templates'),
				'current_tab'                      => 'booking_notifications',
				'email_templates_action'           => 'save',
				RequestMails::SHOWN_FIELD          => '1',
			) + $fields
		);
		EmailTemplates::handle_save_templates();
		$_POST = array();
	}

	/** @return array<string, array{0: bool, 1: bool}> */
	public static function modes(): array
	{
		return array( 'rentals' => array( true, false ), 'transfers' => array( false, true ), 'both' => array( true, true ) );
	}

	/** @dataProvider modes */
	public function test_saving_the_screen_as_it_is_stores_no_text(bool $rentals, bool $transfers): void
	{
		$this->mode($rentals, $transfers);
		$shown = $this->screen();
		$this->assertSame(array(), array_diff(self::FIELDS, array_keys($shown)), 'Fixture: the screen draws all seven.');
		$this->save($shown);

		foreach (self::FIELDS as $option) {
			$this->assertSame('', (string) get_option($option, ''), $option);
		}
		$this->assertSame($shown, $this->screen());
	}

	public function test_an_edited_text_is_kept_and_sent_for_both_kinds(): void
	{
		$this->mode(true, true);
		$shown                                       = $this->screen();
		$shown['mhmrentiva_request_approved_body']    = str_replace('<p', '<p style="color:#b91c1c"', $shown['mhmrentiva_request_approved_body']);
		$shown['mhmrentiva_request_approved_subject'] = 'Ours {request_reference}';
		$this->save($shown);

		$this->assertStringContainsString('#b91c1c', (string) get_option('mhmrentiva_request_approved_body'));
		$this->assertSame('Ours {request_reference}', get_option('mhmrentiva_request_approved_subject'));
		$this->assertSame('', get_option('mhmrentiva_request_received_body'));
	}

	/** What 6.9.0 stored, in the language of whoever saved. */
	public function test_a_default_stored_by_an_earlier_version_reads_as_not_saved(): void
	{
		foreach (array( 'en_US', 'tr_TR' ) as $locale) {
			$switched = switch_to_locale($locale);
			$bodies   = array();
			foreach (array( 'received' => RequestMails::RECEIVED, 'approved' => RequestMails::APPROVED, 'declined' => RequestMails::DECLINED ) as $name => $key) {
				$bodies[ 'mhmrentiva_request_' . $name . '_body' ]    = EmailSettings::get_default_request_body($key);
				$bodies[ 'mhmrentiva_request_' . $name . '_subject' ] = (string) EmailSettings::default_subject($key);
			}
			$bodies['mhmrentiva_booking_reminder_body'] = EmailSettings::get_default_booking_reminder_body();
			if ($switched) {
				restore_previous_locale();
			}
			foreach ($bodies as $option => $text) {
				$this->assertTrue(EmailSettings::is_untouched_text($option, wp_kses_post($text)), $locale . ' ' . $option);
				$this->assertFalse(EmailSettings::is_untouched_text($option, $text . ' Ours'), $locale . ' ' . $option);
			}
		}
		$this->assertFalse(EmailSettings::is_untouched_text('mhmrentiva_booking_reminder_body', ''));
		$this->assertFalse(EmailSettings::is_untouched_text('mhmrentiva_welcome_email_body', EmailSettings::get_default_booking_reminder_body()));
	}

	public function test_a_stored_rental_default_does_not_reach_a_transfer(): void
	{
		update_option('mhmrentiva_booking_reminder_body', EmailSettings::get_default_booking_reminder_body());
		$body = Templates::render_body(
			'booking_reminder_customer',
			array(
				'booking'  => array( 'service_type' => 'transfer', 'id' => 1 ),
				'transfer' => array( 'route' => 'Taksim Square → Kadikoy Pier' ),
			)
		);
		$this->assertStringContainsString('Taksim Square → Kadikoy Pier', $body);
		$this->assertStringNotContainsString('driver', $body);
	}
}
