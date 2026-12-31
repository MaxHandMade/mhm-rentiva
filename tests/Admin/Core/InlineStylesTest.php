<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Core;

use MHMRentiva\Admin\Core\AssetManager;
use WP_UnitTestCase;

/**
 * A visitor's page waits for as few of our stylesheets as WordPress allows:
 * core prints the small ones inside the page when it knows their file.
 */
final class InlineStylesTest extends WP_UnitTestCase
{
	private mixed $styles;

	public function set_up(): void
	{
		parent::set_up();
		$this->styles         = $GLOBALS['wp_styles'] ?? null;
		$GLOBALS['wp_styles'] = new \WP_Styles();
		AssetManager::register_core_styles();
	}

	public function tear_down(): void
	{
		$GLOBALS['wp_styles'] = $this->styles;
		parent::tear_down();
	}

	/** The whole way a page goes: a sheet that joins at the usual moment is already in time. */
	public function test_a_sheet_that_joins_at_the_usual_moment_is_printed_inside_the_page(): void
	{
		// Core's old emoji hook warns or not depending on the tests that ran before.
		remove_action('wp_print_styles', 'print_emoji_styles');
		$join = array( AssetManager::class, 'enqueue_rvs_styles' );
		add_action('wp_enqueue_scripts', $join, 50);
		$html = get_echo('wp_head');
		remove_action('wp_enqueue_scripts', $join, 50);

		$this->assertStringContainsString('mhm-rentiva-rvs-shell-inline-css', $html);
		$this->assertSame(0, has_action('wp_footer', array( AssetManager::class, 'offer_styles_for_inlining' )));
		$this->assertSame(1, has_action('wp_footer', 'wp_maybe_inline_styles'));
	}

	public function test_a_queued_sheet_and_the_ones_it_needs_name_their_file(): void
	{
		AssetManager::enqueue_rvs_styles();
		AssetManager::offer_styles_for_inlining();

		foreach (array( 'tokens', 'shell', 'primitives' ) as $part) {
			$this->assertFileExists( (string) wp_styles()->get_data('mhm-rentiva-rvs-' . $part, 'path'), $part);
		}
		$this->assertFalse(wp_styles()->get_data('mhm-rentiva-rvs-card', 'path'), 'a sheet nothing asked for is left alone');
	}

	/** The cascade is the same as before: base layers first. */
	public function test_the_order_of_the_sheets_does_not_change(): void
	{
		AssetManager::enqueue_rvs_vehicle_styles();
		AssetManager::enqueue_core_css();
		$before = clone wp_styles();
		$before->all_deps($before->queue);

		AssetManager::offer_styles_for_inlining();
		wp_styles()->all_deps(wp_styles()->queue);

		$this->assertSame($before->to_do, wp_styles()->to_do);
	}

	public function test_small_sheets_are_printed_inside_the_page(): void
	{
		AssetManager::enqueue_rvs_styles();
		AssetManager::offer_styles_for_inlining();
		wp_maybe_inline_styles();
		ob_start();
		wp_styles()->do_items();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString('mhm-rentiva-rvs-shell-inline-css', $html);
		$this->assertStringNotContainsString('rvs-shell.css?', $html);
	}

	public function test_another_plugins_sheet_is_not_touched(): void
	{
		wp_enqueue_style('somebody-else', content_url('plugins/somebody/style.css'), array(), '1');
		AssetManager::offer_styles_for_inlining();
		$this->assertFalse(wp_styles()->get_data('somebody-else', 'path'));
	}

	public function test_a_visitors_page_does_not_load_the_admin_notice_sheet(): void
	{
		AssetManager::enqueue_core_css();
		$this->assertFalse(wp_style_is('mhm-rentiva-notice-placement', 'enqueued'));

		set_current_screen('dashboard');
		AssetManager::enqueue_core_css();
		$this->assertTrue(wp_style_is('mhm-rentiva-notice-placement', 'enqueued'));
		set_current_screen('front');
	}
}
