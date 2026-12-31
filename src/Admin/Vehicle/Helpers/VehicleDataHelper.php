<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Vehicle\Helpers;

if (! defined('ABSPATH')) {
	exit;
}

use MHMRentiva\Admin\Core\MetaKeys;

/**
 * Vehicle Data Helper
 *
 * Centralized helper for retrieving vehicle data, handling legacy meta keys,
 * and ensuring consistency across the plugin.
 */
class VehicleDataHelper {



	/**
	 * Get vehicle price per day
	 *
	 * Checks multiple meta keys for backward compatibility.
	 *
	 * @param int $vehicle_id Vehicle ID
	 * @return float Price per day
	 */
	public static function get_price_per_day(int $vehicle_id): float
	{
		// 1. Prioritize Standard Key
		$price = get_post_meta($vehicle_id, MetaKeys::VEHICLE_PRICE_PER_DAY, true);
		if (! empty($price) && is_numeric($price) && floatval($price) > 0) {
			return floatval($price);
		}

		// 2. Legacy fallback (DEV MODE ONLY)
		if (\MHMRentiva\Admin\Core\Utilities\MetaQueryHelper::is_migration_fallback_active()) {
			$meta_keys = array(
				'_mhmrentiva_daily_price',
				'_mhmrentiva_price',
				'daily_price',
				'price_per_day',
				'_price_per_day',
				'_mhmrentiva_price_per_day',
				'price',
			);

			foreach ($meta_keys as $key) {
				$price = get_post_meta($vehicle_id, $key, true);
				if (! empty($price) && is_numeric($price) && floatval($price) > 0) {
					return floatval($price);
				}
			}
		}

		return 0.0;
	}

	/**
	 * A vehicle without a daily price ("Price on request" in the lists): no
	 * total can be quoted for it and the booking form refuses it.
	 */
	public static function is_price_on_request(int $vehicle_id): bool
	{
		return self::get_price_per_day($vehicle_id) <= 0;
	}

	/**
	 * What a visitor reads instead of a total for such a vehicle.
	 */
	public static function price_on_request_message(): string
	{
		return __('The price of this car is on request. Contact us to book it.', 'mhm-rentiva');
	}

	/**
	 * Get vehicle year
	 *
	 * @param int $vehicle_id Vehicle ID
	 * @return string Vehicle year
	 */
	public static function get_year(int $vehicle_id): string
	{
		$val = get_post_meta($vehicle_id, MetaKeys::VEHICLE_YEAR, true);
		if (! empty($val)) {
			return (string) $val;
		}

		if (\MHMRentiva\Admin\Core\Utilities\MetaQueryHelper::is_migration_fallback_active()) {
			$keys = array( '_year', 'year' );
			foreach ($keys as $key) {
				$val = get_post_meta($vehicle_id, $key, true);
				if (! empty($val)) {
					return (string) $val;
				}
			}
		}

		return '';
	}

	/**
	 * Get vehicle mileage
	 *
	 * @param int $vehicle_id Vehicle ID
	 * @return string Vehicle mileage
	 */
	public static function get_mileage(int $vehicle_id): string
	{
		$keys = array( MetaKeys::VEHICLE_MILEAGE, '_mileage', 'mileage' );
		foreach ($keys as $key) {
			$val = get_post_meta($vehicle_id, $key, true);
			if (! empty($val)) {
				return (string) $val;
			}
		}
		return '';
	}

	/**
	 * Get vehicle seats
	 *
	 * @param int $vehicle_id Vehicle ID
	 * @return string Vehicle seats
	 */
	public static function get_seats(int $vehicle_id): string
	{
		$val = get_post_meta($vehicle_id, MetaKeys::VEHICLE_SEATS, true);
		if (! empty($val)) {
			return (string) $val;
		}

		if (\MHMRentiva\Admin\Core\Utilities\MetaQueryHelper::is_migration_fallback_active()) {
			$keys = array( '_seats', 'seats' );
			foreach ($keys as $key) {
				$val = get_post_meta($vehicle_id, $key, true);
				if (! empty($val)) {
					return (string) $val;
				}
			}
		}

		return '';
	}

	/**
	 * Get vehicle featured status
	 */
	public static function is_featured(int $vehicle_id): bool
	{
		$val = get_post_meta($vehicle_id, MetaKeys::VEHICLE_FEATURED, true);
		if ($val === '1') {
			return true;
		}

		if (\MHMRentiva\Admin\Core\Utilities\MetaQueryHelper::is_migration_fallback_active()) {
			return get_post_meta($vehicle_id, '_mhmrentiva_is_featured', true) === '1';
		}

		return false;
	}

