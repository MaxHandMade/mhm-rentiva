<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Core\Utilities;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * Database Migration Manager
 *
 * Runs the plugin's version-gated schema and data migrations. Through 4.2.0
 * this also created and maintained up to 20 named indexes on WordPress CORE
 * tables (wp_posts/wp_postmeta/wp_usermeta) on every install -- a same-day
 * independent audit verdicted REMOVE 20/20 on that surface (core tables are
 * shared with every other plugin and theme; this plugin has no way to know
 * it is safe to keep piling composite indexes onto them), and the owner
 * approved removal. RetiredIndexes::drop() now retires those 20 plus 15
 * prefix-rename:ignore-start -- legacy name mentioned as DATA in this sentence, not a live identifier for the sweep to rename.
 * pre-6.0.0-rename `idx_mhm_*` twins the rename itself never cleaned up.
 * prefix-rename:ignore-end
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This file is the schema migrator: CREATE/ALTER/DROP and one-shot data backfills. WordPress has no core API for DDL. Every statement below is version-gated and runs once per install; each one changes the rows it just read, so there is nothing to cache. Tables touched are this plugin's own plus wp_posts/wp_postmeta/wp_options during the 6.0.0 rename. SchemaChange is not suppressed anywhere in this file: every DDL statement below reports it. Scope is bounded by the version gate, not by user input.
final class DatabaseMigrator {





	/**
	 * Migration version
	 *
	 * Bump this when a new schema-creating migration is added so that
	 * `version_compare()` triggers `run_migrations()` on existing installs.
	 *
	 * 4.11.0 (2026-12-20): PricingCalendarMigration::run() writes the pricing
	 * calendar option (mhmrentiva_pricing_periods) from the 6.6.2 pricing
	 * settings, verifies it, then its own done flag
	 * (mhmrentiva_pricing_calendar_migrated). Called on every body run,
	 * outside the booking_ts_done() condition (plan D12): it does not depend on
	 * the 4.8.0 rebuild. Its result does not hold the stamp -- until the flag
	 * exists the resolver builds the same calendar in memory, so prices do not
	 * change -- and admin_init retries it (Plugin.php,
	 * PricingCalendarMigration::maybe_run_from_hook()).
	 *
	 * 4.10.0 (2026-11-11): release_offline_manual_deadlines_4100() deletes the
	 * payment deadline on bookings entered by hand and paid outside the site.
	 * Before 6.4.0 every such booking got a 30-minute deadline; AutoCancel no
	 * longer sweeps them, but BookingConflicts still reads a pending booking
	 * past its deadline as holding nothing, so the vehicle could be booked
	 * twice. Without the deadline the booking holds its vehicle again.
	 *
	 * 4.9.0 (2026-10-26): clear_elementor_css_490() queues the Elementor page CSS
	 * rebuild again (ElementorStyleIdMigration, idempotent): the booking form
	 * moved to the front-end standard (rvs-booking classes and --rvs-booking-*
	 * tokens), so CSS Elementor generated for the old form selectors would style
	 * nothing until rebuilt. Only queues; the files regenerate on the next visit.
	 *
	 * 4.8.0 (2026-10-26): normalise_booking_timestamps_480() rebuilds every
	 * booking's `_mhmrentiva_start_ts` / `_mhmrentiva_end_ts` from its stored
	 * local date and time in the site timezone. WooCommerce checkouts used to
	 * store the wall time read as UTC; form bookings stored the real instant.
	 * Own done flag (BOOKING_TS_DONE_OPTION), written only after the last
	 * batch -- the add-on reads that flag, not this stamp, to know every
	 * stored stamp is a real instant.
	 *
	 * 4.7.0 (2026-10-25): clear_elementor_css_470() queues the Elementor page CSS
	 * rebuild again (ElementorStyleIdMigration, whose run is idempotent): the
	 * vehicle card moved to the front-end standard (rvs-card classes and
	 * --rvs-card-* tokens), so CSS Elementor generated for the old card
	 * selectors would style nothing until rebuilt.
	 *
	 * 4.6.0 (2026-10-13): rebuild_elementor_plain_text_460() queues
	 * ElementorPlainTextMigration: Elementor pages holding a Rentiva widget get
	 * their stored plain text (post_content) rebuilt and their markdown cache
	 * dropped, removing the saving admin's data those copies leaked. Own done
	 * flag; queued only, like 4.5.0, because Elementor is not up yet here.
	 *
	 * 4.5.0 (2026-10-06): migrate_elementor_style_ids_450() queues
	 * ElementorStyleIdMigration: the search widget's typography and the booking
	 * form's shadow move from their language-derived ids to fixed ones, and
	 * Elementor's page CSS is rebuilt. Own done flag (same reason as 4.4.0). It
	 * only marks the work pending: this migrator runs on plugins_loaded, before
	 * Elementor builds its managers on init, so admin_init does the work.
	 *
	 * 4.4.1 (2026-09-28): migrate_contact_attachments_441() moves contact-form
	 * attachments from the public uploads folder into the private store
	 * (ContactAttachmentMigration). Own done flag, same reason as 4.4.0: the
	 * body replays on every later stamp bump.
	 *
	 * 4.4.0 (2026-09-27): migrate_contact_status_440() marks every contact
	 * message stored before the upgrade as read. It carries its own done flag
	 * because this migrator replays its whole body on every later stamp
	 * bump -- without the flag, messages an admin marked unread would flip
	 * back to read on the next upgrade.
	 *
	 * 4.3.0 (2026-08-03): Retires the core-table index surface -- see the
	 * class docblock. RetiredIndexes::drop() replaces
	 * add_performance_indexes()/add_missing_indexes(); without this bump the
	 * cleanup never runs on an existing install, exactly the failure mode the
	 * 4.1.0 note below already warns about.
	 *
	 * 4.1.0 (2026-08-02): PrefixMigrationMap::POST_TYPES gained the
	 * contact-message type, so the 6.0.0 rename step now moves a family it did
	 * not move at 4.0.0. 4.0.0 has never shipped, so no install can be sitting
	 * on it -- but the standing law is that the stamp moves in the same commit
	 * as the step, and bumping also reaches the dev and CI stacks that already
	 * ran 4.0.0. Every earlier step is idempotent (re-verified for the 3.15.0
	 * bump), so the extra replay costs a run, not correctness.
	 */
	private const CURRENT_VERSION = '4.11.0';

	/**
	 * Set to '1' once normalise_booking_timestamps_480() has gone through
	 * every booking. Written only after the last batch, so a run that dies
	 * half-way leaves it absent: the add-on treats stored stamps as real
	 * instants only while this flag exists.
	 *
	 * @see normalise_booking_timestamps_480()
	 */
	public const BOOKING_TS_DONE_OPTION = 'mhmrentiva_booking_ts_normalised_480';

	/**
	 * Bookings read per query by normalise_booking_timestamps_480().
	 */
	private const BOOKING_TS_BATCH = 100;

	/**
	 * How many admin_init requests may re-run normalise_booking_timestamps_480()
	 * on its own after a run that left BOOKING_TS_DONE_OPTION unset.
	 *
	 * The migrator stamps 4.8.0 whatever this step's outcome, so without this
	 * lane a failed write would wait for the next stamp bump while the add-on
	 * stays on its old reading. Bounded for the same reason as
	 * INDEX_CLEANUP_MAX_ATTEMPTS: admin_init is reachable on every admin
	 * request, and a failure that survives three requests is not transient.
	 *
	 * @see retry_booking_timestamps_480()
	 */
	public const BOOKING_TS_MAX_ATTEMPTS = 3;

	/**
	 * Retry-lane attempts within the current version gate. Deleted when the
	 * step succeeds and before the migrator body runs the step again, so a
	 * later stamp bump starts with a fresh budget.
	 */
	public const BOOKING_TS_ATTEMPTS_OPTION = 'mhmrentiva_booking_ts_normalise_attempts';

	/**
	 * Whether migrate_contact_status_440() has already run once.
	 *
	 * @see migrate_contact_status_440()
	 */
	public const CONTACT_STATUS_DONE_OPTION = 'mhmrentiva_contact_status_migrated';

	/**
	 * The cutoff timestamp (local time, same clock as post_date) below which
	 * migrate_contact_status_440() moves `new` rows to `read`. Recorded the
	 * first time the step runs so a later replay of run_migrations() (see the
	 * class docblock) always compares against the ORIGINAL upgrade moment,
	 * not whatever "now" happens to be on that later request.
	 *
	 * @see migrate_contact_status_440()
	 */
	public const CONTACT_STATUS_CUTOFF_OPTION = 'mhmrentiva_contact_status_migrated_at';

	/**
	 * Mutex for run_migrations(). Same shape and semantics as the add-on's
	 * ProDatabaseMigrator::LOCK_OPTION: a row inserted with INSERT IGNORE, so
	 * two concurrent requests cannot both think they own it.
	 */
	public const LOCK_OPTION = 'mhmrentiva_migration.lock';

	/** A lock older than this is a run that died; the next caller takes it over. */
	public const LOCK_TIMEOUT = 900;

	/**
	 * The LOCK_OPTION value this request wrote ('' when it holds no lock).
	 * release_lock() deletes only a row still carrying it: a run that outlived
	 * LOCK_TIMEOUT may have been taken over, and deleting the new owner's row
	 * would let a third request migrate concurrently. Same rule as the
	 * add-on's VendorPanelPage::release_seed_lock().
	 */
	private static string $held_lock = '';

	/**
	 * Whether a migration lane may run in this request context.
	 *
	 * An admin page load, cron or WP-CLI -- never admin-ajax.php or
	 * admin-post.php, both reachable anonymously. AJAX sets WP_ADMIN (so
	 * is_admin() is true) and fires admin_init even for nopriv actions, which is
	 * how an anonymous contact-form submission used to pay for, and race, the
	 * whole migration. admin-post.php has the identical shape: it also defines
	 * WP_ADMIN and fires admin_init before WordPress has authenticated the
	 * request, then serves `admin_post_nopriv_*` actions to a logged-out
	 * visitor -- so `is_admin()` is true and `wp_doing_ajax()` is false there
	 * too, and without $is_admin_post this gate would wave it through. Pure so
	 * it can be tested without faking the request. Mirrors
	 * mhmrentiva_pro_lane_context_allows().
	 */
	public static function context_allows(bool $is_admin, bool $is_ajax, bool $is_cron, bool $is_cli, bool $is_admin_post = false): bool
	{
		if ($is_cron || $is_cli) {
			return true;
		}

		return $is_admin && ! $is_ajax && ! $is_admin_post;
	}

	/**
	 * How many admin_init requests in a row the core-table index cleanup may
	 * fail before run_migrations() stops retrying and stamps anyway.
	 *
	 * The retry that keeps this version-gated migration from stranding a
	 * half-cleaned install has always run on every `admin_init` (Plugin.php),
	 * a hook that fires for an
	 * unauthenticated admin-post.php/admin-ajax.php request just as it does
	 * for a logged-in one. Unbounded, that turns a DB user without
	 * INDEX/ALTER grants -- ordinary on managed hosting, not a contrived
	 * edge case -- into an unauthenticated, unthrottled trigger for a full
	 * migration replay (dbDelta across ~10 tables, up to 35 SHOW/DROP
	 * statements, one log write) on every such request, forever.
	 *
	 * 3 is enough to self-heal a TRANSIENT failure (a lock, a permissions
	 * grant that lands moments after upgrade, a replica briefly behind) --
	 * each attempt is a separate request, so three tries already span
	 * whatever the site's next few admin/cron hits happen to be, not three
	 * retries in the same second. A DB user that will never have
	 * INDEX/ALTER cannot succeed on attempt 4 any more than attempt 1, so
	 * raising this further only spends more of an unauthenticated caller's
	 * requests on work that cannot finish. Once the budget is exhausted the
	 * version stamps anyway (see run_migrations()) so the retry ends; the
	 * still-undropped names are recorded in
	 * self::INDEX_CLEANUP_UNFINISHED_OPTION for whoever investigates.
	 */
	public const INDEX_CLEANUP_MAX_ATTEMPTS = 3;

	/**
	 * Counts consecutive failed attempts within the CURRENT version gate.
	 * Reset to zero (by deletion) the moment that gate closes, whether by a
	 * clean success or by INDEX_CLEANUP_MAX_ATTEMPTS being exhausted -- so a
	 * future CURRENT_VERSION bump that touches the index surface again
	 * starts its own budget at zero rather than inheriting this one's count.
	 */
	private const INDEX_CLEANUP_ATTEMPTS_OPTION = 'mhmrentiva_index_cleanup_attempts';

	/**
	 * Diagnostic record of the index names still undropped when the retry
	 * budget was exhausted. Written only on that path; not read by any
	 * screen today -- this is a breadcrumb for whoever investigates next,
	 * the same role RetiredIndexes::drop()'s own 'skipped' log entry plays
	 * for the success path.
	 */
	private const INDEX_CLEANUP_UNFINISHED_OPTION = 'mhmrentiva_index_cleanup_unfinished';

	/**
	 * Failed tenant-isolation migrations are retried on separate requests, then
	 * rate-limited without ever stamping an incomplete schema as current.
	 */
	private const MULTI_TENANT_MAX_ATTEMPTS    = 3;
	private const MULTI_TENANT_RETRY_DELAY     = 3600;
	private const MULTI_TENANT_ATTEMPTS_OPTION = 'mhmrentiva_multi_tenant_migration_attempts';
	private const MULTI_TENANT_BLOCKED_OPTION  = 'mhmrentiva_multi_tenant_migration_blocked';

	/**
	 * Rows rewritten per statement by the 6.0.0 rename.
	 *
	 * Every rewrite below is a loop of bounded statements rather than one
	 * unbounded UPDATE, so a site with millions of meta rows makes progress in
	 * chunks instead of holding one lock until the request times out. The step
	 * is idempotent, so a run that dies part-way simply resumes.
	 */
	private const RENAME_BATCH = 5000;

	/**
	 * The merge-loser backup table for the CURRENT run, or null before one is
	 * needed. Reset at the top of migrate_prefix_rename_600() so each run gets
	 * its own table and a run with nothing to discard creates none at all.
	 */
	private static ?string $merge_loser_table = null;

	/**
	 * Set only when the most recent run_migrations() call returned false
	 * because LOCK_OPTION was held by another request -- never for any other
	 * failure. See last_run_was_lock_busy().
	 */
	private static bool $last_run_was_lock_busy = false;

	/**
	 * Whether normalise_booking_timestamps_480() already ran in this request,
	 * so the retry lane never spends an attempt right after the migrator body
	 * (Lane A on plugins_loaded, then admin_init) ran and failed the step.
	 */
	private static bool $booking_ts_ran_this_request = false;

	/**
	 * Sanitize DB table identifiers to a strict whitelist.
	 */
	private static function sanitize_table_identifier(string $table): string
	{
		return preg_replace('/[^A-Za-z0-9_]/', '', $table) ?? '';
	}

	/**
	 * The oldest add-on this Lite may migrate alongside.
	 *
	 * 6.0.0 is the floor for the same reason it is Pro's: that is the release in
	 * which every shared identifier changed name at once, so there is no partial
	 * compatibility to express.
	 */
	private const REQUIRES_PRO = '6.0.0';

	/**
	 * Does this add-on version survive the rename?
	 *
	 * PURE, and separate from the constant it is normally fed, deliberately --
	 * copied from Pro's design for the reason Pro's own docblock gives: a
	 * constant cannot be redefined, so a check written directly against
	 * MHMRENTIVA_PRO_VERSION could only ever be exercised against whichever Pro
	 * happens to be installed. The FAILURE path -- the only one that matters --
	 * would be untestable, which is how Pro's floor constant spent its whole life
	 * as a declaration nothing enforced.
	 *
	 * '' means no add-on present, which is fine: Lite alone migrates happily.
	 *
	 * @param string $pro The add-on's reported version, or '' when absent.
	 */
	public static function pro_satisfies(string $pro): bool
	{
		if ('' === $pro) {
			return true;
		}

		return version_compare($pro, self::REQUIRES_PRO, '>=');
	}

	/**
	 * Which add-on is present, if any.
	 *
	 * MHMRENTIVA_PRO_VERSION is read rather than the underscored spelling because
	 * the add-on has defined THIS name since well before the rename (5.2.3 spells
	 * it exactly this way), so it identifies an OLD add-on just as reliably as a
	 * new one. That is what makes the guard work at all.
	 */
	private static function installed_pro_version(): string
	{
		return defined('MHMRENTIVA_PRO_VERSION') ? (string) constant('MHMRENTIVA_PRO_VERSION') : '';
	}

