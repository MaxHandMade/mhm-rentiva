<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Vehicle;

use MHMRentiva\Admin\Core\Utilities\DatabaseCleaner;
use MHMRentiva\Admin\Vehicle\Meta\SideImage;
use MHMRentiva\Admin\Vehicle\Meta\VehicleMeta;
use WP_UnitTestCase;

/**
 * The optional side view of a vehicle: who may store it, when a theme gets it,
 * and that no other writer of the vehicle screen touches it.
 */
final class SideImageTest extends WP_UnitTestCase
{
	private const KEY = '_mhmrentiva_side_image';

	private int $admin;
	private int $owner;
	private int $other;
	private int $vehicle;

	public function setUp(): void
	{
		parent::setUp();
		$this->admin   = (int) self::factory()->user->create(array( 'role' => 'administrator' ));
		$this->owner   = (int) self::factory()->user->create(array( 'role' => 'author' ));
		$this->other   = (int) self::factory()->user->create(array( 'role' => 'author' ));
		$this->vehicle = $this->vehicle($this->owner);
		wp_set_current_user($this->owner);
	}

	public function tearDown(): void
	{
		$_POST = array();
		parent::tearDown();
	}

	private function vehicle(int $author): int
	{
		return (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish', 'post_author' => $author ));
	}

	private function image(int $author, int $parent = 0, string $mime = 'image/png'): int
	{
		return (int) self::factory()->attachment->create_object(array(
			'file'           => 'image/png' === $mime ? 'side.png' : 'paper.pdf',
			'post_mime_type' => $mime,
			'post_author'    => $author,
			'post_parent'    => $parent,
		));
	}

	/** Straight to the database, as an older version or an integration may have left it. */
	private function plant(int $post, int $image): void
	{
		global $wpdb;
		$wpdb->insert($wpdb->postmeta, array( 'post_id' => $post, 'meta_key' => self::KEY, 'meta_value' => (string) $image ));
		wp_cache_delete($post, 'post_meta');
	}

	private function before_init(callable $do): mixed
	{
		global $wp_actions;
		$count = $wp_actions['init'];
		unset($wp_actions['init']);
		try {
			return $do();
		} finally {
			$wp_actions['init'] = $count;
		}
	}

	// ------------------------------------------------------------- reading

	public function test_a_theme_gets_the_owners_picture(): void
	{
		$this->assertSame(0, mhmrentiva_get_side_image_id($this->vehicle));

		$image = $this->image($this->owner);
		update_post_meta($this->vehicle, self::KEY, $image);
		$this->assertSame($image, mhmrentiva_get_side_image_id($this->vehicle));

		wp_delete_attachment($image, true);
		$this->assertSame(0, mhmrentiva_get_side_image_id($this->vehicle), 'Deleted from the library.');
	}

	public function test_what_the_site_may_not_show_is_not_given(): void
	{
		$stranger = $this->image($this->other);
		$this->plant($this->vehicle, $stranger);
		$this->assertSame(0, SideImage::id($this->vehicle), 'An upload of another ordinary user.');

		wp_update_post(array( 'ID' => $stranger, 'post_author' => $this->owner ));
		$this->assertSame($stranger, SideImage::id($this->vehicle));

		$veto = static fn(bool $allowed, int $id): bool => $stranger !== $id && $allowed;
		add_filter('mhmrentiva_gallery_attachment_allowed', $veto, 10, 2);
		$this->assertSame(0, SideImage::id($this->vehicle), 'A private document.');

		$attached = $this->vehicle($this->owner);
		$this->plant($attached, $this->image(0, $attached));
		$this->assertNotSame(0, SideImage::id($attached), 'Uploaded to this vehicle, by nobody.');

		$paper = $this->vehicle($this->owner);
		$this->plant($paper, $this->image($this->owner, 0, 'application/pdf'));
		$this->assertSame(0, SideImage::id($paper), 'Not a picture.');

		$post = (int) self::factory()->post->create(array( 'post_author' => $this->owner ));
		$this->plant($post, $this->image($this->owner, $post));
		$this->assertSame(0, SideImage::id($post), 'Not a vehicle.');
	}

	public function test_nothing_is_judged_before_the_add_ons_are_loaded(): void
	{
		$image = $this->image($this->owner);
		$this->assertFalse($this->before_init(fn() => update_post_meta($this->vehicle, self::KEY, $image)));
		$this->assertSame('', get_post_meta($this->vehicle, self::KEY, true));

		update_post_meta($this->vehicle, self::KEY, $image);
		$this->assertSame(0, $this->before_init(fn() => SideImage::id($this->vehicle)));
		$this->before_init(fn() => update_post_meta($this->vehicle, self::KEY, -1));
		$this->assertSame('-1', get_post_meta($this->vehicle, self::KEY, true), 'Clearing is never blocked.');
	}

	// ------------------------------------------------------------- writing

	public function test_an_owner_cannot_store_somebody_elses_picture(): void
	{
		$own      = $this->image($this->owner);
		$stranger = $this->image($this->other);

		$this->assertFalse(add_post_meta($this->vehicle, self::KEY, $stranger, true));
		update_post_meta($this->vehicle, self::KEY, $own);
		$this->assertFalse(update_post_meta($this->vehicle, self::KEY, $stranger));
		$this->assertFalse(update_post_meta($this->vehicle, self::KEY, 'a side view'));
		$this->assertSame((string) $own, get_post_meta($this->vehicle, self::KEY, true));

		wp_set_current_user(0);
		$this->assertFalse(update_post_meta($this->vehicle, self::KEY, $stranger), 'An importer.');
		$this->assertNotFalse(update_post_meta($this->vehicle, self::KEY, $this->image(0)));
	}

	/**
	 * A picture an administrator stored under one key is "already there" for
	 * that key only: the owner may not carry it to the other.
	 *
	 * @testWith ["_thumbnail_id", "_mhmrentiva_side_image"]
	 *           ["_mhmrentiva_side_image", "_thumbnail_id"]
	 */
	public function test_one_key_does_not_vouch_for_the_other(string $stored, string $written): void
	{
		$editors = $this->image($this->admin);
		wp_set_current_user($this->admin);
		update_post_meta($this->vehicle, $stored, $editors);

		wp_set_current_user($this->owner);
		$this->assertFalse(update_post_meta($this->vehicle, $written, $editors));
		$this->assertSame('', get_post_meta($this->vehicle, $written, true));
	}

	// ------------------------------------------------------------- the box

	private function submit(array $fields): void
	{
		$_POST = $fields + array( 'mhmrentiva_side_image_nonce' => wp_create_nonce('mhmrentiva_side_image_nonce') );
		SideImage::save($this->vehicle);
	}

	public function test_the_box_saves_and_clears(): void
	{
		$image = $this->image($this->owner);

		$this->submit(array( 'mhmrentiva_side_image' => (string) $image ));
		$this->assertSame($image, SideImage::id($this->vehicle));

		$this->submit(array());
		$this->assertSame($image, SideImage::id($this->vehicle), 'A save without the field leaves it.');
		$this->submit(array( 'mhmrentiva_side_image' => '', 'mhmrentiva_side_image_nonce' => 'x' ));
		$this->assertSame($image, SideImage::id($this->vehicle), 'No nonce.');
		wp_set_current_user($this->other);
		$this->submit(array( 'mhmrentiva_side_image' => '' ));
		$this->assertSame($image, SideImage::id($this->vehicle), 'Not allowed to edit the vehicle.');

		wp_set_current_user($this->owner);
		$this->submit(array( 'mhmrentiva_side_image' => '' ));
		$this->assertFalse(metadata_exists('post', $this->vehicle, self::KEY));
	}

	private function box(): string
	{
		ob_start();
		SideImage::render(get_post($this->vehicle));
		return (string) ob_get_clean();
	}

	public function test_the_box_says_when_the_site_does_not_show_the_picture(): void
	{
		$this->assertStringNotContainsString('Not shown on the site', $this->box());

		$this->plant($this->vehicle, $this->image($this->other));
		$html = $this->box();
		$this->assertStringContainsString('Not shown on the site', $html);
		$this->assertStringContainsString('name="mhmrentiva_side_image" value=""', $html);
		$this->assertStringNotContainsString('side.png', $html, 'The file itself is not shown to the editor either.');
	}

	// ------------------------------------------------------- its neighbours

	/**
	 * A detail an old site named "side_image" has the box's own key.
	 *
	 * @testWith ["mhmrentiva_custom_details"]
	 *           ["mhmrentiva_vehicle_details"]
	 */
	public function test_a_detail_of_the_same_name_does_not_write_it(string $option): void
	{
		wp_set_current_user($this->admin);
		$image = $this->image($this->admin);
		update_post_meta($this->vehicle, self::KEY, $image);
		update_option($option, array( 'side_image' => 'Side image' ));

		$_POST = array(
			'mhmrentiva_vehicle_meta_nonce' => wp_create_nonce('mhmrentiva_vehicle_meta_action'),
			'mhmrentiva_side_image'         => '',
		);
		VehicleMeta::save_meta($this->vehicle, get_post($this->vehicle));

		$this->assertSame($image, SideImage::id($this->vehicle));
	}

	public function test_the_database_cleanup_knows_the_key(): void
	{
		$known = new \ReflectionMethod(DatabaseCleaner::class, 'get_valid_meta_keys');

		$this->assertContains(self::KEY, $known->invoke(null));
	}
}
