<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Vehicle\Samples;

use MHMRentiva\Admin\Vehicle\Meta\VehicleGallery;
use MHMRentiva\Admin\Vehicle\Samples\SampleVehicles;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * Sample vehicles: made once per key, told apart from the owner's vehicles,
 * and deleted only while nobody has changed or booked them.
 *
 * @covers \MHMRentiva\Admin\Vehicle\Samples\SampleVehicles
 */
final class SampleVehiclesTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;

	private const CATEGORY = 'mhmrentiva_vehicle_category';

	/** Queries holding this text fail; '' breaks none. */
	private string $broken = '';

	public function setUp(): void
	{
		parent::setUp();
		wp_set_current_user((int) self::factory()->user->create(array( 'role' => 'administrator' )));
	}

	public function tearDown(): void
	{
		remove_all_filters('pre_delete_post');
		remove_filter('query', array( $this, 'break_query' ));
		$GLOBALS['wpdb']->suppress_errors(false);
		remove_all_filters('pre_option_woocommerce_custom_orders_table_enabled');
		$this->remove_added_uploads();
		wp_set_current_user(0);
		parent::tearDown();
	}

	// ---- Helpers --------------------------------------------------------

	/**
	 * @param array<string, mixed> $over
	 * @return array<string, mixed>
	 */
	private function record(string $key = 'bmw-320i', array $over = array()): array
	{
		return array_merge(
			array(
				'token'        => 'r4nd0mrun',
				'key'          => $key,
				'title'        => 'BMW 320i M Sport ' . $key,
				'content'      => "<!-- wp:paragraph -->\n<p>A sports sedan with room for five.</p>\n<!-- /wp:paragraph -->",
				'excerpt'      => 'A sports sedan with room for five.',
				'category'     => 'Sedan',
				'brand'        => 'BMW',
				'model'        => '320i M Sport',
				'year'         => 2022,
				'price'        => 3200,
				'seats'        => 5,
				'transmission' => 'auto',
				'fuel'         => 'petrol',
				'features'     => array( 'air_conditioning', 'bluetooth', 'navigation', 'cruise_control' ),
				'featured'     => true,
			),
			$over
		);
	}

	/**
	 * @return list<int>
	 */
	private function images(int $count = 2): array
	{
		$ids = array();
		for ($i = 0; $i < $count; $i++) {
			$ids[] = (int) self::factory()->attachment->create_upload_object(DIR_TESTDATA . '/images/canola.jpg');
		}
		return $ids;
	}

	/**
	 * @param array<string, mixed> $over
	 */
	private function sample(string $key = 'bmw-320i', array $over = array(), ?array $images = null): int
	{
		$id = SampleVehicles::create($this->record($key, $over), $images ?? $this->images());
		$this->assertIsInt($id);
		return $id;
	}

	/**
	 * From here on the database answers every query holding $needle with an error.
	 */
	private function break_queries(string $needle): void
	{
		$this->broken = $needle;
		$GLOBALS['wpdb']->suppress_errors(true);
		add_filter('query', array( $this, 'break_query' ));
	}

	public function break_query(string $sql): string
	{
		return str_contains($sql, $this->broken) ? 'SELECT broken FROM' : $sql;
	}

	private function booking(int $vehicle_id, string $status = 'publish', string $key = '_mhmrentiva_vehicle_id'): int
	{
		$id = (int) self::factory()->post->create(
			array(
				'post_type'   => 'mhmrentiva_booking',
				'post_status' => $status,
			)
		);
		update_post_meta($id, $key, $vehicle_id);
		return $id;
	}

	/**
	 * An order whose line carries the booking the customer asked for, as the
	 * cart writes it before any booking exists.
	 */
	private function order_for(int $vehicle_id): \WC_Order
	{
		$this->require_woocommerce();
		$order = wc_create_order(array( 'status' => 'pending' ));
		$item  = new \WC_Order_Item_Product();
		$item->set_product($this->ensure_booking_product('100'));
		$item->set_quantity(1);
		$item->add_meta_data(
			'_mhmrentiva_booking_data',
			array(
				'vehicle_id'  => $vehicle_id,
				'pickup_date' => '2027-03-16',
			)
		);
		$order->add_item($item);
		$order->save();
		return $order;
	}

	/**
	 * @param list<array{id:int,title:string}> $rows
	 * @return list<int>
	 */
	private function ids(array $rows): array
	{
		return array_map('intval', array_column($rows, 'id'));
	}

	// ---- create ---------------------------------------------------------

	public function test_create_is_idempotent_by_key(): void
	{
		$images = $this->images();
		$first  = $this->sample('bmw-320i', array(), $images);
		$second = SampleVehicles::create($this->record('bmw-320i', array( 'token' => 'another-run', 'price' => 1 )), $images);

		$this->assertSame($first, $second);
		$this->assertSame(1, SampleVehicles::count());
		$this->assertSame('3200.00', number_format((float) get_post_meta($first, '_mhmrentiva_price_per_day', true), 2, '.', ''));
	}

	public function test_created_vehicle_is_active_rental_with_price_terms_and_gallery(): void
	{
		$images = $this->images(3);
		$id     = $this->sample('bmw-320i', array(), $images);
		$post   = get_post($id);

		$this->assertSame('mhmrentiva_vehicle', $post->post_type);
		$this->assertSame('publish', $post->post_status);
		$this->assertStringNotContainsString('mhmrentiva_sample', $post->post_name);
		$this->assertSame('bmw-320i', get_post_meta($id, SampleVehicles::META, true));
		$this->assertTrue(SampleVehicles::is_sample($id));
		$this->assertSame('rental', get_post_meta($id, '_mhmrentiva_vehicle_service_type', true));
		$this->assertSame('active', get_post_meta($id, '_mhmrentiva_vehicle_status', true));
		$this->assertSame(3200.0, (float) get_post_meta($id, '_mhmrentiva_price_per_day', true));
		$this->assertSame('BMW', get_post_meta($id, '_mhmrentiva_brand', true));
		$this->assertSame('320i M Sport', get_post_meta($id, '_mhmrentiva_model', true));
		$this->assertSame(2022, (int) get_post_meta($id, '_mhmrentiva_year', true));
		$this->assertSame(5, (int) get_post_meta($id, '_mhmrentiva_seats', true));
		$this->assertSame('auto', get_post_meta($id, '_mhmrentiva_transmission', true));
		$this->assertSame('petrol', get_post_meta($id, '_mhmrentiva_fuel_type', true));
		$this->assertSame('1', get_post_meta($id, '_mhmrentiva_featured', true));
		$this->assertSame(array( 'air_conditioning', 'bluetooth', 'navigation', 'cruise_control' ), get_post_meta($id, '_mhmrentiva_features', true));

		$this->assertSame(array( 'Sedan' ), wp_get_object_terms($id, self::CATEGORY, array( 'fields' => 'names' )));
		$this->assertSame($images[0], (int) get_post_thumbnail_id($id));
		$this->assertSame(array( $images[1], $images[2] ), array_map(array( VehicleGallery::class, 'entry_id' ), VehicleGallery::get_gallery_images($id)));
		$this->assertTrue(VehicleGallery::is_displayable_image($id, $images[1]));
	}

	public function test_text_keeps_its_backslash_and_quote(): void
	{
		$id = $this->sample('odd', array( 'title' => 'C:\\Fleet "A" O\'Neil', 'brand' => 'A\\B' ));

		$this->assertSame('C:\\Fleet "A" O\'Neil', get_post($id)->post_title);
		$this->assertSame('A\\B', get_post_meta($id, '_mhmrentiva_brand', true));
	}

	public function test_record_without_key_or_title_is_refused(): void
	{
		$this->assertWPError(SampleVehicles::create($this->record('', array()), array()));
		$this->assertWPError(SampleVehicles::create($this->record('x', array( 'title' => '' )), array()));
		$this->assertSame(0, SampleVehicles::count());
	}

	public function test_unfinished_draft_is_picked_up_by_its_exact_name(): void
	{
		$draft = (int) self::factory()->post->create(
			array(
				'post_type'   => 'mhmrentiva_vehicle',
				'post_status' => 'draft',
				'post_name'   => 'mhmrentiva_sample_r4nd0mrun_bmw-320i',
			)
		);
		// The owner's own draft, named alike under another token: not ours.
		$owner = (int) self::factory()->post->create(
			array(
				'post_type'   => 'mhmrentiva_vehicle',
				'post_status' => 'draft',
				'post_name'   => 'mhmrentiva_sample_other_bmw-320i',
			)
		);

		$id = $this->sample('bmw-320i');

		$this->assertSame($draft, $id);
		$this->assertSame('publish', get_post_status($id));
		$this->assertSame('draft', get_post_status($owner));
		$this->assertFalse(SampleVehicles::is_sample($owner));
		$this->assertSame(array( $id ), $this->ids(SampleVehicles::groups()['deletable']));
	}

	// ---- groups ---------------------------------------------------------

	/**
	 * The fingerprint is written before the vehicle is published. A run that stopped
	 * between the two left a draft that every later run took for a finished vehicle.
	 */
	public function test_a_draft_whose_publishing_failed_is_published_by_the_next_run(): void
	{
		$record = $this->record('p');
		$refuse = static fn ($empty, $post) => 'publish' === ( $post['post_status'] ?? '' ) ? true : $empty;
		add_filter('wp_insert_post_empty_content', $refuse, 10, 2);
		$this->assertWPError(SampleVehicles::create($record, array()));
		remove_filter('wp_insert_post_empty_content', $refuse, 10);

		$left = get_posts(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'draft', 'fields' => 'ids', 'meta_key' => SampleVehicles::META, 'meta_value' => 'p' ));
		$this->assertCount(1, $left, 'the stopped run left its draft');

		$this->assertSame($left[0], SampleVehicles::create($record, array()));
		$this->assertSame('publish', get_post_status($left[0]));
	}

	/** The owner changed the draft: it is theirs now, and no run may write over it. */
	public function test_a_stopped_draft_the_owner_edited_is_left_alone(): void
	{
		$record = $this->record('q');
		$refuse = static fn ($empty, $post) => 'publish' === ( $post['post_status'] ?? '' ) ? true : $empty;
		add_filter('wp_insert_post_empty_content', $refuse, 10, 2);
		SampleVehicles::create($record, array());
		remove_filter('wp_insert_post_empty_content', $refuse, 10);

		$left = get_posts(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'draft', 'fields' => 'ids', 'meta_key' => SampleVehicles::META, 'meta_value' => 'q' ));
		wp_update_post(array( 'ID' => $left[0], 'post_title' => 'My own car' ));

		$this->assertSame($left[0], SampleVehicles::create($record, array()));
		$this->assertSame('draft', get_post_status($left[0]));
		$this->assertSame('My own car', get_the_title($left[0]));
	}

	public function test_untouched_sample_is_deletable_after_a_plain_resave(): void
	{
		$id = $this->sample();

		// What the edit screen writes back when nothing was changed.
		wp_update_post(array( 'ID' => $id, 'post_content' => "<!-- wp:paragraph -->\r\n<p>A sports sedan with room for five.</p>\r\n<!-- /wp:paragraph -->" ));
		update_post_meta($id, '_mhmrentiva_price_per_day', '3200.00');
		update_post_meta($id, '_mhmrentiva_seats', 5);
		update_post_meta($id, '_mhmrentiva_year', '2022');
		update_post_meta($id, '_mhmrentiva_features', array( 'navigation', 'air_conditioning', 'cruise_control', 'bluetooth' ));
		update_post_meta($id, '_mhmrentiva_rating_average', '4.5');
		// Fields the sample never had, as the screen stores them when left alone.
		foreach (array( 'availability', 'color', 'deposit', 'license_plate', 'mileage', 'vehicle_max_big_luggage' ) as $empty) {
			update_post_meta($id, '_mhmrentiva_' . $empty, '');
		}
		update_post_meta($id, '_mhmrentiva_doors', 4);
		update_post_meta($id, '_mhmrentiva_engine_size', 0.0);
		update_post_meta($id, '_mhmrentiva_equipment', array());
		update_post_meta($id, '_mhmrentiva_custom_details', array());
		update_post_meta($id, '_mhmrentiva_removed_details', array());
		update_post_meta($id, '_mhmrentiva_details_order', array( 'brand', 'model' ));
		update_post_meta($id, '_mhmrentiva_blocked_dates', '[]');
		update_post_meta($id, '_mhmrentiva_blocked_dates_notes', '{}');
		update_post_meta($id, '_mhmrentiva_transfer_max_pax', 0);
		update_post_meta($id, '_mhmrentiva_transfer_max_luggage_score', 0.0);
		update_post_meta($id, '_mhmrentiva_transfer_price_multiplier', 1.0);
		update_post_meta($id, '_mhmrentiva_vehicle_lifecycle_status', 'active');
		update_post_meta($id, '_mhmrentiva_vehicle_listing_started_at', '2026-12-26 10:00:00');

		$groups = SampleVehicles::groups();
		$this->assertSame(array( $id ), $this->ids($groups['deletable']));
		$this->assertSame(array(), $groups['changed']);
		$this->assertSame(array(), $groups['booked']);
		$this->assertSame(get_the_title($id), $groups['deletable'][0]['title']);
	}

	public function test_price_title_image_or_status_change_moves_it_to_changed(): void
	{
		$price  = $this->sample('a');
		$title  = $this->sample('b');
		$image  = $this->sample('c');
		$status = $this->sample('d');
		$draft  = $this->sample('e');
		$term   = $this->sample('f');
		$plain  = $this->sample('g');

		update_post_meta($price, '_mhmrentiva_price_per_day', 3100);
		wp_update_post(array( 'ID' => $title, 'post_title' => 'My own car' ));
		set_post_thumbnail($image, $this->images(1)[0]);
		update_post_meta($status, '_mhmrentiva_vehicle_status', 'maintenance');
		wp_update_post(array( 'ID' => $draft, 'post_status' => 'draft' ));
		wp_set_object_terms($term, array( 'Cabrio' ), self::CATEGORY);

		$groups = SampleVehicles::groups();
		$this->assertEqualsCanonicalizing(array( $price, $title, $image, $status, $draft, $term ), $this->ids($groups['changed']));
		$this->assertSame(array( $plain ), $this->ids($groups['deletable']));

		// The screen tells the owner what it was.
		$what = array_column($groups['changed'], 'what', 'id');
		$this->assertSame(array( 'price' ), $what[ $price ]);
		$this->assertSame(array( 'title' ), $what[ $title ]);
		$this->assertSame(array( 'pictures' ), $what[ $image ]);
		$this->assertSame(array( 'other' ), $what[ $status ]);
		$this->assertSame(array( 'other' ), $what[ $draft ]);
		$this->assertSame(array( 'other' ), $what[ $term ]);
	}

	/**
	 * A sample has none of these, so one that carries a value was filled in by
	 * the owner and is not deleted unasked.
	 *
	 * @dataProvider owner_details
	 * @param mixed $value
	 */
	public function test_a_detail_the_owner_filled_in_moves_it_to_changed(string $meta_key, $value): void
	{
		$id    = $this->sample('a');
		$plain = $this->sample('b');
		update_post_meta($id, $meta_key, $value);

		$groups = SampleVehicles::groups();
		$this->assertSame(array( $plain ), $this->ids($groups['deletable']));
		$this->assertSame(array( $id ), $this->ids($groups['changed']));
		$this->assertSame(array( 'other' ), $groups['changed'][0]['what']);

		SampleVehicles::delete();
		$this->assertNotNull(get_post($id));
		$this->assertNull(get_post($plain));
	}

	/**
	 * @return array<string, array{0:string,1:mixed}>
	 */
	public static function owner_details(): array
	{
		return array(
			'plate'             => array( '_mhmrentiva_license_plate', '34 ABC 123' ),
			'deposit'           => array( '_mhmrentiva_deposit', '20' ),
			'mileage'           => array( '_mhmrentiva_mileage', '45000' ),
			'a new car, 0 km'   => array( '_mhmrentiva_mileage', '0' ),
			'a zero of theirs'  => array( '_mhmrentiva_custom_1785588418_4832', '000' ),
			'location'          => array( '_mhmrentiva_location_id', 7 ),
			'colour'            => array( '_mhmrentiva_color', 'Red' ),
			'doors'             => array( '_mhmrentiva_doors', 2 ),
			'engine'            => array( '_mhmrentiva_engine_size', 1.6 ),
			'equipment'         => array( '_mhmrentiva_equipment', array( 'spare_tire' ) ),
			'daily km limit'    => array( '_mhmrentiva_daily_km_limit', '250' ),
			'blocked day'       => array( '_mhmrentiva_blocked_dates', '["2027-03-01"]' ),
			'period price'      => array( '_mhmrentiva_period_overrides', array( 'summer' => array( 'price' => 900 ) ) ),
			'transfer settings' => array( '_mhmrentiva_transfer_max_pax', 6 ),
			'a field of theirs' => array( '_mhmrentiva_custom_1785588418_4832', 'Yes' ),
			'insurance paper'   => array( '_vehicle_doc_insurance_private', array( 'file' => 'x' ) ),
		);
	}

	public function test_count_leaves_out_the_owners_vehicles_and_the_trash(): void
	{
		$this->sample('a');
		$trashed = $this->sample('b');
		self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle' ));
		wp_trash_post($trashed);

		$this->assertSame(1, SampleVehicles::count());
		// Still ours to remove.
		$this->assertContains($trashed, $this->ids(SampleVehicles::groups()['deletable']));
	}

	// ---- delete: what is never deleted -------------------------------------

	/**
	 * @dataProvider booking_shapes
	 */
	public function test_vehicle_with_any_booking_is_never_deleted(string $post_status, string $meta_key): void
	{
		$id      = $this->sample();
		$booking = $this->booking($id, 'trash' === $post_status ? 'publish' : $post_status, $meta_key);
		if ('trash' === $post_status) {
			wp_trash_post($booking);
		}

		$groups = SampleVehicles::groups();
		$this->assertSame(array( $id ), $this->ids($groups['booked']));
		$this->assertSame(1, $groups['booked'][0]['bookings']);
		$this->assertNotSame('', $groups['booked'][0]['url']);
		// The link leads to the Trash when that is where the booking is, and the row says so.
		$this->assertSame('trash' === $post_status, $groups['booked'][0]['trashed']);
		$this->assertSame('trash' === $post_status, str_contains($groups['booked'][0]['url'], 'post_status=trash'));
		$this->assertSame(array(), $groups['deletable']);

		$result = SampleVehicles::delete(array( $id ));

		$this->assertSame(0, $result['deleted']);
		$this->assertSame('mhmrentiva_vehicle', get_post_type($id));
		$this->assertTrue(SampleVehicles::is_sample($id));
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public function booking_shapes(): array
	{
		return array(
			'published'      => array( 'publish', '_mhmrentiva_vehicle_id' ),
			'draft'          => array( 'draft', '_mhmrentiva_vehicle_id' ),
			'private'        => array( 'private', '_mhmrentiva_vehicle_id' ),
			'in the trash'   => array( 'trash', '_mhmrentiva_vehicle_id' ),
			'older meta key' => array( 'publish', '_mhmrentiva_booking_vehicle_id' ),
		);
	}

	/**
	 * @dataProvider order_storages
	 */
	public function test_vehicle_in_an_order_without_booking_yet_is_never_deleted(string $storage, bool $trashed): void
	{
		$id    = $this->sample('a');
		$other = $this->sample('b');
		$order = $this->order_for($id);
		if ($trashed) {
			$order->delete(false);
		}

		// The line is read from WooCommerce's item tables, which both order
		// storages share: the answer may not depend on the storage switch.
		add_filter('pre_option_woocommerce_custom_orders_table_enabled', static fn () => $storage);

		$groups = SampleVehicles::groups();
		$this->assertSame(array( $id ), $this->ids($groups['booked']));
		$this->assertSame(0, $groups['booked'][0]['bookings']);
		$this->assertSame(1, $groups['booked'][0]['orders']);
		$this->assertSame(array( $other ), $this->ids($groups['deletable']));

		$result = SampleVehicles::delete(array( $id ));

		$this->assertSame(1, $result['deleted']);
		$this->assertSame('mhmrentiva_vehicle', get_post_type($id));
		$this->assertNull(get_post($other));
	}

	/**
	 * @return array<string, array{string, bool}>
	 */
	public function order_storages(): array
	{
		return array(
			'order tables'           => array( 'yes', false ),
			'order tables, trashed'  => array( 'yes', true ),
			'posts storage switch'   => array( 'no', false ),
			'posts storage, trashed' => array( 'no', true ),
		);
	}

	public function test_another_vehicles_order_line_does_not_block(): void
	{
		$id = $this->sample();
		// 1234 holds this id as a substring nowhere; 5-digit neighbours do.
		$this->order_for($id * 10 + 1);
		$this->order_for((int) ( '9' . $id ));

		$this->assertSame(array( $id ), $this->ids(SampleVehicles::groups()['deletable']));
	}

	public function test_booking_created_between_list_and_delete_blocks_delete(): void
	{
		$id     = $this->sample();
		$groups = SampleVehicles::groups();
		$this->assertSame(array( $id ), $this->ids($groups['deletable']));

		$this->booking($id);
		$result = SampleVehicles::delete();

		$this->assertSame(0, $result['deleted']);
		$this->assertSame(0, $result['remaining']);
		$this->assertSame('mhmrentiva_vehicle', get_post_type($id));
	}

	/**
	 * A question the database did not answer is not "no booking": the vehicle stays.
	 *
	 * @dataProvider unanswered_booking_questions
	 */
	public function test_vehicle_is_kept_when_its_bookings_cannot_be_read(string $needle): void
	{
		$this->require_woocommerce();
		$id = $this->sample();
		$this->break_queries($needle);

		$groups = SampleVehicles::groups();
		$result = SampleVehicles::delete(array( $id ));

		$this->assertSame(array( $id ), $this->ids($groups['booked']));
		$this->assertSame(array(), $groups['deletable']);
		// Nothing was found, only not ruled out: the row claims no booking and links nowhere.
		$this->assertSame(array( 0, 0, '' ), array( $groups['booked'][0]['bookings'], $groups['booked'][0]['orders'], $groups['booked'][0]['url'] ));
		$this->assertSame(0, $result['deleted']);
		$this->assertSame(1, $result['kept']);
		$this->assertSame('mhmrentiva_vehicle', get_post_type($id));
	}

	/**
	 * @return array<string, array{string}>
	 */
	public function unanswered_booking_questions(): array
	{
		return array(
			'bookings'              => array( "'_mhmrentiva_booking_vehicle_id'" ),
			'is there an item table' => array( 'SHOW TABLES LIKE' ),
			'order lines'           => array( "'_mhmrentiva_booking_data'" ),
		);
	}

	/**
	 * @dataProvider unanswered_picture_questions
	 */
	public function test_picture_is_kept_when_its_use_cannot_be_read(string $needle): void
	{
		$images = $this->images(1);
		$id     = $this->sample('a', array(), $images);
		$this->break_queries($needle);

		$result = SampleVehicles::delete();

		$this->assertSame(1, $result['deleted']);
		$this->assertNull(get_post($id));
		$this->assertSame('attachment', get_post_type($images[0]));
	}

	/**
	 * @return array<string, array{string}>
	 */
	public function unanswered_picture_questions(): array
	{
		return array(
			'covers'                      => array( "meta_key = '_thumbnail_id'" ),
			'galleries'                   => array( "meta_key = '_mhmrentiva_gallery_images' AND meta_value LIKE" ),
			'texts'                       => array( 'SELECT post_content FROM' ),
			'product galleries, Elementor' => array( "'_product_image_gallery'" ),
			'its address'                 => array( 'AS shown_by_address' ),
		);
	}

	public function test_class_is_kept_when_its_vehicles_cannot_be_read(): void
	{
		$id    = $this->sample('a', array( 'category' => 'Roadster' ), array());
		$terms = wp_get_object_terms($id, self::CATEGORY, array( 'fields' => 'ids' ));
		$this->break_queries('tr.term_taxonomy_id = tt.term_taxonomy_id )');

		$result = SampleVehicles::delete();

		$this->assertSame(1, $result['deleted']);
		$this->assertInstanceOf(\WP_Term::class, get_term($terms[0], self::CATEGORY));
	}

	/**
	 * Core caches what a failed read of a term's objects returned. With a
	 * persistent cache the next delete would read "empty" from there.
	 */
	public function test_class_with_the_owners_vehicle_is_kept_after_a_failed_read_was_cached(): void
	{
		$id    = $this->sample('a', array( 'category' => 'Roadster' ), array());
		$terms = wp_get_object_terms($id, self::CATEGORY, array( 'fields' => 'ids' ));
		$own   = self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle' ));
		wp_set_object_terms($own, $terms, self::CATEGORY);
		wp_delete_object_term_relationships($id, self::CATEGORY);

		$this->break_queries('SELECT tr.object_id FROM');
		$this->assertSame(array(), get_objects_in_term($terms[0], self::CATEGORY), 'The failed read is cached.');
		remove_filter('query', array( $this, 'break_query' ));

		$this->drop_classes($terms);

		$this->assertInstanceOf(\WP_Term::class, get_term($terms[0], self::CATEGORY));
		$this->assertTrue(has_term($terms[0], self::CATEGORY, $own));
	}

	public function test_class_with_a_class_under_it_is_kept(): void
	{
		$id    = $this->sample('a', array( 'category' => 'Roadster' ), array());
		$terms = wp_get_object_terms($id, self::CATEGORY, array( 'fields' => 'ids' ));
		wp_delete_object_term_relationships($id, self::CATEGORY);
		self::factory()->term->create(array( 'taxonomy' => self::CATEGORY, 'parent' => $terms[0] ));
		// What core stores when the read behind it failed.
		update_option(self::CATEGORY . '_children', array());

		$this->drop_classes($terms);

		$this->assertInstanceOf(\WP_Term::class, get_term($terms[0], self::CATEGORY));
	}

	/** @param list<int> $terms */
	private function drop_classes(array $terms): void
	{
		$method = new \ReflectionMethod(SampleVehicles::class, 'drop_classes');
		$method->invoke(null, $terms);
	}

	// ---- delete: what is deleted -------------------------------------------

	public function test_changed_vehicle_is_deleted_only_when_its_id_is_sent(): void
	{
		$plain   = $this->sample('a');
		$changed = $this->sample('b');
		$kept    = $this->sample('c');
		update_post_meta($changed, '_mhmrentiva_price_per_day', 10);
		update_post_meta($kept, '_mhmrentiva_price_per_day', 20);

		$first = SampleVehicles::delete();
		$this->assertSame(1, $first['deleted']);
		$this->assertNull(get_post($plain));
		$this->assertNotNull(get_post($changed));

		$second = SampleVehicles::delete(array( $changed ));
		$this->assertSame(1, $second['deleted']);
		$this->assertSame(0, $second['remaining']);
		$this->assertNull(get_post($changed));
		$this->assertNotNull(get_post($kept));
		$this->assertSame(1, SampleVehicles::count());
	}

	public function test_unmarked_vehicle_id_in_request_is_ignored(): void
	{
		$own    = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle' ));
		$page   = (int) self::factory()->post->create(array( 'post_type' => 'page' ));
		$sample = $this->sample();

		$result = SampleVehicles::delete(array( $own, $page, 0, -4 ));

		$this->assertSame(1, $result['deleted']);
		$this->assertNull(get_post($sample));
		$this->assertSame('publish', get_post_status($own));
		$this->assertSame('publish', get_post_status($page));
	}

	public function test_one_request_deletes_at_most_five(): void
	{
		for ($i = 0; $i < 7; $i++) {
			$this->sample('k' . $i, array(), array());
		}

		$first = SampleVehicles::delete();
		$this->assertSame(5, $first['deleted']);
		$this->assertSame(2, $first['remaining']);

		$second = SampleVehicles::delete();
		$this->assertSame(2, $second['deleted']);
		$this->assertSame(0, $second['remaining']);
		$this->assertSame(0, SampleVehicles::count());
	}

	public function test_delete_loop_ends_when_only_failures_remain(): void
	{
		$a = $this->sample('a', array(), array());
		$b = $this->sample('b', array(), array());
		// Another plugin refuses the delete.
		add_filter('pre_delete_post', static fn ($check, $post) => 'mhmrentiva_vehicle' === $post->post_type ? false : $check, 10, 2);

		$result = SampleVehicles::delete();

		$this->assertSame(0, $result['deleted']);
		$this->assertEqualsCanonicalizing(array( $a, $b ), $result['failed']);
		// Still there to be deleted, so the screen stops on "nothing was deleted".
		$this->assertSame(2, $result['remaining']);
	}

	public function test_vehicles_that_cannot_be_deleted_do_not_hold_up_the_ones_after_them(): void
	{
		$stuck = array();
		foreach (range(1, 6) as $n) {
			$stuck[] = $this->sample('stuck' . $n, array(), array());
		}
		$free = $this->sample('free', array(), array());
		add_filter('pre_delete_post', static fn ($check, $post) => in_array($post->ID, $stuck, true) ? false : $check, 10, 2);

		$result = SampleVehicles::delete();

		$this->assertSame(1, $result['deleted']);
		$this->assertNull(get_post($free));
		$this->assertEqualsCanonicalizing($stuck, $result['failed']);
		$this->assertSame(6, $result['remaining']);
	}

	// ---- delete: pictures and classes ----------------------------------------

	public function test_pictures_and_empty_class_go_with_the_vehicle(): void
	{
		$images = $this->images(2);
		$id     = $this->sample('a', array(), $images);
		$term   = (int) get_term_by('name', 'Sedan', self::CATEGORY)->term_id;

		$result = SampleVehicles::delete();

		$this->assertSame(1, $result['deleted']);
		$this->assertSame(0, $result['kept_media']);
		$this->assertNull(get_post($id));
		$this->assertNull(get_post($images[0]));
		$this->assertNull(get_post($images[1]));
		$this->assertNull(get_term($term, self::CATEGORY));
	}

	public function test_a_sample_the_owner_gave_a_side_view_is_kept(): void
	{
		$images = $this->images(1);
		$id     = $this->sample('a', array(), $images);
		update_post_meta($id, '_mhmrentiva_side_image', $images[0]);

		$this->assertSame(1, SampleVehicles::delete()['kept']);
		$this->assertNotNull(get_post($id));
	}

	public function test_image_used_by_another_post_is_kept(): void
	{
		$images = $this->images(5);
		$this->sample('a', array(), $images);

		// The owner used four of them elsewhere.
		$featured = (int) self::factory()->post->create();
		set_post_thumbnail($featured, $images[0]);
		$own = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle' ));
		update_post_meta($own, '_mhmrentiva_gallery_images', wp_slash((string) wp_json_encode(array( array( 'id' => $images[1], 'url' => '', 'alt' => '', 'title' => '' ) ))));
		self::factory()->post->create(array( 'post_content' => '<img class="wp-image-' . $images[2] . ' size-large" src="x.jpg" alt="" />' ));
		update_post_meta($own, '_mhmrentiva_side_image', $images[4]);

		$result = SampleVehicles::delete();

		$this->assertSame(1, $result['deleted']);
		$this->assertNotNull(get_post($images[0]));
		$this->assertNotNull(get_post($images[1]));
		$this->assertNotNull(get_post($images[2]));
		$this->assertNull(get_post($images[3]));
		$this->assertNotNull(get_post($images[4]), 'The side view of a vehicle of the owner.');
		// Not the owner's edit, only in use: not counted as "you changed it".
		$this->assertSame(0, $result['kept_media']);
	}

	public function test_image_the_owner_shows_outside_the_vehicles_is_kept(): void
	{
		$images = $this->images(5);
		$this->sample('a', array(), $images);

		// A shop product's gallery, a page built with Elementor, the site's icon and its logo.
		$product = (int) self::factory()->post->create(array( 'post_type' => 'product' ));
		update_post_meta($product, '_product_image_gallery', '7,' . $images[0] . ',9');
		$page = (int) self::factory()->post->create(array( 'post_type' => 'page' ));
		update_post_meta($page, '_elementor_data', wp_slash((string) wp_json_encode(array( array( 'id' => '3f2a1b9', 'settings' => array( 'background_image' => array( 'url' => 'x.jpg', 'id' => $images[1] ) ) ) ))));
		update_option('site_icon', $images[2]);
		set_theme_mod('custom_logo', $images[3]);

		// The same digits inside a longer number name another picture.
		$other = (int) self::factory()->post->create(array( 'post_type' => 'product' ));
		update_post_meta($other, '_product_image_gallery', $images[4] . '7,1' . $images[4]);
		update_post_meta($other, '_elementor_data', wp_slash((string) wp_json_encode(array( array( 'id' => 'abc', 'settings' => array( 'image' => array( 'id' => (int) ( $images[4] . '7' ) ) ) ) ))));

		$result = SampleVehicles::delete();

		$this->assertSame(1, $result['deleted']);
		$this->assertNotNull(get_post($images[0]), 'a product gallery shows it');
		$this->assertNotNull(get_post($images[1]), 'an Elementor page shows it');
		$this->assertNotNull(get_post($images[2]), 'it is the site icon');
		$this->assertNotNull(get_post($images[3]), 'it is the site logo');
		$this->assertNull(get_post($images[4]));
		$this->assertSame(0, $result['kept_media']);

		delete_option('site_icon');
		remove_theme_mod('custom_logo');
	}

	/** A picture put on a page by its address alone carries no id to find it by. */
	public function test_image_shown_by_its_address_is_kept(): void
	{
		$images = $this->images(7);
		$this->sample('a', array(), $images);

		self::factory()->post->create(array( 'post_excerpt' => '<img src="' . wp_get_attachment_url($images[5]) . '">' ));
		self::factory()->category->create(array( 'description' => '<a href="' . wp_get_attachment_url($images[6]) . '">car</a>' ));
		self::factory()->post->create(array( 'post_content' => '<img src="' . wp_get_attachment_url($images[0]) . '" alt="">' ));
		// One of its smaller sizes, as a page builder writes it.
		$page = (int) self::factory()->post->create(array( 'post_type' => 'page' ));
		$file = pathinfo( (string) get_attached_file($images[1]), PATHINFO_FILENAME);
		update_post_meta($page, '_a_builder', wp_slash((string) wp_json_encode(array( 'src' => home_url('/wp-content/uploads/' . $file . '-300x225.jpg') ))));
		update_option('widget_block', array( 2 => array( 'content' => '<img src="' . wp_get_attachment_url($images[2]) . '">' ) ));
		$term = (int) self::factory()->category->create();
		update_term_meta($term, 'a_cover', wp_get_attachment_url($images[3]));

		$result = SampleVehicles::delete();

		$this->assertSame(1, $result['deleted']);
		$this->assertNotNull(get_post($images[0]), 'a page shows it');
		$this->assertNotNull(get_post($images[1]), 'a page builder shows it');
		$this->assertNotNull(get_post($images[2]), 'a widget shows it');
		$this->assertNotNull(get_post($images[3]), 'a category shows it');
		$this->assertNotNull(get_post($images[5]), 'an excerpt shows it');
		$this->assertNotNull(get_post($images[6]), 'a category description shows it');
		$this->assertNull(get_post($images[4]));
	}

	public function test_image_shared_by_two_samples_goes_with_the_last_one(): void
	{
		$images = $this->images(1);
		$first  = $this->sample('a', array(), $images);
		$second = $this->sample('b', array(), $images);
		update_post_meta($second, '_mhmrentiva_price_per_day', 1);

		SampleVehicles::delete();
		$this->assertNull(get_post($first));
		$this->assertNotNull(get_post($images[0]));

		SampleVehicles::delete(array( $second ));
		$this->assertNull(get_post($images[0]));
	}

	public function test_image_the_caller_brought_unmarked_and_already_in_use_is_not_ours(): void
	{
		$images = $this->images(1);
		$page   = (int) self::factory()->post->create();
		set_post_thumbnail($page, $images[0]);
		$this->sample('a', array(), $images);
		delete_post_thumbnail($page);

		SampleVehicles::delete();

		// It was the owner's picture before the sample used it.
		$this->assertNotNull(get_post($images[0]));
	}

	public function test_shared_term_is_kept_and_empty_sample_term_is_removed(): void
	{
		// "SUV" was the owner's before; "Sedan" comes with the samples and the
		// owner then filed one own vehicle under it; "Van" stays the samples' own.
		$suv = (int) wp_insert_term('SUV', self::CATEGORY)['term_id'];
		$this->sample('a', array( 'category' => 'SUV' ), array());
		$this->sample('b', array( 'category' => 'Sedan' ), array());
		$this->sample('c', array( 'category' => 'Van' ), array());
		$sedan = (int) get_term_by('name', 'Sedan', self::CATEGORY)->term_id;
		$van   = (int) get_term_by('name', 'Van', self::CATEGORY)->term_id;
		$own   = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle' ));
		wp_set_object_terms($own, array( $sedan ), self::CATEGORY);

		$result = SampleVehicles::delete();

		$this->assertSame(3, $result['deleted']);
		$this->assertSame(0, $result['kept_media']);
		$this->assertInstanceOf(\WP_Term::class, get_term($suv, self::CATEGORY));
		$this->assertInstanceOf(\WP_Term::class, get_term($sedan, self::CATEGORY));
		$this->assertNull(get_term($van, self::CATEGORY));
	}

	public function test_term_renamed_or_image_text_edited_by_owner_is_kept(): void
	{
		$images = $this->images(3);
		$this->sample('a', array( 'category' => 'Sedan' ), $images);
		$sedan = (int) get_term_by('name', 'Sedan', self::CATEGORY)->term_id;

		wp_update_term($sedan, self::CATEGORY, array( 'name' => 'Saloon' ));
		update_post_meta($images[0], '_wp_attachment_image_alt', 'Our own car at the harbour');
		wp_update_post(array( 'ID' => $images[1], 'post_excerpt' => 'A caption' ));

		$result = SampleVehicles::delete();

		$this->assertSame(1, $result['deleted']);
		$this->assertSame(3, $result['kept_media']);
		$this->assertInstanceOf(\WP_Term::class, get_term($sedan, self::CATEGORY));
		$this->assertNotNull(get_post($images[0]));
		$this->assertNotNull(get_post($images[1]));
		$this->assertNull(get_post($images[2]));
		// What stays is the owner's from now on.
		$this->assertSame('', (string) get_post_meta($images[0], SampleVehicles::META, true));
		$this->assertSame('', (string) get_term_meta($sedan, SampleVehicles::META, true));
	}

	public function test_class_the_owner_moved_under_another_is_kept(): void
	{
		$this->sample('a', array( 'category' => 'Sedan' ), array());
		$sedan = (int) get_term_by('name', 'Sedan', self::CATEGORY)->term_id;
		$cars  = (int) wp_insert_term('Cars', self::CATEGORY)['term_id'];

		wp_update_term($sedan, self::CATEGORY, array( 'parent' => $cars ));

		$result = SampleVehicles::delete();

		$this->assertSame(1, $result['deleted']);
		$this->assertSame(1, $result['kept_media']);
		$this->assertInstanceOf(\WP_Term::class, get_term($sedan, self::CATEGORY));
		$this->assertSame('', (string) get_term_meta($sedan, SampleVehicles::META, true));
	}

	public function test_screen_url_is_the_wizards_samples_view(): void
	{
		$this->assertSame(admin_url('admin.php?page=mhm-rentiva-setup&view=samples'), SampleVehicles::screen_url());
	}
}
