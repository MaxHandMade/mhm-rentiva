<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Vehicle\Samples;

use MHMRentiva\Admin\Core\Utilities\DatabaseCleaner;
use MHMRentiva\Admin\Setup\SetupWizard;
use MHMRentiva\Admin\Vehicle\Samples\SampleScreen;
use MHMRentiva\Admin\Vehicle\Samples\SampleVehicles;
use WP_UnitTestCase;

/**
 * Where the owner meets the samples in the admin: the label and the notice on
 * the vehicle list, and the delete screen the setup wizard draws.
 *
 * @covers \MHMRentiva\Admin\Vehicle\Samples\SampleScreen
 * @covers \MHMRentiva\Admin\Setup\SetupWizard
 */
final class SampleScreenTest extends WP_UnitTestCase
{
	private const HANDLE = 'mhm-rentiva-react-sample-vehicles';

	public function setUp(): void
	{
		parent::setUp();
		wp_set_current_user((int) self::factory()->user->create(array( 'role' => 'administrator' )));
	}

	public function tearDown(): void
	{
		unset($_GET['view'], $_GET['step'], $GLOBALS['current_screen'], $GLOBALS['title']);
		wp_dequeue_script(self::HANDLE);
		wp_deregister_script(self::HANDLE);
		wp_dequeue_style('mhm-rentiva-sample-vehicles');
		remove_all_filters('mhmrentiva_setup_steps');
		wp_set_current_user(0);
		parent::tearDown();
	}

	// ---- Helpers --------------------------------------------------------

	private function sample(string $key): int
	{
		$id = SampleVehicles::create(
			array(
				'token' => 'r4nd0mrun',
				'key'   => $key,
				'title' => 'Sample ' . $key,
				'price' => 1500,
			),
			array()
		);
		$this->assertIsInt($id);
		return (int) $id;
	}

	private function notice(string $screen = 'edit-mhmrentiva_vehicle'): string
	{
		set_current_screen($screen);
		ob_start();
		SampleScreen::list_notice();
		return (string) ob_get_clean();
	}

	private function page(): string
	{
		$reflection = new \ReflectionClass(SetupWizard::class);
		// wp-admin sets the page title before a screen is drawn.
		$GLOBALS['title'] = 'Setup Wizard';
		ob_start();
		$reflection->newInstanceWithoutConstructor()->render_page();
		return (string) ob_get_clean();
	}

	// ---- The vehicle list -----------------------------------------------