	/**
	 * Is this id a vehicle whose page a logged-out visitor could already read?
	 *
	 * This is the canonical gate for every PUBLIC surface that accepts a vehicle
	 * id -- shortcodes, `wp_ajax_nopriv_*` handlers and capability-free REST
	 * routes. It answers the only question those surfaces are entitled to ask:
	 * "could this visitor have read the vehicle's own page?"
	 *
	 * Three checks, each for a distinct reason:
	 *
	 *   - post type: an id belonging to some other CPT must not be answered as
	 *     though it were a vehicle.
	 *   - post password: core counts a password-protected post as publicly
	 *     viewable, but its content sits behind the password, so its price,
	 *     schedule and reviews must sit behind it too.
	 *   - `is_post_publicly_viewable()`: draft, pending, private, auto-draft and
	 *     trashed vehicles have no public page. Answering for them would both
	 *     disclose unpublished business data and hand an anonymous caller an
	 *     enumeration oracle -- "success for unpublished vehicle ids, failure for
	 *     everything else" is itself the disclosure.
	 *
	 * Deliberately caller-independent: it does NOT widen for an administrator.
	 * A consumer may cache its result in a role-agnostic transient
	 * (`SearchResults::get_filter_options()`), so a capability-dependent answer
	 * here would let one privileged page-view poison a shared cache with
	 * unpublished data and serve it to the next anonymous visitor.
	 *
	 * @param int $vehicle_id Vehicle post ID.
	 * @return bool True when a logged-out visitor could already read this vehicle.
	 */
	public static function is_publicly_readable(int $vehicle_id): bool
	{
		$post = get_post($vehicle_id);

		if (! $post instanceof \WP_Post || \MHMRentiva\Admin\Vehicle\PostType\Vehicle::POST_TYPE !== $post->post_type) {
			return false;
		}

		if ('' !== (string) $post->post_password) {
			return false;
		}

		return is_post_publicly_viewable($post);
	}

	/** How often this request's answer depended on a vehicle's password. */
	private static int $password_checks = 0;

	/**
	 * May THIS visitor read the vehicle: is_publicly_readable(), or its password
	 * has been entered (WordPress's own form and cookie).
	 *
	 * For answers made per request only: the vehicle's own page, its price and
	 * availability requests, the booking form. Lists, and anything kept in a
	 * cache visitors share, ask is_publicly_readable() -- its answer does not
	 * move with the visitor. A shortcode whose render asked this about a vehicle
	 * with a password is not kept (password_checks()).
	 */
	public static function is_readable_by_visitor(int $vehicle_id): bool
	{
		$post = get_post($vehicle_id);
		if (! $post instanceof \WP_Post || \MHMRentiva\Admin\Vehicle\PostType\Vehicle::POST_TYPE !== $post->post_type) {
			return false;
		}

		if ('' !== (string) $post->post_password) {
			++self::$password_checks;
			if (post_password_required($post)) {
				return false;
			}
		}

		return is_post_publicly_viewable($post);
	}

	/**
	 * A count to compare before and after a render: when it moved, the render
	 * belongs to the visitor it was made for.
	 */
	public static function password_checks(): int
	{
		return self::$password_checks;
	}

	/**
	 * A REST answer about a vehicle not everyone may read is this visitor's: no
	 * cache on the way may keep it. A refusal says the same for a vehicle with a
	 * password, an unpublished one and one that does not exist. `_envelope` moves
	 * the answer's own headers into its body, so WordPress is told to send its own.
	 */
	public static function for_this_visitor(\WP_REST_Response $answer, int $vehicle_id): \WP_REST_Response
	{
		if (! self::is_publicly_readable($vehicle_id)) {
			$answer->header('Cache-Control', 'no-cache, must-revalidate, max-age=0, no-store, private');
			add_filter('rest_send_nocache_headers', '__return_true');
		}

		return $answer;
	}

	/**
	 * The vehicles with a password, for a read that cannot carry `has_password`
	 * (WP_Comment_Query, a booking's vehicle meta).
	 *
	 * @return list<int>
	 */
	public static function password_protected_ids(): array
	{
		return array_values(
			array_map(
				'intval',
				get_posts(
					array(
						'post_type'      => \MHMRentiva\Admin\Vehicle\PostType\Vehicle::POST_TYPE,
						'post_status'    => 'publish',
						'has_password'   => true,
						'posts_per_page' => -1,
						'fields'         => 'ids',
						'no_found_rows'  => true,
					)
				)
			)
		);
	}

