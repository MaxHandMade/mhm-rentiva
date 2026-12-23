<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Unit\Core\Utilities;

use MHMRentiva\Admin\Core\Utilities\DatabaseCleaner;
use WP_UnitTestCase;

/**
 * DatabaseCleaner's meta-key list is a PROTECTION list, not a deletion list.
 *
 * find_invalid_meta_keys() runs
 *
 *     WHERE meta_key LIKE '_mhm%' AND meta_key NOT LIKE '_mhmcs_%'
 *     AND meta_key NOT IN (<the list>)
 *
 * over the whole postmeta table -- it is scoped to no post type at all -- and
 * cleanup_invalid_meta_keys(false) then DELETEs every row whose key came back.
 * So a key the plugin family actually uses but that is absent from the list is
 * not a cosmetic gap: an admin who clicks "clean invalid meta" destroys live
 * data. Omission costs data; over-inclusion costs nothing but an unswept row.
 * The list is therefore maintained as a superset of every meta-key literal in
 * either plugin's source, and test_no_meta_key_literal_in_the_source_is_missing
 * re-derives that superset from the source tree on every run so it cannot drift.
 *
 * The `NOT LIKE '_mhmcs_%'` half is a separate mechanism: it excludes Currency
 * Switcher's whole namespace (a sibling product, not part of this plugin
 * family) by prefix, via DatabaseCleaner::protected_meta_prefixes() --
 * is_prefix_protected() below applies the same rule when judging the two
 * drift gates, so a '_mhmcs_*' literal in either plugin's source counts as
 * protected without needing an entry in the allowlist or in
 * PRO_ONLY_META_KEYS.
 *
 * The Pro add-on is a sibling checkout, not a dependency: CI clones this repo
 * alone, so the scan cannot see Pro there. PRO_ONLY_META_KEYS freezes what Pro
 * contributes so CI still guards it, and test_the_frozen_pro_inventory_matches
 * re-checks that freeze against Pro's real source wherever Pro is present.
 *
 * @covers \MHMRentiva\Admin\Core\Utilities\DatabaseCleaner::valid_meta_keys
 * @covers \MHMRentiva\Admin\Core\Utilities\DatabaseCleaner::find_invalid_meta_keys
 * @covers \MHMRentiva\Admin\Core\Utilities\DatabaseCleaner::cleanup_invalid_meta_keys
 */
final class DatabaseCleanerAllowlistTest extends WP_UnitTestCase
{
	/**
	 * String literals that match the scan pattern but are not meta keys.
	 *
	 * Each entry names the plugin it lives in, because staleness can only be
	 * asserted for a plugin that was actually scanned -- Pro is absent in CI.
	 * Every entry is a positive identification, not a "did not fit" bucket.
	 *
	 * Formerly nine entries. Five were excused only because the scanner used
	 * to read PrefixMigrationMap.php's own prefix-rule DATA and docblock PROSE
	 * as if either were usage -- "PrefixMigrationMap target prefix, not
	 * written by any code yet" / "PrefixMigrationMap docblock: ...". Once that
	 * file joined the file-level exclusions below (the same "a file that IS
	 * the inventory must not BE the evidence" rule as DatabaseCleaner.php and
	 * bin/prefix-rename.php) and comments stopped being scanned at all, those
	 * five literals stopped appearing anywhere in the source this test can
	 * see -- confirmed by grepping every remaining, non-comment call site
	 * before removal, not assumed. A dropped exception with nothing left to
	 * except is correct, not a gap: test_the_non_meta_exception_list_has_no_stale_entries()
	 * would fail on any of the five today.
	 *
	 * @var array<string, array{plugin: string, why: string}>
	 */
	private const NON_META_LITERALS = array(
		'_mhm'                 => array(
			'plugin' => 'lite',
			'why'    => 'LIKE prefix, not a meta key: Locker::withLock()/withBookingLock() lock every row of this plugin in BOTH spellings, because a new-prefix-only pattern locks nothing on an un-migrated site',
		),
		'_mhmrentiva_'         => array(
			'plugin' => 'lite',
			'why'    => 'LIKE prefix and concatenation base, not a meta key by itself: Util::has_overlap_locked() locks every postmeta row on the vehicle post via meta_key LIKE \'_mhmrentiva_%\' (FOR UPDATE); VehicleMeta/VehicleFeatureHelper/VehicleSettings/Plugin.php build the real keys as \'_mhmrentiva_\' . $key',
		),
		'_mhmrentiva_contact_' => array(
			'plugin' => 'lite',
			'why'    => 'concatenation base, not a meta key by itself: ContactMessagesRestController::row()/detail() build the real keys (already-allowlisted _mhmrentiva_contact_name/_email/_type/_status/etc.) as \'_mhmrentiva_contact_\' . $k',
		),
		'_mhmrentiva_deposit'  => array(
			'plugin' => 'lite',
			'why'    => 'a real, already-protected meta key (MetaKeys::VEHICLE_DEPOSIT, guarded directly in DatabaseCleaner\'s own list); excused here too so this drift gate does not hinge on which of two independent sightings scan_roots() happens to record first',
		),
		// Renamed by the 6.0.0 sweep, NOT dropped. The new spelling still begins
		// with '_mhm', so it is still scanned and would be reported as an
		// unprotected meta key -- deleting the exception would trade a stale entry
		// for a false finding. It remains what it always was: a nonce FIELD name,
		// never a meta key.
		'_mhmrentiva_vr_nonce' => array(
			'plugin' => 'pro',
			'why'    => 'nonce field name (VendorReportsAdminPage::check_admin_referer)',
		),
	);

