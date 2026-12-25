<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Frontend\Rvs;

use WP_UnitTestCase;

/**
 * Two rules a theme's own sheet or a narrow container breaks when they go
 * missing; nothing else in the suite sees a layout.
 */
final class NarrowContainerCssTest extends WP_UnitTestCase
{
	private function css(string $file): string
	{
		return (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(MHMRENTIVA_PLUGIN_PATH . 'assets/css/' . $file));
	}

	public function test_the_review_strip_stays_inside_its_shell_without_a_raw_scrollbar(): void
	{
		$css = $this->css('rvs/rvs-reviews.css');

		$this->assertDoesNotMatchRegularExpression('/margin-inline:\s*calc\([^;]*-\s*1\s*\)/', $css, 'A negative margin leaves a shell whose padding the theme removed.');
		$this->assertMatchesRegularExpression('/--carousel \.rvs-testimonials__items \{[^}]*scrollbar-width: none;/', $css);
		$this->assertStringContainsString('.rvs-testimonials--carousel .rvs-testimonials__items::-webkit-scrollbar', $css);
	}

	public function test_the_cart_photo_cell_takes_its_grid_area(): void
	{
		// woocommerce-blocktheme.css: `.woocommerce-page .woocommerce-cart-form .product-thumbnail { width: 120px }`.
		$this->assertMatchesRegularExpression('/tr\.cart_item td\.product-thumbnail \{\s*grid-area: thumb;\s*width: auto;\s*\}/', $this->css('frontend/rvs-checkout.css'));
	}
}