	/** Service type values stored in MetaKeys::VEHICLE_SERVICE_TYPE. */
	public const SERVICE_RENTAL   = 'rental';
	public const SERVICE_TRANSFER = 'transfer';
	public const SERVICE_BOTH     = 'both';

	/**
	 * The service type a vehicle is offered for: 'rental', 'transfer' or 'both'.
	 *
	 * Single source of truth for every surface that has to tell a rental vehicle
	 * from a transfer-only one. The current key wins; the pre-6.0.0 key is read
	 * only when the current one holds no value. Absent, empty or unrecognised
	 * values answer 'rental': the field is written by the add-on, so on a
	 * Lite-only site no vehicle has it and every vehicle must stay rentable.
	 *
	 * @param int $vehicle_id Vehicle post ID.
	 * @return string One of the SERVICE_* constants.
	 */
	public static function get_service_type(int $vehicle_id): string
	{
		$value = trim( (string) get_post_meta($vehicle_id, MetaKeys::VEHICLE_SERVICE_TYPE, true));
		if ('' === $value) {
			$value = trim( (string) get_post_meta($vehicle_id, MetaKeys::VEHICLE_SERVICE_TYPE_LEGACY, true));
		}

		$value = strtolower($value);

		return in_array($value, array( self::SERVICE_RENTAL, self::SERVICE_TRANSFER, self::SERVICE_BOTH ), true)
			? $value
			: self::SERVICE_RENTAL;
	}

	/**
	 * Whether a vehicle may be booked for the given service.
	 *
	 * @param int    $vehicle_id Vehicle post ID.
	 * @param string $service    'rental' or 'transfer'; anything else is refused.
	 */
	public static function allows_service(int $vehicle_id, string $service): bool
	{
		if (self::SERVICE_RENTAL !== $service && self::SERVICE_TRANSFER !== $service) {
			return false;
		}

		$type = self::get_service_type($vehicle_id);

		return $type === $service || self::SERVICE_BOTH === $type;
	}

	/**
	 * The keys service_meta_query() reads.
	 */
	public const SERVICE_META_KEYS = array( MetaKeys::VEHICLE_SERVICE_TYPE, MetaKeys::VEHICLE_SERVICE_TYPE_LEGACY );

	/**
	 * A WP_Query meta_query clause selecting the vehicles allows_service() admits.
	 *
	 * Mirrors get_service_type() in SQL, including its two fallbacks, so a
	 * listing and a booking endpoint can never disagree about a vehicle:
	 *
	 *   - the current key holds a value  -> that value decides;
	 *   - otherwise the legacy key decides;
	 *   - neither holds a recognised value -> 'rental'.
	 *
	 * @param string $service 'rental' or 'transfer'.
	 * @return array<int|string, mixed>
	 */
	public static function service_meta_query(string $service): array
	{
		$current = MetaKeys::VEHICLE_SERVICE_TYPE;
		$legacy  = MetaKeys::VEHICLE_SERVICE_TYPE_LEGACY;

		$current_is_blank = array(
			'relation' => 'OR',
			array(
				'key'     => $current,
				'compare' => 'NOT EXISTS',
			),
			array(
				'key'   => $current,
				'value' => '',
			),
		);

		if (self::SERVICE_TRANSFER === $service) {
			$admitted = array( self::SERVICE_TRANSFER, self::SERVICE_BOTH );

			return array(
				'relation' => 'OR',
				array(
					'key'     => $current,
					'value'   => $admitted,
					'compare' => 'IN',
				),
				array(
					'relation' => 'AND',
					$current_is_blank,
					array(
						'key'     => $legacy,
						'value'   => $admitted,
						'compare' => 'IN',
					),
				),
			);
		}

		// Rental: everything except an effective 'transfer'. Unrecognised values
		// count as rental, so the clause excludes rather than includes.
		return array(
			'relation' => 'OR',
			array(
				'key'     => $current,
				'value'   => array( self::SERVICE_TRANSFER, '' ),
				'compare' => 'NOT IN',
			),
			array(
				'relation' => 'AND',
				$current_is_blank,
				array(
					'relation' => 'OR',
					array(
						'key'     => $legacy,
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'     => $legacy,
						'value'   => self::SERVICE_TRANSFER,
						'compare' => '!=',
					),
				),
			),
		);
	}