	/**
	 * Meta keys that exist ONLY in the Pro add-on's source.
	 *
	 * CI clones this repository on its own, so the scanner never sees Pro there
	 * and would happily stay green while protecting none of the commission,
	 * payout and statement keys that made this a data-loss defect in the first
	 * place. Freezing them here gives CI something real to check.
	 *
	 * This list cannot rot unnoticed: wherever Pro IS checked out beside Lite,
	 * test_the_frozen_pro_inventory_matches_pros_real_source asserts it equals
	 * the live scan exactly, in both directions.
	 *
	 * @var list<string>
	 */
	private const PRO_ONLY_META_KEYS = array(
		'_mhm_attachments',
		// Pro's listing fee marks a completed order line as applied so the
		// completion hook is idempotent. Born after the 6.0.0 rename,
		// so it has no legacy '_mhm_' spelling to list beside it.
		'_mhmrentiva_listing_applied_at',
		// Pro's commission bridge marks an order whose commission is held while
		// no commission policy is active, until a saved rate replays it.
		'_mhmrentiva_commission_held',
		'_mhmrentiva_commission_pending_policy',
		'_mhmrentiva_iban_change_status',
		'_mhmrentiva_pending_iban',
		// Pro marks the payout request opened for what was left when a vendor
		// account was cancelled.
		'_mhmrentiva_payout_closing',
		// Pro's messages thread model (DB 1.0.8) writes these on its
		// mhmrentiva_message posts. legacy_status is a transient migration
		// snapshot, swept at the end of the 1.0.8 migration, but it is on disk
		// while a migration runs.
		'_mhmrentiva_last_activity',
		'_mhmrentiva_last_actor',
		'_mhmrentiva_legacy_status',
		'_mhmrentiva_legacy_thread_uuid',
		'_mhmrentiva_message_count',
		// Pro's conversations between a customer and a vendor.
		'_mhmrentiva_customer_gone',
		'_mhmrentiva_message_kind',
		'_mhmrentiva_message_original',
		'_mhmrentiva_message_original_subject',
		'_mhmrentiva_message_vehicle_id',
		'_mhmrentiva_message_vendor_id',
		'_mhmrentiva_notified_customer_at',
		'_mhmrentiva_notified_vendor_at',
		'_mhmrentiva_report_at',
		'_mhmrentiva_report_customer',
		'_mhmrentiva_report_state',
		'_mhmrentiva_report_vendor',
		'_mhmrentiva_vendor_read_at',
		'_mhmrentiva_vendor_scrub',
		'_mhmrentiva_waiting_notified',
		'_mhmrentiva_waiting_since',
		// Pro's transfer flight-delay handling: flight number, the waiting terms
		// frozen on the booking, the revised landing with its audit trail, and the
		// overlap markers.
		'_mhmrentiva_flight_number',
		'_mhmrentiva_free_wait_min',
		'_mhmrentiva_wait_fee',
		'_mhmrentiva_wait_fee_currency',
		'_mhmrentiva_planned_pickup_ts',
		'_mhmrentiva_planned_dropoff_ts',
		'_mhmrentiva_revised_landing_ts',
		'_mhmrentiva_revision_note',
		'_mhmrentiva_revision_by',
		'_mhmrentiva_revision_at',
		'_mhmrentiva_overlap_notified',
		'_mhmrentiva_overlap_started',
		// Pro's vehicle change approval: one round per assignment, its state, the
		// previous and original vehicle, who and when, the answer key digest and the
		// reminder markers.
		'_mhmrentiva_swap_round',
		'_mhmrentiva_swap_state',
		'_mhmrentiva_swap_old_vehicle',
		'_mhmrentiva_swap_class',
		'_mhmrentiva_swap_by',
		'_mhmrentiva_swap_at',
		'_mhmrentiva_swap_answered_at',
		'_mhmrentiva_swap_key',
		'_mhmrentiva_swap_mail_failed',
		'_mhmrentiva_swap_from',
		'_mhmrentiva_swap_original_vehicle',
		'_mhmrentiva_swap_called',
		// Slice 3 Task 12 bound Lite's last active reader of this key
		// (EmailTemplates, RefundNotifications, BookingColumns) to PaymentState.
		// Pro's BackgroundProcessor.php and Export.php still read it directly, so
		// it graduated from shared to Pro-only the moment Lite's reference
		// disappeared; DatabaseCleaner.php's own protection-list entry does not
		// count (excluded from the scan -- see scan_roots()).
		'_mhmrentiva_payment_amount',
		// T4 removed Lite's paid vehicle/vendor behaviour, not ownership of the
		// historical rows. These remain Pro-written data that Lite's unscoped
		// invalid-meta cleanup must continue protecting.
		'_mhmrentiva_vehicle_pause_count_month',
		// '_mhmrentiva_vehicle_service_type' left this list when Lite gained its
		// own reader (MetaKeys::VEHICLE_SERVICE_TYPE, the rental/transfer gate):
		// it is shared now, and the Lite scan itself keeps it protected.
		'_mhmrentiva_user_agent', // moved home: WP.org T8 Görev 10b deleted Lite's only scanned occurrence (Handler.php's create_booking_atomic()); Pro's Message.php:127 still writes it
		'_mhmrentiva_vendor_account_holder',
		'_mhmrentiva_vendor_approved_at',
		'_mhmrentiva_vendor_bio',
		'_mhmrentiva_vendor_commission_rate',
		'_mhmrentiva_vendor_iban',
		'_mhmrentiva_vendor_iban_unreadable',
		'_mhmrentiva_vendor_phone',
		'_mhmrentiva_vendor_service_areas',
		'_mhmrentiva_vendor_status',
		'_mhmrentiva_vendor_tax_number',
		'_mhmrentiva_vendor_tax_office',
		'_mhmrentiva_vendor_warnings',
		// Pro's ban of a vendor account: the account's ban record and the mark
		// on the listings the cancellation took down.
		'_mhmrentiva_vendor_ban_id',
		'_mhmrentiva_vehicle_unpublished_by_vendor_revoke',
		// Pro's period prices of a vehicle.
		'_mhmrentiva_period_overrides',
		// Pro's child seat add-on: comes pre-ticked on a transfer with
		// children, and its own note for the customer.
		'_mhmrentiva_addon_child_seat',
		'_mhmrentiva_addon_child_seat_note',
		'_mhm_bypass_reason',
		'_mhm_cooling_policy_version',
		'_mhm_ip_address',
		'_mhm_listing_action',
		'_mhm_listing_vehicle_id',
		'_mhm_lock_status',
		'_mhm_log_message',
		'_mhm_message_type',
		'_mhm_payout_amount',
		'_mhm_payout_external_ref',
		'_mhm_payout_maker_id',
		'_mhm_payout_rejection_reason',
		'_mhm_payout_status',
		'_mhm_read_at',
		'_mhm_release_after',
		'_mhm_rentiva_price_per_month',
		'_mhm_rentiva_price_per_week',
		'_mhm_rentiva_transfer_locations',
		'_mhm_rentiva_transfer_route_prices',
		'_mhm_rentiva_transfer_routes',
		'_mhm_rentiva_vehicle_insurance_doc',
		'_mhm_rentiva_vehicle_registration_doc',
		'_mhm_statement_carried_balance',
		'_mhm_statement_commission_total',
		'_mhm_statement_currency',
		'_mhm_statement_emailed_at',
		'_mhm_statement_generated_at',
		'_mhm_statement_gross',
		'_mhm_statement_last_entry_id',
		'_mhm_statement_lines',
		'_mhm_statement_net_activity',
		'_mhm_statement_number',
		'_mhm_statement_paid',
		'_mhm_statement_penalties',
		'_mhm_statement_period_end',
		'_mhm_statement_period_start',
		'_mhm_statement_vendor_snapshot',
		'_mhm_transfer_max_luggage_score',
		'_mhm_transfer_max_pax',
		'_mhm_transfer_price_multiplier',
		'_mhm_vehicle_expiry_warning_first_sent',
		'_mhm_vehicle_expiry_warning_second_sent',
		'_mhm_vehicle_max_small_luggage',
		'_mhm_vehicle_penalty_blocked_dates',
		'_mhm_vehicle_suspended_by_vendor_ban',
		'_mhm_vendor_payout_freeze',
		'_mhm_workflow_state',
	);

	/** Source subdirectories expected to exist and be scanned, per plugin. */
	private const SCANNED_SUBDIRS = array( 'src', 'templates', 'assets', 'bin' );

	/**
	 * A literal starting with any of DatabaseCleaner::protected_meta_prefixes()
	 * belongs to a sibling product's namespace (Currency Switcher's
	 * '_mhmcs_'), not to this plugin family. The cleanup excludes that whole
	 * namespace by prefix rather than by listing each of its keys, so the two
	 * drift gates below must recognise it the same way: neither "missing from
	 * the allowlist" (it is protected by prefix, not by membership) nor
	 * "Pro-only inventory drift" (it is not Pro's key at all, and folding it
	 * into PRO_ONLY_META_KEYS would freeze a different plugin's namespace
	 * inside the wrong list).
	 */
	private function is_prefix_protected( string $literal ): bool
	{
		foreach ( DatabaseCleaner::protected_meta_prefixes() as $protected_prefix ) {
			if ( str_starts_with( $literal, $protected_prefix ) ) {
				return true;
			}
		}

		return false;
	}

	/** @var list<int> */
	private array $seeded_posts = array();

	/** @var list<string> */
	private array $seeded_options = array();

