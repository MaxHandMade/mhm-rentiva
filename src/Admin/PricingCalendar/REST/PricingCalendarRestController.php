<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\PricingCalendar\REST;

if (! defined('ABSPATH')) {
	exit;
}

use MHMRentiva\Admin\Booking\Helpers\Cache;
use MHMRentiva\Admin\Booking\Helpers\SiteTime;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendar;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendarMigration;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendarStore;
use MHMRentiva\Admin\Booking\Pricing\PricingUnavailable;
use MHMRentiva\Admin\Frontend\Shortcodes\Core\AbstractShortcode;
use MHMRentiva\Admin\Frontend\Shortcodes\SearchResults;
use MHMRentiva\Admin\PricingCalendar\PricingCalendarPreview;
use MHMRentiva\Admin\PricingCalendar\PricingCalendarValidator;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * REST surface of the pricing calendar screen. Every route is
 * manage_options. The save here is the only thing that changes the calendar
 * after the migration: one compare-and-swap, so of two managers saving the
 * same revision the second gets a 409 and nothing is lost.
 */
final class PricingCalendarRestController {

	private const NS = 'mhm-rentiva/v1';

	/** The parts of a request body that are the calendar. */
	private const CALENDAR_FIELDS = array( 'enabled', 'base_multiplier', 'weekdays', 'periods', 'extensions' );

	/** Above any real price; keeps the multiplied total a finite number. */
	private const MAX_DAILY_PRICE = 1.0e12;

