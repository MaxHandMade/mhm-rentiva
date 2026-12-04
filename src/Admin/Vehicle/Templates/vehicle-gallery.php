<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Template-scope variables are local render context.
declare(strict_types=1);

/**
 * Vehicle Gallery Template
 *
 * @package MHMRentiva
 *
 * @var \WP_Post $post
 * @var int $max_gallery_images How many images the gallery may hold.
 * @var array<int, array{id:int,url:string,alt:string,title:string,shown:bool}> $gallery_images Normalised entries; `shown` false = the site does not show it.
 */

// Security check
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Template variables are passed from VehicleGallery::render_gallery_meta_box()
// $post, $gallery_images
?>

<div class="mhm-vehicle-gallery-container">
	
	<!-- Gallery Header -->
	<div class="mhm-gallery-header">
		<h4 class="mhm-gallery-title">
			<span class="dashicons dashicons-format-gallery"></span>
			<?php esc_html_e( 'Vehicle Gallery', 'mhm-rentiva' ); ?>
		</h4>
		<button type="button" class="mhm-gallery-add-btn">
			<span class="dashicons dashicons-plus-alt2"></span>
			<?php esc_html_e( 'Add Image', 'mhm-rentiva' ); ?>
		</button>
	</div>

	<!-- Bulk Delete Toolbar -->
	<div class="gallery-bulk-toolbar" id="mhm-gallery-bulk-toolbar" style="display:none;">
		<label class="gallery-select-all-label">
			<input type="checkbox" id="mhm-gallery-select-all">
			<?php esc_html_e( 'Select All', 'mhm-rentiva' ); ?>
		</label>
		<button type="button" id="mhm-gallery-bulk-delete" class="button button-small gallery-bulk-delete-btn" disabled>
			<?php esc_html_e( 'Delete Selected', 'mhm-rentiva' ); ?>
			(<span id="mhm-gallery-selected-count">0</span>)
		</button>
	</div>

	<!-- Gallery Grid -->
	<div class="mhm-gallery-grid" id="vehicle-gallery-grid">
		<?php if ( ! empty( $gallery_images ) ) : ?>
			<?php foreach ( $gallery_images as $index => $image ) : ?>
				<div class="mhm-gallery-item<?php echo $image['shown'] ? '' : ' is-hidden-on-site'; ?>" data-image-id="<?php echo esc_attr( (string) $image['id'] ); ?>">
					<input type="checkbox" class="gallery-item-checkbox" value="<?php echo esc_attr( (string) $image['id'] ); ?>">
					<div class="mhm-gallery-item-inner">
						<?php if ( $image['shown'] ) : ?>
						<img src="<?php echo esc_url( $image['url'] ); ?>"
							alt="<?php echo esc_attr( $image['alt'] ); ?>"
							title="<?php echo esc_attr( $image['title'] ); ?>" />
						<?php else : ?>
						<div class="mhm-gallery-item-hidden">
							<span class="dashicons dashicons-hidden" aria-hidden="true"></span>
							<span class="mhm-gallery-item-hidden-label"><?php esc_html_e( 'Not shown on the site', 'mhm-rentiva' ); ?></span>
							<span class="screen-reader-text"><?php esc_html_e( 'This image is not shown on the site and will be removed when the gallery is saved.', 'mhm-rentiva' ); ?></span>
						</div>
						<?php endif; ?>
						<div class="mhm-gallery-item-overlay">
							<div class="mhm-gallery-item-actions">
								<button type="button" 
										class="mhm-gallery-remove-btn" 
										data-image-id="<?php echo esc_attr( (string) $image['id'] ); ?>"
										title="<?php esc_attr_e( 'Remove Image', 'mhm-rentiva' ); ?>">
									<span class="dashicons dashicons-trash"></span>
								</button>
							</div>
						</div>
						<div class="mhm-gallery-item-number"><?php echo esc_html( $index + 1 ); ?></div>
					</div>
				</div>
			<?php endforeach; ?>
		<?php endif; ?>
	</div>

	<!-- Empty Gallery Message -->
	<?php if ( empty( $gallery_images ) ) : ?>
		<div class="mhm-gallery-no-images">
			<span class="dashicons dashicons-format-gallery"></span>
			<p><?php esc_html_e( 'No images added yet', 'mhm-rentiva' ); ?></p>
			<p><?php esc_html_e( 'Add images for vehicle gallery', 'mhm-rentiva' ); ?></p>
		</div>
	<?php endif; ?>

	<!-- Loading Indicator -->
	<div class="mhm-gallery-loading">
		<span class="dashicons dashicons-update"></span>
		<?php esc_html_e( 'Loading...', 'mhm-rentiva' ); ?>
	</div>

	<!-- Gallery Information -->
	<div class="mhm-gallery-info">
		<p class="description">
			<span class="dashicons dashicons-info"></span>
			<?php
			echo esc_html(
				sprintf(
					/* translators: %d: how many images one vehicle's gallery may hold. */
					_n(
						'You can add up to %d image. You can drag and drop images to reorder them.',
						'You can add up to %d images. You can drag and drop images to reorder them.',
						$max_gallery_images,
						'mhm-rentiva'
					),
					$max_gallery_images
				)
			);
			?>
		</p>
	</div>

	<!-- Hidden Input for Form Submission -->
	<input type="hidden" 
			name="mhmrentiva_gallery_images" 
			id="mhmrentiva_gallery_images" 
			value="<?php echo esc_attr( wp_json_encode( $gallery_images ) ); ?>" />
	
	<!-- Nonce for Security -->
	<?php wp_nonce_field( 'mhmrentiva_gallery_images', 'mhmrentiva_gallery_images_nonce' ); ?>

</div>
