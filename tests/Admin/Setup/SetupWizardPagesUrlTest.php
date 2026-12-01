<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Setup;

use MHMRentiva\Admin\Setup\SetupWizard;
use WP_UnitTestCase;

/**
 * Step 2's URL column must name the address "Create Missing Pages" really
 * produces (a missing page) or the page's real address (a present one) —
 * not a fixed /rentiva/... path that no button creates.
 *
 * @covers \MHMRentiva\Admin\Setup\SetupWizard
 */
final class SetupWizardPagesUrlTest extends WP_UnitTestCase
{
	public function set_up(): void
	{
		parent::set_up();
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));
		$this->set_permalink_structure('/%postname%/');
	}

	/** @param mixed ...$args */
	private function call(string $method, ...$args)
	{
		$reflection = new \ReflectionMethod(SetupWizard::class, $method);
		$reflection->setAccessible(true);
		return $reflection->invoke(null, ...$args);
	}

	private function render_pages_step(): string
	{
		ob_start();
		$this->call('render_step_pages');
		return (string) ob_get_clean();
	}

	/** @return array<string, mixed> */
	private function booking_form_page(): array
	{
		foreach ((array) $this->call('get_required_pages') as $page) {
			if ('rentiva_booking_form' === $page['shortcode']) {
				return $page;
			}
		}
		$this->fail('Booking form page missing from the required list.');
	}

	public function test_no_row_names_the_uncreated_rentiva_parent(): void
	{
		$this->assertStringNotContainsString('/rentiva/', $this->render_pages_step());
	}

	public function test_missing_page_shows_the_slug_create_will_use(): void
	{
		$expected = '/' . sanitize_title($this->booking_form_page()['label']) . '/';
		$this->assertStringContainsString('<code>' . esc_html($expected) . '</code>', $this->render_pages_step());
	}

	public function test_shown_address_matches_the_created_page(): void
	{
		$page  = $this->booking_form_page();
		$shown = (string) $this->call('page_url_for', $page);

		$post_id = $this->call('create_page', $page);
		$this->assertIsInt($post_id);
		$this->assertSame(wp_make_link_relative(get_permalink($post_id)), $shown);
	}

	public function test_taken_slug_shows_the_suffixed_address(): void
	{
		$page = $this->booking_form_page();
		self::factory()->post->create(array(
			'post_type'   => 'page',
			'post_status' => 'publish',
			'post_title'  => 'Unrelated',
			'post_name'   => sanitize_title($page['label']),
		));

		$shown   = (string) $this->call('page_url_for', $page);
		$post_id = $this->call('create_page', $page);
		$this->assertSame(wp_make_link_relative(get_permalink($post_id)), $shown);
	}

	/**
	 * A bare [shortcode] sits in the theme's content width (TT5: 645 px, the
	 * vehicles list measured 565 px of a 1440 px window); the plugin's own
	 * block with "align":"wide" takes the wide size (1325 px measured).
	 */
	public function test_created_pages_are_wide_rentiva_blocks_the_wizard_finds_again(): void
	{
		foreach ((array) $this->call('get_required_pages') as $page) {
			$post_id = $this->call('create_page', $page);
			$this->assertIsInt($post_id, $page['shortcode']);

			$block = 'mhm-rentiva/' . str_replace('_', '-', substr($page['shortcode'], strlen('rentiva_')));
			$this->assertSame(
				'<!-- wp:' . $block . ' {"align":"wide"} /-->',
				get_post_field('post_content', $post_id),
				$page['shortcode']
			);
			$this->assertNotNull(\WP_Block_Type_Registry::get_instance()->get_registered($block), $block . ' is not a registered block');

			wp_cache_delete('page_id_' . $page['shortcode'], 'mhmrentiva_shortcodes');
			$this->assertSame($post_id, $this->call('locate_shortcode_page', $page['shortcode']), $page['shortcode']);
		}
	}

	/**
	 * Plain permalinks: a new page's address is ?page_id=N, unknown until it
	 * exists, and /slug/ would 404. Show no address rather than a wrong one.
	 */
	public function test_plain_permalinks_show_no_address_for_a_missing_page(): void
	{
		$this->set_permalink_structure('');
		$this->assertSame('—', $this->call('page_url_for', $this->booking_form_page()));
	}

	public function test_plain_permalinks_show_a_present_page_by_its_id_address(): void
	{
		$this->set_permalink_structure('');
		$post_id = self::factory()->post->create(array( 'post_type' => 'page', 'post_status' => 'publish' ));

		$this->assertSame(wp_make_link_relative(get_permalink($post_id)), $this->call('page_url_for', $this->booking_form_page(), $post_id));
		$this->assertStringContainsString('page_id=' . $post_id, (string) $this->call('page_url_for', $this->booking_form_page(), $post_id));
	}

	public function test_present_page_shows_its_real_address(): void
	{
		$page    = $this->booking_form_page();
		$post_id = self::factory()->post->create(array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'Book a car',
			'post_name'    => 'book-a-car',
			'post_content' => '[rentiva_booking_form]',
		));

		$this->assertSame(wp_make_link_relative(get_permalink($post_id)), $this->call('page_url_for', $page, $post_id));
	}
}
