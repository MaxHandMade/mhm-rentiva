<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Frontend;

use MHMRentiva\Admin\Core\ShortcodeUrlManager;
use WP_UnitTestCase;

/**
 * A page may hold only a reference: a block theme's page is one
 * `<!-- wp:pattern -->`, a synced pattern is one `<!-- wp:block -->`. What it
 * shows is not in its post_content, so links to it went to the home page.
 *
 * @covers \MHMRentiva\Admin\Core\ShortcodeUrlManager
 */
final class PatternPageDetectionTest extends WP_UnitTestCase
{
	private const TAG = 'rentiva_booking_form';

	/** @var list<string> */
	private array $patterns = array();

	public function set_up(): void
	{
		parent::set_up();
		wp_cache_flush();
		ShortcodeUrlManager::clear_cache();
	}

	public function tear_down(): void
	{
		array_map( 'unregister_block_pattern', $this->patterns );
		ShortcodeUrlManager::clear_cache();
		parent::tear_down();
	}

	private function pattern( string $slug, string $content ): string
	{
		register_block_pattern( $slug, array( 'title' => $slug, 'content' => $content ) );
		$this->patterns[] = $slug;

		return '<!-- wp:pattern {"slug":"' . $slug . '"} /-->';
	}

	private function page( string $content, string $status = 'publish', string $type = 'page' ): int
	{
		return self::factory()->post->create( array( 'post_type' => $type, 'post_status' => $status, 'post_content' => $content ) );
	}

	public function test_a_page_that_is_only_a_pattern_is_found(): void
	{
		$page = $this->page( $this->pattern( 'qa/booking', '<!-- wp:shortcode -->[rentiva_booking_form]<!-- /wp:shortcode -->' ) );

		$this->assertSame( $page, ShortcodeUrlManager::get_page_id( self::TAG ) );
	}

	public function test_a_rentiva_block_in_a_pattern_is_found(): void
	{
		$page = $this->page( $this->pattern( 'qa/booking-block', '<!-- wp:mhm-rentiva/booking-form /-->' ) );

		$this->assertSame( $page, ShortcodeUrlManager::get_page_id( self::TAG ) );
	}

	public function test_a_pattern_inside_a_pattern_is_followed(): void
	{
		$inner = $this->pattern( 'qa/inner', '[rentiva_booking_form]' );
		$page  = $this->page( $this->pattern( 'qa/outer', '<!-- wp:group -->' . $inner . '<!-- /wp:group -->' ) );

		$this->assertSame( $page, ShortcodeUrlManager::get_page_id( self::TAG ) );
	}

	public function test_a_synced_pattern_is_followed(): void
	{
		$block = $this->page( '[rentiva_booking_form]', 'publish', 'wp_block' );
		$page  = $this->page( '<!-- wp:block {"ref":' . $block . '} /-->' );

		$this->assertSame( $page, ShortcodeUrlManager::get_page_id( self::TAG ) );
	}

	public function test_patterns_that_hold_each_other_end(): void
	{
		$a = '<!-- wp:pattern {"slug":"qa/a"} /-->';
		$b = $this->pattern( 'qa/b', $a );
		$this->pattern( 'qa/a', $b );
		$this->page( $a );

		$this->assertNull( ShortcodeUrlManager::get_page_id( self::TAG ) );
	}

	public function test_another_pattern_and_a_draft_are_not_the_page(): void
	{
		$booking = $this->pattern( 'qa/booking', '[rentiva_booking_form]' );
		$this->page( $booking, 'draft' );
		$this->page( $this->pattern( 'qa/other', '[rentiva_contact]' ) );
		$this->page( '<!-- wp:pattern {"slug":"qa/unknown"} /-->' );

		$this->assertNull( ShortcodeUrlManager::get_page_id( self::TAG ) );
	}

	public function test_a_page_with_the_shortcode_itself_wins(): void
	{
		$own = $this->page( '[rentiva_booking_form]' );
		$this->page( $this->pattern( 'qa/booking', '[rentiva_booking_form]' ) );

		$this->assertSame( $own, ShortcodeUrlManager::get_page_id( self::TAG ) );
	}

	public function test_the_page_is_found_as_soon_as_it_is_saved(): void
	{
		$pattern = $this->pattern( 'qa/booking', '[rentiva_booking_form]' );
		$this->assertNull( ShortcodeUrlManager::get_page_id( self::TAG ) );

		$page = $this->page( $pattern );
		$this->assertSame( $page, ShortcodeUrlManager::get_page_id( self::TAG ), 'the remembered miss goes when a pattern page is saved' );
	}

	/** An add-on's page is looked up here too, and its shortcode is not in the list of this plugin. */
	public function test_the_page_of_an_add_on_is_found_as_soon_as_it_is_saved(): void
	{
		$this->assertNull( ShortcodeUrlManager::get_page_id( 'rentiva_qa_add_on' ) );

		$page = $this->page( '[rentiva_qa_add_on]' );
		$this->assertSame( $page, ShortcodeUrlManager::get_page_id( 'rentiva_qa_add_on' ) );
	}