	public function tearDown(): void
	{
		global $wpdb;

		foreach ( $this->seeded_posts as $post_id ) {
			wp_delete_post( $post_id, true );
		}
		$this->seeded_posts = array();

		// In production cleanup_invalid_meta_keys() issues a real CREATE TABLE,
		// which implicitly commits and would strand everything written before it.
		// Under WP_UnitTestCase that does not happen: the suite filters `query`
		// and rewrites CREATE TABLE into CREATE TEMPORARY TABLE
		// (wordpress-tests-lib/includes/abstract-testcase.php:498), so the
		// isolation transaction survives and the rollback still covers these
		// writes -- measured, not assumed. Both cleanups below are therefore
		// belt-and-braces: cheap, explicit, and the difference between "isolated"
		// and "isolated by an accident of the harness we do not control".
		foreach ( $this->seeded_options as $option_name ) {
			delete_option( $option_name );
		}
		$this->seeded_options = array();

		// 'mhmrentiva_postmeta_backup_invalid_', matching what
		// cleanup_invalid_meta_keys() actually names the table -- an earlier
		// version of this pattern searched for 'mhm_postmeta_backup_invalid_'
		// (one underscore after 'mhm', not the real spelling), which SHOW
		// TABLES LIKE never matched, so this sweep had swept nothing since it
		// was written. Harmless only because the table is a CREATE TEMPORARY
		// TABLE under WP_UnitTestCase (connection-scoped, not committed), so
		// it never actually leaked into the persistent schema.
		$leftovers = $wpdb->get_col(
			$wpdb->prepare(
				'SHOW TABLES LIKE %s',
				$wpdb->esc_like( $wpdb->prefix . 'mhmrentiva_postmeta_backup_invalid_' ) . '%'
			)
		);
		foreach ( $leftovers as $table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
		}

		parent::tearDown();
	}

	private function seed_post_with_meta( array $meta ): int
	{
		$post_id              = self::factory()->post->create( array( 'post_type' => 'post' ) );
		$this->seeded_posts[] = $post_id;

		foreach ( $meta as $key => $value ) {
			update_post_meta( $post_id, $key, $value );
		}

		return $post_id;
	}

	private function seed_option( string $option_name, array $value ): void
	{
		$this->seeded_options[] = $option_name;
		update_option( $option_name, $value );
	}

	/**
	 * The keys the audit named: read by the Pro commission bridge and by
	 * the remaining-payment flow, absent from the list, therefore deleted.
	 */
	public function test_every_meta_key_read_by_code_is_in_the_allowlist(): void
	{
		$read_keys = array(
			'_mhm_booking_id',
			'_mhm_is_remaining_payment',
			'_mhm_original_order_id',
			'_mhm_remaining_order_id',
			'_mhm_auto_cancelled',
			'_mhm_auto_cancelled_reason',
		);

		$valid = DatabaseCleaner::valid_meta_keys();

		foreach ( $read_keys as $key ) {
			$this->assertContains(
				$key,
				$valid,
				"$key is read by shipped code but is not in the cleanup protection list -- cleanup deletes it"
			);
		}
	}

	/**
	 * The proof that matters: run the real destructive path against a real
	 * database and show the at-risk rows survive.
	 *
	 * The bogus key is the negative control. Without it this test would pass
	 * just as well against a cleanup that deletes nothing at all.
	 */
	public function test_the_real_cleanup_spares_protected_meta_and_still_removes_unknown_meta(): void
	{
		$post_id = $this->seed_post_with_meta(
			array(
				'_mhm_booking_id'                    => '4242',
				'_mhm_is_remaining_payment'          => 'yes',
				'_mhm_original_order_id'             => '99',
				'_mhm_remaining_order_id'            => '100',
				'_mhm_auto_cancelled'                => '1',
				'_mhm_vendor_commission_rate'        => '15',
				'_mhm_not_a_real_rentiva_key_at_all' => 'garbage',
			)
		);

		$result = DatabaseCleaner::cleanup_invalid_meta_keys( false );

		$this->assertArrayNotHasKey( 'aborted', $result, 'the cleanup should have run, not refused' );

		$this->assertSame( '4242', get_post_meta( $post_id, '_mhm_booking_id', true ) );
		$this->assertSame( 'yes', get_post_meta( $post_id, '_mhm_is_remaining_payment', true ) );
		$this->assertSame( '99', get_post_meta( $post_id, '_mhm_original_order_id', true ) );
		$this->assertSame( '100', get_post_meta( $post_id, '_mhm_remaining_order_id', true ) );
		$this->assertSame( '1', get_post_meta( $post_id, '_mhm_auto_cancelled', true ) );
		$this->assertSame( '15', get_post_meta( $post_id, '_mhm_vendor_commission_rate', true ) );

		$this->assertSame(
			'',
			get_post_meta( $post_id, '_mhm_not_a_real_rentiva_key_at_all', true ),
			'negative control: a key no code writes must still be cleaned, otherwise this test proves nothing'
		);
		$this->assertContains( '_mhm_not_a_real_rentiva_key_at_all', $result['keys_removed'] );
	}

	/**
	 * Currency Switcher (sibling product, not part of this plugin family)
	 * writes '_mhmcs_fixed_prices' on the product post as its per-product
	 * fixed-price override. It begins with '_mhm' like this plugin's own
	 * keys, so without the prefix exclusion the unscoped invalid-meta cleanup
	 * would delete another plugin's product data.
	 */
	public function test_a_currency_switcher_product_price_survives_the_invalid_meta_cleanup(): void
	{
		$post_id = $this->seed_post_with_meta( array( '_mhmcs_fixed_prices' => 'a:0:{}' ) );

		$result = DatabaseCleaner::cleanup_invalid_meta_keys( false );

		$this->assertArrayNotHasKey( 'aborted', $result, 'the cleanup should have run, not refused' );
		$this->assertSame( 'a:0:{}', get_post_meta( $post_id, '_mhmcs_fixed_prices', true ) );
		$this->assertNotContains( '_mhmcs_fixed_prices', $result['keys_removed'] );
	}

	/**
	 * Currency Switcher also writes its currency/rate snapshot onto the order
	 * (postmeta when HPOS is off). All three keys begin with '_mhm' and are
	 * reached by the same unscoped LIKE, so all three must survive together.
	 */
	public function test_the_currency_switcher_order_rate_meta_survives_the_invalid_meta_cleanup(): void
	{
		$post_id = $this->seed_post_with_meta(
			array(
				'_mhmcs_currency_code' => 'EUR',
				'_mhmcs_exchange_rate' => '1.0842',
				'_mhmcs_base_currency' => 'TRY',
			)
		);

		$result = DatabaseCleaner::cleanup_invalid_meta_keys( false );

		$this->assertArrayNotHasKey( 'aborted', $result, 'the cleanup should have run, not refused' );
		$this->assertSame( 'EUR', get_post_meta( $post_id, '_mhmcs_currency_code', true ) );
		$this->assertSame( '1.0842', get_post_meta( $post_id, '_mhmcs_exchange_rate', true ) );
		$this->assertSame( 'TRY', get_post_meta( $post_id, '_mhmcs_base_currency', true ) );
		$this->assertNotContains( '_mhmcs_currency_code', $result['keys_removed'] );
		$this->assertNotContains( '_mhmcs_exchange_rate', $result['keys_removed'] );
		$this->assertNotContains( '_mhmcs_base_currency', $result['keys_removed'] );
	}

	/**
	 * LIKE-escape negative control. '_' is MySQL's single-character wildcard,
	 * so an unescaped '_mhmcs_%' exclusion would also spare '_mhmcsX_fake' --
	 * anything with one extra character standing in for the escaped
	 * underscore. That key is not Currency Switcher's namespace and carries
	 * no cover in get_valid_meta_keys() either, so it must still be deleted;
	 * without this control, a broken (unescaped) exclusion would pass the two
	 * tests above just as well.
	 */
	public function test_a_key_that_only_resembles_the_prefix_is_still_cleaned(): void
	{
		$post_id = $this->seed_post_with_meta( array( '_mhmcsX_fake' => 'garbage' ) );

		$result = DatabaseCleaner::cleanup_invalid_meta_keys( false );

		$this->assertArrayNotHasKey( 'aborted', $result, 'the cleanup should have run, not refused' );
		$this->assertSame( '', get_post_meta( $post_id, '_mhmcsX_fake', true ) );
		$this->assertContains( '_mhmcsX_fake', $result['keys_removed'] );
	}