	/**
	 * Say why nothing is happening, in the one place an administrator will look.
	 *
	 * Touches no add-on symbol and no database: the whole premise is that the
	 * other side speaks a different vocabulary, and a notice that fatals is worse
	 * than no notice at all.
	 */
	public static function render_pro_lockstep_notice(): void
	{
		if (! current_user_can('activate_plugins')) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: 1: installed add-on version, 2: required add-on version. */
					__(
						'MHM Rentiva has paused its database update: MHM Rentiva Pro %1$s is installed, but %2$s or newer is required. Update MHM Rentiva Pro to continue. Your data has not been changed.',
						'mhm-rentiva'
					),
					self::installed_pro_version(),
					self::REQUIRES_PRO
				)
			)
		);
	}

	/**
	 * Run all pending migrations
	 *
	 * 🔴 THE LOCKSTEP IS TWO-SIDED FROM 6.0.0. The add-on refuses to boot or to
	 * migrate against an old Lite; until now nothing on this side reciprocated,
	 * which left one cell of the upgrade matrix open and dangerous: new Lite with
	 * an OLD add-on still installed ran this entire migration -- including the
	 * vendor-identity rewrite -- underneath an add-on whose every query still
	 * spells the old names. The add-on's own bootstrap records that this exact
	 * combination "produced the white screen" during development.
	 *
	 * Refusing is strictly better than half-migrating. A site that stops here
	 * still has all its data under the old names and needs one plugin update; a
	 * site that migrated underneath an old add-on has data the installed code
	 * cannot see, and no way back that does not involve this same migration
	 * running backwards.
	 *
	 * The guard sits HERE rather than at the three call sites (Plugin.php's
	 * admin_init hook and the two paths in the bootstrap file) so that no future
	 * caller can route around it.
	 *
	 * $index_cleanup_expected / $index_cleanup_runner are TEST-ONLY seams,
	 * threaded straight into RetiredIndexes::drop() ($expected / $runner
	 * there). Every real caller passes neither: production always cleans
	 * self::CURRENT_VERSION's real index list with the real DROP INDEX
	 * runner. A test uses them to force a controlled failure against a
	 * disposable fixture table without ever touching a real WordPress core
	 * table -- see IndexCleanupRetryBoundTest.
	 *
	 * @param array<string, array<string, list<array{seq:int, col:string, sub:?int, non_unique:int, type:string}>>>|null $index_cleanup_expected
	 * @param callable(string,string):bool|null $index_cleanup_runner
	 * @param callable():bool|null $multi_tenant_runner Test seam for the Pro-owned tenant schema step.
	 * @return bool True only when the migration is complete or already current.
	 */
	public static function run_migrations(?array $index_cleanup_expected = null, ?callable $index_cleanup_runner = null, ?callable $multi_tenant_runner = null): bool
	{
		self::$last_run_was_lock_busy = false;

		if (! self::pro_satisfies(self::installed_pro_version())) {
			add_action('admin_notices', array( self::class, 'render_pro_lockstep_notice' ));

			return false;
		}

		self::adopt_legacy_db_version();

		// Fast path, before the lock: admin_init calls this on every admin
		// request, and an up-to-date install must not pay an INSERT, a DELETE
		// and an alloptions flush for it. Same placement as the add-on's
		// ProDatabaseMigrator::run_migrations().
		if (! version_compare(self::stored_db_version(), self::CURRENT_VERSION, '<')) {
			return true;
		}

		if (! self::acquire_lock()) {
			self::$last_run_was_lock_busy = true;

			return false;
		}

		try {
			return self::run_migrations_locked($index_cleanup_expected, $index_cleanup_runner, $multi_tenant_runner);
		} finally {
			self::release_lock();
		}
	}

	/**
	 * Whether the last run_migrations() call declined only because another
	 * request held LOCK_OPTION -- never because the migration itself failed.
	 *
	 * Backs mhmrentiva_single_site_activation(): a held lock (e.g. the previous
	 * request died on a fatal mid-migration, and the lock is still fresh for up
	 * to LOCK_TIMEOUT seconds) must not be reported as an activation failure --
	 * the lock holder is doing the work, and the plugin has every reason to
	 * believe it will finish. Reset to false at the top of every
	 * run_migrations() call, so a stale true from an earlier call can never
	 * leak into a later, unrelated one.
	 */
	public static function last_run_was_lock_busy(): bool
	{
		return self::$last_run_was_lock_busy;
	}

	/**
	 * The migration body, entered only while holding LOCK_OPTION.
	 *
	 * @param array<string, array<string, list<array{seq:int, col:string, sub:?int, non_unique:int, type:string}>>>|null $index_cleanup_expected
	 * @param callable(string,string):bool|null $index_cleanup_runner
	 * @param callable():bool|null $multi_tenant_runner
	 */
	private static function run_migrations_locked(?array $index_cleanup_expected, ?callable $index_cleanup_runner, ?callable $multi_tenant_runner): bool
	{
		// Another request may have finished the migration while we waited for
		// the lock; read the stamp fresh rather than from this request's cache.
		wp_cache_delete('alloptions', 'options');
		wp_cache_delete('mhmrentiva_db_version', 'options');

		$current_version = self::stored_db_version();

		if (version_compare($current_version, self::CURRENT_VERSION, '<')) {
			$has_ledger_cluster = class_exists(\MHMRentiva\Core\Database\Migrations\LedgerMigration::class);
			if ( ( $has_ledger_cluster || null !== $multi_tenant_runner ) && self::multi_tenant_circuit_is_open() ) {
				return false;
			}

			// FIRST, and the order is load-bearing rather than tidy. Every other
			// step in this method now speaks the NEW names:
			// migrate_vehicle_lifecycle_status() selects
			// post_type = 'mhmrentiva_vehicle', create_table() builds
			// `mhmrentiva_payout_audit`. Run any of them ahead of the rename and
			// they either see an empty world and stamp their own "done" flag over
			// data they never looked at, or plant an empty destination table the
			// RENAME below then has to reclaim.
			self::migrate_prefix_rename_600();

			self::create_transfer_tables(); // VIP Transfer Tables

			// Payout governance schema (the `payout_audit` table + the seven
			// `mhmrentiva_*` capabilities added to the administrator role)
			// belongs to the add-on's GovernanceService -- the class that actually
			// reads/writes the audit trail and enforces those capabilities.
			// Gated on its presence rather than a registration check for the same
			// reason as the ledger-audit cluster below: this is a question of which
			// FILES this build ships, not which features are registered as
			// active. A registration gate would also skip the schema on an add-on
			// install whose extension is not yet activated, and since
			// run_migrations() is version-gated it would not re-run after
			// activation -- leaving the add-on with a half-built schema.
			if (class_exists(\MHMRentiva\Core\Financial\GovernanceService::class)) {
				self::create_table('mhmrentiva_payout_audit');
				self::register_governance_capabilities();
			}

			// Financial / ledger-audit schema. Every table in this cluster --
			// `ledger`, `commission_policy`, and the `key_registry` that holds the
			// ledger-signing keys -- belongs to the add-on; Lite ships no class that
			// reads or writes any of them, only the add-on does. Creating them anyway
			// left dead schema in every Lite install.
			//
			// Gated on LedgerMigration (the seam that owns the cluster's primary
			// table) rather than on a registration check: this is a question about
			// which FILES this build ships, not which features are registered as
			// active. A registration gate would also skip the schema on an add-on
			// install whose extension is not yet activated, and since
			// run_migrations() is version-gated it would not re-run after
			// activation -- leaving the add-on with a half-built schema. Mirrors
			// create_transfer_tables()'s class_exists() gate below.
			if (class_exists(\MHMRentiva\Core\Database\Migrations\LedgerMigration::class)) {
				\MHMRentiva\Core\Database\Migrations\LedgerMigration::create_table();
				self::create_key_registry_table();

				if (class_exists(\MHMRentiva\Core\Database\Migrations\CommissionPolicyMigration::class)) {
					\MHMRentiva\Core\Database\Migrations\CommissionPolicyMigration::create_table();
				}

				// Adds tenant_id to ledger / key_registry / payout_audit, so it can
				// only run once those exist. In Lite it ALTERed three absent tables,
				// failing three times per upgrade.
			}

			if ( $has_ledger_cluster || null !== $multi_tenant_runner ) {
				$multi_tenant_success = null !== $multi_tenant_runner
					? (bool) $multi_tenant_runner()
					: \MHMRentiva\Core\Database\Migrations\MultiTenantMigration::run();

				if ( ! $multi_tenant_success ) {
					self::record_multi_tenant_failure();
					return false;
				}

				self::clear_multi_tenant_failure_state();
			}
			// SaaS Control Plane scaffolding removed (#4 cleanup) — drop its dead tables.
			self::drop_orchestration_tables();
			// Geo-blocking removed — drop the option that promised it was ON.
			self::delete_dead_country_restriction_option();
			// Settings -> Security tab removed — drop the rows it left behind.
			self::delete_dead_security_setting_keys();
			// API-key management removed — drop the credentials it stored.
			self::delete_dead_api_key_option();
			// The scheduled-notification queue had no producer; the cron and its
			// table go with the class.
			self::remove_dead_notification_queue();
			// Vendor Reports / Appeals (v4.35.0)
			if (class_exists(\MHMRentiva\Core\Database\Migrations\VendorReportsMigration::class)) {
				\MHMRentiva\Core\Database\Migrations\VendorReportsMigration::create_table();
			}
			self::cleanup_orphan_data();
			self::migrate_standalone_settings();
			self::migrate_vehicle_lifecycle_status();
			self::migrate_contact_status_440();
			self::migrate_contact_attachments_441();
			self::migrate_elementor_style_ids_450();
			self::rebuild_elementor_plain_text_460();
			self::clear_elementor_css_470();
			self::clear_elementor_css_490();
			// A body run is a new version gate: the retry lane's budget starts over.
			delete_option(self::BOOKING_TS_ATTEMPTS_OPTION);
			self::normalise_booking_timestamps_480();
			// 4.10.0 judges each booking on its stored instants, so it runs only
			// once the 4.8.0 rebuild has corrected them (an upgrade from 6.3.1
			// runs both in this body). Unfinished: the retry lane runs it when
			// the rebuild completes (retry_booking_timestamps_480()).
			if (self::booking_ts_done()) {
				self::release_offline_manual_deadlines_4100();
			}
			// 4.11.0: after the 6.0.0 rename and the settings steps above, so it
			// reads the legacy pricing settings under their current names.
			// Unconditional; run() catches every \Throwable and logs each failed
			// attempt, so it cannot skip the index cleanup or the stamp below.
			// A false result is retried by admin_init
			// (PricingCalendarMigration::maybe_run_from_hook()).
			\MHMRentiva\Admin\Booking\Pricing\PricingCalendarMigration::run();

			// Retire the core-table index surface. RetiredIndexes is the single
			// source of truth: uninstall.php calls the same method, against the
			// same list. A failed drop is loud, not swallowed -- but it is also
			// BOUNDED (self::INDEX_CLEANUP_MAX_ATTEMPTS): a transient failure
			// still self-heals by retrying from scratch on a later request, but
			// a permanent one (see the constant's own docblock) must not loop
			// forever, because admin_init -- this method's other caller,
			// Plugin.php -- is reachable by an unauthenticated request. Every
			// step above is idempotent (see their own docblocks), so replaying
			// them costs a request, not correctness.
			global $wpdb;
			$index_cleanup = RetiredIndexes::drop($wpdb, $index_cleanup_expected, $index_cleanup_runner);
			if (array() !== $index_cleanup['failed']) {
				$attempts = ( (int) get_option(self::INDEX_CLEANUP_ATTEMPTS_OPTION, 0) ) + 1;
				update_option(self::INDEX_CLEANUP_ATTEMPTS_OPTION, $attempts, false);

				if ($attempts < self::INDEX_CLEANUP_MAX_ATTEMPTS) {
					// Still within budget: loud once for THIS attempt -- a
					// silent unbounded retry is not "failing loudly" if
					// nothing ever says WHY admin_init keeps replaying the
					// whole migration -- then return without stamping, so the
					// next request tries again from scratch. 'skipped' is
					// recorded alongside 'failed' here too -- a name in
					// 'skipped' is not itself a failure, but seeing it next to
					// a genuine failure is exactly when an administrator most
					// needs to know some retired names were left in place
					// because they do not match this plugin's shape.
					if (class_exists(\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::class)) {
						\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::error(
							'Core-table index cleanup did not finish; database migration will retry on the next request',
							array(
								'attempt'      => $attempts,
								'max_attempts' => self::INDEX_CLEANUP_MAX_ATTEMPTS,
								'failed'       => $index_cleanup['failed'],
								'skipped'      => $index_cleanup['skipped'],
							),
							\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::CATEGORY_SYSTEM
						);
					}
					return false;
				}

				// Budget exhausted: self::INDEX_CLEANUP_MAX_ATTEMPTS consecutive
				// requests have all failed to drop the same names, which is the
				// permanent-failure case -- a transient one would have cleared by
				// now. Looping further only spends another caller's request (an
				// unauthenticated one, if it arrives via admin-post.php/
				// admin-ajax.php) on 35 more SHOW/DROP statements for no new
				// outcome. Stamp below so the retry ends -- same as a clean
				// success -- but record exactly what is still undropped for
				// whoever investigates, and log once more at the moment the
				// budget closes rather than on every future request. The
				// attempt counter itself is cleared (not left at
				// INDEX_CLEANUP_MAX_ATTEMPTS): its job was bounding retries
				// within THIS version gate, which is about to close either way.
				delete_option(self::INDEX_CLEANUP_ATTEMPTS_OPTION);
				update_option(self::INDEX_CLEANUP_UNFINISHED_OPTION, $index_cleanup['failed'], false);
				if (class_exists(\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::class)) {
					\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::error(
						'Core-table index cleanup did not finish after the retry budget; stamping the migration so it stops retrying',
						array(
							'attempts' => $attempts,
							'failed'   => $index_cleanup['failed'],
							'skipped'  => $index_cleanup['skipped'],
						),
						\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::CATEGORY_SYSTEM
					);
				}
				// Falls through to the stamp below on purpose.
			} else {
				// A clean run (nothing failed, whether or not anything needed
				// dropping) closes this version gate for good -- reset the
				// budget so a FUTURE CURRENT_VERSION bump that touches the
				// index surface again starts its own count at zero rather than
				// inheriting a stale one, and clear any earlier diagnostic
				// record now that there is nothing outstanding.
				delete_option(self::INDEX_CLEANUP_ATTEMPTS_OPTION);
				delete_option(self::INDEX_CLEANUP_UNFINISHED_OPTION);
			}

			// Update version in database
			update_option('mhmrentiva_db_version', self::CURRENT_VERSION);

			// Log migration
			if (class_exists(\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::class)) {
				$migration_log_context = array(
					'from_version' => $current_version,
					'to_version'   => self::CURRENT_VERSION,
				);
				if (array() !== $index_cleanup['skipped']) {
					// Not a failure on the success path either -- the migration
					// still completes and the version still stamps -- but worth
					// recording once: these retired index names were found with a
					// different shape than this plugin ever created and were left
					// in place rather than assumed to be ours.
					$migration_log_context['index_cleanup_skipped'] = $index_cleanup['skipped'];
				}
				\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::info(
					'Database migration completed',
					$migration_log_context,
					\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::CATEGORY_SYSTEM
				);
			}
		}

		return true;
	}

	/**
	 * WordPress action adapter for the retry lane.
	 *
	 * The migration result remains available to activation and tests, while the
	 * action contract intentionally discards it. Gated by context_allows(): this
	 * is the admin_init retry (Plugin.php), a hook that also fires for an
	 * unauthenticated admin-ajax.php or admin-post.php request, neither of
	 * which must ever trigger a migration.
	 */
	public static function run_migrations_from_hook(): void {
		if (! self::context_allows(is_admin(), wp_doing_ajax(), wp_doing_cron(), defined('WP_CLI') && WP_CLI, 'admin-post.php' === ( $GLOBALS['pagenow'] ?? '' ))) {
			return;
		}

		self::run_migrations();
		self::retry_booking_timestamps_480();
	}

	/**
	 * Whether normalise_booking_timestamps_480() has finished. A method, not an
	 * inline get_option(), because the lane reads it again after the step ran.
	 *
	 * @phpstan-impure
	 */
	private static function booking_ts_done(): bool
	{
		return '1' === get_option(self::BOOKING_TS_DONE_OPTION);
	}

	/**
	 * The bounded retry lane for normalise_booking_timestamps_480().
	 *
	 * Runs ONLY that step -- never the rest of the migrator body -- and only
	 * when the stamp is already at 4.8.0 or later, the done flag is absent,
	 * the step has not run in this request, and fewer than
	 * BOOKING_TS_MAX_ATTEMPTS retries have been spent. The attempt that uses
	 * up the budget logs one error; after that the lane is silent until the
	 * next stamp bump runs the step again with a fresh budget.
	 *
	 * Callers gate the request context (run_migrations_from_hook()).
	 */
	public static function retry_booking_timestamps_480(): void
	{
		if (self::$booking_ts_ran_this_request
			|| ! self::pro_satisfies(self::installed_pro_version())
			|| version_compare(self::stored_db_version(), '4.8.0', '<')
			|| self::booking_ts_done()
		) {
			return;
		}

		$attempts = (int) get_option(self::BOOKING_TS_ATTEMPTS_OPTION, 0);
		if ($attempts >= self::BOOKING_TS_MAX_ATTEMPTS) {
			return;
		}

		if (! self::acquire_lock()) {
			return;
		}

		try {
			// Another request may have finished the step while we waited.
			wp_cache_delete(self::BOOKING_TS_DONE_OPTION, 'options');
			wp_cache_delete('alloptions', 'options');
			if (self::booking_ts_done()) {
				return;
			}

			++$attempts;
			update_option(self::BOOKING_TS_ATTEMPTS_OPTION, $attempts, false);

			$counts = self::normalise_booking_timestamps_480();
			if (self::booking_ts_done()) {
				// Deferred from the body run: see run_migrations_locked().
				self::release_offline_manual_deadlines_4100();
			}

			if (! self::booking_ts_done()
				&& $attempts >= self::BOOKING_TS_MAX_ATTEMPTS
				&& class_exists(\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::class)
			) {
				\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::error(
					'Booking timestamp rebuild (4.8.0) still failing after the retry budget; it stops retrying until the next migration run',
					array(
						'attempts' => $attempts,
						'counts'   => $counts,
					),
					\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::CATEGORY_SYSTEM
				);
			}
		} finally {
			self::release_lock();
		}
	}

	/**
	 * Check whether repeated tenant-schema failures are temporarily rate-limited.
	 *
	 * The circuit only delays another attempt. It never advances the stored
	 * schema version, so an incomplete tenant schema cannot be reported current.
	 */
	private static function multi_tenant_circuit_is_open(): bool {
		$blocked = get_option(self::MULTI_TENANT_BLOCKED_OPTION, array());
		if (! is_array($blocked) || array() === $blocked) {
			return false;
		}

		$blocked_version = isset($blocked['version']) ? (string) $blocked['version'] : '';
		if (self::CURRENT_VERSION !== $blocked_version) {
			delete_option(self::MULTI_TENANT_ATTEMPTS_OPTION);
			delete_option(self::MULTI_TENANT_BLOCKED_OPTION);
			return false;
		}

		$retry_after = isset($blocked['retry_after']) ? (int) $blocked['retry_after'] : 0;
		if ($retry_after > time()) {
			return true;
		}

		delete_option(self::MULTI_TENANT_BLOCKED_OPTION);
		return false;
	}

	/**
	 * Record a failed tenant-schema attempt and open the temporary circuit.
	 */
	private static function record_multi_tenant_failure(): void {
		$attempts = ( (int) get_option(self::MULTI_TENANT_ATTEMPTS_OPTION, 0) ) + 1;
		update_option(self::MULTI_TENANT_ATTEMPTS_OPTION, $attempts, false);

		$context = array(
			'attempt'      => $attempts,
			'max_attempts' => self::MULTI_TENANT_MAX_ATTEMPTS,
		);

		if ($attempts >= self::MULTI_TENANT_MAX_ATTEMPTS) {
			$retry_after = time() + self::MULTI_TENANT_RETRY_DELAY;
			update_option(
				self::MULTI_TENANT_BLOCKED_OPTION,
				array(
					'version'     => self::CURRENT_VERSION,
					'attempts'    => $attempts,
					'retry_after' => $retry_after,
				),
				false
			);
			$context['retry_after'] = $retry_after;
		}

		if (class_exists(\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::class)) {
			\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::error(
				$attempts >= self::MULTI_TENANT_MAX_ATTEMPTS
					? 'Tenant schema migration failed repeatedly; retries are temporarily rate-limited'
					: 'Tenant schema migration failed; database migration will retry on the next request',
				$context,
				\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::CATEGORY_SYSTEM
			);
		}
	}

	/**
	 * Clear tenant-schema failure state after a complete successful run.
	 */
	private static function clear_multi_tenant_failure_state(): void {
		delete_option(self::MULTI_TENANT_ATTEMPTS_OPTION);
		delete_option(self::MULTI_TENANT_BLOCKED_OPTION);
	}

	/**
	 * The stored schema version, reading through the 6.0.0 rename.
	 *
	 * This single read gates the ENTIRE body of run_migrations() -- all twelve
	 * pre-existing steps as well as the rename below -- so getting it wrong is
	 * not a local mistake. The option was itself renamed in 6.0.0, and on an
	 * upgrading site the new name does not exist yet: the value is still under
	 * the old one. Falling through to the '1.0.0' default there would make
	 * version_compare() true and replay every earlier step as though this were
	 * a fresh install.
	 *
	 * Pure on purpose -- get_migration_status() calls it to render a screen.
	 * The one-time adoption of the legacy row is adopt_legacy_db_version().
	 */
	private static function stored_db_version(): string
	{
		$version = (string) get_option('mhmrentiva_db_version', '');
		if ('' !== $version) {
			return $version;
		}

		// PrefixMigrationMap::BOOTSTRAP_FALLBACK_ALLOWLIST -- this literal is
		// deliberately exempt from the rename sweep. It is how a pre-6.0.0
		// install is recognised at all, so it has to keep naming the old row.
		$legacy = (string) get_option('mhm_rentiva_db_version', '');

		return '' !== $legacy ? $legacy : '1.0.0';
	}

	/**
	 * Move a pre-6.0.0 version stamp onto its new name, once.
	 *
	 * Deliberately outside PrefixMigrationMap::OPTIONS: this option has its own
	 * bootstrap path (it is read before the map-driven pass could possibly run),
	 * and carrying it a second time through that pass would be a double move.
	 */
	private static function adopt_legacy_db_version(): void
	{
		if ('' !== (string) get_option('mhmrentiva_db_version', '')) {
			return;
		}

		$legacy = (string) get_option('mhm_rentiva_db_version', '');
		if ('' === $legacy) {
			return;
		}

		add_option('mhmrentiva_db_version', $legacy, '', true);
		delete_option('mhm_rentiva_db_version');
	}

	/**
	 * Log a migration failure under a title that describes what actually failed.
	 *
	 * 🔴 THE TITLE USED TO BE HARDCODED. A single fixed-title wrapper used to
	 * funnel every caller -- taxonomy renames, the merge-loser backup, RENAME
	 * TABLE, the cron rekey, and index maintenance (now retired; see
	 * RetiredIndexes) -- through one string, "Database index creation
	 * failed", and only a minority of call sites had anything to do with an
	 * index. A site owner whose scheduled events failed to carry read ERROR
	 * lines telling them their database indexes were broken, and went
	 * looking for a problem that did not exist. A log that misnames the
	 * failure is worse than no log: it spends the reader's attention on the
	 * wrong thing.
	 *
	 * @param string $title   What failed, in the operator's terms.
	 * @param string $context The statement or operation that produced it.
	 * @param string $error   The detail.
	 */
	private static function log_migration_error(string $title, string $context, string $error): void
	{
		if (class_exists(\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::class)) {
			\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::error(
				$title,
				array(
					'sql'   => $context,
					'error' => $error,
				),
				\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::CATEGORY_SYSTEM
			);
		}
	}

	/**
	 * Creates VIP Transfer tables (locations + routes).
	 *
	 * Both tables belong to the Transfer add-on module. Lite has no location search
	 * and no Transfer module, so it must not ship the
	 * schema: an empty `rentiva_transfer_locations` that nothing can populate or
	 * read is dead schema, which is WP.org-unclean (cf. the exit decisions
	 * REQUIREMENT 2).
	 *
	 * Extension point: the actual CREATE TABLE / legacy-rename SQL moved
	 * verbatim to the add-on's `\MHMRentiva\Core\Database\Migrations\TransferMigration`
	 * (same "Migrations" cluster as LedgerMigration/VendorReportsMigration below),
	 * so this file no longer names any class from the Transfer module itself.
	 * Gate stays a class_exists() check -- unchanged semantics, only the target
	 * class changed -- keeping the single-point guard for all three call sites
	 * (run_migrations + the two create_table switch arms).
	 *
	 * @return bool True if the tables were created; false if skipped (no Transfer).
	 */
	private static function create_transfer_tables(): bool
	{
		if (! class_exists(\MHMRentiva\Core\Database\Migrations\TransferMigration::class)) {
			return false;
		}

		return \MHMRentiva\Core\Database\Migrations\TransferMigration::create_tables();
	}

	/**
	 * Creates rating database table
	 */
	public static function create_rating_table(): bool
	{
		global $wpdb;

		$table_name = $wpdb->prefix . 'mhmrentiva_ratings';

		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            vehicle_id bigint(20) NOT NULL,
            user_id bigint(20) DEFAULT NULL,
            user_ip varchar(45) DEFAULT NULL,
            rating decimal(2,1) NOT NULL,
            comment text DEFAULT NULL,
            status varchar(20) DEFAULT 'approved',
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY unique_vehicle_user (vehicle_id, user_id),
            KEY vehicle_id (vehicle_id),
            KEY user_id (user_id),
            KEY rating (rating),
            KEY status (status)
        ) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta($sql);

		return self::table_exists($table_name);
	}

	/**
	 * Cleanup orphan data
	 */
	private static function cleanup_orphan_data(): void
	{
		global $wpdb;

		// 1. Orphan Post Meta Cleaning.
		//
		// The pattern was `_mhmrentiva_%%`, a leftover from a prepare() this statement
		// never went through. Measured rather than assumed: in MySQL LIKE, `%%`
		// is simply two wildcards and behaves identically to `%` (verified over
		// `_mhmrentiva_status`, `_mhmrentiva_%_legacy`, `_mhmrentiva_`, `xmhmrentiva_foo`, `_mhmX_foo` --
		// all match both patterns). So this is a no-op cleanup, NOT a bug fix:
		// the doubling only becomes wrong the day someone wraps this statement
		// in prepare(), where `%%` means a literal percent sign and the clause
		// would silently stop matching. Written singly so that trap is gone.
		//
		// Note the leading `_` is itself a single-character wildcard, so this
		// also reaches e.g. `xmhmrentiva_foo`. Pre-existing and deliberately left
		// alone here; escaping it would change which rows get deleted.
		$wpdb->query(
			"DELETE pm
        FROM {$wpdb->postmeta} pm
        LEFT JOIN {$wpdb->posts} wp ON wp.ID = pm.post_id
        WHERE wp.ID IS NULL
        AND pm.meta_key LIKE '_mhmrentiva_%'"
		);

		// prefix-rename:ignore-start
		// 2. Transient Data Cleaning
		$wpdb->query(
			// Four DISTINCT patterns: the current family, plus the two pre-6.0.0
			// families the rename collapsed onto it. Written out because
			// 'mhm_rentiva_rate_limit_' and the bare 'mhm_rate_limit_' both become
			// 'mhmrentiva_rate_limit_', so the list otherwise reads as two
			// duplicates and the bare family stops being swept on any site that
			// has not run the 6.0.0 migration.
			"DELETE FROM {$wpdb->options}
             WHERE option_name LIKE '_transient_mhmrentiva_rate_limit_%'
             OR option_name LIKE '_transient_timeout_mhmrentiva_rate_limit_%'
             OR option_name LIKE '_transient_mhm_rentiva_rate_limit_%'
             OR option_name LIKE '_transient_timeout_mhm_rentiva_rate_limit_%'
             OR option_name LIKE '_transient_mhm_rate_limit_%'
             OR option_name LIKE '_transient_timeout_mhm_rate_limit_%'"
		);
		// prefix-rename:ignore-end
	}
	/**
	 * Create specific table by key
	 */
	public static function create_table(string $table_key): bool
	{
		switch ($table_key) {
			case 'payment_log':
			case 'mhmrentiva_payment_log':
				return self::create_payment_log_table();
			case 'sessions':
			case 'mhmrentiva_sessions':
				return self::create_sessions_table();
			// Report the real outcome: without the Transfer module these tables are
			// deliberately not created, so claiming success would be a lie.
			case 'transfer_locations':
			case 'mhm_rentiva_transfer_locations':
			case 'rentiva_transfer_locations':
				return self::create_transfer_tables();
			case 'transfer_routes':
			case 'mhm_rentiva_transfer_routes':
			case 'rentiva_transfer_routes':
				return self::create_transfer_tables();
			case 'ratings':
			case 'mhmrentiva_ratings':
				return self::create_rating_table();
			case 'queue':
			case 'mhmrentiva_queue':
				return self::create_queue_table();
			case 'report_queue':
			case 'background_jobs':
			case 'mhmrentiva_background_jobs':
				return self::create_background_jobs_table();
			case 'message_logs':
			case 'mhmrentiva_message_logs':
				return self::create_message_logs_table();
			case 'payout_audit':
			case 'mhmrentiva_payout_audit':
				return self::create_payout_audit_table();
		}
		return false;
	}

	/**
	 * Register governance capabilities to the administrator role.
	 */
	public static function register_governance_capabilities(): void
	{
		$role = get_role('administrator');
		if ($role instanceof \WP_Role) {
			$role->add_cap('mhmrentiva_approve_payout');
			$role->add_cap('mhmrentiva_freeze_payouts');
			$role->add_cap('mhmrentiva_view_financial_audit');

			// Sprint 10: Multi-Actor Workflow Capabilities
			$role->add_cap('mhmrentiva_create_payout');
			$role->add_cap('mhmrentiva_review_payout');
			$role->add_cap('mhmrentiva_finalize_payout');
			$role->add_cap('mhmrentiva_override_maker_checker');
		}
	}

	/**
	 * Create payout audit table (append-only)
	 */
	public static function create_payout_audit_table(): bool
	{
		global $wpdb;
		$table_name      = $wpdb->prefix . 'mhmrentiva_payout_audit';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			tenant_id bigint(20) unsigned NOT NULL DEFAULT 1,
			payout_id bigint(20) unsigned NOT NULL,
			actor_user_id bigint(20) unsigned NOT NULL,
			action varchar(50) NOT NULL,
			tx_uuid varchar(36) NOT NULL,
			ip_hash varchar(64) DEFAULT NULL,
			metadata_json text DEFAULT NULL,
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY tenant_id  (tenant_id),
			KEY payout_id  (payout_id),
			KEY actor_user_id  (actor_user_id),
			KEY action  (action)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta($sql);

		// Add unique payout-action idempotency key once; dbDelta re-add attempts can emit duplicate-key warnings on reruns.
		if (! self::index_exists($table_name, 'payout_action_tx')) {
			$wpdb->query(
				$wpdb->prepare(
					'ALTER TABLE %i ADD UNIQUE KEY `payout_action_tx` (`tenant_id`, `payout_id`, `action`, `tx_uuid`)',
					$table_name
				)
			);
		}

		return self::table_exists($table_name);
	}

	/**
	 * Create payment log table
	 */
	public static function create_payment_log_table(): bool
	{
		global $wpdb;
		$table_name      = $wpdb->prefix . 'mhmrentiva_payment_log';
		$table_escaped   = esc_sql($table_name);
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE `{$table_escaped}` (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            booking_id bigint(20) NOT NULL,
            transaction_id varchar(100) DEFAULT NULL,
            amount decimal(10,2) NOT NULL,
            currency varchar(10) DEFAULT 'USD',
            gateway varchar(50) DEFAULT NULL,
            method varchar(50) DEFAULT NULL,
            status varchar(50) DEFAULT 'pending',
            raw_data text DEFAULT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY booking_id (booking_id),
            KEY transaction_id (transaction_id),
            KEY status (status)
        ) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta($sql);

		return self::table_exists($table_name);
	}

	/**
	 * Create sessions table
	 */
	public static function create_sessions_table(): bool
	{
		global $wpdb;
		$table_name      = $wpdb->prefix . 'mhmrentiva_sessions';
		$table_escaped   = esc_sql($table_name);
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE `{$table_escaped}` (
            session_id bigint(20) NOT NULL AUTO_INCREMENT,
            session_key varchar(32) NOT NULL,
            session_value longtext NOT NULL,
            session_expiry bigint(20) NOT NULL,
            PRIMARY KEY (session_id),
            UNIQUE KEY session_key (session_key)
        ) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta($sql);

		return self::table_exists($table_name);
	}

	/**
	 * Create queue table
	 */
	public static function create_queue_table(): bool
	{
		global $wpdb;

		if (! class_exists(\MHMRentiva\Admin\Core\Utilities\QueueManager::class)) {
			return false;
		}

		\MHMRentiva\Admin\Core\Utilities\QueueManager::create_table();

		return self::table_exists($wpdb->prefix . 'mhmrentiva_queue');
	}

	/**
	 * Create background jobs table
	 */
	public static function create_background_jobs_table(): bool
	{
		global $wpdb;

		if (! class_exists(\MHMRentiva\Admin\Reports\BackgroundProcessor::class)) {
			return false;
		}

		\MHMRentiva\Admin\Reports\BackgroundProcessor::create_background_jobs_table();

		return self::table_exists($wpdb->prefix . 'mhmrentiva_background_jobs');
	}

	/**
	 * Create message logs table
	 */
	public static function create_message_logs_table(): bool
	{
		global $wpdb;
		$table_name      = $wpdb->prefix . 'mhmrentiva_message_logs';
		$table_escaped   = esc_sql($table_name);
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE `{$table_escaped}` (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            level varchar(20) NOT NULL DEFAULT 'info',
            message text NOT NULL,
            context longtext,
            user_id bigint(20),
            ip_address varchar(45),
            user_agent text,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY level (level),
            KEY created_at (created_at),
            KEY user_id (user_id)
        ) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta($sql);

		return self::table_exists($table_name);
	}

	/**
	 * Create Key Registry table
	 */
	public static function create_key_registry_table(): void
	{
		global $wpdb;
		$table_name      = $wpdb->prefix . 'mhmrentiva_key_registry';
		$table_escaped   = esc_sql($table_name);
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE `{$table_escaped}` (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            tenant_id bigint(20) unsigned NOT NULL DEFAULT 1,
            key_uuid varchar(64) NOT NULL,
            key_algorithm varchar(32) NOT NULL DEFAULT 'ed25519',
            fingerprint char(64) NOT NULL,
            public_key text NOT NULL,
            private_key_encrypted text NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'active',
            active_key tinyint(1) DEFAULT NULL,
            revocation_reason text,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            signed_at datetime,
            expires_at datetime,
            PRIMARY KEY  (id),
            UNIQUE KEY tenant_key_active  (tenant_id, key_uuid, active_key),
            KEY tenant_id (tenant_id),
            KEY status (status)
        ) $charset_collate;";

		// Drop old non-tenant-aware UNIQUE key if exists (dbDelta won't drop it automatically).
		// Only a table that already exists can carry it: on a first install the
		// table is not there yet, and SHOW INDEX on it is a database error that
		// lands in the log on every fresh activation.
		if (self::table_exists($table_name) && self::index_exists($table_name, 'key_uuid')) {
			$wpdb->query(
				$wpdb->prepare(
					'ALTER TABLE %i DROP INDEX `key_uuid`',
					$table_escaped
				)
			);
		}

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta($sql);
	}

	/**
	 * Migrate standalone settings into unified array
	 */
	private static function migrate_standalone_settings(): void
	{
		$settings = (array) get_option('mhmrentiva_settings', array());

		// Map old mhmrentiva_ keys to new rentiva_ keys in the settings array
		$standalone_mapping = array(
			'mhmrentiva_transfer_deposit_type' => 'rentiva_transfer_deposit_type',
			'mhmrentiva_transfer_deposit_rate' => 'rentiva_transfer_deposit_rate',
			'mhmrentiva_transfer_custom_types' => 'rentiva_transfer_custom_types',
		);

		// Defaults
		$defaults = array(
			'rentiva_transfer_deposit_type' => 'full_payment',
			'rentiva_transfer_deposit_rate' => 20,
			'rentiva_transfer_custom_types' => '',
		);

		$migrated = false;

		foreach ($standalone_mapping as $old_key => $new_key) {
			// Check if old option exists
			$old_val = get_option($old_key, null);

			// If old option exists and new key is NOT in settings
			if ($old_val !== null && ! isset($settings[ $new_key ])) {
				$settings[ $new_key ] = $old_val;
				$migrated             = true;
				// The old standalone option is deliberately left in place: this copy is
				// additive, and deleting the source would make the migration
				// unrepeatable if it were ever interrupted.
			} elseif (! isset($settings[ $new_key ])) {
				// Set default if not set
				$settings[ $new_key ] = $defaults[ $new_key ] ?? '';
				$migrated             = true;
			}
		}

		if ($migrated) {
			update_option('mhmrentiva_settings', $settings);
		}
	}

	/**
	 * Check if index exists on a table
	 */
	private static function index_exists(string $table, string $index_name): bool
	{
		global $wpdb;

		$table_name = self::sanitize_table_identifier($table);
		if (empty($table_name)) {
			return false;
		}

		$results = $wpdb->get_results(
			$wpdb->prepare('SHOW INDEX FROM %i WHERE Key_name = %s', $table_name, $index_name)
		);

		return ! empty($results);
	}

	/**
	 * Migrate existing vehicles to the new lifecycle status meta key.
	 *
	 * Maps: active → active, maintenance → paused, inactive → withdrawn (draft).
	 * Vehicles without _mhmrentiva_vehicle_status get 'active' (legacy default).
	 * Also sets initial listing_started_at and listing_expires_at for published vehicles.
	 *
	 * Idempotent — skips vehicles that already have _mhmrentiva_vehicle_lifecycle_status set.
	 */
	private static function migrate_vehicle_lifecycle_status(): void
	{
		if (get_option('mhmrentiva_lifecycle_migration_done') === '1') {
			return;
		}

		global $wpdb;

		// Get all vehicles that do NOT already have the lifecycle meta.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A one-shot backfill during a version-gated migration: a LEFT JOIN ... IS NULL anti-join has no WP_Query form (meta_query cannot express "row absent" without loading every vehicle). The migration runs once and then changes the rows it just read, so there is nothing to cache.
		$vehicle_ids = $wpdb->get_col(
			"SELECT p.ID FROM {$wpdb->posts} p
			 LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_mhmrentiva_vehicle_lifecycle_status'
			 WHERE p.post_type = 'mhmrentiva_vehicle' AND pm.meta_id IS NULL"
		);

		if (empty($vehicle_ids)) {
			update_option('mhmrentiva_lifecycle_migration_done', '1', false);
			return;
		}

		$status_map = array(
			'active'      => 'active',
			'maintenance' => 'paused',
			'inactive'    => 'withdrawn',
		);

		$now = gmdate('Y-m-d H:i:s');

		foreach ($vehicle_ids as $vid) {
			$vid        = (int) $vid;
			$old_status = get_post_meta($vid, '_mhmrentiva_vehicle_status', true);
			$new_status = $status_map[ $old_status ] ?? 'active';

			update_post_meta($vid, '_mhmrentiva_vehicle_lifecycle_status', $new_status);

			// Set listing timer for active/published vehicles.
			$post_status = get_post_status($vid);
			if ($new_status === 'active' && $post_status === 'publish') {
				$published = get_post_field('post_date_gmt', $vid);
				if (! empty($published) && $published !== '0000-00-00 00:00:00') {
					update_post_meta($vid, '_mhmrentiva_vehicle_listing_started_at', $published);
					$expires = gmdate('Y-m-d H:i:s', strtotime($now . ' +90 days'));
					update_post_meta($vid, '_mhmrentiva_vehicle_listing_expires_at', $expires);
				}
			}
		}

		update_option('mhmrentiva_lifecycle_migration_done', '1', false);
	}

	/**
	 * 4.4.0: contact messages stored before this upgrade become `read`.
	 *
	 * Until 4.4.0 no screen read the status the form wrote, so every stored
	 * row still says `new`; showing them all as new messages the day the new
	 * screen appears would be noise, not information. Only rows dated before
	 * the cutoff move, and only once (own done flag): the migrator replays its
	 * body on every later stamp bump, and "mark unread" must survive that.
	 */
	private static function migrate_contact_status_440(): void
	{
		if ('1' === get_option(self::CONTACT_STATUS_DONE_OPTION)) {
			return;
		}

		global $wpdb;

		$cutoff = (string) get_option(self::CONTACT_STATUS_CUTOFF_OPTION, '');
		if ('' === $cutoff) {
			// Local time, the same clock as post_date.
			$cutoff = current_time('mysql');
			add_option(self::CONTACT_STATUS_CUTOFF_OPTION, $cutoff, '', false);
		}

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s
				 WHERE p.post_type = %s AND p.post_date < %s AND pm.meta_value = %s",
				\MHMRentiva\Admin\ContactMessages\ContactStatus::META_KEY,
				'mhmrentiva_contact',
				$cutoff,
				\MHMRentiva\Admin\ContactMessages\ContactStatus::STATUS_NEW
			)
		);

		if (array() !== $ids) {
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->postmeta} pm
					 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
					 SET pm.meta_value = %s
					 WHERE pm.meta_key = %s AND p.post_type = %s AND p.post_date < %s AND pm.meta_value = %s",
					\MHMRentiva\Admin\ContactMessages\ContactStatus::STATUS_READ,
					\MHMRentiva\Admin\ContactMessages\ContactStatus::META_KEY,
					'mhmrentiva_contact',
					$cutoff,
					\MHMRentiva\Admin\ContactMessages\ContactStatus::STATUS_NEW
				)
			);
			if (false === $updated) {
				// The backfill did not land. This does NOT retry on the next
				// request: run_migrations() gates this whole locked block on
				// stored_db_version() < CURRENT_VERSION, and the steps after this
				// one still stamp mhmrentiva_db_version to CURRENT_VERSION
				// regardless of this step's own outcome (see
				// run_migrations_locked()). Leaving CONTACT_STATUS_DONE_OPTION
				// unset means the step is retried on the NEXT migration run --
				// the next CURRENT_VERSION bump -- not on the next
				// admin_init/plugins_loaded pass; that is deliberately bounded
				// rather than an unbounded per-request retry of a failing UPDATE.
				// Log once so a stranded backfill is visible before that day
				// comes, instead of only being discoverable by noticing the
				// records are still "new".
				if (class_exists(\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::class)) {
					\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::error(
						'Contact message status backfill (4.4.0) failed: the UPDATE did not run; affected records remain "new" until the next migration run',
						array(
							'cutoff'   => $cutoff,
							'affected' => count($ids),
						),
						\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::CATEGORY_SYSTEM
					);
				}
				return;
			}
			foreach ($ids as $id) {
				wp_cache_delete( (int) $id, 'post_meta');
			}
		}

		\MHMRentiva\Admin\ContactMessages\ContactStatus::forget_badge();
		update_option(self::CONTACT_STATUS_DONE_OPTION, '1', false);
	}

	/**
	 * 4.4.1: contact attachments into the private store. A run that cannot
	 * finish (unwritable folder, failed copy) logs once and leaves its done
	 * flag unset; like 4.4.0 it runs again on the next stamp bump, never on
	 * every request -- admin_init is reachable anonymously.
	 */
	private static function migrate_contact_attachments_441(): void
	{
		\MHMRentiva\Admin\ContactMessages\ContactAttachmentMigration::run();
	}

	/**
	 * 4.5.0: Elementor style ids. Only queues the work (Elementor is not up yet on
	 * plugins_loaded); ElementorStyleIdMigration::maybe_run_pending() finishes it on
	 * admin_init with a bounded number of attempts, and clears the page CSS even
	 * when the data was migrated before.
	 */
	private static function migrate_elementor_style_ids_450(): void
	{
		ElementorStyleIdMigration::mark_pending();
	}

	/**
	 * 4.6.0: Elementor plain text. Only queues the work (Elementor is not up yet on
	 * plugins_loaded); ElementorPlainTextMigration::maybe_run_pending() rebuilds the
	 * pages on admin_init, one batch per request.
	 */
	private static function rebuild_elementor_plain_text_460(): void
	{
		ElementorPlainTextMigration::mark_pending();
	}

	/**
	 * 4.7.0: the vehicle card's Elementor controls now write --rvs-card-* tokens
	 * and target rvs-card classes. Queues the existing bounded run (style-id
	 * pass, a no-op when done, then the page CSS flush) on admin_init.
	 */
	private static function clear_elementor_css_470(): void
	{
		ElementorStyleIdMigration::mark_pending();
	}

	/**
	 * 4.9.0: the booking form's Elementor controls now write --rvs-booking-*
	 * tokens and target rvs-booking classes. Queues the same bounded run as
	 * 4.7.0 (style-id pass, then Elementor's files_manager->clear_cache()) on
	 * admin_init; CSS files regenerate on the next visit.
	 */
	private static function clear_elementor_css_490(): void
	{
		ElementorStyleIdMigration::mark_pending();
	}

	/**
	 * 4.10.0: a booking entered by hand and paid outside the site keeps no
	 * payment deadline (see the version note above). Idempotent: a second run
	 * finds no such meta row.
	 *
	 * The trash is left out on purpose ('any' excludes it): released, a
	 * trashed booking would come back from the trash holding its vehicle
	 * whatever was sold since; kept, it comes back holding nothing, as before
	 * 6.4.0, and the operator gets no log line about a booking they threw away.
	 *
	 * @return int How many bookings lost a deadline.
	 */
	private static function release_offline_manual_deadlines_4100(): int
	{
		$ids = get_posts(
			array(
				'post_type'      => 'mhmrentiva_booking',
				'post_status'    => 'any',
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'posts_per_page' => -1,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one-time migration step.
				'meta_query'     => array(
					'relation' => 'AND',
					array(
						'key'   => '_mhmrentiva_created_via',
						'value' => 'admin_manual',
					),
					array(
						'key'   => '_mhmrentiva_payment_method',
						'value' => 'offline',
					),
					array(
						'key'     => '_mhmrentiva_payment_deadline',
						'compare' => 'EXISTS',
					),
				),
			)
		);

		$released = 0;
		foreach (array_map('intval', $ids) as $id) {
			// While the old deadline ran out the dates were free, and another
			// customer may have booked them since: restoring the hold then would
			// leave two active bookings on one vehicle (PR #196 review). Checked
			// under the vehicle's lock, as WooCommerceBridge::claim_booking() does
			// before it restores a lost hold; a conflict, or a booking that cannot
			// be checked, is left as it is and handed to a human.
			$vehicle_id = (int) get_post_meta($id, '_mhmrentiva_vehicle_id', true);
			$start_ts   = (int) get_post_meta($id, '_mhmrentiva_start_ts', true);
			$end_ts     = (int) get_post_meta($id, '_mhmrentiva_end_ts', true);
			$outcome    = null;
			if ($vehicle_id > 0 && $start_ts > 0 && $end_ts > $start_ts) {
				$outcome = \MHMRentiva\Admin\Booking\Helpers\Locker::withLock(
					$vehicle_id,
					static function () use ($id, $vehicle_id, $start_ts, $end_ts): bool|string|null {
						$overlaps = \MHMRentiva\Admin\Booking\Helpers\BookingConflicts::count_booking_overlaps_locked($vehicle_id, $start_ts, $end_ts, $id);
						if (null === $overlaps) {
							return null;
						}
						if ($overlaps > 0) {
							return false;
						}

						return delete_post_meta($id, '_mhmrentiva_payment_deadline') ? true : 'delete_failed';
					}
				);
			}

			if (true === $outcome) {
				++$released;
				continue;
			}

			// The upgrade runs on plugins_loaded, before translations may load
			// (WordPress 6.7+ reports an earlier call): the line is then kept
			// in English, as the rest of this log is.
			$format = did_action('after_setup_theme')
				/* translators: %d: the booking id. */
				? __('Booking #%d was entered by hand to be paid outside the site, but its dates were released when an old payment deadline ran out and may have been booked again since. It no longer holds the vehicle: check its dates, then confirm, move or cancel it.', 'mhm-rentiva')
				: 'Booking #%d was entered by hand to be paid outside the site, but its dates were released when an old payment deadline ran out and may have been booked again since. It no longer holds the vehicle: check its dates, then confirm, move or cancel it.';

			\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::error_linked(
				sprintf($format, $id),
				$id,
				array(
					'surface' => 'migration_4100',
					'reason'  => false === $outcome ? 'dates_taken' : ( 'delete_failed' === $outcome ? 'delete_failed' : 'not_checkable' ),
				),
				\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::CATEGORY_SYSTEM
			);
		}

		return $released;
	}

	/**
	 * 4.8.0: every booking's stored stamps become the real instant its local
	 * date and time name (SiteTime::instant(), the site timezone).
	 *
	 * The dates and times stay the source of truth and are not touched. Times
	 * are read the way the booking code reads them -- `start_time` before the
	 * `pickup_time` alias, `end_time` before `dropoff_time`, an empty time
	 * taking the same filtered default as Util::parse_datetimes() -- and the
	 * return date is `_mhmrentiva_dropoff_date`, the only one the overlap
	 * query joins. A row without both dates (or with an unreadable one) and a
	 * row whose window is inverted (end <= start) are left as they are and
	 * counted separately. Rerunning finds nothing to change.
	 *
	 * Own done flag, written only after the last batch. A write that fails
	 * leaves the flag unset and logs; the migrator still stamps 4.8.0, so
	 * retry_booking_timestamps_480() re-runs this step alone from admin_init,
	 * at most BOOKING_TS_MAX_ATTEMPTS times, then the next stamp bump.
	 *
	 * @return array{changed: int, unchanged: int, inverted: int, dateless: int, failed: int}
	 */
	private static function normalise_booking_timestamps_480(): array
	{
		$counts = array(
			'changed'   => 0,
			'unchanged' => 0,
			'inverted'  => 0,
			'dateless'  => 0,
			'failed'    => 0,
		);

		if ('1' === get_option(self::BOOKING_TS_DONE_OPTION)) {
			return $counts;
		}

		self::$booking_ts_ran_this_request = true;

		$default_pickup  = (string) apply_filters('mhmrentiva_default_pickup_time', '10:00');
		$default_dropoff = (string) apply_filters('mhmrentiva_default_dropoff_time', '10:00');

		$paged = 1;
		do {
			$ids = get_posts(
				array(
					'post_type'      => 'mhmrentiva_booking',
					// The trash too: a trashed booking restored later holds its
					// vehicle with the stamps it carries. With 'any' in the list
					// WP_Query only excludes the exclude_from_search statuses
					// not named (auto-draft), so a status registered after
					// plugins_loaded, or by a plugin since removed, still comes.
					'post_status'    => array( 'any', 'trash' ),
					'fields'         => 'ids',
					'no_found_rows'  => true,
					'posts_per_page' => self::BOOKING_TS_BATCH,
					'paged'          => $paged,
					'orderby'        => 'ID',
					'order'          => 'ASC',
				)
			);
			$ids = array_map('intval', $ids);
			if (array() !== $ids) {
				update_meta_cache('post', $ids);
			}

			foreach ($ids as $id) {
				$pickup_date  = (string) get_post_meta($id, '_mhmrentiva_pickup_date', true);
				$dropoff_date = (string) get_post_meta($id, '_mhmrentiva_dropoff_date', true);
				$pickup_time  = (string) ( get_post_meta($id, '_mhmrentiva_start_time', true) ?: get_post_meta($id, '_mhmrentiva_pickup_time', true) );
				$dropoff_time = (string) ( get_post_meta($id, '_mhmrentiva_end_time', true) ?: get_post_meta($id, '_mhmrentiva_dropoff_time', true) );

				$start = '' === $pickup_date ? null : \MHMRentiva\Admin\Booking\Helpers\SiteTime::instant($pickup_date, '' === $pickup_time ? $default_pickup : $pickup_time);
				$end   = '' === $dropoff_date ? null : \MHMRentiva\Admin\Booking\Helpers\SiteTime::instant($dropoff_date, '' === $dropoff_time ? $default_dropoff : $dropoff_time);

				if (null === $start || null === $end) {
					++$counts['dateless'];
					continue;
				}
				if ($end <= $start) {
					++$counts['inverted'];
					continue;
				}

				$same_start = (string) $start === (string) get_post_meta($id, '_mhmrentiva_start_ts', true);
				$same_end   = (string) $end === (string) get_post_meta($id, '_mhmrentiva_end_ts', true);
				if ($same_start && $same_end) {
					++$counts['unchanged'];
					continue;
				}

				$ok = ( $same_start || false !== update_post_meta($id, '_mhmrentiva_start_ts', $start) )
					&& ( $same_end || false !== update_post_meta($id, '_mhmrentiva_end_ts', $end) );
				++$counts[ $ok ? 'changed' : 'failed' ];
			}

			// Keep memory flat on large sites: this batch's meta is not read again.
			foreach ($ids as $id) {
				wp_cache_delete($id, 'post_meta');
			}

			++$paged;
			$batch_was_full = self::BOOKING_TS_BATCH === count($ids);
		} while ($batch_was_full);

		// The per-row meta listeners already ran; clear the derived caches
		// once more now that every row is final.
		\MHMRentiva\Admin\Booking\Helpers\Cache::clearAll();
		OccupancyMapService::invalidate();

		if (0 === $counts['failed']) {
			update_option(self::BOOKING_TS_DONE_OPTION, '1', false);
			delete_option(self::BOOKING_TS_ATTEMPTS_OPTION);
		}

		if (class_exists(\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::class)) {
			if (0 === $counts['failed']) {
				\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::info(
					'Booking timestamps rebuilt in the site timezone (4.8.0)',
					array(
						'changed'   => $counts['changed'],
						'unchanged' => $counts['unchanged'],
						'inverted'  => $counts['inverted'],
						'dateless'  => $counts['dateless'],
					),
					\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::CATEGORY_SYSTEM
				);
			} else {
				\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::error(
					'Booking timestamp rebuild (4.8.0) did not finish: some stamps could not be written; the bounded admin_init retry runs it again',
					$counts,
					\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::CATEGORY_SYSTEM
				);
			}
		}

		return $counts;
	}

	/**
	 * Drop the dead SaaS orchestration tables.
	 *
	 * The multi-tenant "Control Plane" scaffolding (OrchestrationMigration) was removed in the
	 * #4 cleanup. Its two tables were never read by any live code path and are empty on
	 * single-site installs, so dropping them loses no data.
	 */
	private static function drop_orchestration_tables(): void
	{
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Dropping dead orchestration tables IS this method. There is no core API for DROP TABLE. One-shot DDL has nothing to cache.
		$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}mhmrentiva_usage_metrics");
		$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}mhmrentiva_tenants");
		// And the PRE-6.0.0 spellings, which are the ones a real install
		// actually has. Neither table is in PrefixMigrationMap::TABLES, so no
		// rename ever produces the names above -- dropping only those meant
		// dropping nothing at all on every existing site, leaving dead schema
		// behind forever. Same both-spellings lesson as legacy_option_name()
		// next door.
		// prefix-rename:ignore-start
		$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}mhm_rentiva_usage_metrics");
		$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}mhm_rentiva_tenants");
		// prefix-rename:ignore-end
	}

	/**
	 * Delete the dead `mhmrentiva_country_restriction_enabled` option.
	 *
	 * WHAT WAS WRONG
	 * --------------
	 * The geo-blocking feature is gone: the free core's country check was removed
	 * in an earlier release (it sent the visitor's IP to ip-api.com over plain HTTP), and the
	 * add-on's `CountryRestriction` that inherited that call was deleted in a later one
	 * Zero callers, no UI, absent from the monolith. No code reads this
	 * option any more.
	 *
	 * A leftover `mhmrentiva_country_restriction_enabled = 1` row therefore states
	 * that geo-restriction is ON while nothing whatsoever enforces it. That is a
	 * false security promise, and this project has shipped that exact bug before:
	 * the "Brute Force Protection" toggle read ON while nothing enforced it,
	 * which is why the whole Security tab was removed and is cleaned up by
	 * `delete_dead_security_setting_keys()` below. A control that claims to be on
	 * and is not is worse than an absent one: it is relied upon. So the row goes.
	 *
	 * WHY NO SEPARATE run-once FLAG
	 * -----------------------------
	 * `run_migrations()` is already version-gated, so the version bump that carries
	 * this method IS the run-once. Adding an `..._done` flag would import a trap
	 * this project has been bitten by twice:
	 *   - a flag stamped BEFORE the pollution exists means the cleanup never fires
	 *     (v4.27.2);
	 *   - a migration added without bumping CURRENT_VERSION silently never runs on
	 *     existing installs at all.
	 * `delete_option()` is idempotent — deleting an absent option is a harmless
	 * no-op returning false — so there is nothing a flag would protect.
	 * CURRENT_VERSION is bumped to 3.11.0 alongside this method; without that bump
	 * this code would be dead on every existing site.
	 * (Steps whose replay is not harmless, or whose completion something else
	 * reads, do carry one, written only after their last row: 4.4.0
	 * CONTACT_STATUS_DONE_OPTION, 4.8.0 BOOKING_TS_DONE_OPTION.)
	 *
	 * SCOPE — deliberately exactly one key
	 * ------------------------------------
	 * Only the standalone `mhmrentiva_country_restriction_enabled` row is deleted:
	 * it is the one that makes the false ON claim. Two related leftovers are
	 * KNOWINGLY left alone, as they are not this bug and removing user data needs
	 * its own decision:
	 *   - the standalone `mhmrentiva_allowed_countries` row (a value list; claims
	 *     nothing on its own);
	 *   - the same two keys inside the `mhmrentiva_settings` array, where
	 *     `SettingsCore::get()` actually reads and where the enabled key is already
	 *     `'0'`. (This is why the feature was doubly dead: even when
	 *     `CountryRestriction` existed, it read `'0'` from the array and never saw
	 *     the standalone `1`.)
	 */
	private static function delete_dead_country_restriction_option(): void
	{
		delete_option('mhmrentiva_country_restriction_enabled');
	}

	/**
	 * Remove the rows the deleted Settings -> Security tab left in
	 * `mhmrentiva_settings`.
	 *
	 * WHY
	 * ---
	 * That screen rendered seventeen controls under headings like "Brute Force
	 * Protection", "SQL Injection Protection" and "Enable Rate Limiting". None
	 * was wired to anything: `LockoutManager`, `WafManager` and
	 * `SecurityManager` autoloaded and registered zero hooks, so each toggle
	 * wrote a row that nothing ever read. The screen and those three classes
	 * are gone.
	 *
	 * Deleting the UI is only half of it. Wherever an administrator saved that
	 * tab, the option still carries `..._brute_force_protection = '1'` and its
	 * siblings: rows asserting that protections are ON while nothing enforces
	 * them. This is the same false-security-promise bug as the dead
	 * `..._country_restriction_enabled` row handled directly above, and it is
	 * settled the same way.
	 *
	 * SCOPE
	 * -----
	 * Exactly the fifteen keys that tab owned, and only inside the settings
	 * array it wrote to. `mhmrentiva_ip_whitelist` also existed as a
	 * standalone option read by `AuthHelper::isIpWhitelisted()` — both the
	 * reader and the method's only caller were absent, so the method went with
	 * the tab; no standalone row is touched here because the tab never wrote
	 * one.
	 *
	 * Like the method above, this needs no run-once flag: `run_migrations()` is
	 * version-gated, and the CURRENT_VERSION bump that carries this method IS
	 * the run-once. The write is skipped entirely when there is nothing to
	 * remove, so a clean install is not rewritten.
	 */
	/**
	 * Remove the API keys the deleted key manager stored.
	 *
	 * The Integration tab offered "Secure API Access Tokens" with READ / WRITE /
	 * ADMIN ("Full system control") levels. `APIKeyManager::verify_api_key()`
	 * had no caller anywhere in either edition: every REST route authenticates
	 * through `AuthHelper::verifyAuth()`, which accepts a WordPress nonce and
	 * nothing else. A key issued there opened no endpoint, and the stored
	 * permission was never evaluated. The whole surface is gone.
	 *
	 * The option holds hashes rather than the keys themselves, so leaving it
	 * would not expose a credential — but it would leave a row describing
	 * ADMIN-level grants that no longer have any machinery behind them, which
	 * is the same misleading state the sibling method above exists to clear.
	 *
	 * Same version gate, same reasoning about run-once flags as
	 * `delete_dead_country_restriction_option()`; `delete_option()` on an absent
	 * option is a harmless no-op.
	 */
	/**
	 * Remove the scheduled-notification queue.
	 *
	 * `NotificationManager` registered an hourly cron, drained a queue table and
	 * reported itself in Cron Monitor as a healthy "Scheduled Notifications"
	 * job. Nothing ever filled that queue: `send_notification()` and
	 * `queue_notification()` had no callers in either edition, so the job ran
	 * forever over an empty table while the monitor showed it working. Real
	 * email never went through it -- booking confirmations, reminders and
	 * refunds are sent synchronously by the Emails module.
	 *
	 * Deleting the class is not enough. A scheduled event lives in the `cron`
	 * option and outlives the code that scheduled it, so both the current hook
	 * name and its pre-5.2.0 spelling are cleared here, and the queue table --
	 * which nothing has written since it was introduced -- is dropped.
	 */
	private static function remove_dead_notification_queue(): void
	{
		global $wpdb;

		// All three spellings: the current name and the two PRE-6.0.0 ones the
		// rename collapsed onto it. A scheduled event lives in wp_cron
		// independently of the code that scheduled it, so clearing only the
		// current name leaves an orphan that fires into a hook nothing listens to.
		// prefix-rename:ignore-start
		foreach (array( 'mhmrentiva_send_scheduled_notifications', 'mhm_rentiva_send_scheduled_notifications', 'mhm_send_scheduled_notifications' ) as $hook) {
			// prefix-rename:ignore-end
			$timestamp = wp_next_scheduled($hook);
			while ($timestamp) {
				wp_unschedule_event($timestamp, $hook);
				$timestamp = wp_next_scheduled($hook);
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A schema change is the entire point of the method: this is the migration that removes the queue table whose feature was deleted. There is nothing to cache.
		// Both spellings. This table has NO PrefixMigrationMap::TABLES entry, so
		// the migration never renames the physical table -- on every real install it
		// still carries its pre-6.0.0 name, and dropping only the new one would
		// leave the table this method exists to remove sitting there.
		//
		// The explanation is outside the region on purpose: a region is a blind
		// spot, so it wraps the literals and nothing else. (It used to open here
		// AND again below -- two starts closed by one end. The tool takes the
		// first start, the accountability test took the last, so four lines were
		// silenced by the tool and inspected by nothing.)
		// prefix-rename:ignore-start
		foreach (array( 'mhmrentiva_notification_queue', 'mhm_notification_queue' ) as $legacy_queue_table) {
			// prefix-rename:ignore-end
			$wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . $legacy_queue_table));
		}
	}

	private static function delete_dead_api_key_option(): void
	{
		delete_option('mhmrentiva_api_keys');
	}

	private static function delete_dead_security_setting_keys(): void
	{
		$dead_keys = array(
			'mhmrentiva_ip_whitelist_enabled',
			'mhmrentiva_ip_whitelist',
			'mhmrentiva_ip_blacklist_enabled',
			'mhmrentiva_ip_blacklist',
			'mhmrentiva_brute_force_protection',
			'mhmrentiva_max_login_attempts',
			'mhmrentiva_login_lockout_duration',
			'mhmrentiva_sql_injection_protection',
			'mhmrentiva_xss_protection',
			'mhmrentiva_csrf_protection',
			'mhmrentiva_rate_limit_enabled',
			'mhmrentiva_rate_limit_block_duration',
			'mhmrentiva_rate_limit_requests_per_minute',
			'mhmrentiva_rate_limit_booking_per_minute',
			'mhmrentiva_rate_limit_payment_per_minute',
		);

		$settings = get_option('mhmrentiva_settings');

		if (! is_array($settings)) {
			return;
		}

		$removed = false;
		foreach ($dead_keys as $key) {
			if (array_key_exists($key, $settings)) {
				unset($settings[ $key ]);
				$removed = true;
			}
		}

		if ($removed) {
			update_option('mhmrentiva_settings', $settings);
		}
	}

	/**
	 * The 6.0.0 prefix rename.
	 *
	 * Every identifier in this tree now reads `mhmrentiva_`. No live database
	 * has ever stored that name, so this step is the only thing that makes the
	 * code and the data agree, and there is no way back: the old names are gone
	 * from the source.
	 *
	 * PrefixMigrationMap owns WHICH name becomes which. This method owns two
	 * things that map cannot express -- the SCOPE of each rewrite (whose rows
	 * they are) and what to do when the destination already exists -- plus the
	 * order the families move in.
	 *
	 * Idempotent and resumable throughout. Every rewrite is "find rows still
	 * carrying the old name and move them", so a run that dies half-way simply
	 * has less to do next time, and a completed run finds nothing.
	 *
	 * 🔴 THIS STEP IS WHAT MAKES THE ADD-ON'S OLD-NAME FALLBACKS DEAD CODE.
	 *
	 * Several add-on read sites deliberately keep a genuine fallback to the
	 * pre-6.0.0 spelling -- the add-on's transfer meta box's luggage and
	 * pricing reads are the clearest -- and they are NOT redundant during the
	 * transition. The
	 * migration lane only runs under is_admin() || wp_doing_cron() || WP_CLI, so
	 * a front-end-first request on an un-migrated site reaches those reads before
	 * this step has ever executed: without the fallback, transfer search returns
	 * nothing and cart pricing computes from zero.
	 *
	 * So the condition for removing those fallbacks is THIS MIGRATION HAVING RUN
	 * on the site in question -- not a release number and not elapsed time. A
	 * site can sit un-migrated indefinitely if nobody opens wp-admin and cron is
	 * disabled.
	 */
	private static function migrate_prefix_rename_600(): void
	{
		self::$merge_loser_table = null;

		self::rename_options();
		self::rename_post_types();
		self::rename_taxonomies();
		self::rename_post_meta();
		self::rename_user_meta();
		self::rename_comment_meta();
		self::rename_tables();
		self::rekey_cron_hooks();
		self::purge_legacy_transients();

		// Saved page content, not schema. Runs inside this step because it is the
		// same rename: the three Elementor widget names moved in 6.0.0, and
		// Elementor stores them in every page built with one.
		self::migrate_elementor_widget_types_600();

		// One flush rather than per-row invalidation. The rewrites above go
		// through SQL because there is no API for "rename a meta key", so every
		// option, post, term and meta cache in this request now describes names
		// that no longer exist. This runs once in the life of an install.
		wp_cache_flush();
	}

	/**
	 * Options: an exact-name allowlist, 135 entries, straight from the map.
	 *
	 * Scope: `option_name = %s`. No pattern, nothing a sibling product's option
	 * can satisfy.
	 */
	private static function rename_options(): void
	{
		global $wpdb;

		foreach (PrefixMigrationMap::OPTIONS as $old => $new) {
			// Read the source RAW. get_option($old, '__missing__') cannot tell
			// "absent" from "stores the string __missing__", and it discards the
			// autoload flag -- which is part of the value, not metadata about it:
			// an autoloaded setting that lands as autoload=no stops arriving on
			// every page load, and a large blob that lands as autoload=yes is a
			// permanent performance regression.
			$row = $wpdb->get_row(
				$wpdb->prepare("SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", $old),
				ARRAY_A
			);

			if (! is_array($row)) {
				// Nothing left to carry. This is also where a second run lands,
				// and it is what makes the whole step idempotent.
				continue;
			}

			// MEASURE THE DESTINATION. On a real upgrade it usually already
			// exists: the renamed code reaches add_option() under the new name
			// before this migration gets a turn, which is what killed the rename sweep's
			// dev run with a duplicate key on
			// mhmrentiva_addon_context_migrated_4_36_0 -- and eight destination
			// options were sitting in the pre-rename backup for the same reason.
			//
			// The OLD value wins, uniformly. In the collision case it is the
			// customer's accumulated setting while the new-name row is a default
			// written seconds ago by code that could not find the real one; in the
			// resumed-run case the two hold the same value, so preferring the old
			// one is a no-op. Preferring the new one is silent data loss in the
			// first case and buys nothing in the second.
			delete_option($new);
			$stored_autoload = (string) $row['autoload'];
			$autoload        = self::autoload_flag($stored_autoload);
			add_option($new, maybe_unserialize($row['option_value']), '', $autoload);
			delete_option($old);
		}
	}

	/**
	 * Normalise a raw wp_options.autoload column to what add_option() takes.
	 *
	 * WP < 6.6 stored yes/no; 6.6 added on/off/auto/auto-on/auto-off. Returned
	 * as a bool because add_option() has accepted one in every version -- core
	 * normalises anything that is not 'no'/false to 'yes'.
	 */
	private static function autoload_flag(string $stored): bool
	{
		return in_array($stored, array( 'yes', 'on', 'auto', 'auto-on' ), true);
	}

	/**
	 * Post types.
	 *
	 * Scope: exact equality against a type this plugin owns rows of. Not
	 * "registers" -- the contact-message bucket is the whole reason this family
	 * needed a map entry and nobody calls register_post_type() for it. Nothing
	 * another plugin's post type can satisfy, and no collision is possible:
	 * wp_posts.post_type carries no uniqueness constraint that two name families
	 * could contend for.
	 */
	private static function rename_post_types(): void
	{
		global $wpdb;

		foreach (PrefixMigrationMap::POST_TYPES as $old => $new) {
			$wpdb->query(
				$wpdb->prepare("UPDATE {$wpdb->posts} SET post_type = %s WHERE post_type = %s", $new, $old)
			);
		}

		// One statement for rows a non-strict server TRUNCATED before the contact
		// type got a map entry: 'mhmrentiva_contact_message' is 26 characters and
		// varchar(20) silently keeps the first 20. Those rows belong to no family
		// -- the old name is gone and the new one never matched them.
		//
		// 6.0.0 has never shipped, so no customer install can hold them (measured:
		// 0 on the dev database). But dev and CI stacks that ran 4.0.0 and then
		// took a submission do, and recovering them costs one statement.
		// prefix-rename:ignore-start
		$truncated   = 'mhmrentiva_contact_m';
		$contact_key = 'mhm_contact_message';
		// prefix-rename:ignore-end
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->posts} SET post_type = %s WHERE post_type = %s",
				PrefixMigrationMap::POST_TYPES[ $contact_key ],
				$truncated
			)
		);
	}

	/**
	 * Taxonomies.
	 *
	 * Scope: exact equality on wp_term_taxonomy.taxonomy.
	 */
	private static function rename_taxonomies(): void
	{
		global $wpdb;

		foreach (PrefixMigrationMap::TAXONOMIES as $old => $new) {
			self::drop_empty_duplicate_terms($old, $new);

			$wpdb->query(
				$wpdb->prepare("UPDATE {$wpdb->term_taxonomy} SET taxonomy = %s WHERE taxonomy = %s", $new, $old)
			);
		}
	}

	/**
	 * Clear the way for a taxonomy rename.
	 *
	 * Measured, not hypothetical: the pre-rename dev backup carried three
	 * `addon_context` terms holding the object relationships AND three EMPTY
	 * `mhmrentiva_addon_context` terms with the same slugs. AddonContextMigration
	 * had re-created them under the new name because its own "already migrated"
	 * flag was still stored under the old OPTION name. Renaming on top of that
	 * leaves two terms per slug inside one taxonomy, and get_term_by('slug')
	 * then returns whichever the storage engine orders first.
	 *
	 * Only EMPTY duplicates go, and only where the old taxonomy has the same
	 * slug: a term with no relationships at all can only be the copy the new
	 * code just made. A populated duplicate is left in place and logged --
	 * merging two term trees is not a decision a migration may take on its own.
	 */
	private static function drop_empty_duplicate_terms(string $old_taxonomy, string $new_taxonomy): void
	{
		global $wpdb;

		$term_taxonomy_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT ntt.term_taxonomy_id
                   FROM {$wpdb->term_taxonomy} ntt
                   JOIN {$wpdb->terms} nt ON nt.term_id = ntt.term_id
                   JOIN {$wpdb->term_taxonomy} ott ON ott.taxonomy = %s
                   JOIN {$wpdb->terms} ot ON ot.term_id = ott.term_id AND ot.slug = nt.slug
                  WHERE ntt.taxonomy = %s
                    AND NOT EXISTS (
                        SELECT 1 FROM {$wpdb->term_relationships} tr
                         WHERE tr.term_taxonomy_id = ntt.term_taxonomy_id
                    )",
				$old_taxonomy,
				$new_taxonomy
			)
		);

		foreach ($term_taxonomy_ids as $term_taxonomy_id) {
			$id = (int) $term_taxonomy_id;
			self::delete_term_taxonomy_row($id);
		}

		// A POPULATED duplicate is left alone -- merging two term trees is not a
		// migration's decision -- but silence is not an option either: the site
		// ends with two same-slug terms in one taxonomy and nothing tells anyone.
		$populated = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT ntt.term_taxonomy_id)
                   FROM {$wpdb->term_taxonomy} ntt
                   JOIN {$wpdb->terms} nt ON nt.term_id = ntt.term_id
                   JOIN {$wpdb->term_taxonomy} ott ON ott.taxonomy = %s
                   JOIN {$wpdb->terms} ot ON ot.term_id = ott.term_id AND ot.slug = nt.slug
                  WHERE ntt.taxonomy = %s",
				$old_taxonomy,
				$new_taxonomy
			)
		);

		if ($populated > 0) {
			self::log_migration_error(
				'Taxonomy rename left both copies in place',
				'taxonomy rename ' . $old_taxonomy,
				$populated . ' term(s) already exist under ' . $new_taxonomy . ' with the same slug and carry objects; both copies left in place for manual review'
			);
		}
	}

	/**
	 * Remove one term_taxonomy row, and the wp_terms row behind it only when
	 * nothing else still points at it -- a term is shared across taxonomies.
	 */
	private static function delete_term_taxonomy_row(int $term_taxonomy_id): void
	{
		global $wpdb;

		$term_id = (int) $wpdb->get_var(
			$wpdb->prepare("SELECT term_id FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id = %d", $term_taxonomy_id)
		);

		$wpdb->delete($wpdb->term_taxonomy, array( 'term_taxonomy_id' => $term_taxonomy_id ), array( '%d' ));

		if ($term_id <= 0) {
			return;
		}

		$remaining = (int) $wpdb->get_var(
			$wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->term_taxonomy} WHERE term_id = %d", $term_id)
		);

		if (0 === $remaining) {
			$wpdb->delete($wpdb->termmeta, array( 'term_id' => $term_id ), array( '%d' ));
			$wpdb->delete($wpdb->terms, array( 'term_id' => $term_id ), array( '%d' ));
		}
	}

	/**
	 * Post meta, in the only order that is correct.
	 */
	private static function rename_post_meta(): void
	{
		// 1. The exact overrides FIRST. They are excluded from the prefix pass
		//    by construction rather than by a WHERE clause: once applied, no row
		//    carries their old key any more.
		foreach (PrefixMigrationMap::POSTMETA_EXACT_OVERRIDES as $old => $new) {
			self::rename_meta_key_exact('postmeta', $old, $new);
		}

		// 2. Collapse the six merged pairs BEFORE the prefix rules run, while the
		//    two spellings are still distinguishable.
		self::resolve_post_meta_merge_collisions();

		// 3. The prefix rules, in POSTMETA_PREFIX_RULES order -- longest first,
		//    so the rentiva-qualified prefix is consumed before the bare vendor
		//    one can cut at the wrong offset.
		foreach (PrefixMigrationMap::POSTMETA_PREFIX_RULES as $old_prefix => $new_prefix) {
			if (! self::is_addon_prefix_rule($old_prefix)) {
				self::rename_post_meta_prefix($old_prefix, $new_prefix);
			}
		}

		// 4. The addon family, by exact key on addon posts. See addon_meta_keys().
		foreach (self::addon_meta_keys() as $old_key => $new_key) {
			foreach (self::addon_post_types() as $post_type) {
				self::rename_post_meta_key_on_post_type($old_key, $new_key, $post_type);
			}
		}
	}

	/**
	 * Hazard 1: wp_postmeta has NO unique index on (post_id, meta_key).
	 *
	 * A colliding rename therefore does not overwrite -- it leaves TWO rows with
	 * the same key, and get_post_meta( $id, $key, true ) returns whichever the
	 * storage engine happens to order first. Silent, and different on different
	 * servers.
	 *
	 * The winner is the owner's decision in POSTMETA_MERGE_WINNERS, and it is
	 * NOT re-derived here. Measured on the real pre-rename database: the BARE
	 * spelling of the vehicle-id key holds 25 rows -- every writer uses it --
	 * and the rentiva-qualified one, which is what Testimonials filtered on, has
	 * NO writer and no live rows at all, so Testimonials resolved 0 of 29
	 * bookings. After the merge it resolves 25 of 29. "Prefer the more specific
	 * spelling" gives the wrong answer exactly where being wrong costs most.
	 */
	private static function resolve_post_meta_merge_collisions(): void
	{
		foreach (PrefixMigrationMap::POSTMETA_MERGE_WINNERS as $new_key => $winner) {
			foreach (self::merge_loser_keys($new_key, $winner) as $loser) {
				self::discard_post_meta_loser($loser, $winner);
			}
		}
	}

	/**
	 * Discard one losing spelling, but ONLY where a collision can actually occur.
	 *
	 * A collision needs BOTH keys to be carried onto the same new name on the
	 * same post. The rename pass does not carry every key everywhere -- the
	 * vendor-token-only prefixes are restricted to our own post types -- so a
	 * DELETE that ignored that scope would destroy a row the rename then
	 * declines to replace. On a `product` or `shop_order_placehold` post
	 * carrying both spellings (a shape this very database has, from a
	 * mis-scoped metabox) the object would end with ZERO rows under the name
	 * the code now reads, having had a readable value before.
	 *
	 * Where either key would not be carried there is no collision, so nothing is
	 * deleted: the two spellings simply stay as they are.
	 */
	private static function discard_post_meta_loser(string $loser, string $winner): void
	{
		$winner_scope = self::post_meta_carry_scope($winner);
		$loser_scope  = self::post_meta_carry_scope($loser);

		if (null === $winner_scope || null === $loser_scope) {
			return;
		}

		if ('any' === $winner_scope && 'any' === $loser_scope) {
			self::discard_post_meta_loser_scoped($loser, $winner, null);
			return;
		}

		// The intersection of the two carry scopes. 'addon' is the narrower of
		// the two restricted scopes, so it wins whenever either side asks for it.
		$post_types = ( 'addon' === $winner_scope || 'addon' === $loser_scope )
			? self::addon_post_types()
			: self::owned_post_types();

		foreach ($post_types as $post_type) {
			self::discard_post_meta_loser_scoped($loser, $winner, $post_type);
		}
	}

	/**
	 * Where the rename pass would carry this post-meta key.
	 *
	 * 'any'   -- the key's prefix carries the product token, so it moves on every
	 *            post regardless of type.
	 * 'owned' -- vendor-token-only or token-less prefix; moves only on our own
	 *            post types (plus the enumerated foreign keys, which return
	 *            'any' because they are carried by exact name).
	 * 'addon' -- one of the five addon keys, carried only on addon posts.
	 * null    -- the rename pass does not carry this key at all.
	 */
	private static function post_meta_carry_scope(string $key): ?string
	{
		if (array_key_exists($key, self::foreign_post_meta_keys())) {
			return 'any';
		}

		if (array_key_exists($key, self::addon_meta_keys())) {
			return 'addon';
		}

		// Map order matters exactly as it does in the rename pass: the first
		// matching rule is the one that would fire.
		foreach (PrefixMigrationMap::POSTMETA_PREFIX_RULES as $old_prefix => $new_prefix) {
			if (self::is_addon_prefix_rule($old_prefix)) {
				continue;
			}

			if (0 === strpos($key, $old_prefix)) {
				return self::is_self_scoping_prefix($old_prefix) ? 'any' : 'owned';
			}
		}

		return null;
	}

	/**
	 * Copy, then delete -- and only delete when the copy is known to have
	 * landed. See record_post_meta_losers().
	 */
	private static function discard_post_meta_loser_scoped(string $loser, string $winner, ?string $post_type): void
	{
		global $wpdb;

		if (! self::record_post_meta_losers($loser, $winner, $post_type)) {
			// Never delete what could not be copied. Leaving both spellings in
			// place is the map's own stated posture: an unresolved collision is
			// visible as duplicate rows; a row deleted without a recovery copy
			// is gone, and this step cannot be un-run.
			return;
		}

		// Only where the SAME post carries both. A post holding only a losing
		// spelling keeps its value: the prefix pass renames it and there is no
		// collision to resolve. The derived table is required -- MySQL will not
		// let a DELETE read its own target in a bare subquery.
		if (null === $post_type) {
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->postmeta}
					  WHERE meta_key = %s
					    AND post_id IN (
					        SELECT post_id FROM (
					            SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s
					        ) AS winner_rows
					    )",
					$loser,
					$winner
				)
			);

			return;
		}

		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->postmeta}
				  WHERE meta_key = %s
				    AND post_id IN (
				        SELECT post_id FROM (
				            SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s
				        ) AS winner_rows
				    )
				    AND post_id IN ( SELECT ID FROM {$wpdb->posts} WHERE post_type = %s )",
				$loser,
				$winner,
				$post_type
			)
		);
	}

	/**
	 * Hazard 1 again, on wp_usermeta -- which has no unique index on
	 * (user_id, meta_key) either.
	 *
	 * One declared pair: see PrefixMigrationMap::USERMETA_MERGE_WINNERS. Runs
	 * BEFORE the usermeta prefix rewrites, while the two spellings are still
	 * distinguishable.
	 */
	private static function resolve_user_meta_merge_collisions(): void
	{
		foreach (PrefixMigrationMap::USERMETA_MERGE_WINNERS as $new_key => $winner) {
			foreach (self::user_meta_merge_loser_keys($new_key, $winner) as $loser) {
				self::discard_user_meta_loser($loser, $winner);
			}
		}
	}

	/**
	 * Discard one losing user-meta spelling, subject to the same two conditions
	 * as the postmeta twin: both keys must actually be carried, and the copy
	 * must be known to have landed.
	 *
	 * The carry check is not academic here. user_meta_merge_loser_keys() derives
	 * the bare-vendor spelling of vendor_city as a candidate loser, and the
	 * bare-vendor user-meta family is DELIBERATELY excluded from
	 * owned_user_meta_keys() because it is not Rentiva-exclusive -- sibling
	 * products write user meta too. Deleting it here would touch by derivation
	 * exactly the family the design refuses to touch by pattern.
	 */
	private static function discard_user_meta_loser(string $loser, string $winner): void
	{
		global $wpdb;

		if (! self::user_meta_is_carried($winner) || ! self::user_meta_is_carried($loser)) {
			return;
		}

		if (! self::record_user_meta_losers($loser, $winner)) {
			return;
		}

		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->usermeta}
				  WHERE meta_key = %s
				    AND user_id IN (
				        SELECT user_id FROM (
				            SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s
				        ) AS winner_rows
				    )",
				$loser,
				$winner
			)
		);
	}

	/**
	 * Would the rename pass carry this user-meta key at all?
	 *
	 * The wp_usermeta table has no post to scope against, so a key is carried
	 * only when its prefix bears the product token, or when it is named
	 * explicitly in the allowlist. Map order decides which rule would fire.
	 */
	private static function user_meta_is_carried(string $key): bool
	{
		foreach (PrefixMigrationMap::USERMETA_PREFIX_RULES as $old_prefix => $new_prefix) {
			if (0 !== strpos($key, $old_prefix)) {
				continue;
			}

			return self::is_self_scoping_prefix($old_prefix)
				|| array_key_exists($key, self::owned_user_meta_keys());
		}

		return false;
	}

	/**
	 * The other spellings that land on a merged USER-meta key.
	 *
	 * Same fail-safe as merge_loser_keys(): an empty list unless the declared
	 * winner is genuinely one of the candidates, so a map entry this code does
	 * not understand deletes nothing.
	 *
	 * @return list<string>
	 */
	private static function user_meta_merge_loser_keys(string $new_key, string $winner): array
	{
		// prefix-rename:ignore-start
		// Which old spellings can reach this destination depends on whether the
		// destination is underscore-prefixed: USERMETA_PREFIX_RULES sends
		// '_mhm_rentiva_'/'_rentiva_'/'_mhm_' to '_mhmrentiva_', and
		// 'mhm_rentiva_'/'mhm_' to the underscore-less 'mhmrentiva_'.
		$families = array(
			'_mhmrentiva_' => array( '_mhm_', '_mhm_rentiva_', '_rentiva_' ),
			'mhmrentiva_'  => array( 'mhm_', 'mhm_rentiva_' ),
		);
		// prefix-rename:ignore-end

		foreach ($families as $new_prefix => $old_prefixes) {
			if (0 !== strpos($new_key, $new_prefix)) {
				continue;
			}

			$suffix = substr($new_key, strlen($new_prefix));
			if ('' === $suffix) {
				continue;
			}

			$candidates = array();
			foreach ($old_prefixes as $old_prefix) {
				$candidates[] = $old_prefix . $suffix;
			}

			if (! in_array($winner, $candidates, true)) {
				continue;
			}

			return array_values(array_diff($candidates, array( $winner )));
		}

		return array();
	}

	/**
	 * Copy the postmeta rows a merge is about to discard, into a recoverable
	 * backup table.
	 *
	 * A merge discards a row that held a REAL value -- three of the four vendors
	 * affected by the vendor_city pair hold a different city on the losing row --
	 * and this migration cannot be un-run. If a winner choice turns out wrong on
	 * some site, that table is the only way back.
	 *
	 * Deliberately reuses DatabaseCleaner's backup naming rather than inventing a
	 * mechanism: `{prefix}mhmrentiva_%_backup%` is exactly what
	 * DatabaseCleaner::list_backups() enumerates, and is_managed_backup_table()
	 * -- which gates export -- decides membership from that same enumeration. So
	 * the table shows up in the existing Backups screen and exports through the
	 * existing path with no new UI. Restore-in-place is explicitly refused there:
	 * the rows span two different target tables and only the `family` column says
	 * which, so a blind INSERT would put user meta into wp_postmeta.
	 *
	 * The table is created LAZILY, on the first row actually written, which keeps
	 * a second run a true no-op: with nothing left to discard there is no table
	 * and no row, rather than a fresh empty table per run.
	 *
	 * Written out in full rather than sharing one parameterised statement with
	 * the usermeta twin below. The two differ only in a table and a column name,
	 * and folding them together meant interpolating both into the SQL -- which is
	 * precisely the shape the prepared-statement work drove to zero.
	 *
	 * 🔴 Returns TRUE only when the rows are safely copied -- including the case
	 * where there is nothing to copy. FALSE means the caller must NOT delete: the
	 * backup table could not be created (a DB user without CREATE is normal on
	 * managed and shared hosting), the INSERT failed, or fewer rows landed than
	 * were counted. Logging the failure and deleting anyway is how a routine
	 * permissions problem turns into permanent, unrecoverable data loss.
	 */
	private static function record_post_meta_losers(string $loser, string $winner, ?string $post_type): bool
	{
		if (null === $post_type) {
			return self::record_post_meta_losers_everywhere($loser, $winner);
		}

		return self::record_post_meta_losers_on_post_type($loser, $winner, $post_type);
	}

	/**
	 * The unscoped variant: both keys are carried on every post type.
	 */
	private static function record_post_meta_losers_everywhere(string $loser, string $winner): bool
	{
		global $wpdb;

		// Count FIRST. Without this the backup table would be created on every
		// run even when there is nothing to discard, and the idempotency claim
		// ("the second run is a no-op") would be false by one empty table a run.
		$colliding = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->postmeta}
				  WHERE meta_key = %s
				    AND post_id IN (
				        SELECT post_id FROM (
				            SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s
				        ) AS winner_rows
				    )",
				$loser,
				$winner
			)
		);

		if (0 === $colliding) {
			return true;
		}

		$table = self::merge_loser_backup_table();
		if (null === $table) {
			return false;
		}

		$written = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (family, object_id, meta_key, meta_value)
				 SELECT %s, post_id, meta_key, meta_value FROM {$wpdb->postmeta}
				  WHERE meta_key = %s
				    AND post_id IN (
				        SELECT post_id FROM (
				            SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s
				        ) AS winner_rows
				    )",
				$table,
				'postmeta',
				$loser,
				$winner
			)
		);

		return self::merge_loser_write_landed($written, $colliding, $loser, 'postmeta');
	}

	/**
	 * The scoped variant, for keys the rename only carries on our own post
	 * types. Written out in full rather than appending a clause to a shared
	 * string: building the statement from variables is the shape the prepared-statement work drove
	 * to zero, and it came straight back the first time this method tried to be
	 * clever about it.
	 */
	private static function record_post_meta_losers_on_post_type(string $loser, string $winner, string $post_type): bool
	{
		global $wpdb;

		$colliding = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->postmeta}
				  WHERE meta_key = %s
				    AND post_id IN (
				        SELECT post_id FROM (
				            SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s
				        ) AS winner_rows
				    )
				    AND post_id IN ( SELECT ID FROM {$wpdb->posts} WHERE post_type = %s )",
				$loser,
				$winner,
				$post_type
			)
		);

		if (0 === $colliding) {
			return true;
		}

		$table = self::merge_loser_backup_table();
		if (null === $table) {
			return false;
		}

		$written = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (family, object_id, meta_key, meta_value)
				 SELECT %s, post_id, meta_key, meta_value FROM {$wpdb->postmeta}
				  WHERE meta_key = %s
				    AND post_id IN (
				        SELECT post_id FROM (
				            SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s
				        ) AS winner_rows
				    )
				    AND post_id IN ( SELECT ID FROM {$wpdb->posts} WHERE post_type = %s )",
				$table,
				'postmeta',
				$loser,
				$winner,
				$post_type
			)
		);

		return self::merge_loser_write_landed($written, $colliding, $loser, 'postmeta');
	}

	/**
	 * Did the copy land, row for row?
	 *
	 * @param mixed $written What $wpdb->query() returned.
	 */
	private static function merge_loser_write_landed($written, int $colliding, string $loser, string $family): bool
	{
		if (false !== $written && (int) $written === $colliding) {
			return true;
		}

		$recorded = ( false === $written ) ? 'a failed query' : (string) (int) $written;

		self::log_migration_error(
			'Migration refused to discard rows: the recovery copy is incomplete',
			'merge loser backup',
			'refusing to discard ' . $loser . ': recorded ' . $recorded . ' of ' . $colliding . ' ' . $family . ' rows'
		);

		return false;
	}

	/**
	 * Copy the usermeta rows a merge is about to discard. See the note on the
	 * postmeta twin above for why this is not folded into one statement.
	 */
	private static function record_user_meta_losers(string $loser, string $winner): bool
	{
		global $wpdb;

		$colliding = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->usermeta}
				  WHERE meta_key = %s
				    AND user_id IN (
				        SELECT user_id FROM (
				            SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s
				        ) AS winner_rows
				    )",
				$loser,
				$winner
			)
		);

		if (0 === $colliding) {
			return true;
		}

		$table = self::merge_loser_backup_table();
		if (null === $table) {
			return false;
		}

		$written = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (family, object_id, meta_key, meta_value)
				 SELECT %s, user_id, meta_key, meta_value FROM {$wpdb->usermeta}
				  WHERE meta_key = %s
				    AND user_id IN (
				        SELECT user_id FROM (
				            SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s
				        ) AS winner_rows
				    )",
				$table,
				'usermeta',
				$loser,
				$winner
			)
		);

		return self::merge_loser_write_landed($written, $colliding, $loser, 'usermeta');
	}

	/**
	 * The per-run backup table, created on first use -- or NULL when it could
	 * not be created, which every caller treats as "do not delete anything".
	 */
	private static function merge_loser_backup_table(): ?string
	{
		global $wpdb;

		// Per RUN, not per PHP process. A `static` local here would have survived
		// for the life of the request and, in the test suite, across every test in
		// the process -- so a later run would keep appending to a table an earlier
		// one had named, which is both wrong semantically ("one table per
		// migration") and invisible in tests, where the first caller may have
		// created it as a TEMPORARY table.
		if (null !== self::$merge_loser_table) {
			return self::$merge_loser_table;
		}

		// Timestamp AND a random suffix. The timestamp alone has one-second
		// resolution, so two runs in the same second would silently share a
		// table -- harmless when appending on a live site, but in the test suite
		// a TEMPORARY table of that name from an earlier test SHADOWS the real
		// CREATE, so the rows land somewhere SHOW TABLES cannot see and the
		// recovery copy looks absent. list_backups() still parses the date, which
		// is the only part of the name it reads.
		$table = $wpdb->prefix . 'mhmrentiva_merge_losers_backup_'
			. gmdate('Ymd_His') . '_' . wp_generate_password(6, false, false);

		$created = $wpdb->query(
			$wpdb->prepare(
				'CREATE TABLE IF NOT EXISTS %i (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    family VARCHAR(20) NOT NULL,
                    object_id BIGINT UNSIGNED NOT NULL,
                    meta_key VARCHAR(255) NOT NULL,
                    meta_value LONGTEXT NULL,
                    PRIMARY KEY (id),
                    KEY family_object (family, object_id)
                ) ' . $wpdb->get_charset_collate(),
				$table
			)
		);

		// Prove it is really there before anyone deletes on the strength of it.
		// $wpdb->query() returning non-false is not enough on its own, and
		// SHOW TABLES is the wrong probe here: the test suite rewrites CREATE
		// TABLE to CREATE TEMPORARY TABLE, and temporary tables are invisible to
		// SHOW TABLES while being perfectly writable. A COUNT(*) answers the
		// question that actually matters -- can we read and write this name --
		// for both kinds of table.
		if (false === $created || null === $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table))) {
			self::log_migration_error(
				'Migration could not create the recovery table; nothing was discarded',
				'merge loser backup',
				'could not create ' . $table . ' -- no rows will be discarded: ' . (string) $wpdb->last_error
			);

			return null;
		}

		self::$merge_loser_table = $table;

		return $table;
	}

	/**
	 * The other spelling of a merged pair.
	 *
	 * THREE postmeta prefix rules target `_mhmrentiva_`, so a merged new key can
	 * have been produced by any of three old spellings. Seven of the eight
	 * declared pairs collide between the first two; the eighth
	 * (`vehicle_service_type`) collides between the bare vendor prefix and
	 * `_rentiva_`, which is why the original seven-pair analysis did not see it.
	 *
	 * The map declares ONE survivor per merged key, so every other spelling that
	 * lands on the same new key is a loser by definition and all of them are
	 * returned. Returns an EMPTY list unless the declared winner is genuinely one
	 * of the candidates -- a map entry this code does not understand must delete
	 * nothing. That fail-safe is what lets a future pair be added to the map
	 * before this method learns its shape: the worst case is an unresolved
	 * collision, visible as duplicate rows, never a row deleted on a guess.
	 *
	 * @return list<string>
	 */
	private static function merge_loser_keys(string $new_key, string $winner): array
	{
		$new_prefix = '_mhmrentiva_';
		if (0 !== strpos($new_key, $new_prefix)) {
			return array();
		}

		$suffix = substr($new_key, strlen($new_prefix));
		if ('' === $suffix) {
			return array();
		}

		// prefix-rename:ignore-start
		$old_prefixes = array( '_mhm_', '_mhm_rentiva_', '_rentiva_' );
		// prefix-rename:ignore-end

		$candidates = array();
		foreach ($old_prefixes as $old_prefix) {
			$candidates[] = $old_prefix . $suffix;
		}

		if (! in_array($winner, $candidates, true)) {
			return array();
		}

		return array_values(array_diff($candidates, array( $winner )));
	}

	/**
	 * One postmeta prefix rule, scoped to rows this plugin actually owns.
	 *
	 * Two classes of prefix, two scoping mechanisms:
	 *
	 * - A prefix carrying the 'rentiva' token is its own scope: no other
	 *   product's key can satisfy it. This arm is also the only one that can
	 *   carry dynamically built keys -- VehicleFeatureHelper composes that
	 *   prefix plus a per-field $custom_key, and no enumeration could list
	 *   those.
	 *
	 * - A prefix carrying only the VENDOR token, or none at all, cannot be
	 *   trusted as a pattern. The bare vendor prefix is shared with the currency
	 *   switcher's own `cs_`-tokened keys and mhm-pay's `pay_`-tokened ones --
	 *   an earlier prefix-only draft renamed the currency switcher's
	 *   fixed-prices row on the dev database --
	 *   and `_booking_` and `_contact_` carry no vendor token whatsoever
	 *   (WooCommerce Bookings writes `_booking_*` onto products). Those get the
	 *   union of two POSITIVE scopes: our own post types, plus an exact
	 *   allowlist of the keys we write onto posts we do not own.
	 */
	private static function rename_post_meta_prefix(string $old_prefix, string $new_prefix): void
	{
		if (self::is_self_scoping_prefix($old_prefix)) {
			self::rename_post_meta_prefix_scoped($old_prefix, $new_prefix, null);
			return;
		}

		foreach (self::owned_post_types() as $post_type) {
			self::rename_post_meta_prefix_scoped($old_prefix, $new_prefix, $post_type);
		}

		foreach (self::foreign_post_meta_keys() as $old_key => $new_key) {
			if (0 === strpos($old_key, $old_prefix)) {
				self::rename_meta_key_exact('postmeta', $old_key, $new_key);
			}
		}
	}

	/**
	 * Rewrite one prefix in batches, optionally restricted to a post type.
	 */
	private static function rename_post_meta_prefix_scoped(string $old_prefix, string $new_prefix, ?string $post_type): void
	{
		global $wpdb;

		// esc_like() is load-bearing, not hygiene. In SQL LIKE `_` is a
		// single-character WILDCARD, so an unescaped bare-vendor pattern matches
		// '_mhmrentiva_...' -- this statement's OWN output -- and the batch loop
		// would keep re-prefixing what it had just written.
		$pattern = $wpdb->esc_like($old_prefix) . '%';
		$cut     = strlen($old_prefix) + 1;

		do {
			if (null === $post_type) {
				$changed = $wpdb->query(
					$wpdb->prepare(
						"UPDATE {$wpdb->postmeta} SET meta_key = CONCAT(%s, SUBSTRING(meta_key, %d))
						  WHERE meta_key LIKE %s
						  LIMIT %d",
						$new_prefix,
						$cut,
						$pattern,
						self::RENAME_BATCH
					)
				);
			} else {
				$changed = $wpdb->query(
					$wpdb->prepare(
						"UPDATE {$wpdb->postmeta} SET meta_key = CONCAT(%s, SUBSTRING(meta_key, %d))
						  WHERE meta_key LIKE %s
						    AND post_id IN ( SELECT ID FROM {$wpdb->posts} WHERE post_type = %s )
						  LIMIT %d",
						$new_prefix,
						$cut,
						$pattern,
						$post_type,
						self::RENAME_BATCH
					)
				);
			}
		} while (self::RENAME_BATCH === $changed);
	}

	/**
	 * Rewrite one exact meta key on one post type, in batches.
	 */
	private static function rename_post_meta_key_on_post_type(string $old_key, string $new_key, string $post_type): void
	{
		global $wpdb;

		do {
			$changed = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->postmeta} SET meta_key = %s
					  WHERE meta_key = %s
					    AND post_id IN ( SELECT ID FROM {$wpdb->posts} WHERE post_type = %s )
					  LIMIT %d",
					$new_key,
					$old_key,
					$post_type,
					self::RENAME_BATCH
				)
			);
		} while (self::RENAME_BATCH === $changed);
	}

	/**
	 * Rewrite one exact meta key across a whole meta table, in batches.
	 *
	 * @param string $meta_table One of 'postmeta', 'usermeta', 'commentmeta'.
	 */
	private static function rename_meta_key_exact(string $meta_table, string $old_key, string $new_key): void
	{
		global $wpdb;

		$table = self::meta_table_name($meta_table);
		if ('' === $table) {
			return;
		}

		do {
			$changed = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET meta_key = %s WHERE meta_key = %s LIMIT %d',
					$table,
					$new_key,
					$old_key,
					self::RENAME_BATCH
				)
			);
		} while (self::RENAME_BATCH === $changed);
	}

	/**
	 * Fixed allowlist of the three meta tables this migration writes to.
	 */
	private static function meta_table_name(string $meta_table): string
	{
		global $wpdb;

		switch ($meta_table) {
			case 'postmeta':
				return $wpdb->postmeta;
			case 'usermeta':
				return $wpdb->usermeta;
			case 'commentmeta':
				return $wpdb->commentmeta;
		}

		return '';
	}

	/**
	 * User meta.
	 *
	 * The product-token prefixes are their own scope, exactly as in postmeta.
	 * The vendor-only ones have no post to join against, so their scope is an
	 * exact key allowlist -- see owned_user_meta_keys().
	 */
	private static function rename_user_meta(): void
	{
		// Collapse the declared merge pair BEFORE the rewrites, while the two
		// spellings are still distinguishable -- same order as postmeta.
		self::resolve_user_meta_merge_collisions();

		foreach (PrefixMigrationMap::USERMETA_PREFIX_RULES as $old_prefix => $new_prefix) {
			if (self::is_self_scoping_prefix($old_prefix)) {
				self::rename_user_meta_prefix($old_prefix, $new_prefix);
			}
		}

		foreach (self::owned_user_meta_keys() as $old_key => $new_key) {
			self::rename_meta_key_exact('usermeta', $old_key, $new_key);
		}
	}

	/**
	 * Rewrite one user-meta prefix in batches. See the esc_like() note in
	 * rename_post_meta_prefix_scoped() -- the same wildcard trap applies.
	 */
	private static function rename_user_meta_prefix(string $old_prefix, string $new_prefix): void
	{
		global $wpdb;

		$pattern = $wpdb->esc_like($old_prefix) . '%';
		$cut     = strlen($old_prefix) + 1;

		do {
			$changed = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->usermeta} SET meta_key = CONCAT(%s, SUBSTRING(meta_key, %d))
					  WHERE meta_key LIKE %s
					  LIMIT %d",
					$new_prefix,
					$cut,
					$pattern,
					self::RENAME_BATCH
				)
			);
		} while (self::RENAME_BATCH === $changed);
	}

	/**
	 * Comment meta: two exact keys. Vehicle ratings are stored as WP comments
	 * and the key never carried a product token, so a prefix rule could not
	 * have expressed this family at all.
	 */
	private static function rename_comment_meta(): void
	{
		foreach (PrefixMigrationMap::COMMENTMETA as $old => $new) {
			self::rename_meta_key_exact('commentmeta', $old, $new);
		}
	}

	/**
	 * Custom tables.
	 *
	 * Scope: names composed from $wpdb->prefix and a class constant, bound
	 * through %i. Nothing here can originate from a request.
	 *
	 * The destination is measured first, and it is routinely already there: the
	 * pre-rename dev database carried an EMPTY `wp_mhmrentiva_key_registry`
	 * planted by the renamed code next to its pre-6.0.0 counterpart, which held
	 * 12 rows. "Rename only when the destination is absent" strands all
	 * 12, permanently and silently. An empty destination can only be that
	 * planted copy, so it is reclaimed; a populated one is left alone and
	 * logged, because merging two tables is not a migration's decision.
	 */
	private static function rename_tables(): void
	{
		global $wpdb;

		foreach (PrefixMigrationMap::TABLES as $old => $new) {
			$from = $wpdb->prefix . $old;
			$to   = $wpdb->prefix . $new;

			if (! self::table_exists($from)) {
				continue;
			}

			if (self::table_exists($to)) {
				$rows = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $to));

				if ($rows > 0) {
					self::log_migration_error(
						'Table rename skipped: the destination was not empty',
						'RENAME TABLE ' . $from,
						'destination already holds ' . $rows . ' rows; both tables left in place for manual review'
					);
					continue;
				}

				$wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $to));
			}

			$wpdb->query($wpdb->prepare('RENAME TABLE %i TO %i', $from, $to));
		}
	}

	/**
	 * Does a table exist? esc_like() again -- `_` is a LIKE wildcard, and every
	 * table name here is full of them.
	 */
	private static function table_exists(string $table): bool
	{
		global $wpdb;

		return null !== $wpdb->get_var(
			$wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))
		);
	}

	/**
	 * Cron hooks.
	 */
	private static function rekey_cron_hooks(): void
	{
		self::ensure_custom_schedules_registered();

		foreach (PrefixMigrationMap::CRON_HOOKS as $old => $new) {
			self::rekey_cron_hook($old, $new);
		}
	}

	/**
	 * Attach this plugin's own `cron_schedules` providers before asking whether a
	 * recurrence exists.
	 *
	 * 🔴 THE MIGRATION RUNS BEFORE THE INTERVALS ARE REGISTERED, and that is a
	 * load-order fact rather than a bug in either half. AutoCancel::register()
	 * and AutoComplete::register() add the `cron_schedules` filter from
	 * Plugin::initialize_core_services(), which runs on `init` priority 2. The
	 * version-drift lane in the bootstrap calls run_migrations() on
	 * `plugins_loaded`, and the activation hook calls it earlier still -- both
	 * before `init`. So wp_get_schedules() at rekey time did not contain
	 * `mhmrentiva_5min` or `mhmrentiva_15min`, the registration check below
	 * failed, and the carry was abandoned.
	 *
	 * The failure was SAFE -- the old event is left scheduled rather than
	 * deleted, which is the right call -- but it repeated on every subsequent
	 * upgrade, so the orphans were permanent. Measured on the dev database from a
	 * true first-upgrade state (legacy events present, new names absent): two
	 * events survived the upgrade and four ERROR log lines were written.
	 *
	 * Attaching the filters here rather than moving the migration keeps the fix
	 * local: a filter added twice is harmless (has_filter() guards it anyway),
	 * and nothing else about the boot order has to change.
	 */
	private static function ensure_custom_schedules_registered(): void
	{
		$providers = array(
			\MHMRentiva\Admin\PostTypes\Maintenance\AutoCancel::class,
			\MHMRentiva\Admin\PostTypes\Maintenance\AutoComplete::class,
		);

		foreach ($providers as $provider) {
			if (! class_exists($provider)) {
				continue;
			}

			$callback = array( $provider, 'schedules' );

			if (false === has_filter('cron_schedules', $callback)) {
				add_filter('cron_schedules', $callback, 1);
			}
		}
	}

	/**
	 * Carry one hook's scheduled events onto its new name.
	 *
	 * `wp_clear_scheduled_hook( $old )` -- the obvious call -- is wrong twice
	 * over for the booking-reminder hook. It only matches events whose
	 * args are EMPTY, and that hook is a per-booking single event carrying the
	 * booking id, so it would not find them at all; and clearing is not what
	 * those rows need. The recurring hooks re-schedule themselves on init, but
	 * this one has no self-heal: every reminder already scheduled when a site
	 * upgrades would simply never fire again.
	 *
	 * When ANY event of a hook cannot be carried, the old name is left scheduled
	 * rather than cleared -- see the failure branch below. Assumed self-heal is
	 * exactly what hazard 4 exists to distrust.
	 */
	private static function rekey_cron_hook(string $old_hook, string $new_hook): void
	{
		$crons = _get_cron_array();

		$carried = true;

		if (is_array($crons)) {
			foreach ($crons as $timestamp => $hooks) {
				if (! is_array($hooks) || ! isset($hooks[ $old_hook ]) || ! is_array($hooks[ $old_hook ])) {
					continue;
				}

				$when = (int) $timestamp;
				foreach ($hooks[ $old_hook ] as $event) {
					if (! self::reschedule_cron_event($when, $new_hook, $event)) {
						$carried = false;
					}
				}
			}
		}

		if (! $carried) {
			// Leave the old rows alone. Unscheduling them after a failed carry
			// deletes the recurring event outright; leaving them means the worst
			// case is a lingering old-name row that nothing handles, which is
			// visible and harmless, rather than a job that silently stops.
			self::log_migration_error('Scheduled event could not be carried to its new name', 'cron rekey', $old_hook . ' left in place: at least one event could not be carried to ' . $new_hook);

			return;
		}

		// wp_unschedule_hook(), not wp_clear_scheduled_hook(): only the former
		// removes events that carry args.
		wp_unschedule_hook($old_hook);
	}

	/**
	 * Re-schedule one event under the new hook name, at the same moment and
	 * with the same args.
	 *
	 * @param mixed $event One entry of a wp_cron hook array.
	 * @return bool True when the event is now scheduled under the new name.
	 */
	private static function reschedule_cron_event(int $timestamp, string $new_hook, $event): bool
	{
		$args = ( is_array($event) && isset($event['args']) && is_array($event['args']) ) ? $event['args'] : array();

		// Measure the destination first: a recurring hook that already
		// re-scheduled itself under the new name must not end up with two rows
		// firing the same job. Already there counts as carried.
		if (false !== wp_next_scheduled($new_hook, $args)) {
			return true;
		}

		$schedule = ( is_array($event) && ! empty($event['schedule']) ) ? (string) $event['schedule'] : '';

		if ('' === $schedule) {
			return false !== wp_schedule_single_event($timestamp, $new_hook, $args);
		}

		// The RECURRENCE NAME was renamed too, and that is easy to miss because
		// it is not a hook name. AutoCancel::SCHEDULE is 'mhmrentiva_5min' and
		// AutoComplete::SCHEDULE is 'mhmrentiva_15min' post-rename, so a
		// pre-6.0.0 `cron` option holds these events under interval names that
		// wp_get_schedules() no longer registers. Passing one straight through
		// makes wp_schedule_event() return false (and trips _doing_it_wrong
		// under WP_DEBUG), after which the old row would have been unscheduled
		// and the recurring job simply stops.
		$schedule = self::current_schedule_name($schedule);

		if (! array_key_exists($schedule, (array) wp_get_schedules())) {
			self::log_migration_error('Scheduled event could not be carried: its repeat interval is not registered', 'cron rekey', 'no registered schedule named ' . $schedule . ' for ' . $new_hook);

			return false;
		}

		return false !== wp_schedule_event($timestamp, $schedule, $new_hook, $args);
	}

	/**
	 * A cron recurrence name in its current spelling.
	 *
	 * Returns the name unchanged when it is already registered; otherwise maps
	 * it through the same RUNTIME_STRING_RULES that renamed it in the source.
	 */
	private static function current_schedule_name(string $schedule): string
	{
		if (array_key_exists($schedule, (array) wp_get_schedules())) {
			return $schedule;
		}

		$mapped = self::apply_first_prefix_rule($schedule, PrefixMigrationMap::RUNTIME_STRING_RULES);

		return null !== $mapped ? $mapped : $schedule;
	}

	/**
	 * Drop the pre-6.0.0 transients.
	 *
	 * Only the 'rentiva'-tokened family. A bare vendor-prefix sweep here would
	 * delete the currency switcher's exchange-rate rows. Anything this misses
	 * expires on
	 * its own TTL; nothing reads it in the meantime, because the code now asks
	 * for the new names.
	 */
	private static function purge_legacy_transients(): void
	{
		global $wpdb;

		foreach (self::legacy_transient_prefixes() as $prefix) {
			do {
				$deleted = $wpdb->query(
					$wpdb->prepare(
						"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT %d",
						$wpdb->esc_like($prefix) . '%',
						self::RENAME_BATCH
					)
				);
			} while (self::RENAME_BATCH === $deleted);
		}
	}

	/**
	 * @return list<string>
	 */
	private static function legacy_transient_prefixes(): array
	{
		// prefix-rename:ignore-start
		return array( '_transient_mhm_rentiva_', '_transient_timeout_mhm_rentiva_' );
		// prefix-rename:ignore-end
	}

	/**
	 * Does this prefix carry the 'rentiva' token, and so scope itself?
	 *
	 * The rentiva-qualified meta prefix and `_rentiva_` do; the bare vendor
	 * prefix (vendor token only), `_booking_` and `_contact_` (no token at all)
	 * do not. PrefixMigrationMap has the exact spellings.
	 *
	 * Deliberately not named after the word this token identifies: the
	 * check-no-pro-refs gate matches the edition prefix as a plain substring,
	 * and the obvious name would trip a licence gate that has nothing to do
	 * with meta keys.
	 */
	private static function is_self_scoping_prefix(string $prefix): bool
	{
		return false !== strpos($prefix, 'rentiva');
	}

	/**
	 * Is this the map's one token-less rule? See addon_meta_keys().
	 */
	private static function is_addon_prefix_rule(string $prefix): bool
	{
		return 'addon_' === $prefix;
	}

	/**
	 * Post types whose meta rows this migration owns.
	 *
	 * The first of the two positive scopes the postmeta rewrite unions. Both
	 * spellings of every renamed type appear, because the post_type rewrite has
	 * already run and because a resumed run may find either.
	 *
	 * The three trailing types are the add-on's CPTs. Lite neither registers nor
	 * renames them, but Lite's own renamed code reads their meta under the new
	 * names (MetaQueryHelper, Mailer, TrendService, DatabaseCleaner), so their
	 * rows have to move with everything else -- the same reasoning that puts
	 * add-on-populated options in PrefixMigrationMap::OPTIONS.
	 *
	 * The contact-message type used to be a FOURTH hard-coded entry here. It is
	 * now a real POST_TYPES entry, so both spellings arrive through the map and
	 * repeating it here would only duplicate them -- and naming it here was
	 * never enough anyway: this list scopes META, it does not rewrite the type.
	 *
	 * @return list<string>
	 */
	private static function owned_post_types(): array
	{
		// prefix-rename:ignore-start
		$addon_post_types = array( 'mhm_message', 'mhm_payout', 'mhm_vendor_app' );
		// prefix-rename:ignore-end

		return array_values(
			array_unique(
				array_merge(
					array_keys(PrefixMigrationMap::POST_TYPES),
					array_values(PrefixMigrationMap::POST_TYPES),
					$addon_post_types
				)
			)
		);
	}

	/**
	 * Both spellings of the addon post type.
	 *
	 * @return list<string>
	 */
	private static function addon_post_types(): array
	{
		// prefix-rename:ignore-start
		$old = 'vehicle_addon';
		// prefix-rename:ignore-end

		return array( $old, PrefixMigrationMap::POST_TYPES[ $old ] );
	}

	/**
	 * The meta keys this plugin writes onto posts it does NOT own.
	 *
	 * The second positive scope. Post-type scoping alone strands these:
	 * the shortcode and auto-created markers land on `page` posts
	 * (ShortcodePageActions), and the rest land on WooCommerce orders through
	 * WooCommerceBridge's `$order->update_meta_data()` calls, which write to
	 * postmeta on every non-HPOS site.
	 *
	 * A prefix LIKE would reach those rows -- and would also reach the currency
	 * switcher's fixed-prices row, which sits on one of the very same foreign
	 * posts. The bare prefix names the VENDOR, not this plugin, so enumerating
	 * our own keys is the only way to take ours and leave theirs.
	 * Derived from the pre-rename tree's own foreign-post write sites.
	 *
	 * @return array<string,string> old key => new key
	 */
	private static function foreign_post_meta_keys(): array
	{
		// prefix-rename:ignore-start
		return array(
			'_mhm_shortcode'            => '_mhmrentiva_shortcode',
			'_mhm_auto_created'         => '_mhmrentiva_auto_created',
			'_mhm_booking_id'           => '_mhmrentiva_booking_id',
			'_mhm_booking_payment_type' => '_mhmrentiva_booking_payment_type',
			'_mhm_booking_pending'      => '_mhmrentiva_booking_pending',
			'_mhm_is_remaining_payment' => '_mhmrentiva_is_remaining_payment',
			'_mhm_original_order_id'    => '_mhmrentiva_original_order_id',
			'_mhm_wc_payment_type'      => '_mhmrentiva_wc_payment_type',
		);
		// prefix-rename:ignore-end
	}

	/**
	 * The five addon meta keys, by exact name.
	 *
	 * `'addon_' => 'mhmrentiva_addon_'` is the one rule in the map carrying no
	 * vendor token whatsoever, so `meta_key LIKE 'addon_%'` would capture ANY
	 * plugin's `addon_*` postmeta. It migrates as these five keys, on addon
	 * posts, and as nothing else.
	 *
	 * @return array<string,string> old key => new key
	 */
	private static function addon_meta_keys(): array
	{
		// prefix-rename:ignore-start
		return array(
			'addon_price'       => 'mhmrentiva_addon_price',
			'addon_enabled'     => 'mhmrentiva_addon_enabled',
			'addon_required'    => 'mhmrentiva_addon_required',
			'addon_description' => 'mhmrentiva_addon_description',
			'addon_type'        => 'mhmrentiva_addon_type',
		);
		// prefix-rename:ignore-end
	}

	/**
	 * The user-meta keys this plugin owns under the VENDOR-only prefixes.
	 *
	 * The wp_usermeta table has no post to join against, so post-type scoping is
	 * not available and the scope has to be an exact allowlist. Read out of the
	 * pre-rename tree's own get/update_user_meta() call sites, Lite and add-on
	 * together.
	 *
	 * It deliberately excludes the demo-user and customer-phone keys,
	 * which are in the dev database but in no Rentiva source file -- exactly the
	 * rows a bare vendor-prefix sweep would have taken from whoever owns them.
	 *
	 * The map still owns the TRANSFORMATION: each key goes through
	 * USERMETA_PREFIX_RULES in map order. This method only decides which keys
	 * are ours.
	 *
	 * @return array<string,string> old key => new key
	 */
	private static function owned_user_meta_keys(): array
	{
		// prefix-rename:ignore-start
		$keys = array(
			'_mhm_vendor_commission_rate',
			'_mhm_vendor_payout_freeze',
			'mhm_anonymization_date',
			'mhm_booking_notifications',
			'mhm_dashboard_widget_order',
			'mhm_data_anonymized',
			'mhm_data_consent_date',
			'mhm_data_consent_given',
			'mhm_favorite_vehicles',
			'mhm_gdpr_consent_date',
			'mhm_gdpr_consent_given',
			'mhm_gdpr_consent_withdrawal_date',
			'mhm_gdpr_consent_withdrawn',
			'mhm_marketing_emails',
			'mhm_welcome_email',
		);
		// prefix-rename:ignore-end

		$renamed = array();
		foreach ($keys as $key) {
			$new = self::apply_first_prefix_rule($key, PrefixMigrationMap::USERMETA_PREFIX_RULES);
			if (null !== $new) {
				$renamed[ $key ] = $new;
			}
		}

		return $renamed;
	}

	/**
	 * Apply the first matching rule, honouring map order (longest prefix first).
	 *
	 * @param array<string,string> $rules Ordered prefix rules.
	 */
	private static function apply_first_prefix_rule(string $key, array $rules): ?string
	{
		foreach ($rules as $old_prefix => $new_prefix) {
			if (0 === strpos($key, $old_prefix)) {
				return $new_prefix . substr($key, strlen($old_prefix));
			}
		}

		return null;
	}

	/**
	 * Elementor widget names, in the pages that already store them.
	 *
	 * Elementor persists get_name() as "widgetType" inside each page's
	 * `_elementor_data`, so renaming the three Lite widgets in 6.0.0 turns every
	 * saved instance into a "missing widget" placeholder unless the stored value
	 * moves with the code. This step moves it.
	 *
	 * WHY A STRING REWRITE IS SAFE HERE, when it usually is not: `_elementor_data`
	 * is JSON, verified with JSON_VALID() on the dev row, not PHP-serialized. A
	 * serialized payload carries `s:29:` length prefixes that a substring
	 * replacement desynchronises, silently making the whole blob unreadable --
	 * that is the standard reason to refuse this kind of migration. JSON has no
	 * length prefixes, and both names are plain ASCII needing no escaping, so the
	 * replacement cannot change the document's structure.
	 *
	 * The match is anchored on `"widgetType":"<name>"` rather than the bare name.
	 * A page can legitimately contain the old string as prose -- in a heading, a
	 * text editor widget, a CSS class -- and none of that is ours to rewrite.
	 *
	 * Revisions are included deliberately. They are the same postmeta key on a
	 * different post ID, and restoring a revision that still said the old name
	 * would quietly reintroduce the broken widget long after the migration ran.
	 *
	 * @return int Rows actually changed.
	 */
	private static function migrate_elementor_widget_types_600(): int
	{
		global $wpdb;

		// prefix-rename:ignore-start
		// The OLD names are the whole point: a migration that went looking for
		// the new spelling would match nothing. Without this region the sweep
		// rewrites these keys to new => new and the step becomes a silent no-op.
		$widget_types = array(
			'mhm_rentiva_featured_vehicles' => 'mhmrentiva_featured_vehicles',
			'mhm_rentiva_vehicles_grid'     => 'mhmrentiva_vehicles_grid',
			'mhm_rentiva_vehicles_list'     => 'mhmrentiva_vehicles_list',
		);
		// prefix-rename:ignore-end

		$changed = 0;

		// NOT $old/$new. The prefix-inventory check's option-shape detector is
		// single-file and not
		// scope-aware: this file's rename_options() calls delete_option($old) and
		// add_option($new), so a foreach here over those variable names makes the
		// gate harvest this array's keys and values as option names and report six
		// unmapped options that do not exist. Distinct names, not an exemption --
		// the gate's question stays exactly as strict as it was.
		foreach ($widget_types as $stored_type => $renamed_type) {
			$old_token = '"widgetType":"' . $stored_type . '"';
			$new_token = '"widgetType":"' . $renamed_type . '"';

			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->postmeta} SET meta_value = REPLACE( meta_value, %s, %s )
					 WHERE meta_key = '_elementor_data' AND meta_value LIKE %s",
					$old_token,
					$new_token,
					'%' . $wpdb->esc_like($old_token) . '%'
				)
			);

			if (is_int($updated) && $updated > 0) {
				$changed += $updated;
			}
		}

		if ($changed > 0) {
			// Elementor caches each page's generated CSS in `_elementor_css` and
			// keys the rules off widgetType. Leaving the cache in place serves
			// stale CSS for a widget name that no longer exists; deleting the
			// meta makes Elementor regenerate on next render. This is a cache,
			// so dropping it is safe -- unlike _elementor_data above.
			$wpdb->delete($wpdb->postmeta, array( 'meta_key' => '_elementor_css' ));
		}

		return $changed;
	}

	/**
	 * Run $work while holding LOCK_OPTION; false (and $work not run) when another
	 * request holds it.
	 *
	 * For background lanes that must never overlap each other or the migration
	 * itself -- ElementorPlainTextMigration's batch is driven by both WP-Cron and
	 * admin_init. Not re-entrant: called inside run_migrations() it reports busy.
	 *
	 * @param callable():void $work
	 */
	public static function run_exclusive(callable $work): bool
	{
		if ('' !== self::$held_lock || ! self::acquire_lock()) {
			return false;
		}
		try {
			$work();
		} finally {
			self::release_lock();
		}

		return true;
	}

	/**
	 * Take LOCK_OPTION. INSERT IGNORE is atomic; an expired lock is taken over
	 * with a conditional UPDATE so exactly one racer wins. Same primitives as
	 * the add-on's ProDatabaseMigrator::acquire_lock().
	 */
	private static function acquire_lock(): bool
	{
		global $wpdb;

		$stamp = (string) time();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A mutex: add_option() is not atomic across requests (it reads before it writes); INSERT IGNORE is.
		$taken = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' )",
				self::LOCK_OPTION,
				$stamp
			)
		);
		wp_cache_delete(self::LOCK_OPTION, 'options');
		wp_cache_delete('notoptions', 'options');
		wp_cache_delete('alloptions', 'options');

		if ($taken) {
			self::$held_lock = $stamp;
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reading the mutex row itself; a cached value is exactly what must not be trusted here.
		$held = $wpdb->get_var(
			$wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION)
		);
		if (null === $held || (int) $held > ( time() - self::LOCK_TIMEOUT )) {
			return false;
		}

		// A fresh stamp, not the one from the INSERT attempt: however long this
		// request stalled in between, the lock it takes over must start its
		// LOCK_TIMEOUT now. Same fix as the add-on's a008905.
		$stamp = (string) time();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional takeover of an expired mutex; the loser's UPDATE matches no row.
		$stolen = (bool) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
				$stamp,
				self::LOCK_OPTION,
				(string) $held
			)
		);
		if ($stolen) {
			self::$held_lock = $stamp;
		}

		return $stolen;
	}

	/** Give back only the lock this request took (see $held_lock). */
	private static function release_lock(): void
	{
		global $wpdb;

		if ('' === self::$held_lock) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional release of the mutex row; a taken-over lock carries another value and is left alone.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
				self::LOCK_OPTION,
				self::$held_lock
			)
		);
		self::$held_lock = '';
		wp_cache_delete(self::LOCK_OPTION, 'options');
		wp_cache_delete('notoptions', 'options');
		wp_cache_delete('alloptions', 'options');
	}
}
