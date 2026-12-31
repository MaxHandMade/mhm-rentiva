<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Frontend\Rvs;

use MHMRentiva\Tests\Support\RvsTokenFile;
use WP_UnitTestCase;

/**
 * The edge of a control tells a visitor where to type or tap, so it needs 3:1
 * against the white it stands on (WCAG 1.4.11). The quiet divider line does not
 * reach that, and must not come back as a control's edge.
 */
final class RvsFieldLineContrastTest extends WP_UnitTestCase
{
	public function test_field_line_reaches_three_to_one_on_white_surfaces(): void
	{
		$line = RvsTokenFile::resolve('--rvs-field-line');
		foreach (array( '--rvs-surface', '--rvs-raised' ) as $surface) {
			$this->assertGreaterThanOrEqual(3.0, RvsTokenFile::contrast($line, RvsTokenFile::resolve($surface)), $surface);
		}
	}

	public function test_hover_is_darker_than_the_field_line(): void
	{
		$this->assertLessThan(
			RvsTokenFile::luminance(RvsTokenFile::resolve('--rvs-field-line')),
			RvsTokenFile::luminance(RvsTokenFile::resolve('--rvs-field-line-hover'))
		);
	}

	/** @return array<string,array{0:string,1:string,2:string}> */
	public static function controls(): array
	{
		return array(
			'input'            => array( 'rvs/rvs-primitives.css', '.rvs-shell .rvs-input', '--rvs-field-line' ),
			'input hover'      => array( 'rvs/rvs-primitives.css', '.rvs-shell .rvs-input:hover', '--rvs-field-line-hover' ),
			'option'           => array( 'rvs/rvs-forms.css', '.rvs-shell .rvs-option', '--rvs-field-line' ),
			'option hover'     => array( 'rvs/rvs-forms.css', '.rvs-shell .rvs-option:hover', '--rvs-field-line-hover' ),
			'stepper'          => array( 'rvs/rvs-forms.css', '.rvs-shell .rvs-stepper', '--rvs-field-line' ),
			'segments'         => array( 'rvs/rvs-forms.css', '.rvs-shell .rvs-seg', '--rvs-field-line' ),
			'segment divider'  => array( 'rvs/rvs-forms.css', '.rvs-shell .rvs-seg--choice > label + label', '--rvs-field-line' ),
			'vehicle password' => array( 'rvs/rvs-vehicle.css', '.rvs-shell .rvs-vd-locked input[type="password"]', '--rvs-field-line' ),
			'calendar vehicle' => array( 'frontend/rvs-availability.css', '.rvs-shell .rvs-availability__option', '--rvs-field-line' ),
			'checkout field'   => array( 'frontend/rvs-checkout.css', 'body.rvs-rental .woocommerce .input-text', '--rvs-field-line' ),
			'checkout select'  => array( 'frontend/rvs-checkout.css', 'body.rvs-rental .woocommerce .select2-container .select2-selection--single', '--rvs-field-line' ),
			'validated field'  => array( 'frontend/rvs-checkout.css', 'body.rvs-rental .woocommerce form .form-row.woocommerce-validated .input-text', '--rvs-field-line' ),
			'payment method'   => array( 'frontend/rvs-checkout.css', 'body.rvs-rental .woocommerce #payment ul.payment_methods li', '--rvs-field-line' ),
		);
	}

	/** @dataProvider controls */
	public function test_control_edge_uses_the_field_line(string $file, string $selector, string $token): void
	{
		$css = (string) file_get_contents(MHMRENTIVA_PLUGIN_DIR . 'assets/css/' . $file); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test reads a shipped asset.
		$css = (string) preg_replace('!/\*.*?\*/!s', '', $css);
		preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);

		$edges = array();
		foreach ($rules as $rule) {
			$selectors = array_map('trim', explode(',', $rule[1]));
			if (in_array($selector, $selectors, true) && preg_match_all('/border(?:-color|-inline-start)?:[^;]*var\((--rvs-[a-z-]+)/', $rule[2], $m)) {
				$edges = array_merge($edges, $m[1]);
			}
		}
		$this->assertSame(array( $token ), $edges, $selector);
	}
}
