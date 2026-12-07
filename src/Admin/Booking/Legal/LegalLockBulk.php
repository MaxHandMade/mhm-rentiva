<?php
/**
 * Bulk trash, bulk delete and "Empty Trash" leave locked bookings alone.
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Legal;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Core's bulk loop (wp-admin/edit.php) stops the page at the first booking
 * it may not delete, after it has already acted on the ones before it. On
 * `load-edit.php`, which runs before that loop, the locked bookings are
 * taken out of the request core will read: `post[]` and `ids` both (core
 * prefers `ids`), and "Empty Trash" becomes a delete of the unlocked IDs
 * (core would otherwise collect every ID of the status from the database).
 * Everything else stays core's: its nonce check, its per-post capability
 * check, edit locks, counts, Undo and redirect. The list then says how
 * many bookings were kept.
 *
 * @since 6.6.0
 */
final class LegalLockBulk {

	public const NOTICE_PREFIX = 'mhmrentiva_lock_kept_';

	private const BOOKING_TYPE = 'mhmrentiva_booking';

	private const ACTIONS = array( 'trash', 'delete' );

	public static function register(): void {
		add_action( 'load-edit.php', array( self::class, 'on_load_edit' ) );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
	}

	/**
	 * `load-edit.php`: take the locked bookings out of a bulk request.
	 */
	public static function on_load_edit(): void {
		global $typenow, $wpdb;

		if ( self::BOOKING_TYPE !== $typenow ) {
			return;
		}

		// First: nothing of the request is read before its nonce holds. A
		// request without one (the list itself, a filter) is left to core.
		$nonce = isset( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['_wpnonce'] ) ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'bulk-posts' ) ) {
			return;
		}

		// Read the request the way core's edit.php reads it, so the list
		// filtered here is the list core acts on: `delete_all`, then the
		// `action` field (core reads no other; the screen's script copies the
		// bottom selector into it), then `media`, `ids`, `post[]`.
		$empty_trash = isset( $_REQUEST['delete_all'] ) || isset( $_REQUEST['delete_all2'] );
		$action      = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['action'] ) ) : '';
		if ( ! $empty_trash && ! in_array( $action, self::ACTIONS, true ) ) {
			return;
		}

		$source = 'post';
		if ( $empty_trash ) {
			// As core does for "Empty Trash": every ID of this type with the
			// requested status. The request always becomes an explicit
			// delete: a status that resolves to nothing deletes nothing, it
			// does not fall back to core collecting the IDs itself.
			$status = isset( $_REQUEST['post_status'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['post_status'] ) ) : '';
			$ids    = array();
			if ( '' !== $status && get_post_status_object( $status ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The same query core runs for Empty Trash, run first so its result can be filtered.
				$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = %s", self::BOOKING_TYPE, $status ) ) );
			}
			foreach ( array( 'delete_all', 'delete_all2' ) as $key ) {
				unset( $_REQUEST[ $key ], $_GET[ $key ], $_POST[ $key ] );
			}
			unset( $_REQUEST['media'], $_REQUEST['ids'], $_GET['ids'], $_POST['ids'] );
			$_REQUEST['action'] = 'delete';
		} elseif ( isset( $_REQUEST['media'] ) ) {
			$source = 'media';
			$ids    = array_map( 'intval', (array) wp_unslash( $_REQUEST['media'] ) );
		} elseif ( isset( $_REQUEST['ids'] ) ) {
			// Core casts each piece to an integer when it acts on it; so does
			// wp_parse_id_list() (it also splits on spaces: a locked ID is
			// never kept in the list either way).
			$ids = wp_parse_id_list( wp_unslash( (string) $_REQUEST['ids'] ) );
		} else {
			$ids = isset( $_REQUEST['post'] ) ? array_map( 'intval', (array) wp_unslash( $_REQUEST['post'] ) ) : array();
		}

		$kept     = array();
		$unlocked = array();
		foreach ( array_filter( $ids ) as $id ) {
			if ( LegalLock::is_locked( $id ) ) {
				$kept[] = $id;
			} else {
				$unlocked[] = $id;
			}
		}

		if ( array() === $kept && ! $empty_trash ) {
			return;
		}

		// The list core acts on: `post[]`, and `ids` where the request
		// carried it. An empty `ids` is removed, not left empty: core would
		// read it as one empty ID.
		if ( 'media' === $source ) {
			$_REQUEST['media'] = $unlocked;
			if ( array() === $unlocked ) {
				// Core would loop over an empty `media` list and redirect; keep it plain.
				unset( $_REQUEST['media'] );
			}
		}
		$list             = array() === $unlocked ? null : implode( ',', $unlocked );
		$_REQUEST['post'] = $unlocked;
		$_REQUEST         = self::with_ids( $_REQUEST, $list );
		if ( isset( $_GET['post'] ) ) {
			$_GET['post'] = $unlocked;
		}
		$_GET = self::with_ids( $_GET, $list );
		if ( isset( $_POST['post'] ) ) {
			$_POST['post'] = $unlocked;
		}
		$_POST = self::with_ids( $_POST, $list );

		if ( array() !== $kept ) {
			$earliest = null;
			foreach ( $kept as $id ) {
				$until = LegalLock::retain_until( $id );
				if ( null !== $until && ( null === $earliest || $until < $earliest ) ) {
					$earliest = $until;
				}
			}
			set_transient(
				self::NOTICE_PREFIX . get_current_user_id(),
				array(
					'count'    => count( $kept ),
					'earliest' => (string) $earliest,
				),
				5 * MINUTE_IN_SECONDS
			);
		}
	}

	/**
	 * `admin_notices`: on the bookings list, once, how many were kept.
	 */
	public static function notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen || 'edit-' . self::BOOKING_TYPE !== $screen->id ) {
			return;
		}

		$key  = self::NOTICE_PREFIX . get_current_user_id();
		$kept = get_transient( $key );
		if ( ! is_array( $kept ) || (int) ( $kept['count'] ?? 0 ) <= 0 ) {
			return;
		}
		delete_transient( $key );

		$count = (int) $kept['count'];
		printf(
			'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: 1: number of bookings, 2: date the earliest retention period ends */
					_n(
						'%1$d booking kept until the legal retention period ends (earliest: %2$s).',
						'%1$d bookings kept until the legal retention period ends (earliest: %2$s).',
						$count,
						'mhm-rentiva'
					),
					$count,
					LegalLockGuard::date( (string) ( $kept['earliest'] ?? '' ) )
				)
			)
		);
	}

	/**
	 * The request array with `ids` set to the list, or without it when the
	 * list is empty; unchanged when it carries no `ids`.
	 *
	 * @param array       $source A request array.
	 * @param string|null $list   Comma-separated IDs, or null for none.
	 * @return array
	 */
	private static function with_ids( array $source, ?string $list ): array {
		if ( ! isset( $source['ids'] ) ) {
			return $source;
		}
		if ( null === $list ) {
			unset( $source['ids'] );
		} else {
			$source['ids'] = $list;
		}

		return $source;
	}
}
