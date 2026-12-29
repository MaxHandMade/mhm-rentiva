<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Core;

use WP_UnitTestCase;

/**
 * mhmrentiva_get_location_details(): the contract themes read.
 *
 * @covers \MHMRentiva\Admin\Core\LocationDetails
 */
final class LocationDetailsTest extends WP_UnitTestCase
{
	/** @param mixed $value */
	private function answer($value): void
	{
		remove_all_filters('mhmrentiva_location_details');
		add_filter('mhmrentiva_location_details', static fn() => $value);
	}

	public function test_no_provider_is_an_empty_array(): void
	{
		remove_all_filters('mhmrentiva_location_details');

		$this->assertSame(array(), mhmrentiva_get_location_details(5));
	}

	public function test_an_invalid_id_does_not_ask_the_provider(): void
	{
		$asked = 0;
		add_filter('mhmrentiva_location_details', static function ($details) use (&$asked) {
			++$asked;
			return array( 'address' => 'X' );
		});

		$this->assertSame(array(), mhmrentiva_get_location_details(0));
		$this->assertSame(array(), mhmrentiva_get_location_details(-3));
		$this->assertSame(0, $asked);
	}

	public function test_the_id_reaches_the_provider_and_the_shape_is_fixed(): void
	{
		add_filter('mhmrentiva_location_details', static fn($details, $id) => 7 === $id ? array(
			'address' => ' Moda Cad. 42 ',
			'phone'   => '+90 216 000 00 00',
			'hours'   => '09:00 - 18:00',
			'lat'     => '40.983100',
			'lng'     => '29.025600',
			'secret'  => 'not part of the contract',
		) : $details, 10, 2);

		$this->assertSame(array(
			'address' => 'Moda Cad. 42',
			'phone'   => '+90 216 000 00 00',
			'hours'   => '09:00 - 18:00',
			'lat'     => 40.9831,
			'lng'     => 29.0256,
		), mhmrentiva_get_location_details(7));
		$this->assertSame(array(), mhmrentiva_get_location_details(8));
	}

	public function test_a_point_with_no_information_is_known_but_empty(): void
	{
		$this->answer(array( 'address' => '', 'phone' => null, 'hours' => array( 'x' ) ));

		$this->assertSame(array(
			'address' => '',
			'phone'   => '',
			'hours'   => '',
			'lat'     => null,
			'lng'     => null,
		), mhmrentiva_get_location_details(1));
	}

	/**
	 * @dataProvider bad_positions
	 * @param mixed $lat
	 * @param mixed $lng
	 */
	public function test_a_position_is_whole_or_absent($lat, $lng): void
	{
		$this->answer(array( 'lat' => $lat, 'lng' => $lng ));

		$details = mhmrentiva_get_location_details(1);

		$this->assertNull($details['lat']);
		$this->assertNull($details['lng']);
	}

	/** @return array<string, array{mixed, mixed}> */
	public static function bad_positions(): array
	{
		return array(
			'half'         => array( 41.0, null ),
			'other half'   => array( null, 29.0 ),
			'latitude'     => array( 90.1, 29.0 ),
			'longitude'    => array( 41.0, -180.1 ),
			'text'         => array( 'north', 29.0 ),
			'not a number' => array( NAN, 29.0 ),
		);
	}

	public function test_the_equator_and_the_edges_are_positions(): void
	{
		$this->answer(array( 'lat' => 0, 'lng' => '-180' ));

		$details = mhmrentiva_get_location_details(1);

		$this->assertSame(0.0, $details['lat']);
		$this->assertSame(-180.0, $details['lng']);
	}

	/** @dataProvider not_details */
	public function test_an_answer_that_is_not_details_is_no_details($answer): void
	{
		$this->answer($answer);

		$this->assertSame(array(), mhmrentiva_get_location_details(1));
	}

	/** @return array<string, array{mixed}> */
	public static function not_details(): array
	{
		return array(
			'empty' => array( array() ),
			'null'  => array( null ),
			'text'  => array( 'Moda' ),
			'false' => array( false ),
		);
	}
}
