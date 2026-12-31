<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Vehicle\Samples;

if (! defined('ABSPATH')) {
	exit;
}

use MHMRentiva\Admin\Core\MetaKeys;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use MHMRentiva\Admin\Setup\SetupWizard;
use MHMRentiva\Admin\Vehicle\Meta\VehicleGallery;
use MHMRentiva\Admin\Vehicle\Meta\VehicleMeta;
use MHMRentiva\Admin\Vehicle\PostType\Vehicle;
use MHMRentiva\Admin\Vehicle\Settings\VehicleSettings;
use MHMRentiva\Admin\Vehicle\Taxonomies\VehicleCategory;

/**
 * Sample vehicles a site builder brings, so that a new site does not look
 * empty. The records and their pictures come from the caller (a theme); what
 * a vehicle is made of is known here.
 *
 * Only what this class marked is ever deleted, and only while it is still as
 * it was made: a sample the owner changed is deleted when the owner says so,
 * a sample with a booking or an order never.
 */
final class SampleVehicles {

	/** On a sample vehicle: the key of its record. Also marks its pictures and the classes made for it. */
	public const META = MetaKeys::VEHICLE_SAMPLE;

	/** What the vehicle, picture or class looked like when it was made. */
	public const META_HASH = MetaKeys::VEHICLE_SAMPLE_HASH;

	/** How many vehicles one delete request removes; the screen asks again. */
	private const PER_REQUEST = 5;

	private const GALLERY_META = '_mhmrentiva_gallery_images';

	/**
	 * Vehicle values the plugin writes by itself: ratings, the order of
	 * the fields on the screen, the life of a listing. None of them is a change
	 * of the owner's.
	 */
	private const UPKEEP = array(
		self::META,
		self::META_HASH,
		MetaKeys::VEHICLE_RATING_AVERAGE,
		MetaKeys::VEHICLE_RATING_COUNT,
		MetaKeys::VEHICLE_CONFIDENCE_SCORE,
		MetaKeys::VEHICLE_LIFECYCLE_STATUS,
		MetaKeys::VEHICLE_LISTING_STARTED_AT,
		MetaKeys::VEHICLE_LISTING_EXPIRES_AT,
		MetaKeys::VEHICLE_LISTING_RENEWED_AT,
		MetaKeys::VEHICLE_LISTING_RENEWAL_CNT,
		'_mhmrentiva_vehicle_expiry_warning_first_sent',
		'_mhmrentiva_vehicle_expiry_warning_second_sent',
		'_mhmrentiva_details_order',
		'_mhmrentiva_features_order',
		'_mhmrentiva_equipment_order',
	);

	/** Every status a vehicle can be found in, the Trash included. */
	private const STATUSES = array( 'publish', 'draft', 'pending', 'private', 'future', 'trash' );