	public static function register_routes(): void
	{
		$can = static fn(): bool => current_user_can('manage_options');

		register_rest_route(self::NS, '/pricing-calendar', array(
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'get_calendar' ),
				'permission_callback' => $can,
			),
			array(
				'methods'             => 'PUT',
				'callback'            => array( self::class, 'save_calendar' ),
				'permission_callback' => $can,
				// The calendar itself is checked by PricingCalendarValidator, which
				// names the field and says what is wrong with it.
				'args'                => array(
					'revision' => array(
						'type'     => 'string',
						'pattern'  => '^(none|[0-9a-f]{32})$',
						'required' => true,
					),
				),
			),
		));

		register_rest_route(self::NS, '/pricing-calendar/preview', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => array( self::class, 'preview' ),
			'permission_callback' => $can,
			'args'                => array(
				'draft'  => array(
					'type'     => 'object',
					'required' => true,
				),
				'lookup' => array(
					'type' => array( 'object', 'null' ),
				),
			),
		));

		register_rest_route(self::NS, '/pricing-calendar/welcome-dismiss', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => array( self::class, 'dismiss_welcome' ),
			'permission_callback' => $can,
		));
	}

	/** @return WP_REST_Response|WP_Error */
	public static function get_calendar()
	{
		return self::guarded(
			'pricing_calendar_load',
			static function () {
				$state = self::load();
				return self::answer($state['calendar'], $state['raw'], $state['missing'], $state['corrupt']);
			}
		);
	}

	/** @return WP_REST_Response|WP_Error */
	public static function save_calendar(WP_REST_Request $request)
	{
		return self::guarded('pricing_calendar_save', static fn() => self::save($request));
	}

	/** @return WP_REST_Response|WP_Error */
	public static function preview(WP_REST_Request $request)
	{
		return self::guarded(
			'pricing_calendar_preview',
			static function () use ($request) {
				$state = self::load();
				$valid = PricingCalendarValidator::validate(self::calendar_fields($request['draft']), $state['calendar']);
				if ($valid instanceof WP_Error) {
					return $valid;
				}

				$lookup = null;
				if (null !== $request['lookup']) {
					$day = self::lookup_fields( (array) $request['lookup']);
					if ($day instanceof WP_Error) {
						return $day;
					}
					$lookup = PricingCalendarPreview::lookup($valid['calendar'], $state['corrupt'] ? null : $state['calendar'], $day['date'], $day['daily_price']);
				}

				return new WP_REST_Response(
					array(
						'days'   => PricingCalendarPreview::days($valid['calendar'], $state['calendar'], $valid['id_map']),
						'lookup' => $lookup,
					)
				);
			}
		);
	}

	public static function dismiss_welcome(): WP_REST_Response
	{
		delete_option(PricingCalendarMigration::WELCOME_OPTION);
		return new WP_REST_Response(array( 'welcome' => null ));
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 * @throws PricingUnavailable When the calendar cannot be read.
	 */
	private static function save(WP_REST_Request $request)
	{
		PricingCalendarStore::forget();
		$state = self::load();

		// A calendar saved before the migration would stop it from carrying the
		// old prices over. It cannot finish over a corrupt row, though: that one
		// is replaced first, and the migration then adopts the new calendar.
		$migrate_after = false;
		if (! PricingCalendarMigration::is_done()) {
			if (! PricingCalendarMigration::body_has_run()) {
				return self::update_pending();
			}
			if ($state['corrupt']) {
				$migrate_after = true;
			} elseif (PricingCalendarMigration::run()) {
				$state = self::load();
			} else {
				return self::update_pending();
			}
		}

		// Before validation: checked against a calendar the client has not seen,
		// its rows would get misleading errors.
		if (PricingCalendarStore::revision($state['raw']) !== $request['revision']) {
			return self::conflict();
		}

		$valid = PricingCalendarValidator::validate(self::calendar_fields($request->get_json_params()), $state['calendar']);
		if ($valid instanceof WP_Error) {
			return $valid;
		}

		$raw = serialize($valid['calendar']); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- The store compares raw bytes; this is the exact form get_option() would decode.
		if ($raw === $state['raw']) {
			return self::answer($valid['calendar'], $raw);
		}

		$result = null === $state['raw']
			? PricingCalendarStore::insert($raw)
			: PricingCalendarStore::compare_and_swap($state['raw'], $raw);
		if ('error' === $result) {
			return new WP_Error('mhmrentiva_calendar_not_saved', __('The pricing calendar could not be saved. Please try again.', 'mhm-rentiva'), array( 'status' => 500 ));
		}
		if ('ok' !== $result) {
			return self::conflict();
		}

		if ($migrate_after) {
			PricingCalendarMigration::run();
		}
		self::after_save($valid['calendar'], $valid['deleted_ids']);

		return self::answer($valid['calendar'], $raw);
	}

	/**
	 * The stored calendar, or what stands in for it: before the migration the
	 * one the old settings describe, else the explicit default.
	 *
	 * @return array{calendar: array<string, mixed>, raw: ?string, missing: bool, corrupt: bool}
	 * @throws PricingUnavailable When the calendar cannot be read.
	 */
	private static function load(): array
	{
		// The flag first: a migration that finishes between the two reads then
		// shows its calendar, not a "missing" one.
		$migrated = PricingCalendarMigration::is_done();
		$row      = PricingCalendarStore::read_for_edit();

		if (null !== $row['data']) {
			$calendar = $row['data'];
		} elseif ($row['corrupt'] || $migrated) {
			$calendar = PricingCalendar::explicit_default();
		} else {
			$calendar = PricingCalendarMigration::build_from_legacy();
		}

		return array(
			'calendar' => $calendar,
			'raw'      => $row['raw'],
			'missing'  => ! $row['exists'] && $migrated,
			'corrupt'  => $row['corrupt'],
		);
	}

	/**
	 * The body of a GET and of a successful save.
	 *
	 * @param array<string, mixed> $calendar
	 */
	private static function answer(array $calendar, ?string $raw, bool $missing = false, bool $corrupt = false): WP_REST_Response
	{
		$weekdays = array();
		for ($day = 1; $day <= 7; $day++) {
			$weekdays[ $day ] = PricingCalendar::weekday_multiplier($calendar, $day);
		}

		$periods = array();
		foreach ($calendar['periods'] as $period) {
			$period['multiplier'] = (float) $period['multiplier'];
			$period['label']      = PricingCalendarValidator::period_label($period);
			$periods[]            = $period;
		}

		$welcome = get_option(PricingCalendarMigration::WELCOME_OPTION);

		return new WP_REST_Response(
			array(
				'revision'        => PricingCalendarStore::revision($raw),
				'enabled'         => $calendar['enabled'],
				'base_multiplier' => (float) $calendar['base_multiplier'],
				// Objects, so that an empty map does not reach the client as [].
				'weekdays'        => (object) $weekdays,
				'periods'         => $periods,
				'extensions'      => (object) $calendar['extensions'],
				'notices'         => array(
					'welcome' => in_array($welcome, array( 'enabled', 'disabled' ), true) ? $welcome : null,
					'missing' => $missing,
					'corrupt' => $corrupt,
				),
			)
		);
	}

	/**
	 * @param mixed $body
	 * @return array<string, mixed>
	 */
	private static function calendar_fields($body): array
	{
		return is_array($body) ? array_intersect_key($body, array_flip(self::CALENDAR_FIELDS)) : array();
	}

	/**
	 * @param array<string, mixed> $lookup
	 * @return array{date: string, daily_price: float}|WP_Error The error has the shape of the validator's.
	 */
	private static function lookup_fields(array $lookup)
	{
		$fields = array();

		$date = is_string($lookup['date'] ?? null) ? $lookup['date'] : '';
		if (null === SiteTime::instant($date, '12:00')) {
			$fields[] = array(
				'path'    => 'lookup.date',
				'message' => __('Please enter a valid date.', 'mhm-rentiva'),
			);
		}

		$sent  = $lookup['daily_price'] ?? null;
		$price = is_numeric($sent) ? (float) $sent : -1.0;
		if (! ( $price >= 0 && $price <= self::MAX_DAILY_PRICE )) {
			$fields[] = array(
				'path'    => 'lookup.daily_price',
				'message' => __('Enter a valid daily price.', 'mhm-rentiva'),
			);
		}

		if (array() !== $fields) {
			return new WP_Error(
				PricingCalendarValidator::ERROR_CODE,
				__('Some fields need your attention.', 'mhm-rentiva'),
				array(
					'status' => 400,
					'fields' => $fields,
				)
			);
		}

		return array(
			'date'        => $date,
			'daily_price' => $price,
		);
	}

	private static function update_pending(): WP_Error
	{
		return new WP_Error('mhmrentiva_calendar_update_pending', __('Finish the plugin update first.', 'mhm-rentiva'), array( 'status' => 503 ));
	}

	private static function conflict(): WP_Error
	{
		return new WP_Error('mhmrentiva_calendar_conflict', __('Someone else saved the calendar. Reload to see their changes.', 'mhm-rentiva'), array( 'status' => 409 ));
	}

	/**
	 * Everything that follows a completed write. Each step stands alone: the
	 * calendar is saved, so a failure is logged and never reaches the answer.
	 *
	 * @param array<string, mixed> $saved
	 * @param list<string>         $deleted_ids
	 */
	private static function after_save(array $saved, array $deleted_ids): void
	{
		$steps = array(
			// So that a calendar lost later is reported again.
			'missing_notice' => static fn() => delete_option(PricingCalendar::MISSING_NOTICE),
			'availability'   => static fn() => Cache::bump_generation('avail'),
			'html'           => static fn() => AbstractShortcode::flush_all_html_caches(),
			'search_filters' => static fn() => delete_transient(SearchResults::FILTERS_CACHE_KEY),
			'saved_action'   => static function () use ($saved, $deleted_ids): void {
				/**
				 * Fires after the pricing calendar was changed from its screen and
				 * the price caches were cleared. An exception thrown here is logged.
				 *
				 * @param array    $saved       The stored calendar.
				 * @param string[] $deleted_ids Ids of the periods this save removed.
				 */
				do_action('mhmrentiva_pricing_calendar_saved', $saved, $deleted_ids);
			},
		);

		foreach ($steps as $step => $run) {
			try {
				$run();
			} catch (\Throwable $e) {
				self::log('saved, but the step "' . $step . '" failed', $e);
			}
		}
	}

	/**
	 * Run a route. WordPress does not catch what a callback throws, and the
	 * calendar's filters run other plugins' code.
	 *
	 * @param callable(): (WP_REST_Response|WP_Error) $route
	 * @return WP_REST_Response|WP_Error
	 */
	private static function guarded(string $entry, callable $route)
	{
		try {
			return $route();
		} catch (PricingUnavailable $e) {
			$e->report($entry);
			return new WP_Error('mhmrentiva_calendar_unavailable', PricingUnavailable::admin_message(), array( 'status' => 500 ));
		} catch (\Throwable $e) {
			self::log($entry . ' failed', $e);
			return new WP_Error('mhmrentiva_calendar_failed', __('Something went wrong. Please try again.', 'mhm-rentiva'), array( 'status' => 500 ));
		}
	}

	private static function log(string $what, \Throwable $e): void
	{
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- The exception stops here; without this line its cause would be lost.
		error_log(sprintf('MHM Rentiva: pricing calendar: %s: %s: %s in %s:%d', $what, get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
	}
}
