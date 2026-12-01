<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Frontend;

use MHMRentiva\Frontend\PreviewSamples;
use MHMRentiva\Frontend\RenderContext;
use MHMRentiva\Tests\Support\RequestSimulator;
use MHMRentiva\Tests\Support\ResetsRenderContext;
use WP_UnitTestCase;

/**
 * The sticky comparison band belongs to the live page. In an editor preview it
 * would show the editor's own selection and sit over the block's filters.
 */
final class SearchResultsPreviewBandTest extends WP_UnitTestCase
{
	use ResetsRenderContext {
		tear_down as private reset_context_and_tear_down;
	}

	public function set_up(): void
	{
		parent::set_up();
		$this->assertTrue(defined('ELEMENTOR_VERSION'), 'Elementor is not loaded; a preview cannot be entered.');
		RenderContext::reset();
		PreviewSamples::reset();
		add_filter('mhmrentiva_shortcode_html_cache_enabled', '__return_false', 999);
	}

	public function tear_down(): void
	{
		\Elementor\Plugin::$instance->editor->set_edit_mode(false);
		remove_filter('mhmrentiva_shortcode_html_cache_enabled', '__return_false', 999);
		$this->reset_context_and_tear_down();
	}

	private function render(): string
	{
		RequestSimulator::new_request();
		return do_shortcode('[rentiva_search_results]');
	}

	public function test_the_live_page_draws_the_band(): void
	{
		$this->assertStringContainsString('data-rvs-compare-band', $this->render());
	}

	public function test_an_editor_preview_does_not(): void
	{
		\Elementor\Plugin::$instance->editor->set_edit_mode(true);

		$html = $this->render();

		$this->assertNotSame('', trim($html));
		$this->assertStringNotContainsString('data-rvs-compare-band', $html);
	}
}