	/**
	 * Regression control for the backup-table name collision fixed alongside
	 * this task: two cleanup_invalid_meta_keys(false) calls issued back to
	 * back -- exactly what the three tests above already do in this class --
	 * used to build the IDENTICAL backup table name (a gmdate('Ymd_His')
	 * timestamp is only one-second resolution), so the second call's CREATE
	 * TABLE failed and WordPress echoed a raw
	 * `<div id="error">...wpdberror...` block into test output. `$wpdb->last_error`
	 * cannot detect this: wpdb clears it at the start of every new query, and
	 * the cleanup's own later queries (the INSERT, the DELETE) succeed and
	 * overwrite it before the function returns -- see
	 * UpcomingOperationsLocationBranchParityTest's docblock for the same
	 * observation about this class of bug. Output capture is what actually
	 * saw the error originally, so it is what has to catch its return.
	 */
	public function test_two_cleanups_in_the_same_second_do_not_collide_on_the_backup_table(): void
	{
		$first_post  = $this->seed_post_with_meta( array( '_mhm_not_a_real_rentiva_key_at_all' => 'garbage' ) );
		$second_post = $this->seed_post_with_meta( array( '_mhm_also_not_a_real_rentiva_key' => 'garbage' ) );

		ob_start();
		$first = DatabaseCleaner::cleanup_invalid_meta_keys( false );
		$first_output = ob_get_clean();

		ob_start();
		$second = DatabaseCleaner::cleanup_invalid_meta_keys( false );
		$second_output = ob_get_clean();

		$this->assertArrayNotHasKey( 'aborted', $first, 'the first cleanup should have run, not refused' );
		$this->assertArrayNotHasKey( 'aborted', $second, 'the second cleanup should have run, not refused' );

		$this->assertStringNotContainsString(
			'wpdberror',
			$first_output,
			"the first cleanup's own backup-table CREATE reported a database error"
		);
		$this->assertStringNotContainsString(
			'wpdberror',
			$second_output,
			'two cleanups issued back-to-back collided on the same backup table name -- the timestamp-only name is not unique within one second'
		);

		$this->assertSame( '', get_post_meta( $first_post, '_mhm_not_a_real_rentiva_key_at_all', true ) );
		$this->assertSame( '', get_post_meta( $second_post, '_mhm_also_not_a_real_rentiva_key', true ) );
	}

	/**
	 * Round-2 fix. Fixing the same-second collision above by simply
	 * appending a fixed-length tail (round 1) narrowed the margin between
	 * "longest $wpdb->prefix this still works for" and MySQL's 64-character
	 * identifier limit from 14 characters down to 8 -- a hardened/randomised
	 * custom prefix longer than 8 characters (a common security practice,
	 * and previously safe up to 14) would make CREATE TABLE %i fail with
	 * "Identifier name is too long", which the caller did not check for at
	 * all. invalid_meta_backup_table_name() is the pure, stateless builder
	 * extracted to fix that: these tests exercise it directly, against
	 * arbitrary prefixes, without needing a live $wpdb->prefix override
	 * (which WP_UnitTestCase cannot safely do mid-test -- every core query in
	 * the same test uses the same $wpdb->prefix).
	 *
	 * For the default `'wp_'`-shaped prefix (and this suite's own
	 * `'wptests_'`, 8 characters), the full form -- timestamp AND unique tail
	 * -- must still be present: this is the common case and round 1's
	 * behaviour must not regress for it.
	 */
	public function test_the_backup_table_name_keeps_the_full_form_for_a_normal_length_prefix(): void
	{
		$name = DatabaseCleaner::invalid_meta_backup_table_name( 'wptests_', '20260914_120000', 'ab12d' );

		$this->assertLessThanOrEqual( 64, strlen( $name ) );
		$this->assertStringStartsWith( 'wptests_mhmrentiva_postmeta_backup_invalid_', $name );
		$this->assertMatchesRegularExpression( '/\d{8}_\d{6}/', $name, 'the date-extraction regex list_backups() uses must still find the timestamp' );
		$this->assertStringEndsWith( '_ab12d', $name, 'the full unique tail must survive for a normal-length prefix' );
	}

	/**
	 * A 20-character prefix is well past the 8-character margin round 1 left
	 * (and well within what a hardened/randomised prefix realistically
	 * reaches). At this length there is no room left for the human-readable
	 * timestamp at all -- list_backups()'s displayed date becomes "unknown"
	 * for this table, which is a cosmetic trade-off documented on
	 * invalid_meta_backup_table_name() -- but every reader that decides
	 * ROUTING or TYPING must still recognise the name, checked here against
	 * the exact pattern each one actually uses:
	 *  - list_backups()'s `SHOW TABLES LIKE '{prefix}mhmrentiva_%_backup%'`
	 *    (reproduced here as the string checks that pattern compiles to,
	 *    since SHOW TABLES needs a live table to query against);
	 *  - list_backups()'s and restore_backup()'s
	 *    `strpos($name, 'postmeta_backup_invalid') !== false` typing/routing
	 *    check.
	 */
	public function test_the_backup_table_name_stays_within_the_mysql_limit_and_stays_recognisable_for_a_20_character_prefix(): void
	{
		$prefix = str_repeat( 'p', 20 );
		$name   = DatabaseCleaner::invalid_meta_backup_table_name( $prefix, '20260914_120000', 'ab12d' );

		$this->assertNotSame( '', $name, 'a 20-character prefix must still get a real backup table name' );
		$this->assertLessThanOrEqual( 64, strlen( $name ), "MySQL's identifier limit" );

		// list_backups()'s SHOW TABLES LIKE '{prefix}mhmrentiva_%_backup%'.
		$this->assertStringStartsWith( $prefix . 'mhmrentiva_', $name );
		$this->assertStringContainsString( '_backup', substr( $name, strlen( $prefix . 'mhmrentiva_' ) ) );

		// list_backups()'s and restore_backup()'s typing/routing check.
		$this->assertStringContainsString( 'postmeta_backup_invalid', $name );
	}

	/**
	 * The documented ceiling: $table_prefix .
	 * DatabaseCleaner::INVALID_META_BACKUP_TABLE_LITERAL (the mandatory,
	 * never-shortened part) exactly fills 64 characters at
	 * max_supported_backup_table_prefix_length(), with zero room left for a
	 * timestamp or tail -- still a real, recognisable name, just with no
	 * uniqueness protection at this one exact boundary. One character longer
	 * and no recognisable name can be built at all: the builder returns ''
	 * so cleanup_invalid_meta_keys() can fail closed instead of handing
	 * CREATE TABLE a name MySQL is guaranteed to reject.
	 */
	public function test_the_backup_table_name_still_fits_at_the_maximum_supported_prefix_length(): void
	{
		$max = DatabaseCleaner::max_supported_backup_table_prefix_length();

		$at_max = DatabaseCleaner::invalid_meta_backup_table_name( str_repeat( 'p', $max ), '20260914_120000', 'ab12d' );
		$this->assertNotSame( '', $at_max, 'the documented maximum prefix length must still produce a name' );
		$this->assertLessThanOrEqual( 64, strlen( $at_max ) );
		$this->assertStringContainsString( 'postmeta_backup_invalid', $at_max );

		$over_max = DatabaseCleaner::invalid_meta_backup_table_name( str_repeat( 'p', $max + 1 ), '20260914_120000', 'ab12d' );
		$this->assertSame( '', $over_max, 'one character past the documented maximum, no recognisable name can be built' );
	}