	/**
	 * Narrow vehicle query args to the vehicles offered for a service.
	 *
	 * The clause is added beside any existing meta_query without changing what
	 * that query selects: a top-level OR is wrapped so the service clause ANDs
	 * with it instead of joining its alternatives.
	 *
	 * @param array<string, mixed> $args    WP_Query / get_posts() arguments.
	 * @param string               $service 'rental' or 'transfer'.
	 * @return array<string, mixed>
	 */
	public static function restrict_query_to_service(array $args, string $service): array
	{
		$clause   = self::service_meta_query($service);
		$existing = isset($args['meta_query']) && is_array($args['meta_query']) ? $args['meta_query'] : array();

		if (array() === $existing) {
			$args['meta_query'] = array( 'mhmrentiva_service_type' => $clause );
			return $args;
		}

		if ('OR' === strtoupper( (string) ( $existing['relation'] ?? 'AND' ))) {
			$args['meta_query'] = array(
				'relation'                => 'AND',
				$existing,
				'mhmrentiva_service_type' => $clause,
			);
			return $args;
		}

		$existing['mhmrentiva_service_type'] = $clause;
		$args['meta_query']                  = $existing;

		return $args;
	}

	/**
	 * Answers the service clause and the active-vehicle clause first and hands the
	 * query its IDs.
	 *
	 * Both clauses join postmeta on post_id alone in several branches, so the rows
	 * multiply by every meta row a vehicle has: with 300 vehicles of 22 rows the
	 * rental clause took 4 s and the active clause 0.8 s. Here each clause asks one
	 * single-join query for the vehicles it may refuse, and PHP decides those.
	 * Call it last, on the args the query will run with (after
	 * `mhmrentiva_vehicle_query_args`), so extensions still see both clauses.
	 *
	 * WP_Query ignores post__not_in beside post__in, so a query that only had an
	 * exclusion gets it applied here; one that had both keeps ignoring it, as before.
	 * A top-level OR means the clauses do not narrow the query: they stay. So does a
	 * clause an extension changed.
	 *
	 * @param array<string, mixed> $args WP_Query arguments.
	 * @return array<string, mixed>
	 */
	public static function prefilter_service_clause(array $args): array
	{
		$meta_query = $args['meta_query'] ?? null;
		if (! is_array($meta_query) || 'OR' === strtoupper( (string) ( $meta_query['relation'] ?? 'AND' ))) {
			return $args;
		}

		$scope    = array(
			'post_type'   => $args['post_type'] ?? 'mhmrentiva_vehicle',
			'post_status' => $args['post_status'] ?? 'publish',
		);
		$admitted = null;
		$refused  = array();
		$answered = false;

		$service = $meta_query['mhmrentiva_service_type'] ?? null;
		if (null !== $service) {
			if (self::service_meta_query(self::SERVICE_RENTAL) === $service) {
				$refused = self::refused_for_rental($scope);
			} elseif (self::service_meta_query(self::SERVICE_TRANSFER) === $service) {
				$admitted = self::offered_for_transfer($scope);
			} else {
				$admitted = self::vehicle_ids($scope, array( $service ));
			}
			unset($meta_query['mhmrentiva_service_type']);
			$answered = true;
		}

		$active = array_search(\MHMRentiva\Admin\Core\Utilities\MetaQueryHelper::get_active_vehicle_meta_query(), $meta_query, true);
		if (false !== $active) {
			$refused = array_merge($refused, self::inactive($scope));
			unset($meta_query[ $active ]);
			$answered = true;
		}

		if (! $answered) {
			return $args;
		}

		if (isset($args['post__in']) && is_array($args['post__in']) && array() !== $args['post__in']) {
			$ids = array_map('intval', $args['post__in']);
			$ids = null === $admitted ? $ids : array_intersect($ids, $admitted);
		} else {
			$ids = array_diff($admitted ?? self::vehicle_ids($scope), array_map('intval', (array) ( $args['post__not_in'] ?? array() )));
		}
		$ids = array_diff($ids, $refused);

		$args['meta_query'] = $meta_query;
		// An empty post__in means "no restriction" to WP_Query.
		$args['post__in'] = array() === $ids ? array( 0 ) : array_values($ids);

		return $args;
	}

