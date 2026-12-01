<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Frontend\Card;

use MHMRentiva\Admin\Core\Utilities\Templates;
use WP_UnitTestCase;

/**
 * The cards print an add-on's "who provides this car" line, and nothing
 * without one.
 *
 * @coversNothing
 */
final class VehicleCardDealerLineTest extends WP_UnitTestCase
{
	private int $vehicle_id;

	public function setUp(): void
	{
		parent::setUp();
		$this->vehicle_id = self::factory()->post->create(
			array(
				'post_type'   => 'mhmrentiva_vehicle',
				'post_status' => 'publish',
			)
		);
		update_post_meta($this->vehicle_id, '_mhmrentiva_price_per_day', '1000');
	}

	public function tearDown(): void
	{
		remove_all_filters('mhmrentiva_vehicle_card_dealer_line');
		parent::tearDown();
	}

	/**
	 * @return array<string, array{0: string, 1: string}> Template, marker class.
	 */
	public static function cards(): array
	{
		return array(
			'standard card' => array( 'partials/rvs-vehicle-card', 'rvs-card__dealer' ),
			'classic card'  => array( 'partials/vehicle-card', 'mhm-card-dealer' ),
		);
	}

	private function render(string $template): string
	{
		return Templates::render(
			$template,
			array(
				'vehicle' => array(
					'id'           => $this->vehicle_id,
					'title'        => 'Hyundai Tucson',
					'permalink'    => 'http://example.org/arac/tucson/',
					'image'        => array( 'id' => 0, 'url' => '', 'alt' => '' ),
					'category'     => array( 'name' => 'SUV' ),
					'availability' => array( 'is_available' => true ),
					'booking_url'  => 'http://example.org/rezervasyon/',
				),
				'atts'    => array(),
				'layout'  => 'grid',
			),
			true
		);
	}

	/**
	 * @dataProvider cards
	 */
	public function test_prints_the_filter_output_under_the_title(string $template, string $marker): void
	{
		$seen = array();
		add_filter(
			'mhmrentiva_vehicle_card_dealer_line',
			static function ( $line, $vehicle_id ) use ( &$seen ) {
				$seen = array( $line, $vehicle_id );
				return '<strong>Acme Rentals</strong><script>alert(1)</script>';
			},
			10,
			2
		);

		$html = $this->render($template);

		$this->assertSame(array( '', $this->vehicle_id ), $seen);
		$this->assertStringContainsString($marker, $html);
		$this->assertStringContainsString('<strong>Acme Rentals</strong>', $html);
		$this->assertStringNotContainsString('<script>', $html, 'The value passes through wp_kses_post().');
		$this->assertLessThan(strpos($html, $marker), strpos($html, 'Hyundai Tucson'));
	}

	/**
	 * @dataProvider cards
	 */
	public function test_prints_nothing_without_a_filter_value(string $template, string $marker): void
	{
		$this->assertStringNotContainsString($marker, $this->render($template));

		add_filter('mhmrentiva_vehicle_card_dealer_line', static fn(): string => '');
		$this->assertStringNotContainsString($marker, $this->render($template));
	}
}