	/**
	 * A hardened prefix of 9 to 14 characters (`wp_a1b2c3_` is 10) leaves room
	 * for the timestamp AND a shorter unique tail. The first version of this
	 * builder dropped the timestamp whenever the FULL five-character tail did
	 * not fit after it -- so for exactly these prefixes list_backups() showed
	 * the date as "unknown" and sorted the backup above every dated one, where
	 * 6.1.4 had shown the date. Keep the date while any tail fits.
	 *
	 * @dataProvider hardened_prefix_lengths
	 */
	public function test_a_hardened_prefix_keeps_the_timestamp_and_a_unique_tail( int $length ): void
	{
		$prefix = str_repeat( 'p', $length );
		$name   = DatabaseCleaner::invalid_meta_backup_table_name( $prefix, '20260914_120000', 'ab12d' );

		$this->assertLessThanOrEqual( 64, strlen( $name ), "MySQL's identifier limit" );
		$this->assertStringContainsString( '20260914_120000', $name, 'list_backups() must still find the date' );

		// 64 - 35 (literal) - length = room after the literal. The date is 15;
		// "_" plus at least one tail character needs 17. So 9-12 keep a tail,
		// 13-14 keep the date alone -- the name 6.1.4 used for them -- and a
		// same-second collision there refuses (no backup, no delete) rather than
		// hiding the date.
		if ( 64 - 35 - $length >= 17 ) {
			$this->assertMatchesRegularExpression( '/20260914_120000_[0-9a-f]+$/', $name, 'a unique tail must still follow the date' );
		} else {
			$this->assertStringEndsWith( '20260914_120000', $name );
		}
	}

	/** @return array<string, array{0: int}> */
	public function hardened_prefix_lengths(): array
	{
		$cases = array();
		for ( $length = 9; $length <= 14; $length++ ) {
			$cases[ $length . ' characters' ] = array( $length );
		}
		return $cases;
	}

	/**
	 * When the tail has to be shortened, it keeps the FINE end of the unique
	 * value. The caller passes the last five hex characters of uniqid() --
	 * microseconds -- whose leading character changes only every ~65 ms; two
	 * cleanups in the same second must differ in what survives.
	 */
	public function test_a_shortened_tail_keeps_the_fine_end_of_the_unique_value(): void
	{
		$prefix = str_repeat( 'p', 12 );
		$first  = DatabaseCleaner::invalid_meta_backup_table_name( $prefix, '20260914_120000', 'aaaa1' );
		$second = DatabaseCleaner::invalid_meta_backup_table_name( $prefix, '20260914_120000', 'aaaa2' );

		$this->assertNotSame( $first, $second );
	}

	/**
	 * Uniqueness is the entire point of this mechanism (it is what fixes the
	 * same-second collision above), so two calls that differ only in their
	 * unique tail must never collapse onto the same table name.
	 */
	public function test_two_different_unique_tails_produce_different_backup_table_names(): void
	{
		$first  = DatabaseCleaner::invalid_meta_backup_table_name( 'wptests_', '20260914_120000', 'aaaaa' );
		$second = DatabaseCleaner::invalid_meta_backup_table_name( 'wptests_', '20260914_120000', 'bbbbb' );

		$this->assertNotSame( $first, $second );
	}

	/**
	 * Drift gate. Re-derives the inventory from the source tree, so a new meta
	 * key added anywhere in either plugin fails here until it is protected.
	 * MetaKeys' constants are literals inside src/, so this subsumes a
	 * MetaKeys-only check.
	 */
	public function test_no_meta_key_literal_in_the_source_is_missing_from_the_allowlist(): void
	{
		$found = $this->scan_source_for_meta_key_literals();

		$valid   = DatabaseCleaner::valid_meta_keys();
		$missing = array();

		foreach ( $found as $literal => $where ) {
			if ( isset( self::NON_META_LITERALS[ $literal ] ) ) {
				continue;
			}
			if ( $this->is_prefix_protected( $literal ) ) {
				continue;
			}
			if ( ! in_array( $literal, $valid, true ) ) {
				$missing[] = "$literal ({$where})";
			}
		}

		$this->assertSame(
			array(),
			$missing,
			"These meta-key literals exist in the source but are not protected from the invalid-meta cleanup:\n"
			. implode( "\n", $missing )
		);
	}

	/**
	 * The drift gate is only worth its green if it really read the source.
	 *
	 * A total-literals threshold cannot show that: DatabaseCleaner.php's own
	 * list would clear any threshold single-handedly, which is exactly why the
	 * scanner skips that file. So assert coverage positively, directory by
	 * directory, and require the ones that must yield literals to have done so.
	 */
	public function test_the_drift_gate_actually_scanned_every_expected_source_root(): void
	{
		$scanned = $this->roots_scanned();

		foreach ( self::SCANNED_SUBDIRS as $subdir ) {
			$this->assertArrayHasKey(
				"lite/$subdir",
				$scanned,
				"the drift gate did not scan this plugin's $subdir/ -- it is not watching what it claims to"
			);
		}

		$this->assertGreaterThan(
			0,
			$scanned['lite/src'],
			'lite/src was scanned but yielded no meta-key literals, which cannot be true'
		);
		$this->assertGreaterThan(
			0,
			$scanned['lite/templates'],
			'lite/templates was scanned but yielded no meta-key literals, which cannot be true'
		);

		if ( ! $this->pro_is_present() ) {
			// Nothing more to assert here: Pro's contribution is covered by the
			// frozen PRO_ONLY_META_KEYS list, which is checked unconditionally.
			return;
		}

		$this->assertArrayHasKey( 'pro/src', $scanned, 'Pro is checked out but its src/ was not scanned' );
		$this->assertGreaterThan( 0, $scanned['pro/src'] );
	}

	/**
	 * Pro's keys must be protected even where Pro cannot be seen -- i.e. in CI.
	 */
	public function test_the_frozen_pro_only_keys_are_protected(): void
	{
		$valid = DatabaseCleaner::valid_meta_keys();

		foreach ( self::PRO_ONLY_META_KEYS as $key ) {
			$this->assertContains(
				$key,
				$valid,
				"$key is written by the Pro add-on but is not protected -- the Lite cleanup deletes Pro's rows"
			);
		}
	}

	/**
	 * ...and the freeze must not drift away from Pro's real source, wherever
	 * Pro can actually be read.
	 */
	public function test_the_frozen_pro_inventory_matches_pros_real_source(): void
	{
		if ( ! $this->pro_is_present() ) {
			$this->markTestSkipped( 'the Pro add-on is not checked out beside this plugin' );
		}

		// Lite and Pro are renamed in separate commits (Görev 12 then Görev 14),
		// so for the whole window between them Lite spells a key
		// '_mhmrentiva_payout_status' while Pro still spells the SAME key
		// '_mhm_payout_status'. Diffing raw literals would then report every one
		// of Pro's keys as Pro-only and this test would measure the spelling gap
		// instead of the inventory. Both sides are canonicalised to the post-rename
		// spelling first, so the comparison is about which KEYS Pro contributes --
		// the question the freeze actually exists to answer -- and it keeps
		// working unchanged once Pro is swept too.
		$lite_literals = array_map( array( $this, 'canonical_meta_key' ), array_keys( $this->scan_roots( $this->roots_for( 'lite' ) ) ) );
		$pro_literals  = array_map( array( $this, 'canonical_meta_key' ), array_keys( $this->scan_roots( $this->roots_for( 'pro' ) ) ) );

		// The exception list is written in the pre-rename spelling too, so it has
		// to be canonicalised on the same terms or it stops matching.
		$exceptions = array_map( array( $this, 'canonical_meta_key' ), array_keys( self::NON_META_LITERALS ) );

		$pro_only = array_values(
			array_unique(
				array_filter(
					array_diff( $pro_literals, $lite_literals ),
					function ( string $literal ) use ( $exceptions ): bool {
						return ! in_array( $literal, $exceptions, true )
							&& ! $this->is_prefix_protected( $literal );
					}
				)
			)
		);

		sort( $pro_only );
		$frozen = array_values( array_unique( array_map( array( $this, 'canonical_meta_key' ), self::PRO_ONLY_META_KEYS ) ) );
		sort( $frozen );

		$this->assertSame(
			$frozen,
			$pro_only,
			"PRO_ONLY_META_KEYS no longer matches Pro's source. Added in Pro: "
			. implode( ', ', array_diff( $pro_only, $frozen ) )
			. ' | gone from Pro: ' . implode( ', ', array_diff( $frozen, $pro_only ) )
		);
	}