	/**
	 * Vehicles a rental list leaves out: allows_service() of those with a 'transfer' row.
	 *
	 * @param array{post_type: mixed, post_status: mixed} $scope Post type and status.
	 * @return list<int>
	 */
	private static function refused_for_rental(array $scope): array
	{
		return array_values(
			array_filter(
				self::vehicle_ids($scope, array( self::rows_clause(self::SERVICE_META_KEYS, array( self::SERVICE_TRANSFER ), 'IN') ), true),
				static fn(int $id): bool => ! self::allows_service($id, self::SERVICE_RENTAL)
			)
		);
	}

	/**
	 * Vehicles a transfer list may show: allows_service() of those with a 'transfer' or 'both' row.
	 *
	 * @param array{post_type: mixed, post_status: mixed} $scope Post type and status.
	 * @return list<int>
	 */
	private static function offered_for_transfer(array $scope): array
	{
		return array_values(
			array_filter(
				self::vehicle_ids($scope, array( self::rows_clause(self::SERVICE_META_KEYS, array( self::SERVICE_TRANSFER, self::SERVICE_BOTH ), 'IN') ), true),
				static fn(int $id): bool => self::allows_service($id, self::SERVICE_TRANSFER)
			)
		);
	}

	/**
	 * Vehicles the active-vehicle clause leaves out: a listing status decides when
	 * there is one, the vehicle status otherwise, and neither means active.
	 *
	 * @param array{post_type: mixed, post_status: mixed} $scope Post type and status.
	 * @return list<int>
	 */
	private static function inactive(array $scope): array
	{
		return array_values(
			array_filter(
				self::vehicle_ids($scope, array( self::rows_clause(array( MetaKeys::VEHICLE_LIFECYCLE_STATUS, MetaKeys::VEHICLE_STATUS ), 'active', '!=') ), true),
				static function (int $id): bool {
					foreach (array( MetaKeys::VEHICLE_LIFECYCLE_STATUS, MetaKeys::VEHICLE_STATUS ) as $key) {
						$rows = get_post_meta($id, $key, false);
						if (array() !== $rows) {
							// The clause compares in SQL, which ignores case.
							return ! in_array('active', array_map(static fn($row): string => is_scalar($row) ? strtolower( (string) $row) : '', $rows), true);
						}
					}

					return false;
				}
			)
		);
	}

	/**
	 * One join for several keys: vehicles with a row of any of them that compares.
	 *
	 * @param list<string>        $keys
	 * @param string|list<string> $value
	 * @return array<string, mixed>
	 */
	private static function rows_clause(array $keys, $value, string $compare): array
	{
		return array(
			'key'         => $keys,
			'compare_key' => 'IN',
			'value'       => $value,
			'compare'     => $compare,
		);
	}

	/**
	 * @param array{post_type: mixed, post_status: mixed} $scope      Post type and status.
	 * @param list<array<string, mixed>> $meta_query Clauses; none is every vehicle.
	 * @param bool                       $prime      Whether the caller reads the vehicles' meta next.
	 * @return list<int>
	 */
	private static function vehicle_ids(array $scope, array $meta_query = array(), bool $prime = false): array
	{
		$ids = array_values(
			array_map(
				'intval',
				get_posts(
					array(
						'post_type'      => $scope['post_type'],
						'post_status'    => $scope['post_status'],
						'posts_per_page' => -1,
						'fields'         => 'ids',
						'orderby'        => 'none',
						'meta_query'     => $meta_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- One join; the house rules for a listed vehicle.
					)
				)
			)
		);
		if ($prime && array() !== $ids) {
			update_meta_cache('post', $ids);
		}

		return $ids;
	}

	/**
	 * Get vehicle status
	 */
	public static function get_status(int $vehicle_id): string
	{
		$status = get_post_meta($vehicle_id, MetaKeys::VEHICLE_STATUS, true);
		if (! empty($status)) {
			return (string) $status;
		}

		if (\MHMRentiva\Admin\Core\Utilities\MetaQueryHelper::is_migration_fallback_active()) {
			$old = get_post_meta($vehicle_id, '_mhmrentiva_vehicle_availability', true);
			if (empty($old)) {
				$old = get_post_meta($vehicle_id, '_mhmrentiva_vehicle_availability', true);
			}

			$mapping = array(
				'yes'         => 'active',
				'no'          => 'inactive',
				'1'           => 'active',
				'active'      => 'active',
				'0'           => 'inactive',
				'inactive'    => 'inactive',
				'passive'     => 'inactive',
				'maintenance' => 'maintenance',
			);

			if (isset($mapping[ $old ])) {
				return $mapping[ $old ];
			}
		}

		return 'active'; // Default
	}

