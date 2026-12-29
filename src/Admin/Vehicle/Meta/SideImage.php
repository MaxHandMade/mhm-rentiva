<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Vehicle\Meta;

use MHMRentiva\Admin\Core\MetaKeys;
use MHMRentiva\Admin\Core\Utilities\CacheManager;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * The vehicle seen from the side: one optional picture that themes read with
 * mhmrentiva_get_side_image_id(). The plugin's own pages do not show it.
 *
 * Which pictures may be stored and shown is the featured image's rule
 * (VehicleGallery), so another user's upload or a private document stays out.
 */
final class SideImage {

	private const FIELD = 'mhmrentiva_side_image';
	private const NONCE = 'mhmrentiva_side_image_nonce';

	public static function register(): void
	{
		add_action('add_meta_boxes_mhmrentiva_vehicle', array( self::class, 'add_box' ));
		add_action('admin_enqueue_scripts', array( self::class, 'enqueue' ));
		add_action('save_post_mhmrentiva_vehicle', array( self::class, 'save' ));
	}

	/**
	 * The picture's attachment id, or 0: none, deleted, or not to be shown.
	 */
	public static function id(int $vehicle_id): int
	{
		if (! self::is_ready() || 'mhmrentiva_vehicle' !== get_post_type($vehicle_id)) {
			return 0;
		}

		$id = self::stored($vehicle_id);

		return $id > 0 && VehicleGallery::is_displayable_image($vehicle_id, $id) ? $id : 0;
	}

	/**
	 * Write guard of the key, on `update_post_metadata` and `add_post_metadata`.
	 *
	 * @param mixed  $check      Short-circuit value from earlier filters.
	 * @param int    $object_id  Post ID.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value Value about to be stored.
	 * @return mixed `$check` unchanged to allow, `false` to reject.
	 */
	public static function guard($check, int $object_id, string $meta_key, $meta_value)
	{
		if (MetaKeys::VEHICLE_SIDE_IMAGE !== $meta_key) {
			return $check;
		}

		$clears = '' === $meta_value || ( is_numeric($meta_value) && in_array( (int) $meta_value, array( 0, -1 ), true) );
		if (! $clears && ! self::is_ready()) {
			return false;
		}

		return VehicleGallery::guard_single_image($check, $object_id, $meta_key, $meta_value);
	}

	public static function add_box(): void
	{
		add_meta_box('mhmrentiva_vehicle_side_image', __('Side view', 'mhm-rentiva'), array( self::class, 'render' ), 'mhmrentiva_vehicle', 'side', 'low');
	}

	public static function enqueue(): void
	{
		global $post_type, $pagenow;
		if ('mhmrentiva_vehicle' !== $post_type || ! in_array($pagenow, array( 'post.php', 'post-new.php' ), true)) {
			return;
		}

		wp_enqueue_media();
		wp_enqueue_script('mhm-rentiva-vehicle-side-image', MHMRENTIVA_PLUGIN_URL . 'assets/js/admin/vehicle-side-image.js', array( 'media-views' ), MHMRENTIVA_VERSION, true);
	}

	public static function render(\WP_Post $post): void
	{
		$id     = self::id($post->ID);
		$hidden = 0 === $id && self::stored($post->ID) > 0;
		$url    = $id > 0 ? (string) wp_get_attachment_image_url($id, 'medium') : '';

		wp_nonce_field(self::NONCE, self::NONCE, false);
		?>
		<div class="mhm-side-image" data-title="<?php esc_attr_e('Side view', 'mhm-rentiva'); ?>" data-button="<?php esc_attr_e('Set side view', 'mhm-rentiva'); ?>">
			<input type="hidden" name="<?php echo esc_attr(self::FIELD); ?>" value="<?php echo $id > 0 ? esc_attr( (string) $id) : ''; ?>" />
			<?php if ($hidden) : ?>
				<p class="mhm-thumbnail-hidden">
					<span class="dashicons dashicons-hidden" aria-hidden="true"></span>
					<strong><?php esc_html_e('Not shown on the site', 'mhm-rentiva'); ?></strong><br />
					<?php esc_html_e('This picture will be removed when the vehicle is saved.', 'mhm-rentiva'); ?>
				</p>
			<?php endif; ?>
			<div class="mhm-side-image-chosen hide-if-no-js" <?php echo $id > 0 ? '' : 'hidden'; ?>>
				<button type="button" class="button-link mhm-side-image-change" aria-describedby="mhm-side-image-hint"><img src="<?php echo esc_url($url); ?>" alt="<?php esc_attr_e('Side view', 'mhm-rentiva'); ?>" /></button>
				<p class="howto" id="mhm-side-image-hint"><?php esc_html_e('Click the image to edit or update', 'mhm-rentiva'); ?></p>
				<p><button type="button" class="button-link button-link-delete mhm-side-image-remove"><?php esc_html_e('Remove side view', 'mhm-rentiva'); ?></button></p>
			</div>
			<p class="mhm-side-image-empty hide-if-no-js" <?php echo $id > 0 ? 'hidden' : ''; ?>>
				<button type="button" class="button-link mhm-side-image-set"><?php esc_html_e('Set side view', 'mhm-rentiva'); ?></button>
			</p>
			<p class="description"><?php esc_html_e('A transparent PNG or WebP. The car should face right, its wheels touching the bottom edge. Some themes show the vehicle with this picture; without it they use the vehicle image.', 'mhm-rentiva'); ?></p>
		</div>
		<?php
	}

	/**
	 * Saved with the vehicle; a save without the box (quick edit, import, a
	 * front-end form) leaves the picture alone.
	 */
	public static function save(int $post_id): void
	{
		$nonce = isset($_POST[ self::NONCE ]) ? sanitize_text_field(wp_unslash( (string) $_POST[ self::NONCE ])) : '';
		if (! wp_verify_nonce($nonce, self::NONCE) || ! isset($_POST[ self::FIELD ])) {
			return;
		}
		if (! current_user_can('edit_post', $post_id) || wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) {
			return;
		}

		$id = absint(wp_unslash($_POST[ self::FIELD ]));
		if ($id > 0) {
			update_post_meta($post_id, MetaKeys::VEHICLE_SIDE_IMAGE, $id);
		} else {
			delete_post_meta($post_id, MetaKeys::VEHICLE_SIDE_IMAGE);
		}
		CacheManager::clear_vehicle_cache($post_id);
	}

	private static function stored(int $vehicle_id): int
	{
		$value = get_post_meta($vehicle_id, MetaKeys::VEHICLE_SIDE_IMAGE, true);

		return is_numeric($value) ? (int) $value : 0;
	}

	/**
	 * Whether every add-on had its say: the filter that keeps private documents
	 * out of pictures is added while plugins load, so nothing is judged before `init`.
	 */
	private static function is_ready(): bool
	{
		return did_action('init') > 0;
	}
}
