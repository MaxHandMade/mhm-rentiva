<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Handover;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Handover\HandoverAjax;
use MHMRentiva\Admin\Booking\Handover\HandoverMetaBox;
use MHMRentiva\Admin\Booking\Handover\HandoverRecord;
use MHMRentiva\Admin\Booking\Legal\AgreementCopy;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use MHMRentiva\Tests\Support\CanonicalHtml;
use MHMRentiva\Tests\Support\HandoverFixtures;
use WP_UnitTestCase;

/**
 * The box as staff see it: what it offers before and after a record is
 * issued, and that printing it keeps every control it draws.
 *
 * @covers \MHMRentiva\Admin\Booking\Handover\HandoverMetaBox
 */
final class HandoverMetaBoxTest extends WP_UnitTestCase
{
	use HandoverFixtures;

	public function setUp(): void
	{
		parent::setUp();
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));
		$this->make_booking();
		add_filter('pre_wp_mail', '__return_true');
	}

	public function tearDown(): void
	{
		remove_all_filters('pre_wp_mail');
		parent::tearDown();
	}

	private function printed(): string
	{
		ob_start();
		HandoverMetaBox::render(get_post($this->booking));

		return (string) ob_get_clean();
	}

	public function test_kses_keeps_every_control_of_the_form(): void
	{
		$html = HandoverMetaBox::render_html($this->booking);

		// Compared in one spelling: the two kses parsers order attributes and
		// write character references differently; a dropped tag or attribute
		// still shows.
		$this->assertSame(CanonicalHtml::of($html), CanonicalHtml::of(wp_kses($html, HandoverMetaBox::allowed_html())));
		$this->assertStringContainsString('data-mhm-handover-issue', $this->printed());
		$this->assertStringContainsString('data-field="reason-agreement"', $html);
		$this->assertStringContainsString('data-equipment="spare_tire"', $html);
	}

	public function test_kses_keeps_the_issued_view_and_correction(): void
	{
		HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'printed' ), 'pickup-1', false, array( 'agreement' => 'x' ));

		$html = HandoverMetaBox::render_html($this->booking);

		// Compared in one spelling: the two kses parsers order attributes and
		// write character references differently; a dropped tag or attribute
		// still shows.
		$this->assertSame(CanonicalHtml::of($html), CanonicalHtml::of(wp_kses($html, HandoverMetaBox::allowed_html())));
		$this->assertStringContainsString('Sealed, not given to the renter yet', $html);
		$this->assertStringContainsString('data-mhm-handover-printed=', $html);
		$this->assertStringContainsString('data-supersedes=', $html);
		$this->assertStringContainsString('(opens version 2)', $html);
	}

	/**
	 * K2 (K2 PR 5): the four fuel shortcuts wrap as one group, so "Full" is
	 * never left alone on the next line of a narrow column.
	 */
	public function test_the_fuel_shortcuts_wrap_as_one_group(): void
	{
		$html = HandoverMetaBox::render_html($this->booking);

		$this->assertMatchesRegularExpression(
			'#<span class="mhm-handover__energy-quick">(\s*<button[^>]*data-mhm-handover-energy="(25|50|75|100)"[^>]*>[^<]*</button>){4}\s*</span>#',
			$html
		);
		// Survives the screen's kses list.
		$this->assertStringContainsString('mhm-handover__energy-quick', wp_kses($html, HandoverMetaBox::allowed_html()));
	}

	/**
	 * break-ui (12-15): a damage or fault note is a multi-line field. The record
	 * already keeps line breaks (HandoverRecord::text) and prints them (nl2br);
	 * the one-line input dropped them as staff typed. "Where on the vehicle"
	 * stays one line.
	 */
	public function test_damage_and_fault_notes_are_multi_line_fields(): void
	{
		$fields              = $this->pickup_fields();
		$fields['damages'][0]['note'] = "5 cm çizik\nboya kalkmış";
		$fields['faults']    = array( array( 'note' => "Klima zayıf\nfan sesli" ) );
		HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $fields, array( 'printed' ), 'pickup-ml', false, array( 'agreement' => 'x' ));

		$html = HandoverMetaBox::render_html($this->booking);

		$this->assertMatchesRegularExpression('#<textarea[^>]*data-key="note"[^>]*>5 cm çizik\nboya kalkmış</textarea>#u', $html, 'The damage note keeps its line break in the correction form.');
		$this->assertMatchesRegularExpression('#<textarea[^>]*data-key="note"[^>]*>Klima zayıf\nfan sesli</textarea>#u', $html, 'So does the fault note.');
		$this->assertMatchesRegularExpression('#<input type="text" data-key="area"#', $html, 'Where on the vehicle stays one line.');
		$this->assertDoesNotMatchRegularExpression('#<input[^>]*data-key="note"#', $html);
		$this->assertSame(CanonicalHtml::of($html), CanonicalHtml::of(wp_kses($html, HandoverMetaBox::allowed_html())), 'The textarea survives the box kses list.');
	}

	public function test_without_email_only_print_is_offered(): void
	{
		delete_post_meta($this->booking, '_mhmrentiva_customer_email');

		$html = HandoverMetaBox::render_html($this->booking);

		$this->assertMatchesRegularExpression('/<input type="checkbox" data-method="email" disabled>/', $html);
		$this->assertMatchesRegularExpression('/<input type="checkbox" data-method="printed" checked>/', $html);
	}

	public function test_status_option_follows_the_status(): void
	{
		$this->assertStringContainsString('data-field="set_status"', HandoverMetaBox::render_html($this->booking));

		update_post_meta($this->booking, '_mhmrentiva_status', Status::PENDING);
		$this->assertStringNotContainsString('In Progress', HandoverMetaBox::render_html($this->booking));

		update_post_meta($this->booking, '_mhmrentiva_status', Status::CANCELLED);
		$html = HandoverMetaBox::render_html($this->booking);
		$this->assertStringNotContainsString('data-mhm-handover-issue', $html);
		$this->assertStringContainsString('cancelled or refunded', $html);
	}

	public function test_the_warning_offers_only_what_the_box_offers(): void
	{
		delete_post_meta($this->booking, '_mhmrentiva_customer_email');
		HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'printed' ), 'pickup-1', false, array( 'agreement' => 'x' ));

		$html = HandoverMetaBox::render_html($this->booking);

		$this->assertStringNotContainsString('data-mhm-handover-complete', $html);
		$this->assertStringContainsString('Print it, hand it over and confirm it here.', $html);
		$this->assertStringNotContainsString('Send it by e-mail', $html);
	}

	public function test_printed_record_keeps_line_breaks_and_a_percent_format(): void
	{
		$fields               = $this->pickup_fields();
		$fields['faults']     = array( array( 'note' => "Lastik uyarısı yanıyor\nKlima sıcak üflüyor" ) );
		$fields['energy_pct'] = '0';
		$issued               = HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $fields, array( 'printed' ), 'pickup-1', false, array( 'agreement' => 'x' ));

		$html = \MHMRentiva\Admin\Booking\Handover\HandoverRenderer::html($issued['doc'], true);

		$this->assertStringContainsString("Lastik uyarısı yanıyor<br />\nKlima sıcak üflüyor", $html);
		$this->assertStringContainsString('<td>0 %</td>', $html, 'the English format; a language may place the sign first');
		$this->assertStringContainsString('mhm-legal-doc__refs', $html);
	}

	public function test_drawing_the_box_seals_nothing(): void
	{
		$this->accept_agreement();
		HandoverAjax::issue($this->booking, HandoverRecord::PICKUP, $this->pickup_fields(), array( 'printed' ), 'pickup-1', false, array());
		update_post_meta($this->booking, '_mhmrentiva_total_price', '9999.00');
		$before = count(LegalRecord::all($this->booking));

		HandoverMetaBox::render_html($this->booking);

		$this->assertCount($before, LegalRecord::all($this->booking));
		$this->assertNull(LegalRecord::latest($this->booking, AgreementCopy::ADDENDUM_TYPE));
	}
}