	/**
	 * Get status label
	 */
	public static function get_status_label(string $status): string
	{
		$labels = array(
			'active'      => __('Active', 'mhm-rentiva'),
			'inactive'    => __('Inactive', 'mhm-rentiva'),
			'maintenance' => __('Maintenance', 'mhm-rentiva'),
		);
		return $labels[ $status ] ?? ucfirst($status);
	}
	/**
	 * Get fuel type label
	 *
	 * @param string $key Fuel type key
	 * @return string Translated label
	 */
	public static function get_fuel_type_label(string $key): string
	{
		// The vehicle editor's own list is the single source, so every surface prints the label
		// the vehicle page shows. 'gasoline' is a legacy stored value for petrol.
		$types = \MHMRentiva\Admin\Vehicle\Meta\VehicleMeta::get_fuel_types();
		if ('gasoline' === $key) {
			$key = 'petrol';
		}

		return $types[ $key ] ?? $key;
	}

	/**
	 * Get transmission label
	 *
	 * @param string $key Transmission key
	 * @return string Translated label
	 */
	public static function get_transmission_label(string $key): string
	{
		$types = \MHMRentiva\Admin\Vehicle\Meta\VehicleMeta::get_transmission_types();

		return $types[ $key ] ?? $key;
	}

	/**
	 * Vehicle placeholder image URL, for a vehicle with no featured image.
	 *
	 * THE SINGLE SOURCE. This is the mechanism VehiclesGrid and VehiclesList
	 * already used (as two byte-identical private copies); it now lives here so
	 * the account templates and the booking form's alternative-vehicle cards
	 * can reach it too. Those three templates used to hardcode
	 * `assets/images/no-image.png`, a file this plugin has never shipped --
	 * every vehicle without a featured image rendered a broken <img> on the
	 * customer's bookings list and booking detail screens.
	 *
	 * It resolves in two steps:
	 *   1. a real image, if a site or a future release drops one of the
	 *      recognised filenames into assets/images/ (the list is unchanged
	 *      from the two originals, `no-image.png` included -- so shipping such
	 *      a file later needs no code change);
	 *   2. otherwise an inline SVG data URI -- a flat grey card reading
	 *      "Vehicle Image". No file, no HTTP request, no third-party asset,
	 *      and nothing that can 404.
	 *
	 * @return string Image URL or data URI. Never empty.
	 */
	public static function get_placeholder_image_url(): string
	{
		$possible_files = array(
			'placeholder-vehicle.jpg',
			'placeholder-vehicle.png',
			'placeholder-vehicle.svg',
			'no-image.jpg',
			'no-image.png',
		);

		foreach ($possible_files as $filename) {
			$file_path = MHMRENTIVA_PLUGIN_DIR . 'assets/images/' . $filename;
			if (file_exists($file_path)) {
				return MHMRENTIVA_PLUGIN_URL . 'assets/images/' . $filename;
			}
		}

		return self::PLACEHOLDER_IMAGE_DATA_URI;
	}

	/**
	 * Inline fallback used by get_placeholder_image_url().
	 *
	 * A 300x200 SVG: `<rect fill="#ddd"/>` plus centred `Vehicle Image` text in
	 * #999. Base64 rather than raw so it can sit in an `src` attribute without
	 * any escaping question. Deliberately NOT run through __() -- it is baked
	 * into the encoded payload, and making it translatable would mean building
	 * and encoding the SVG on every call for a string no screen reader reads
	 * (every consumer supplies its own alt text).
	 */
	private const PLACEHOLDER_IMAGE_DATA_URI = 'data:image/svg+xml;base64,PHN2ZyB3aWR0aD0iMzAwIiBoZWlnaHQ9IjIwMCIgeG1sbnM9Imh0dHA6Ly93d3cudzMub3JnLzIwMDAvc3ZnIj48cmVjdCB3aWR0aD0iMTAwJSIgaGVpZ2h0PSIxMDAlIiBmaWxsPSIjZGRkIi8+PHRleHQgeD0iNTAlIiB5PSI1MCUiIGZvbnQtc2l6ZT0iMTgiIHRleHQtYW5jaG9yPSJtaWRkbGUiIGR5PSIuM2VtIiBmaWxsPSIjOTk5Ij5WZWhpY2xlIEltYWdlPC90ZXh0Pjwvc3ZnPg==';
}