	/**
	 * A meta key in its post-6.0.0 spelling, whichever spelling it arrives in.
	 *
	 * Longest matching prefix wins, exactly as PrefixMigrationMap documents and
	 * as DatabaseCleaner::legacy_meta_keys() applies in the opposite direction.
	 * Already-renamed keys are returned unchanged, because no old prefix matches
	 * them -- so this is safe to apply to both sides of a comparison.
	 *
	 * @param string $key Meta key in either spelling.
	 * @return string Canonical (post-rename) spelling.
	 */
	private function canonical_meta_key( string $key ): string
	{
		$rules = array_merge(
			\MHMRentiva\Admin\Core\Utilities\PrefixMigrationMap::POSTMETA_PREFIX_RULES,
			\MHMRentiva\Admin\Core\Utilities\PrefixMigrationMap::USERMETA_PREFIX_RULES
		);
		uksort( $rules, static fn( $a, $b ) => strlen( $b ) <=> strlen( $a ) );

		foreach ( $rules as $old => $new ) {
			if ( str_starts_with( $key, $old ) ) {
				return $new . substr( $key, strlen( $old ) );
			}
		}

		return $key;
	}

	/**
	 * Every declared exception must still be present in the source, otherwise
	 * the exception list itself rots into a place to hide a real key. Only
	 * entries whose plugin was actually scanned can be judged.
	 */
	public function test_the_non_meta_exception_list_has_no_stale_entries(): void
	{
		$found      = $this->scan_source_for_meta_key_literals();
		$pro_absent = ! $this->pro_is_present();
		$checked    = 0;

		foreach ( self::NON_META_LITERALS as $literal => $meta ) {
			if ( 'pro' === $meta['plugin'] && $pro_absent ) {
				continue;
			}

			++$checked;
			$this->assertArrayHasKey(
				$literal,
				$found,
				"$literal is excused as a non-meta literal but no longer appears in the source -- drop the exception"
			);
		}

		$this->assertGreaterThan( 0, $checked, 'no exception entry was checked at all' );
	}

	/**
	 * Vehicle custom fields are admin-defined: their meta keys are built at
	 * runtime as '_mhm_rentiva_' . $field_key and cannot be listed statically.
	 */
	public function test_admin_defined_custom_vehicle_fields_are_protected(): void
	{
		$this->seed_option( 'mhm_custom_details', array( 'engine_torque' => 'Engine torque' ) );

		$this->assertContains( '_mhm_rentiva_engine_torque', DatabaseCleaner::valid_meta_keys() );

		$post_id = $this->seed_post_with_meta( array( '_mhm_rentiva_engine_torque' => '400 Nm' ) );

		DatabaseCleaner::cleanup_invalid_meta_keys( false );

		$this->assertSame( '400 Nm', get_post_meta( $post_id, '_mhm_rentiva_engine_torque', true ) );
	}

	/**
	 * When the field definitions are gone but their rows are not, the cleanup
	 * must refuse to run rather than delete meta it can no longer identify.
	 */
	public function test_the_cleanup_aborts_when_custom_field_definitions_have_vanished(): void
	{
		// No mhm_custom_* / mhm_vehicle_* options are set, so the derivation
		// comes back empty exactly as it would after a reset or failed import.
		$post_id = $this->seed_post_with_meta( array( '_mhm_rentiva_engine_torque' => '400 Nm' ) );

		$result = DatabaseCleaner::cleanup_invalid_meta_keys( false );

		$this->assertTrue( $result['aborted'] ?? false, 'the cleanup must fail closed, not delete' );
		$this->assertSame( 0, $result['deleted'] );
		$this->assertContains( '_mhm_rentiva_engine_torque', $result['at_risk_keys'] );
		$this->assertSame(
			'400 Nm',
			get_post_meta( $post_id, '_mhm_rentiva_engine_torque', true ),
			'the abort must actually spare the row, not merely report it'
		);
	}

	/**
	 * The abort must not become a way to disable the feature: an empty
	 * derivation on a site that simply has no custom-field rows is normal, and
	 * the cleanup has to carry on doing its job there.
	 */
	public function test_an_empty_derivation_alone_does_not_abort_the_cleanup(): void
	{
		$post_id = $this->seed_post_with_meta( array( '_mhm_not_a_real_rentiva_key_at_all' => 'garbage' ) );

		$result = DatabaseCleaner::cleanup_invalid_meta_keys( false );

		$this->assertArrayNotHasKey(
			'aborted',
			$result,
			'no unvouched custom-field rows exist, so there is nothing to fail closed about'
		);
		$this->assertSame( '', get_post_meta( $post_id, '_mhm_not_a_real_rentiva_key_at_all', true ) );
	}

	/**
	 * mhmrentiva_valid_meta_keys is an extension point on a DESTRUCTIVE
	 * operation. A filter that can shrink it is a filter that can make any
	 * third party's bug delete this plugin's data, so the built-in entries are
	 * unioned back in and only additions survive.
	 */
	public function test_the_filter_can_add_keys_but_cannot_shrink_the_protection_list(): void
	{
		$shrink = static function (): array {
			return array( '_mhm_only_this_one' );
		};

		add_filter( 'mhmrentiva_valid_meta_keys', $shrink );
		$valid = DatabaseCleaner::valid_meta_keys();
		remove_filter( 'mhmrentiva_valid_meta_keys', $shrink );

		$this->assertContains( '_mhm_only_this_one', $valid, 'a filter must still be able to add keys' );
		$this->assertContains( '_mhm_booking_id', $valid, 'a filter must not be able to remove built-in protection' );
		$this->assertContains( '_mhm_status', $valid, 'a filter must not be able to remove built-in protection' );
	}

	/**
	 * Fix round 1 review finding: a backslash-escaped slash immediately
	 * followed by another slash -- exactly the tail of a real, shipped regex
	 * literal, assets/js/core/core.js:163's '/(.*\/mhm-rentiva)\//' -- must
	 * not be misread by strip_comments_js() as a line-comment opener. Regex
	 * literals are not tracked as a string type, so without a guard the
	 * escaped slash's own `/` plus the literal's closing `/` read as a plain
	 * `//`, and everything after it on the line -- including a real meta-key
	 * literal sharing that line -- silently vanishes from the scan. That is
	 * the DANGEROUS direction (a false negative), not the safe one the old
	 * docblock claimed was the only kind of mistake possible here.
	 *
	 * A companion positive case on the next line proves the fix is the
	 * narrow backslash-count guard it claims to be, not a blunt "stop
	 * detecting `//` at all": an ordinary, unescaped line comment on a
	 * structurally similar line must still be stripped.
	 */
	public function test_strip_comments_js_does_not_misread_an_escaped_slash_as_a_comment_opener(): void
	{
		$code = 'const m = str.match(/(.*\/mhm-rentiva)\//); const probe = "_mhm_probe";' . "\n"
			. 'const n = 1; // "_mhm_should_be_stripped" is commented out' . "\n";

		// strip_comments_js() is private, but this test lives in the same
		// class, so PHP visibility permits calling it directly -- no
		// reflection needed.
		$stripped = self::strip_comments_js( $code );

		$this->assertStringContainsString(
			'_mhm_probe',
			$stripped,
			'a backslash-escaped slash was misread as a // comment opener, silently dropping the rest of the line'
		);
		$this->assertStringNotContainsString(
			'_mhm_should_be_stripped',
			$stripped,
			'the guard for escaped slashes must not also disable detection of a genuine, unescaped // comment'
		);
	}

