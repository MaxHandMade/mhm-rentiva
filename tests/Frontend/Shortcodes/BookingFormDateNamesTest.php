<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Frontend\Shortcodes;

use MHMRentiva\Admin\Core\Assets\DatepickerAssets;
use MHMRentiva\Admin\Frontend\Shortcodes\BookingForm;
use MHMRentiva\Tests\Support\RentalDates;
use WP_UnitTestCase;

/**
 * The booking form prints a date its own calendar reads back. In Polish and
 * Russian WordPress writes the month of a full date in another case ("21
 * stycznia") than the calendar's list ("styczeń"); the field could not be read
 * and the form stayed locked.
 *
 * @covers \MHMRentiva\Admin\Frontend\Shortcodes\BookingForm::site_date
 * @covers \MHMRentiva\Admin\Frontend\Shortcodes\BookingForm::get_datepicker_options
 */
final class BookingFormDateNamesTest extends WP_UnitTestCase
{
	/** @var array<string, array<string, string>> */
	private array $saved = array();

	private string $saved_format = '';

	public function set_up(): void
	{
		parent::set_up();
		global $wp_locale;
		$this->saved_format = (string) get_option('date_format');
		foreach ( array( 'month', 'month_genitive', 'month_abbrev', 'weekday', 'weekday_abbrev' ) as $list ) {
			$this->saved[ $list ] = $wp_locale->$list;
		}
		add_filter('gettext_with_context', array( $this, 'decline' ), 10, 2);
		// A language with cases: every name of a full date differs from the list's.
		for ( $month = 1; $month <= 12; $month++ ) {
			$key                               = sprintf('%02d', $month);
			$name                              = 'miesiąc' . chr(96 + $month);
			$wp_locale->month[ $key ]          = $name;
			$wp_locale->month_genitive[ $key ] = $name . 'ia';
			$wp_locale->month_abbrev[ $name ]  = 'mi' . chr(96 + $month) . '.';
		}
		for ( $day = 0; $day <= 6; $day++ ) {
			$name                              = 'dzień' . chr(97 + $day);
			$wp_locale->weekday[ $day ]        = $name;
			$wp_locale->weekday_abbrev[ $name ] = 'dz' . chr(97 + $day) . '.';
		}
	}

	/** What a Polish or Russian language pack answers: months take their case inside a date. */
	public function decline(string $translation, string $text): string
	{
		return 'off' === $text ? 'on' : $translation;
	}

	public function tear_down(): void
	{
		remove_filter('gettext_with_context', array( $this, 'decline' ), 10);
		global $wp_locale;
		foreach ( $this->saved as $list => $names ) {
			$wp_locale->$list = $names;
		}
		update_option('date_format', $this->saved_format);
		parent::tear_down();
	}

	/** @return array<string, array{0: string}> */
	public function formats(): array
	{
		return array(
			'j F Y'    => array( 'j F Y' ),
			'F j, Y'   => array( 'F j, Y' ),
			'F jS, Y'  => array( 'F jS, Y' ),
			'D, j M Y' => array( 'D, j M Y' ),
			'l j F Y'  => array( 'l j F Y' ),
			'd/m/Y'    => array( 'd/m/Y' ),
		);
	}

	/** The ground this test stands on: WordPress itself writes the other name. */
	public function test_wordpress_declines_the_month_here(): void
	{
		$this->assertSame('21 miesiącaia 2027', wp_date('j F Y', gmmktime(12, 0, 0, 1, 21, 2027), new \DateTimeZone('UTC')));
	}

	/** @dataProvider formats */
	public function test_a_prefilled_date_is_one_the_calendar_reads(string $format): void
	{
		update_option('date_format', $format);
		$start = RentalDates::day(30);
		$end   = RentalDates::day(33);
		$car   = self::factory()->post->create( array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish' ) );

		$atts = BookingForm::get_data( array( 'vehicle_id' => $car, 'start_date' => $start, 'end_date' => $end ) )['atts'];

		$this->assertSame($start, DatepickerAssets::parse_date($atts['start_date']), $atts['start_date']);
		$this->assertSame($end, DatepickerAssets::parse_date($atts['end_date']), $atts['end_date']);
	}

	/** The calendar of the form and the page speak from one list, in every format. */
	public function test_the_form_gives_its_calendar_the_names_the_page_prints(): void
	{
		$options = ( new \ReflectionMethod(BookingForm::class, 'get_datepicker_options') )->invoke(null);

		foreach ( DatepickerAssets::names() as $list => $names ) {
			$this->assertSame($names, $options[ $list ], $list);
		}
		$this->assertSame('miesiąca', $options['monthNames'][0]);
		$this->assertSame('dza.', $options['dayNamesShort'][0]);
	}
}
