<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Emails;

use MHMRentiva\Admin\Emails\Core\Templates;
use WP_UnitTestCase;

/**
 * Values put into an e-mail body by its placeholders are text: a customer who
 * types markup into their name must not add a link, an image or a script to
 * the e-mail. Subjects are plain text and stay as typed.
 */
final class PlaceholderEscapingTest extends WP_UnitTestCase
{
	private const HOSTILE = '<a href="https://evil.example/pay">Pay here</a><script>alert(1)</script>';

	/** @return array<string, mixed> */
	private function ctx(): array
	{
		return array(
			'customer' => array(
				'name'  => self::HOSTILE,
				'email' => 'ali@example.com',
			),
			'vehicle'  => array(
				'title' => 'Fiat "Egea" & Co',
				'url'   => 'https://example.org/vehicle/egea?a=1&b=2',
			),
			'message'  => array( 'reply' => 'Tom &amp; Jerry' ),
			'site'     => array( 'name' => 'Sahil', 'url' => 'https://example.org/' ),
		);
	}

	public function test_body_mode_escapes_both_token_styles(): void
	{
		foreach (array( '{customer_name}', '{{customer.name}}' ) as $token) {
			$out = Templates::replace_placeholders('<p>Hi ' . $token . '</p>', $this->ctx(), true);
			$this->assertStringNotContainsString('<a ', $out, $token);
			$this->assertStringNotContainsString('<script', $out, $token);
			$this->assertStringContainsString('&lt;a href=', $out, $token);
		}
	}

	public function test_body_mode_keeps_ordinary_text_readable(): void
	{
		$out = Templates::replace_placeholders('{vehicle_title}|{reply_body}', $this->ctx(), true);
		$this->assertSame('Fiat &quot;Egea&quot; &amp; Co|Tom &amp; Jerry', $out);
	}

	public function test_body_mode_keeps_urls_working_inside_attributes(): void
	{
		$out = Templates::replace_placeholders('<a href="{{vehicle.url}}">x</a><a href="{site_url}">y</a>', $this->ctx(), true);
		$this->assertStringContainsString('href="https://example.org/vehicle/egea?a=1&#038;b=2"', $out);
		$this->assertStringContainsString('href="https://example.org/"', $out);
	}

	public function test_a_hostile_value_cannot_become_a_url(): void
	{
		$ctx                    = $this->ctx();
		$ctx['vehicle']['url'] = 'javascript:alert(1)';
		$out                    = Templates::replace_placeholders('<a href="{{vehicle.url}}">x</a>', $ctx, true);
		$this->assertStringNotContainsString('javascript:', $out);
	}

	public function test_subject_mode_is_unchanged(): void
	{
		$this->assertSame('Fiat "Egea" & Co', Templates::replace_placeholders('{vehicle_title}', $this->ctx()));
	}

	public function test_a_saved_full_document_body_is_escaped_too(): void
	{
		update_option('mhmrentiva_booking_created_body', '<html><body><p>Hi {customer_name}</p></body></html>');
		$html = Templates::render_body('booking_created_customer', $this->ctx());
		delete_option('mhmrentiva_booking_created_body');

		$this->assertStringNotContainsString('<script', $html);
		$this->assertStringNotContainsString('href="https://evil.example', $html);
	}

	public function test_the_default_body_is_escaped(): void
	{
		$html = Templates::render_body('booking_created_customer', $this->ctx());

		$this->assertStringNotContainsString('href="https://evil.example', $html);
	}

	public function test_the_subject_of_the_same_email_is_not_escaped(): void
	{
		update_option('mhmrentiva_booking_created_subject', 'Booking for {vehicle_title}');
		$subject = Templates::compile_subject('booking_created_customer', $this->ctx());
		delete_option('mhmrentiva_booking_created_subject');

		$this->assertSame('Booking for Fiat "Egea" & Co', $subject);
	}
}