	/**
	 * Makes one sample vehicle, or returns the one already made for the key.
	 *
	 * @param array<string, mixed> $record    token (id of the run), key, title, content, excerpt, category, brand,
	 *                                        model, year, price, seats, transmission, fuel, features, featured.
	 * @param array<int, int>      $image_ids Its pictures; the first is the cover.
	 */
	public static function create(array $record, array $image_ids): int|\WP_Error
	{
		$key   = sanitize_key( (string) ( $record['key'] ?? '' ));
		$title = trim( (string) ( $record['title'] ?? '' ));
		if ('' === $key || '' === $title) {
			return new \WP_Error('mhmrentiva_sample_record', __('A sample vehicle needs a key and a title.', 'mhm-rentiva'), array( 'status' => 400 ));
		}

		$found = self::find(
			array(
				'meta_key'   => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one record's vehicle.
				'meta_value' => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- as above.
			)
		);
		if ($found > 0 && ! self::is_unfinished($found)) {
			return $found;
		}

		// A run that stopped half way left a draft under this exact name. The
		// token belongs to one run and cannot be guessed, so an owner's vehicle
		// with a similar name is never taken for it.
		$draft_name = sanitize_title('mhmrentiva_sample_' . sanitize_key( (string) ( $record['token'] ?? '' )) . '_' . $key);
		$fields     = array(
			'post_type'    => Vehicle::POST_TYPE,
			'post_status'  => 'draft',
			'post_name'    => $draft_name,
			'post_title'   => $title,
			'post_content' => (string) ( $record['content'] ?? '' ),
			'post_excerpt' => (string) ( $record['excerpt'] ?? '' ),
		);
		$existing   = $found > 0 ? $found : self::find(
			array(
				'name'        => $draft_name,
				'post_status' => 'draft',
			)
		);
		if ($existing > 0) {
			$fields['ID'] = $existing;
		}

		$id = wp_insert_post(wp_slash($fields), true);
		if (is_wp_error($id)) {
			return $id;
		}

		update_post_meta($id, self::META, $key);
		foreach (self::meta_of($record) as $meta_key => $value) {
			// The meta API strips one level of slashes.
			update_post_meta($id, $meta_key, wp_slash($value));
		}

		self::file_under($id, trim( (string) ( $record['category'] ?? '' )), $key);
		self::attach_pictures($id, array_values(array_filter(array_map('intval', $image_ids))), $key);

		// The fingerprint is written before the vehicle goes public: a run that
		// stops here leaves a draft, picked up again above.
		update_post_meta($id, self::META_HASH, self::fingerprint($id, 'publish'));

		$published = wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'publish',
				'post_name'   => '',
			),
			true
		);

		return is_wp_error($published) ? $published : (int) $id;
	}

	public static function is_sample(int $vehicle_id): bool
	{
		return $vehicle_id > 0 && '' !== (string) get_post_meta($vehicle_id, self::META, true);
	}

	/**
	 * Sample vehicles on the site; those in the Trash are not counted.
	 */
	public static function count(): int
	{
		return count(self::ids(false));
	}

	/**
	 * Every sample vehicle, by what a delete would do with it.
	 *
	 * `what` names the changed parts: title, price, pictures, other.
	 *
	 * @return array{deletable:list<array{id:int,title:string}>,changed:list<array{id:int,title:string,what:list<string>}>,booked:list<array{id:int,title:string,bookings:int,orders:int,url:string,trashed:bool}>}
	 */
	public static function groups(): array
	{
		$groups = array(
			'deletable' => array(),
			'changed'   => array(),
			'booked'    => array(),
		);

		foreach (self::ids(true) as $id) {
			$state = self::state($id);
			$row   = array(
				'id'    => $id,
				'title' => html_entity_decode(get_the_title($id), ENT_QUOTES, 'UTF-8'),
			);
			if ('booked' === $state['group']) {
				$row['bookings'] = $state['bookings'];
				$row['orders']   = $state['orders'];
				$row['url']      = $state['url'];
				$row['trashed']  = $state['trashed'];
			}
			if ('changed' === $state['group']) {
				$row['what'] = $state['what'];
			}
			$groups[ $state['group'] ][] = $row;
		}

		return $groups;
	}

	/**
	 * Deletes the untouched samples, and of the changed ones those named.
	 * At most PER_REQUEST vehicles a call; `remaining` says how many are left
	 * for the next one.
	 *
	 * @param array<int, mixed> $also_changed_ids Changed samples the owner ticked.
	 * @return array{deleted:int,kept:int,failed:list<int>,remaining:int,kept_media:int}
	 */
	public static function delete(array $also_changed_ids = array()): array
	{
		$also   = array_map('intval', array_filter($also_changed_ids, 'is_numeric'));
		$result = array(
			'deleted'    => 0,
			'kept'       => 0,
			'failed'     => array(),
			'remaining'  => 0,
			'kept_media' => 0,
		);

		foreach (self::ids(true) as $id) {
			// Sorted out again right before its delete: a booking may have
			// arrived since the list was shown.
			$group = self::state($id)['group'];
			if ('booked' === $group || ( 'changed' === $group && ! in_array($id, $also, true) )) {
				++$result['kept'];
				continue;
			}
			// Counted by what went, not by what was tried: a vehicle that
			// cannot be deleted must not use up the request of those after it.
			if ($result['deleted'] >= self::PER_REQUEST) {
				++$result['remaining'];
				continue;
			}

			$pictures = self::picture_ids($id);
			$classes  = wp_get_object_terms($id, VehicleCategory::TAXONOMY, array( 'fields' => 'ids' ));

			if (! wp_delete_post($id, true)) {
				$result['failed'][] = $id;
				++$result['remaining'];
				continue;
			}
			++$result['deleted'];
			$result['kept_media'] += self::drop_pictures($pictures) + self::drop_classes(is_array($classes) ? array_map('intval', $classes) : array());
		}

		return $result;
	}

	public static function screen_url(): string
	{
		return admin_url('admin.php?page=' . SetupWizard::PAGE_SLUG . '&view=samples');
	}

	// ---- Making -------------------------------------------------------------

	/**
	 * The record as the vehicle screen itself would save it, so that pressing
	 * Update on an untouched sample changes nothing.
	 *
	 * @param array<string, mixed> $record
	 * @return array<string, mixed>
	 */
	private static function meta_of(array $record): array
	{
		$transmission = (string) ( $record['transmission'] ?? '' );
		$fuel         = (string) ( $record['fuel'] ?? '' );
		$known        = array_map('strval', array_keys(VehicleSettings::get_all_available_features()));
		$features     = array_map('sanitize_key', array_filter( (array) ( $record['features'] ?? array() ), 'is_string'));

		return array(
			// Every sample is for rent; a transfer is sold on another path.
			MetaKeys::VEHICLE_SERVICE_TYPE  => 'rental',
			MetaKeys::VEHICLE_STATUS        => 'active',
			MetaKeys::VEHICLE_PRICE_PER_DAY => max(0.0, (float) ( $record['price'] ?? 0 )),
			MetaKeys::VEHICLE_BRAND         => sanitize_text_field( (string) ( $record['brand'] ?? '' )),
			MetaKeys::VEHICLE_MODEL         => sanitize_text_field( (string) ( $record['model'] ?? '' )),
			MetaKeys::VEHICLE_YEAR          => absint($record['year'] ?? 0),
			MetaKeys::VEHICLE_SEATS         => max(1, absint($record['seats'] ?? 0)),
			MetaKeys::VEHICLE_TRANSMISSION  => array_key_exists($transmission, VehicleMeta::get_transmission_types()) ? $transmission : 'auto',
			MetaKeys::VEHICLE_FUEL_TYPE     => array_key_exists($fuel, VehicleMeta::get_fuel_types()) ? $fuel : 'petrol',
			MetaKeys::VEHICLE_FEATURES_LIST => array_values(array_intersect($features, $known)),
			MetaKeys::VEHICLE_FEATURED      => empty($record['featured']) ? '0' : '1',
		);
	}

	/**
	 * Files the vehicle under its class. A class made here is marked; one the
	 * site already had stays the owner's.
	 */
	private static function file_under(int $id, string $name, string $key): void
	{
		if ('' === $name) {
			return;
		}

		// Both functions take the name slashed.
		$term = get_term_by('name', wp_slash($name), VehicleCategory::TAXONOMY);
		if ($term instanceof \WP_Term) {
			$term_id = (int) $term->term_id;
		} else {
			$made = wp_insert_term(wp_slash($name), VehicleCategory::TAXONOMY);
			if (is_wp_error($made)) {
				return;
			}
			$term_id = (int) $made['term_id'];
			update_term_meta($term_id, self::META, $key);
			update_term_meta($term_id, self::META_HASH, self::class_hash($term_id));
		}

		wp_set_object_terms($id, array( $term_id ), VehicleCategory::TAXONOMY);
	}

	/**
	 * Cover and gallery. A picture nothing else uses yet is marked as the
	 * samples' own; one already in use was the owner's before and stays so.
	 *
	 * @param list<int> $image_ids
	 */
	private static function attach_pictures(int $id, array $image_ids, string $key): void
	{
		foreach ($image_ids as $image_id) {
			if ('attachment' !== get_post_type($image_id) || '' !== (string) get_post_meta($image_id, self::META, true) || self::picture_in_use($image_id, $id)) {
				continue;
			}
			update_post_meta($image_id, self::META, $key);
			update_post_meta($image_id, self::META_HASH, self::picture_hash($image_id));
		}

		if (array() === $image_ids) {
			return;
		}

		set_post_thumbnail($id, $image_ids[0]);

		$entries = array_map(static fn (int $image_id): array => array( 'id' => $image_id ), array_slice($image_ids, 1));
		update_post_meta($id, self::GALLERY_META, wp_slash( (string) wp_json_encode(VehicleGallery::filter_allowed_entries($id, $entries))));
	}

	/**
	 * A marked draft that a stopped run never published: it still has its working
	 * name, and either no fingerprint yet or the one written just before
	 * publishing, with nothing the owner changed or filled in since.
	 */
	private static function is_unfinished(int $id): bool
	{
		if ('draft' !== get_post_status($id) || ! str_starts_with( (string) get_post_field('post_name', $id), 'mhmrentiva_sample_')) {
			return false;
		}

		$made = (string) get_post_meta($id, self::META_HASH, true);

		return '' === $made || ( hash_equals($made, self::fingerprint($id, 'publish')) && ! self::has_owner_details($id) );
	}

	// ---- Sorting ------------------------------------------------------------

	/**
	 * @return array{group:string,bookings:int,orders:int,url:string,trashed:bool,what:list<string>}
	 */
	private static function state(int $id): array
	{
		$bookings = self::booking_ids($id);
		$orders   = self::order_ids($id);
		$unread   = null === $bookings || null === $orders;
		$bookings = $bookings ?? array();
		$orders   = $orders ?? array();
		$state    = array(
			'group'    => 'deletable',
			'bookings' => count($bookings),
			'orders'   => count($orders),
			'url'      => '',
			'trashed'  => false,
			'what'     => array(),
		);

		if (array() !== $bookings || array() !== $orders) {
			$state['group'] = 'booked';
			$state['url']   = array() !== $bookings ? self::booking_url($bookings) : self::order_url($orders[0]);
			// Every booking is in the Trash: the owner looks for it there.
			$state['trashed'] = array() !== $bookings && array() === self::not_trashed($bookings);
			return $state;
		}
		if ($unread) {
			// Not ruled out, so held like a booked one; the row counts nothing.
			$state['group'] = 'booked';
			return $state;
		}

		if (self::is_unfinished($id)) {
			return $state;
		}

		$made = json_decode( (string) get_post_meta($id, self::META_HASH, true), true);
		$made = is_array($made) ? $made : array();
		foreach (self::parts($id) as $part => $hash) {
			if (! is_string($made[ $part ] ?? null) || ! hash_equals($made[ $part ], $hash)) {
				$state['what'][] = $part;
			}
		}
		if (! in_array('other', $state['what'], true) && self::has_owner_details($id)) {
			$state['what'][] = 'other';
		}
		if (array() !== $state['what']) {
			$state['group'] = 'changed';
		}

		return $state;
	}

	/**
	 * The stored form of parts().
	 */
	private static function fingerprint(int $id, ?string $status = null): string
	{
		return (string) wp_json_encode(self::parts($id, $status));
	}

	/**
	 * What create() wrote, as one hash a part: name, price, pictures and the
	 * rest, so that the screen can say what the owner changed. Values that
	 * appear later on their own (ratings, listing dates) are not part
	 * of it, and neither is the form a value takes when the vehicle screen
	 * saves it again.
	 *
	 * @return array<string, string> title, price, pictures, other.
	 */
	private static function parts(int $id, ?string $status = null): array
	{
		$post = get_post($id);
		if (! $post instanceof \WP_Post) {
			return array();
		}

		if (null === $status) {
			// A vehicle in the Trash is judged by what it was before.
			$status = 'trash' === $post->post_status ? (string) get_post_meta($id, '_wp_trash_meta_status', true) : $post->post_status;
		}

		$terms = wp_get_object_terms($id, VehicleCategory::TAXONOMY, array( 'fields' => 'ids' ));
		$terms = is_array($terms) ? array_map('intval', $terms) : array();
		sort($terms);

		$features = array_map('strval', (array) get_post_meta($id, MetaKeys::VEHICLE_FEATURES_LIST, true));
		sort($features);

		$parts = array(
			'title'    => $post->post_title,
			'price'    => number_format( (float) get_post_meta($id, MetaKeys::VEHICLE_PRICE_PER_DAY, true), 2, '.', ''),
			'pictures' => self::picture_ids($id),
			'other'    => array(
				self::plain($post->post_content),
				self::plain($post->post_excerpt),
				$status,
				$terms,
				(string) get_post_meta($id, MetaKeys::VEHICLE_SERVICE_TYPE, true),
				(string) get_post_meta($id, MetaKeys::VEHICLE_STATUS, true),
				(string) get_post_meta($id, MetaKeys::VEHICLE_BRAND, true),
				(string) get_post_meta($id, MetaKeys::VEHICLE_MODEL, true),
				(int) get_post_meta($id, MetaKeys::VEHICLE_YEAR, true),
				(int) get_post_meta($id, MetaKeys::VEHICLE_SEATS, true),
				(string) get_post_meta($id, MetaKeys::VEHICLE_TRANSMISSION, true),
				(string) get_post_meta($id, MetaKeys::VEHICLE_FUEL_TYPE, true),
				$features,
				'1' === (string) get_post_meta($id, MetaKeys::VEHICLE_FEATURED, true),
			),
		);

		return array_map(static fn ($part): string => hash('sha256', (string) wp_json_encode($part)), $parts);
	}

	/**
	 * Does the vehicle carry a value create() never writes: a plate, a deposit,
	 * a blocked day, a price for a period, a field of the owner's own? Asked of
	 * every key and not of a list of them, so that a value this class does not
	 * know keeps the vehicle.
	 */
	private static function has_owner_details(int $id): bool
	{
		$settled = array_merge(self::UPKEEP, array_keys(self::meta_of(array())), array( self::GALLERY_META ));

		foreach ( (array) get_post_meta($id) as $key => $values) {
			$key = (string) $key;
			if (( ! str_starts_with($key, '_mhmrentiva_') && ! str_starts_with($key, '_vehicle_doc_') ) || in_array($key, $settled, true)) {
				continue;
			}
			foreach ( (array) $values as $value) {
				if (! self::is_left_alone($key, maybe_unserialize($value))) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Is this what the vehicle screen stores for a field nobody filled in?
	 *
	 * @param mixed $value
	 */
	private static function is_left_alone(string $key, $value): bool
	{
		if (! is_scalar($value)) {
			return empty($value);
		}

		$value = trim( (string) $value);
		if (in_array($value, array( '', '[]', '{}' ), true)) {
			return true;
		}
		if (! is_numeric($value)) {
			return false;
		}

		// The number the screen fills in, within the limits of the settings.
		$filled_in = array(
			'_mhmrentiva_doors'                      => max(2, min( (int) SettingsCore::get('mhmrentiva_vehicle_max_doors', 20), 4)),
			'_mhmrentiva_engine_size'                => (float) SettingsCore::get('mhmrentiva_vehicle_min_engine_size', 0.0),
			'_mhmrentiva_transfer_max_pax'           => 0,
			'_mhmrentiva_transfer_max_luggage_score' => 0,
			'_mhmrentiva_transfer_price_multiplier'  => 1,
		);

		// Any other number was typed, a 0 too: a new car has 0 km.
		return isset($filled_in[ $key ]) && (float) $filled_in[ $key ] === (float) $value;
	}

	/**
	 * Text without what an editor adds or drops on its own: block comments,
	 * paragraph tags, line ends.
	 */
	private static function plain(string $text): string
	{
		$text = (string) preg_replace('/<!--\s*\/?wp:.*?-->/s', ' ', $text);
		$text = (string) preg_replace('#</?p(\s[^>]*)?>|<br\s*/?>#i', ' ', $text);
		return trim( (string) preg_replace('/\s+/', ' ', $text));
	}

	/**
	 * Cover first, then the gallery.
	 *
	 * @return list<int>
	 */
	private static function picture_ids(int $id): array
	{
		$ids = array( (int) get_post_thumbnail_id($id) );
		foreach (VehicleGallery::get_gallery_images($id) as $entry) {
			$ids[] = VehicleGallery::entry_id($entry);
		}
		return array_values(array_filter($ids));
	}

	// ---- Bookings and orders ------------------------------------------------

	/**
	 * Whether the last query failed. $wpdb answers a failed query like one that
	 * found nothing, and nothing found is what lets a delete go ahead: every
	 * question a delete rests on asks this too, and keeps what it is unsure of.
	 *
	 * @phpstan-impure The answer changes with every query.
	 */
	private static function unanswered(): bool
	{
		global $wpdb;

		return '' !== (string) $wpdb->last_error;
	}

	/**
	 * Bookings of the vehicle in every status, the Trash included. Asked of
	 * the database itself: a query filter may hide a booking from a list, it
	 * may not let its vehicle be deleted.
	 *
	 * @return list<int>|null Newest first; null when the database did not answer.
	 */
	private static function booking_ids(int $vehicle_id): ?array
	{
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must be current: decides whether a vehicle may be deleted.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT p.ID FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
				WHERE p.post_type = 'mhmrentiva_booking' AND m.meta_key IN ('_mhmrentiva_vehicle_id', '_mhmrentiva_booking_vehicle_id') AND m.meta_value = %s
				ORDER BY p.ID DESC",
				(string) $vehicle_id
			)
		);
		if (self::unanswered()) {
			return null;
		}

		return array_map('intval', is_array($ids) ? $ids : array());
	}

	/**
	 * Orders with a line that asks for this vehicle. The line carries the
	 * booking until payment; the booking itself is made after. Order lines
	 * live in WooCommerce's item tables under both order storages.
	 *
	 * @return list<int>|null Null when the database did not answer.
	 */
	private static function order_ids(int $vehicle_id): ?array
	{
		global $wpdb;

		$items = $wpdb->prefix . 'woocommerce_order_itemmeta';
		// Any answer means the table is there: a server that folds table names
		// to lower case returns the name in another case than the prefix has.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the table is WooCommerce's and is not there without it.
		if (null === $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($items)))) {
			return self::unanswered() ? null : array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must be current: decides whether a vehicle may be deleted.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT oi.order_id, im.meta_value FROM {$wpdb->prefix}woocommerce_order_items oi
				INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta im ON im.order_item_id = oi.order_item_id
				WHERE im.meta_key = '_mhmrentiva_booking_data' AND im.meta_value LIKE %s",
				'%vehicle_id%' . $wpdb->esc_like( (string) $vehicle_id) . '%'
			)
		);
		if (self::unanswered()) {
			return null;
		}

		$orders = array();
		foreach (is_array($rows) ? $rows : array() as $row) {
			// The pattern only narrows the rows; the line decides.
			$data = maybe_unserialize($row->meta_value);
			if (! is_array($data) || (int) ( $data['vehicle_id'] ?? 0 ) !== $vehicle_id) {
				continue;
			}
			$order_id = (int) $row->order_id;
			// A line whose order is gone is nothing the owner could clear.
			if (function_exists('wc_get_order') && ! wc_get_order($order_id)) {
				continue;
			}
			$orders[ $order_id ] = $order_id;
		}

		return array_values($orders);
	}

	/**
	 * Where the owner finds what blocks the delete.
	 *
	 * @param list<int> $bookings
	 */
	private static function booking_url(array $bookings): string
	{
		$live = self::not_trashed($bookings);
		if (array() === $live) {
			return admin_url('edit.php?post_status=trash&post_type=mhmrentiva_booking');
		}
		return admin_url('post.php?post=' . $live[0] . '&action=edit');
	}

	/**
	 * @param list<int> $bookings
	 * @return list<int>
	 */
	private static function not_trashed(array $bookings): array
	{
		return array_values(array_filter($bookings, static fn (int $id): bool => 'trash' !== get_post_status($id)));
	}

	private static function order_url(int $order_id): string
	{
		$order = function_exists('wc_get_order') ? wc_get_order($order_id) : null;
		return $order instanceof \WC_Order ? (string) $order->get_edit_order_url() : '';
	}

	// ---- Pictures and classes -----------------------------------------------

	/**
	 * Deletes the pictures of a vehicle that is gone. Kept: what was never
	 * marked, what something else shows, and what the owner edited.
	 *
	 * @param list<int> $image_ids
	 * @return int How many were kept because the owner changed them.
	 */
	private static function drop_pictures(array $image_ids): int
	{
		$kept = 0;
		foreach (array_unique($image_ids) as $image_id) {
			if ('' === (string) get_post_meta($image_id, self::META, true) || self::picture_in_use($image_id)) {
				continue;
			}
			if (! hash_equals( (string) get_post_meta($image_id, self::META_HASH, true), self::picture_hash($image_id))) {
				// The owner's from now on.
				delete_post_meta($image_id, self::META);
				delete_post_meta($image_id, self::META_HASH);
				++$kept;
				continue;
			}
			wp_delete_attachment($image_id, true);
		}
		return $kept;
	}

	/**
	 * Deletes the classes made for the samples once they are empty.
	 *
	 * @param list<int> $term_ids
	 * @return int How many were kept because the owner changed them.
	 */
	private static function drop_classes(array $term_ids): int
	{
		$kept = 0;
		foreach ($term_ids as $term_id) {
			if ('' === (string) get_term_meta($term_id, self::META, true)) {
				continue;
			}
			if (! hash_equals( (string) get_term_meta($term_id, self::META_HASH, true), self::class_hash($term_id))) {
				delete_term_meta($term_id, self::META);
				delete_term_meta($term_id, self::META_HASH);
				++$kept;
				continue;
			}
			if (self::is_empty_class($term_id)) {
				wp_delete_term($term_id, VehicleCategory::TAXONOMY);
			}
		}
		return $kept;
	}

	/**
	 * Whether no vehicle is in the class and no class is under it. Asked of the
	 * database itself: core caches the empty answer of a failed read, for a
	 * term's objects and for its children alike, and would repeat it later.
	 * Only a counted zero is empty; no answer is not.
	 */
	private static function is_empty_class(int $term_id): bool
	{
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must be current: decides whether a class may be deleted.
		$used = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ( SELECT COUNT(*) FROM {$wpdb->term_relationships} tr WHERE tr.term_taxonomy_id = tt.term_taxonomy_id )
					+ ( SELECT COUNT(*) FROM {$wpdb->term_taxonomy} child WHERE child.taxonomy = tt.taxonomy AND child.parent = tt.term_id )
				FROM {$wpdb->term_taxonomy} tt WHERE tt.term_id = %d AND tt.taxonomy = %s",
				$term_id,
				VehicleCategory::TAXONOMY
			)
		);

		return ! self::unanswered() && '0' === $used;
	}

	/**
	 * Whether something shows the picture: a post as its cover, a vehicle as its
	 * side view, in a vehicle gallery or in its text, or one of the places of picture_named_elsewhere().
	 * A place that could not be read counts as showing it.
	 *
	 * @param int $except A post that does not count (the vehicle being made).
	 */
	private static function picture_in_use(int $image_id, int $except = 0): bool
	{
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must be current: decides whether a picture may be deleted.
		$cover = $wpdb->get_var($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE ( meta_key = '_thumbnail_id' OR meta_key = %s ) AND meta_value = %s AND post_id <> %d LIMIT 1", MetaKeys::VEHICLE_SIDE_IMAGE, (string) $image_id, $except));
		if (null !== $cover || self::unanswered()) {
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- as above.
		$galleries = $wpdb->get_col($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s AND post_id <> %d", self::GALLERY_META, '%' . $wpdb->esc_like( (string) $image_id) . '%', $except));
		if (self::unanswered()) {
			return true;
		}
		foreach (is_array($galleries) ? $galleries : array() as $post_id) {
			if (in_array($image_id, array_map(array( VehicleGallery::class, 'entry_id' ), VehicleGallery::get_gallery_images( (int) $post_id)), true)) {
				return true;
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- as above.
		$texts = $wpdb->get_col($wpdb->prepare("SELECT post_content FROM {$wpdb->posts} WHERE post_type <> 'revision' AND post_status <> 'auto-draft' AND ID <> %d AND post_content LIKE %s", $except, '%' . $wpdb->esc_like('wp-image-' . $image_id) . '%'));
		if (self::unanswered()) {
			return true;
		}
		foreach (is_array($texts) ? $texts : array() as $text) {
			if (1 === preg_match('/wp-image-' . $image_id . '(?!\d)/', (string) $text)) {
				return true;
			}
		}

		return self::picture_named_elsewhere($image_id, $except) || self::picture_shown_by_address($image_id, $except);
	}

	/**
	 * Whether the picture's address, in any of its sizes, is written somewhere:
	 * a post's text, excerpt or details, an option (a widget, a theme setting),
	 * a term. An address carries no id, so its file name is what is looked for.
	 */
	private static function picture_shown_by_address(int $image_id, int $except): bool
	{
		global $wpdb;

		$stem = (string) preg_replace('/(-scaled)?(-e\d{9,})?$/', '', pathinfo( (string) get_post_meta($image_id, '_wp_attached_file', true), PATHINFO_FILENAME));
		if ('' === $stem) {
			return false;
		}
		$like  = '%' . $wpdb->esc_like('/' . $stem) . '%';
		$exact = '/' . preg_quote($stem, '/') . '(-scaled)?(-e[0-9]+)?(-[0-9]+x[0-9]+)?[.]';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must be current: decides whether a picture may be deleted.
		$shown = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ( EXISTS ( SELECT 1 FROM {$wpdb->posts} WHERE post_type NOT IN ('revision', 'attachment') AND ID <> %d AND ( ( post_content LIKE %s AND post_content REGEXP %s ) OR ( post_excerpt LIKE %s AND post_excerpt REGEXP %s ) ) )
					OR EXISTS ( SELECT 1 FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.post_type NOT IN ('revision', 'attachment') AND m.post_id <> %d AND m.meta_value LIKE %s AND m.meta_value REGEXP %s )
					OR EXISTS ( SELECT 1 FROM {$wpdb->options} WHERE option_name NOT LIKE %s AND option_value LIKE %s AND option_value REGEXP %s )
					OR EXISTS ( SELECT 1 FROM {$wpdb->term_taxonomy} WHERE description LIKE %s AND description REGEXP %s )
					OR EXISTS ( SELECT 1 FROM {$wpdb->termmeta} WHERE meta_value LIKE %s AND meta_value REGEXP %s ) ) AS shown_by_address",
				$except,
				$like,
				$exact,
				$like,
				$exact,
				$except,
				$like,
				$exact,
				'%' . $wpdb->esc_like('_transient_') . '%',
				$like,
				$exact,
				$like,
				$exact,
				$like,
				$exact
			)
		);

		return self::unanswered() || '0' !== (string) $shown;
	}

	/**
	 * The places that name a picture by its id without writing it into a
	 * post's text: the site's icon and logo, a shop product's gallery, a page
	 * built with Elementor. Erring towards "in use" only leaves a picture.
	 */
	private static function picture_named_elsewhere(int $image_id, int $except): bool
	{
		global $wpdb;

		foreach (array( get_option('site_icon'), get_option('site_logo'), get_theme_mod('custom_logo') ) as $identity) {
			if (is_numeric($identity) && (int) $identity === $image_id) {
				return true;
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must be current: decides whether a picture may be deleted.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.meta_key, m.meta_value FROM {$wpdb->postmeta} m
				INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
				WHERE p.post_type <> 'revision' AND m.meta_key IN ('_product_image_gallery', '_elementor_data') AND m.post_id <> %d AND m.meta_value LIKE %s",
				$except,
				'%' . $wpdb->esc_like( (string) $image_id) . '%'
			)
		);
		if (self::unanswered()) {
			return true;
		}
		foreach (is_array($rows) ? $rows : array() as $row) {
			// The pattern only narrows the rows; the value decides.
			$named = '_product_image_gallery' === $row->meta_key
				? in_array($image_id, wp_parse_id_list( (string) $row->meta_value), true)
				: 1 === preg_match('/"id":\s*"?' . $image_id . '(?!\w)/', (string) $row->meta_value);
			if ($named) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The texts an owner can give a picture.
	 */
	private static function picture_hash(int $image_id): string
	{
		$image = get_post($image_id);
		return hash(
			'sha256',
			(string) wp_json_encode(
				array(
					(string) get_post_meta($image_id, '_wp_attachment_image_alt', true),
					$image instanceof \WP_Post ? $image->post_title : '',
					$image instanceof \WP_Post ? $image->post_excerpt : '',
					$image instanceof \WP_Post ? $image->post_content : '',
				)
			)
		);
	}

	private static function class_hash(int $term_id): string
	{
		$term = get_term($term_id, VehicleCategory::TAXONOMY);
		// Its place in the tree counts too: a class moved under another is the owner's arrangement.
		return hash('sha256', (string) wp_json_encode($term instanceof \WP_Term ? array( $term->name, $term->slug, $term->description, (int) $term->parent ) : array()));
	}

	// ---- Finding ------------------------------------------------------------

	/**
	 * Ids of the sample vehicles, by title.
	 *
	 * @return list<int>
	 */
	private static function ids(bool $with_trash): array
	{
		$ids = get_posts(
			array(
				'post_type'   => Vehicle::POST_TYPE,
				'post_status' => $with_trash ? self::STATUSES : array_diff(self::STATUSES, array( 'trash' )),
				'meta_key'    => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- the samples of one site, a handful.
				'numberposts' => -1,
				'orderby'     => 'title',
				'order'       => 'ASC',
				'fields'      => 'ids',
			)
		);

		return array_map('intval', $ids);
	}

	/**
	 * First vehicle that matches, in any status; 0 for none.
	 *
	 * @param array<string, mixed> $query
	 */
	private static function find(array $query): int
	{
		$ids = get_posts(
			array_merge(
				array(
					'post_type'   => Vehicle::POST_TYPE,
					'post_status' => self::STATUSES,
					'numberposts' => 1,
					'orderby'     => 'ID',
					'order'       => 'ASC',
					'fields'      => 'ids',
				),
				$query
			)
		);

		return (int) ( $ids[0] ?? 0 );
	}
}