	public function test_sample_is_labelled_on_the_vehicle_list_and_the_owners_vehicle_is_not(): void
	{
		$sample = get_post($this->sample('a'));
		$own    = get_post((int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle' )));

		$this->assertSame(array( 'mhmrentiva_sample' => 'Sample' ), SampleScreen::post_state(array(), $sample));
		$this->assertSame(array(), SampleScreen::post_state(array(), $own));
		$this->assertSame(array( 'draft' => 'Draft' ), SampleScreen::post_state(array( 'draft' => 'Draft' ), $own));
	}

	public function test_label_is_registered_where_the_list_table_asks(): void
	{
		SampleScreen::register();
		$sample = get_post($this->sample('a'));

		$states = apply_filters('display_post_states', array(), $sample);
		remove_filter('display_post_states', array( SampleScreen::class, 'post_state' ));
		remove_action('admin_notices', array( SampleScreen::class, 'list_notice' ));

		$this->assertArrayHasKey('mhmrentiva_sample', $states);
	}

	/**
	 * The vehicle list draws its own "Vehicle" column in place of WordPress's
	 * title column, the only place WordPress prints a post's states.
	 *
	 * @dataProvider list_faces
	 */
	public function test_label_is_drawn_on_the_vehicle_list(string $face): void
	{
		require_once ABSPATH . 'wp-admin/includes/template.php';
		SampleScreen::register();
		$sample = $this->sample('a');
		$own    = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_title' => 'Skoda Octavia' ));
		$draft  = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'draft' ));

		$html = array();
		foreach (array( 'sample' => $sample, 'own' => $own, 'draft' => $draft ) as $name => $id) {
			ob_start();
			if ('list' === $face) {
				\MHMRentiva\Admin\Vehicle\ListTable\VehicleColumns::render('mhmrentiva_vehicle', $id);
			} else {
				( new \ReflectionMethod(\MHMRentiva\Admin\Vehicle\ListTable\VehicleColumns::class, 'render_vehicle_card') )->invoke(null, $id);
			}
			$html[ $name ] = (string) ob_get_clean();
		}
		remove_filter('display_post_states', array( SampleScreen::class, 'post_state' ));
		remove_action('admin_notices', array( SampleScreen::class, 'list_notice' ));

		$this->assertStringContainsString('<span class="rv-vhl-state-badge">Sample</span>', $html['sample']);
		$this->assertStringNotContainsString('rv-vhl-state-badge', $html['own']);
		// WordPress's own states come with it, as on every other list.
		$this->assertStringContainsString('<span class="rv-vhl-state-badge">Draft</span>', $html['draft']);
		$this->assertStringNotContainsString('Sample', $html['draft']);
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function list_faces(): array
	{
		return array(
			'the list'  => array( 'list' ),
			'the cards' => array( 'cards' ),
		);
	}

	public function test_notice_counts_the_samples_and_links_to_the_delete_screen(): void
	{
		$this->sample('a');
		$this->sample('b');
		wp_trash_post($this->sample('c'));

		$html = $this->notice();

		$this->assertStringContainsString('There are 2 sample vehicles on the site.', $html);
		$this->assertStringContainsString('page=mhm-rentiva-setup', $html);
		$this->assertStringContainsString('view=samples', $html);
		$this->assertStringContainsString('Delete the samples', $html);
	}

	public function test_notice_speaks_of_one_vehicle_in_the_singular(): void
	{
		$this->sample('a');

		$this->assertStringContainsString('There is 1 sample vehicle on the site.', $this->notice());
	}

	public function test_no_notice_without_samples(): void
	{
		self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle' ));

		$this->assertSame('', $this->notice());
	}

	public function test_no_notice_on_another_list(): void
	{
		$this->sample('a');

		$this->assertSame('', $this->notice('edit-mhmrentiva_booking'));
		$this->assertSame('', $this->notice('edit-post'));
	}

	public function test_no_notice_for_someone_who_cannot_delete_them(): void
	{
		$this->sample('a');
		wp_set_current_user((int) self::factory()->user->create(array( 'role' => 'editor' )));

		$this->assertSame('', $this->notice());
	}

	// ---- The delete screen in the wizard --------------------------------

	public function test_wizard_draws_the_delete_screen_in_place_of_the_step(): void
	{
		$_GET['view'] = 'samples';
		$_GET['step'] = 'system';

		$html = $this->page();

		$this->assertStringContainsString('id="mhm-sample-vehicles-root"', $html);
		// The first step's own content is not drawn under it.
		$this->assertStringNotContainsString('mhm-setup-badge', $html);
		// The bar shows the end of the setup, whatever `step` says.
		$this->assertMatchesRegularExpression('/<li class="[^"]*current[^"]*" aria-current="step">(?:(?!<\/li>).)*step=summary/s', $html);
	}

	public function test_wizard_without_the_view_draws_its_step(): void
	{
		$_GET['step'] = 'system';

		$html = $this->page();

		$this->assertStringNotContainsString('mhm-sample-vehicles-root', $html);
		$this->assertStringContainsString('mhm-setup-badge', $html);
	}

	public function test_another_view_value_draws_the_step(): void
	{
		$_GET['view'] = 'samples2';
		$_GET['step'] = 'system';

		$this->assertStringNotContainsString('mhm-sample-vehicles-root', $this->page());
	}

	public function test_delete_screen_loads_its_script_and_not_the_steps(): void
	{
		$ran = 0;
		add_filter(
			'mhmrentiva_setup_steps',
			static function (array $steps) use (&$ran): array {
				$steps['theme_last'] = array(
					'id'          => 'theme_last',
					'label'       => 'Theme step',
					'render'      => static function (): void {
						echo 'theme step';
					},
					'is_complete' => '__return_false',
					'save'        => null,
					'capability'  => 'manage_options',
					'enqueue'     => static function () use (&$ran): void {
						++$ran;
					},
				);
				return $steps;
			}
		);
		$_GET['view'] = 'samples';
		$_GET['step'] = 'theme_last';

		SetupWizard::enqueue_assets('mhm-rentiva_page_mhm-rentiva-setup');

		$this->assertSame(0, $ran, 'the step\'s own assets were loaded under the delete screen');
		$this->assertTrue(wp_script_is(self::HANDLE, 'enqueued'));
		$data = (string) wp_scripts()->get_data(self::HANDLE, 'data');
		$this->assertStringContainsString('mhmRentivaSampleVehicles', $data);
		// "Back" leads to the last step of the setup, the theme's when it adds one.
		$this->assertMatchesRegularExpression('/"backUrl":"[^"]*step=theme_last"/', $data);
	}

	public function test_back_leads_to_the_last_step_whatever_step_the_address_names(): void
	{
		$_GET['view'] = 'samples';
		$_GET['step'] = 'system';

		SetupWizard::enqueue_assets('mhm-rentiva_page_mhm-rentiva-setup');

		$this->assertMatchesRegularExpression('/"backUrl":"[^"]*step=summary"/', (string) wp_scripts()->get_data(self::HANDLE, 'data'));
	}

	public function test_step_loads_its_own_assets_without_the_view(): void
	{
		$_GET['step'] = 'system';

		SetupWizard::enqueue_assets('mhm-rentiva_page_mhm-rentiva-setup');

		$this->assertFalse(wp_script_is(self::HANDLE, 'enqueued'));
	}

	public function test_delete_screen_script_is_not_loaded_on_another_admin_page(): void
	{
		$_GET['view'] = 'samples';

		SetupWizard::enqueue_assets('edit.php');

		$this->assertFalse(wp_script_is(self::HANDLE, 'enqueued'));
	}

	// ---- The marks survive the database cleaner -------------------------

	public function test_cleaner_knows_the_sample_marks(): void
	{
		$keys = DatabaseCleaner::valid_meta_keys();

		$this->assertContains(SampleVehicles::META, $keys);
		$this->assertContains(SampleVehicles::META_HASH, $keys);
	}
}
