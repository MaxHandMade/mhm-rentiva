<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Core;

use WP_UnitTestCase;

/**
 * A page keeps the shortcode of an add-on that is no longer active: a visitor
 * must not read the tag.
 *
 * @covers \MHMRentiva\Admin\Core\ShortcodeServiceProvider::hide_unknown_tags
 */
final class UnknownShortcodeTagsTest extends WP_UnitTestCase
{
	public function setUp(): void
	{
		parent::setUp();
		wp_set_current_user(0);
	}

	public function test_a_visitor_does_not_read_a_tag_nothing_registered(): void
	{
		$html = $this->shown('Before [rentiva_no_such_tag title="x"] between [rentiva_no_such_tag] inside [/rentiva_no_such_tag] after');

		$this->assertStringNotContainsString('rentiva_no_such_tag', $html);
		$this->assertMatchesRegularExpression('/Before\s+between\s+inside\s+after/', $html, 'The page\'s own words stay.');
	}

	public function test_a_page_builder_that_prints_its_own_output_is_covered(): void
	{
		$builder = static fn (): string => '<div class="builder">[rentiva_no_such_tag]</div>';
		add_filter('the_content', $builder, 9);
		$html = $this->shown('anything');
		remove_filter('the_content', $builder, 9);

		$this->assertStringContainsString('<div class="builder"></div>', $html);
	}

	public function test_who_edits_the_page_still_sees_the_tag(): void
	{
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'editor' )));

		$this->assertStringContainsString('[rentiva_no_such_tag]', $this->shown('[rentiva_no_such_tag]'));
	}

	public function test_other_tags_are_left_alone(): void
	{
		add_shortcode('rentiva_known_here', static fn (): string => 'known output');
		$html = $this->shown('[other_plugin_tag] [rentiva_known_here] [rentiva_no_such_tag] [[rentiva_no_such_tag]]');
		remove_shortcode('rentiva_known_here');

		$this->assertStringContainsString('[other_plugin_tag]', $html);
		$this->assertStringContainsString('known output', $html);
		$this->assertSame(1, substr_count($html, 'rentiva_no_such_tag'), 'Only the one written to be read stays.');
	}

	private function shown(string $content): string
	{
		return (string) apply_filters('the_content', $content);
	}
}