	public function test_a_page_with_a_rentiva_block_is_found_as_soon_as_it_is_saved(): void
	{
		$this->assertNull( ShortcodeUrlManager::get_page_id( self::TAG ) );

		$page = $this->page( '<!-- wp:mhm-rentiva/booking-form /-->' );
		$this->assertSame( $page, ShortcodeUrlManager::get_page_id( self::TAG ) );
	}

	public function test_a_changed_synced_pattern_is_read_again(): void
	{
		$block = $this->page( 'nothing yet', 'publish', 'wp_block' );
		$page  = $this->page( '<!-- wp:block {"ref":' . $block . '} /-->' );
		$this->assertNull( ShortcodeUrlManager::get_page_id( self::TAG ) );

		wp_update_post( array( 'ID' => $block, 'post_content' => '[rentiva_booking_form]' ) );
		$this->assertSame( $page, ShortcodeUrlManager::get_page_id( self::TAG ) );
	}

	public function test_another_theme_brings_other_patterns(): void
	{
		$page = $this->page( $this->pattern( 'qa/booking', '[rentiva_booking_form]' ) );
		$this->assertSame( $page, ShortcodeUrlManager::get_page_id( self::TAG ) );

		unregister_block_pattern( array_pop( $this->patterns ) );
		do_action( 'switch_theme' );
		$this->assertNull( ShortcodeUrlManager::get_page_id( self::TAG ) );
	}

	public function test_a_page_that_no_longer_shows_the_pattern_is_dropped(): void
	{
		$page = $this->page( $this->pattern( 'qa/booking', '[rentiva_booking_form]' ) );
		$this->assertSame( $page, ShortcodeUrlManager::get_page_id( self::TAG ) );

		wp_update_post( array( 'ID' => $page, 'post_content' => '' ) );
		$this->assertNull( ShortcodeUrlManager::get_page_id( self::TAG ) );
	}

	public function test_a_synced_pattern_with_a_password_shows_nothing(): void
	{
		$block = $this->page( '[rentiva_booking_form]', 'publish', 'wp_block' );
		wp_update_post( array( 'ID' => $block, 'post_password' => 'qa' ) );
		$this->page( '<!-- wp:block {"ref":' . $block . '} /-->' );

		$this->assertNull( ShortcodeUrlManager::get_page_id( self::TAG ) );
	}

	/** The account endpoints ask at init 5, a theme registers its patterns at init 10, the vehicle address rule asks after that. */
	public function test_an_answer_given_before_the_patterns_does_not_stay_and_does_not_change(): void
	{
		$page = $this->page( $this->pattern( 'qa/booking', '[rentiva_booking_form]' ) );
		$asked = array();
		$ask   = static function () use ( &$asked ): void {
			$asked[] = ShortcodeUrlManager::get_page_id( self::TAG );
		};

		$hooks                       = $GLOBALS['wp_filter']['init'] ?? null;
		$GLOBALS['wp_filter']['init'] = new \WP_Hook();
		add_action( 'init', $ask, 5 );
		add_action( 'init', $ask, 15 );
		do_action( 'init' );
		do_action( 'init' );
		$GLOBALS['wp_filter']['init'] = $hooks;

		$this->assertSame( array( null, $page, null, $page ), $asked, 'an endpoint slug that depended on the cache would move between requests' );
		$this->assertSame( $page, ShortcodeUrlManager::get_page_id( self::TAG ) );
	}

	/** A vehicle's address is built on the details page, so its rule must know that page too. */
	public function test_the_vehicle_address_rule_is_registered_after_the_patterns(): void
	{
		$at = array();
		foreach ( $GLOBALS['wp_filter']['init']->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && 'register_vehicle_rewrite_rules' === $callback['function'][1] ) {
					$at[] = $priority;
				}
			}
		}

		$this->assertSame( array( 998 ), $at, 'after every pattern, before the rules are flushed at 999' );
	}

	/** WordPress reads any white space in a block comment. */
	public function test_white_space_in_the_comment_does_not_matter(): void
	{
		$other = $this->page( 'nothing', 'publish', 'wp_block' );
		$block = $this->page( '[rentiva_booking_form]', 'publish', 'wp_block' );
		$page  = $this->page( '<!--  wp:block  {"ref":' . $other . "}  /-->\n<!-- wp:block\t{\"ref\":" . $block . '} /-->' );

		$this->assertSame( $page, ShortcodeUrlManager::get_page_id( self::TAG ) );
	}

	public function test_a_reference_written_as_text_is_the_same_pattern(): void
	{
		$block = $this->page( '[rentiva_booking_form]', 'publish', 'wp_block' );
		$page  = $this->page( '<!-- wp:block {"ref":"' . $block . '"} /-->' );

		$this->assertSame( $page, ShortcodeUrlManager::get_page_id( self::TAG ) );
	}
}