	// ---------------------------------------------------------------- scanning

	private function lite_dir(): string
	{
		return dirname( __DIR__, 4 );
	}

	private function pro_dir(): string
	{
		return dirname( $this->lite_dir() ) . '/mhm-rentiva-pro';
	}

	private function pro_is_present(): bool
	{
		return is_dir( $this->pro_dir() . '/src' );
	}

	/**
	 * @return array<string, string> "lite/src" => absolute path
	 */
	private function roots_for( string $plugin ): array
	{
		$base   = 'lite' === $plugin ? $this->lite_dir() : $this->pro_dir();
		$subs   = self::SCANNED_SUBDIRS;
		$subs[] = 'src-react';

		$roots = array();
		foreach ( $subs as $sub ) {
			if ( is_dir( "$base/$sub" ) ) {
				$roots[ "$plugin/$sub" ] = "$base/$sub";
			}
		}

		return $roots;
	}

	/**
	 * Every '_mhm...' literal in both plugins' shipped source.
	 *
	 * @return array<string, string> literal => "first file it was seen in"
	 */
	private function scan_source_for_meta_key_literals(): array
	{
		$roots = $this->roots_for( 'lite' );

		if ( $this->pro_is_present() ) {
			$roots += $this->roots_for( 'pro' );
		}

		return $this->scan_roots( $roots );
	}

	/**
	 * @return array<string, int> "lite/src" => number of literals it yielded
	 */
	private function roots_scanned(): array
	{
		$roots = $this->roots_for( 'lite' );

		if ( $this->pro_is_present() ) {
			$roots += $this->roots_for( 'pro' );
		}

		$counts = array();
		foreach ( $roots as $label => $path ) {
			$counts[ $label ] = count( $this->scan_roots( array( $label => $path ) ) );
		}

		return $counts;
	}

	/**
	 * @param array<string, string> $roots
	 * @return array<string, string> literal => "first file it was seen in"
	 */
	/**
	 * Blank out `prefix-rename:ignore-start/end` regions before scanning.
	 *
	 * Those regions mark literals present as DATA rather than as usage. Applied
	 * to the migration only -- see the call site for why, and for why it is not
	 * applied to every file that has regions.
	 */
	private static function strip_ignore_regions( string $code ): string
	{
		$lines  = explode( "\n", $code );
		$open   = false;
		$output = array();

		foreach ( $lines as $line ) {
			if ( str_contains( $line, 'prefix-rename:ignore-start' ) ) {
				$open = true;
			}
			$output[] = $open ? '' : $line;
			if ( str_contains( $line, 'prefix-rename:ignore-end' ) ) {
				$open = false;
			}
		}

		return implode( "\n", $output );
	}

	/**
	 * Discard PHP comments before scanning, using PHP's own tokenizer rather
	 * than a second regex.
	 *
	 * The literal regex below already cannot be fooled by a `//` inside a
	 * string, because it only matches an exact QUOTED run -- but it has no
	 * concept of a comment at all, and prose reads identically to code to a
	 * pattern that just looks for quotes. That is exactly how '_mhmrentiva_x'
	 * -- a docblock's illustration of a string that matches NO rename rule --
	 * was reported as a meta key Pro had newly added: ProDatabaseMigrator.php's
	 * docblock writes it quoted, in prose, as a counter-example.
	 *
	 * token_get_all() is PHP's own lexer: it already knows the difference
	 * between a comment and a string, so T_COMMENT (a `//`, `#`, or block
	 * comment) and T_DOC_COMMENT (a docblock) token can be dropped outright
	 * while every other token's text -- including string literals verbatim,
	 * quotes and all -- passes through unchanged for the existing regex to
	 * match against exactly as before.
	 *
	 * @param string $code Full PHP source, one file.
	 * @return string The same source with every comment token's text replaced
	 *                by as many newlines as it spanned, so line numbers stay
	 *                meaningful to a future caller even though nothing here
	 *                currently reads them.
	 */
	private static function strip_comments_php( string $code ): string
	{
		$out = '';

		foreach ( token_get_all( $code ) as $token ) {
			if ( ! is_array( $token ) ) {
				// Single-character tokens (braces, operators, ...) carry no
				// comment risk and are never a string literal by themselves.
				$out .= $token;
				continue;
			}

			list( $id, $text ) = $token;

			if ( T_COMMENT === $id || T_DOC_COMMENT === $id ) {
				$out .= str_repeat( "\n", substr_count( $text, "\n" ) );
				continue;
			}

			$out .= $text;
		}

		return $out;
	}

	/**
	 * Discard JS/JSX comments before scanning.
	 *
	 * PHP has no JS lexer available, so unlike strip_comments_php() this is a
	 * hand-written character scan, not a real tokenizer -- it tracks whichever
	 * of `'`, `"` or a backtick currently opens a string (honouring a
	 * backslash-escaped quote) so a line- or block-comment opener that lives
	 * INSIDE a string literal is not mistaken for a real comment start, which
	 * is the one failure mode that would silently truncate everything after
	 * it on the line.
	 *
	 * It also guards the mirror case OUTSIDE a string: a slash that is itself
	 * backslash-escaped (an odd run of backslashes immediately before it) is
	 * never treated as opening a comment, even when the next character would
	 * otherwise open one. Regex literals are not tracked as a string type, so
	 * without this guard the tail of a real, shipped regex literal --
	 * assets/js/core/core.js:163's '/(.*\/mhm-rentiva)\//' -- is misread: the
	 * escaped slash's own `/` immediately followed by the literal's closing
	 * `/` produces two slashes in a row, which used to be read as a line
	 * comment and silently dropped everything after it on the line. That is a
	 * FALSE NEGATIVE -- a real meta-key literal sharing that line vanishes
	 * from the scan -- the DANGEROUS direction, not the only kind of mistake
	 * this docblock used to claim was possible here. preceding_backslashes()
	 * counts that run; an odd count means escaped, not a comment opener.
	 *
	 * Honest limits, stated rather than discovered later: this is a
	 * backslash-precedence guard, not a regex-literal parser, so it only
	 * catches the ESCAPED case. An unescaped slash that is syntactically safe
	 * only because of regex grammar this scan has no concept of -- a
	 * character class, where a bare slash never needs escaping, is one such
	 * shape (the `//` inside a pattern like `/a[//]/ ` is untouched by the
	 * guard) -- can still misread as a comment opener and silently drop the
	 * rest of the line: the same dangerous, false-negative direction as the
	 * bug above, just a narrower trigger this scan cannot close without a
	 * real regex-literal parser. Separately, and genuinely in the safe
	 * direction, this scan treats a template literal's interpolated `${...}`
	 * content as opaque string text, so a comment written inside an
	 * interpolated expression is not stripped -- the comment text merely
	 * survives and gets matched, addable via NON_META_LITERALS, never
	 * silently dropping anything. It is a drift gate, not a linter: good
	 * enough to stop reading comment text, or an escaped-slash regex tail, as
	 * something it is not -- not a substitute for a real JS parser.
	 *
	 * @param string $code Full JS/JSX source, one file.
	 * @return string The same source with comment text blanked out (newlines
	 *                preserved) wherever this scan is confident it found one.
	 */
	private static function strip_comments_js( string $code ): string
	{
		$length    = strlen( $code );
		$out       = '';
		$i         = 0;
		$in_string = null;

		while ( $i < $length ) {
			$ch = $code[ $i ];

			if ( null !== $in_string ) {
				$out .= $ch;
				if ( '\\' === $ch && $i + 1 < $length ) {
					// An escaped character (including an escaped quote) is
					// copied verbatim and skipped whole, so it can never be
					// misread as the string's closing delimiter.
					$out .= $code[ $i + 1 ];
					$i   += 2;
					continue;
				}
				if ( $ch === $in_string ) {
					$in_string = null;
				}
				++$i;
				continue;
			}

			if ( '\'' === $ch || '"' === $ch || '`' === $ch ) {
				$in_string = $ch;
				$out      .= $ch;
				++$i;
				continue;
			}

			$two = substr( $code, $i, 2 );

			if ( ( '//' === $two || '/*' === $two ) && 1 === self::preceding_backslashes( $code, $i ) % 2 ) {
				// The slash at $i is itself escaped -- an odd run of
				// backslashes immediately precedes it, e.g. the '\/' half of
				// a regex literal like '/\//'. It is ordinary text, not a
				// comment opener, so only this ONE character is consumed;
				// the NEXT position (here, the regex's own closing slash) is
				// then judged independently, on its own merits.
				$out .= $ch;
				++$i;
				continue;
			}

			if ( '//' === $two ) {
				while ( $i < $length && "\n" !== $code[ $i ] ) {
					++$i;
				}
				continue;
			}

			if ( '/*' === $two ) {
				$end     = strpos( $code, '*/', $i + 2 );
				$comment = false === $end ? substr( $code, $i ) : substr( $code, $i, $end + 2 - $i );
				$out    .= str_repeat( "\n", substr_count( $comment, "\n" ) );
				$i       = false === $end ? $length : $end + 2;
				continue;
			}

			$out .= $ch;
			++$i;
		}

		return $out;
	}

