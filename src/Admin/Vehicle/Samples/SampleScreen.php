<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Vehicle\Samples;

if (! defined('ABSPATH')) {
	exit;
}

use MHMRentiva\Admin\Core\AssetManager;
use MHMRentiva\Admin\Vehicle\PostType\Vehicle;

/**
 * Where an owner meets the sample vehicles in the admin: the "Sample" label
 * and the notice on the vehicle list, and the "Delete the sample vehicles"
 * screen (React), which the setup wizard draws in place of a step.
 */
final class SampleScreen {

	private const SCRIPT_HANDLE = 'mhm-rentiva-react-sample-vehicles';

	public static function register(): void
	{
		add_filter('display_post_states', array( self::class, 'post_state' ), 10, 2);
		add_action('admin_notices', array( self::class, 'list_notice' ));
	}

	/**
	 * "Sample" beside the title on the vehicle list.
	 *
	 * @param array<string, string>|mixed $states
	 * @param \WP_Post|mixed              $post
	 * @return array<string, string>|mixed
	 */
	public static function post_state($states, $post)
	{
		if (is_array($states) && $post instanceof \WP_Post && Vehicle::POST_TYPE === $post->post_type && SampleVehicles::is_sample( (int) $post->ID)) {
			$states['mhmrentiva_sample'] = __('Sample', 'mhm-rentiva');
		}
		return $states;
	}

	/**
	 * One notice above the vehicle list while samples are on the site.
	 */
	public static function list_notice(): void
	{
		$screen = function_exists('get_current_screen') ? get_current_screen() : null;
		if (! $screen || 'edit-' . Vehicle::POST_TYPE !== $screen->id || ! current_user_can('manage_options')) {
			return;
		}

		$count = SampleVehicles::count();
		if ($count <= 0) {
			return;
		}

		$text = sprintf(
			/* translators: %s: number of sample vehicles. */
			_n(
				'There is %s sample vehicle on the site. Visitors see it but cannot rent it.',
				'There are %s sample vehicles on the site. Visitors see them but cannot rent them.',
				$count,
				'mhm-rentiva'
			),
			number_format_i18n($count)
		);

		echo '<div class="notice notice-info mhm-sample-vehicles-notice"><p>' . esc_html($text) . ' <a href="' . esc_url(SampleVehicles::screen_url()) . '">' . esc_html__('Delete the samples', 'mhm-rentiva') . '</a></p></div>';
	}

	/**
	 * The screen's script and what the REST routes do not carry.
	 *
	 * @param string $back_url Where "Back" leads: the wizard's last step.
	 */
	public static function enqueue(string $back_url): void
	{
		AssetManager::enqueue_react_page('sample-vehicles');

		wp_enqueue_style(
			'mhm-rentiva-sample-vehicles',
			MHMRENTIVA_PLUGIN_URL . 'build/admin/sample-vehicles.css',
			// The stylesheet reads ui-core tokens, declared on .mhmui-admin by the kit.
			array( 'mhmuicore-admin' ),
			AssetManager::get_file_version('build/admin/sample-vehicles.css')
		);

		wp_localize_script(
			self::SCRIPT_HANDLE,
			'mhmRentivaSampleVehicles',
			array(
				'backUrl' => $back_url,
			)
		);
	}

	public static function render(): void
	{
		echo '<div id="mhm-sample-vehicles-root"></div>';
	}
}