	/**
	 * How many consecutive backslashes immediately precede position $i in
	 * $code. An odd count means whatever character sits AT $i is escaped by
	 * the last of them; an even count (including zero) means it is not --
	 * each adjacent PAIR of backslashes is itself one escaped backslash and
	 * cancels out, leaving the character at $i unescaped.
	 */
	private static function preceding_backslashes( string $code, int $i ): int
	{
		$count = 0;
		while ( $i - $count - 1 >= 0 && '\\' === $code[ $i - $count - 1 ] ) {
			++$count;
		}

		return $count;
	}

	private function scan_roots( array $roots ): array
	{
		$found = array();

		foreach ( $roots as $root ) {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS )
			);

			foreach ( $iterator as $file ) {
				$path = str_replace( '\\', '/', $file->getPathname() );

				if ( str_contains( $path, '/vendor/' ) || str_contains( $path, '/node_modules/' ) ) {
					continue;
				}
				$extension = $file->getExtension();
				if ( ! in_array( $extension, array( 'php', 'js', 'jsx' ), true ) ) {
					continue;
				}
				// The protection list itself is not evidence that a key is used.
				// Scanning it would let the list vouch for its own entries, and
				// would clear any "did the scanner find anything?" threshold on
				// its own -- hiding the absence of every other file.
				if ( str_ends_with( $path, '/Admin/Core/Utilities/DatabaseCleaner.php' ) ) {
					continue;
				}
				// Same reasoning, second instance: bin/prefix-rename.php IS the
				// 6.0.0 rename -- it necessarily carries old meta-key literals as
				// data (PrefixRenamer::RESOLVED_META_KEYS), exactly as the
				// protection list above carries them. Scanning it would feed the
				// tool's own inventory back in as "evidence that a key is used"
				// and drift this gate against Pro's frozen list. A file that IS
				// the inventory must not BE the evidence.
				//
				// Deliberately narrow: every OTHER file under bin/ is still
				// scanned, so a stray meta-key literal introduced in a sibling
				// script still turns this gate red (mutation-proven).
				if ( str_ends_with( $path, '/bin/prefix-rename.php' ) ) {
					continue;
				}
				// Same reasoning, third instance: bin/audit-retired-meta.php IS
				// the retired-meta probe -- its own $keys array necessarily
				// spells '_mhmrentiva_payment_amount' as a literal, because that
				// is what the probe searches for, exactly as bin/prefix-rename.php
				// carries old meta-key literals as data above. Scanning it would
				// feed the probe's own search target back in as "evidence Lite
				// still uses this key," undoing what Task 12 earned when Lite's
				// last reader was bound to PaymentState and re-drifting this gate
				// against Pro's frozen list. A file that IS the inventory must
				// not BE the evidence.
				//
				// Deliberately narrow: every OTHER file under bin/ is still
				// scanned, so a stray meta-key literal introduced in a sibling
				// script still turns this gate red.
				if ( str_ends_with( $path, '/bin/audit-retired-meta.php' ) ) {
					continue;
				}
				// Fourth instance of the same rule. PrefixMigrationMap.php IS
				// the 6.0.0 rename's single source of truth: every entry in
				// POSTMETA_PREFIX_RULES/USERMETA_PREFIX_RULES,
				// POSTMETA_MERGE_WINNERS/USERMETA_MERGE_WINNERS and
				// POSTMETA_EXACT_OVERRIDES is old-or-new-spelling meta-key DATA
				// by definition, not evidence that Lite reads or writes that
				// key. Its docblocks additionally illustrate, in prose, strings
				// that match no rename rule at all ('_mhmrentiva_x') or that
				// exist only as a rule-order counter-example
				// ('_mhmrentiva_rentiva_welcome_sent'). Scanning it fed the
				// map's own contents back in as "evidence that a key is used"
				// two different ways at once: the prose example was reported as
				// a meta key Pro had newly added, and seven of Pro's genuinely
				// Pro-only keys were wrongly read as no longer Pro-only merely
				// for being named as POSTMETA_MERGE_WINNERS DATA here.
				//
				// Deliberately narrow: every OTHER file that references or
				// consumes this map (DatabaseMigrator.php, DatabaseCleaner.php's
				// own legacy-key handling, ...) is still scanned, so a genuine
				// new meta-key literal introduced anywhere else still turns
				// this gate red -- mutation-proven below.
				if ( str_ends_with( $path, '/Admin/Core/Utilities/PrefixMigrationMap.php' ) ) {
					continue;
				}

				$code = (string) file_get_contents( $path );

				// Third instance of the rule the two exclusions above state: a
				// file that IS the inventory must not BE the evidence. Görev
				// 13's migration has to NAME the add-on's payout-freeze
				// user-meta key in order to carry those rows onto their new
				// name, and that mention is not Lite starting to write a key
				// the add-on owns. Without this, adding the key to the
				// migration's scope list silently dropped it out of Pro's
				// frozen inventory -- the very inventory that stops Lite's
				// cleanup deleting the add-on's rows.
				//
				// Narrower than the two exclusions above on purpose: only the
				// marked spans of this one file go, so every meta key
				// DatabaseMigrator genuinely uses is still evidence, and the
				// marks are themselves capped and registered by
				// PrefixRenameRegionsTest.
				if ( str_ends_with( $path, '/Admin/Core/Utilities/DatabaseMigrator.php' ) ) {
					$code = self::strip_ignore_regions( $code );
				}

				// Comments are not evidence either, and a plain-text regex
				// cannot tell prose inside a comment from a live string
				// literal -- see strip_comments_php()'s docblock for the
				// concrete failure ('_mhmrentiva_x') this fixes.
				$code = 'php' === $extension ? self::strip_comments_php( $code ) : self::strip_comments_js( $code );

				if ( ! preg_match_all( '/[\'"](_mhm[A-Za-z0-9_]*)[\'"]/', $code, $matches ) ) {
					continue;
				}

				foreach ( $matches[1] as $literal ) {
					if ( ! isset( $found[ $literal ] ) ) {
						$found[ $literal ] = basename( $path );
					}
				}
			}
		}

		return $found;
	}
}
