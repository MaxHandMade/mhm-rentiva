<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Resource;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Helpers\BookingMetaReader;
use MHMRentiva\Admin\Booking\Helpers\BookingMutex;
use MHMRentiva\Admin\Booking\Helpers\Locker;
use MHMRentiva\Admin\Booking\Meta\BookingEditNotice;
use MHMRentiva\Admin\Booking\Meta\BookingMeta;
use MHMRentiva\Admin\Payment\Pickup\RequestGate;
use MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * The one place that lets a booking without a vehicle hold its places again
 * when no money is involved: Status::update_status() sends such changes here,
 * and so do a restore from the Trash and "Publish".
 *
 * Nothing else would ask. Such a booking has no vehicle whose dates could be
 * compared, and its places may have been sold since it let go of them. The
 * answer and the write are one transaction, under the booking's lock, then the
 * resource's, then the booking's row. Listeners run after the commit and
 * outside the lock.
 *
 * @since 6.10.0
 */
final class ResourceGate {

	private const POST_TYPE = 'mhmrentiva_booking';

	/** From these a booking may have let go: BookingResources::state_of_booking() says whether it did. */
	private const MAY_HAVE_LET_GO = array( Status::DRAFT, Status::CANCELLED, Status::PENDING, Status::PENDING_PAYMENT );

	/** In these it holds its places. Completed too, while its time is not over. */
	private const HOLDS = array( Status::PENDING_PAYMENT, Status::PENDING, Status::CONFIRMED, Status::IN_PROGRESS );

	/** @var array<int, string> Why the latest change of a booking was refused in this request. */
	private static array $refusals = array();

	public static function register(): void
	{
		add_filter('wp_untrash_post_status', array( self::class, 'untrash_status' ), 10, 3);
		add_filter('wp_insert_post_data', array( self::class, 'ask_before_publish' ), 10, 4);
		add_action('admin_notices', array( self::class, 'render_notices' ));
	}

	/** Whether this change is decided here: it may give a booking without a vehicle its places back. */
	public static function covers(int $booking_id, string $from, string $to): bool
	{
		if (! in_array($from, self::MAY_HAVE_LET_GO, true) || ! BookingResources::is_named_booking($booking_id)) {
			return false;
		}

		return in_array($to, self::HOLDS, true)
			|| ( Status::COMPLETED === $to && (int) get_post_meta($booking_id, '_mhmrentiva_end_ts', true) > time() );
	}

	/** Decide and write the change. False when it was refused; refusal() says why. */
	public static function change(int $booking_id, string $from, string $to): bool
	{
		unset(self::$refusals[ $booking_id ]);
		if (Locker::isTransactionOpen()) {
			return self::refuse($booking_id, RequestGate::busy_message());
		}

		try {
			$refusal = BookingMutex::run(
				$booking_id,
				static function () use ($booking_id, $from, $to): string {
					clean_post_cache($booking_id);
					$resource = BookingResources::for_booking($booking_id);
					$locked   = false;
					$answer   = $resource->lock(static fn(): string => self::change_locked($booking_id, $resource, $from, $to), $locked);

					return true === $locked && is_string($answer) ? $answer : RequestGate::unknown_message();
				},
				BookingMutex::waitSeconds($booking_id)
			);
		} catch (\Throwable $e) {
			$refusal = self::message_of($booking_id, $e);
		} finally {
			wp_cache_delete($booking_id, 'post_meta');
		}
		if ('' !== $refusal) {
			return self::refuse($booking_id, $refusal);
		}

		do_action('mhmrentiva_booking_status_changed', $booking_id, $from, $to);

		return true;
	}

	/** Why the latest change of this booking was refused in this request; '' when it was not. */
	public static function refusal(int $booking_id): string
	{
		return self::$refusals[ $booking_id ] ?? '';
	}

	/** Show the refusal on the booking's edit screen. */
	public static function tell_editor(int $booking_id): void
	{
		BookingEditNotice::add($booking_id, self::refusal($booking_id));
	}

	/** @return string '' when the change was written, else the refusal. */
	private static function change_locked(int $booking_id, BookingResource $resource, string $from, string $to): string
	{
		BookingMetaReader::lockBookingRow($booking_id);
		$stored = BookingMetaReader::one($booking_id, '_mhmrentiva_status', true);
		// A status that is missing or unknown reads as pending (Status::get()).
		if ($from !== ( in_array($stored, Status::allowed(), true) ? $stored : Status::PENDING )) {
			return RequestGate::changed_message();
		}

		$room = BookingResources::room_for($resource, $booking_id, array( 0, 0 ));
		if (BookingResources::TAKEN === $room || BookingResource::GONE === $room) {
			return BookingResources::refusal($room, $resource);
		}
		if (BookingResources::FREE !== $room && BookingResource::HOLDS !== $room) {
			return RequestGate::unknown_message();
		}

		RequestGate::store($booking_id, array( '_mhmrentiva_status' => $to ));

		return '';
	}

	/**
	 * Since WordPress 5.6 a restored post is a draft, and a draft takes no
	 * places. One without a vehicle comes back as it was, so that it is asked
	 * about at once (ask_before_publish()) and not forgotten.
	 *
	 * @param mixed $new_status      Status core is about to assign.
	 * @param mixed $post_id         The restored post.
	 * @param mixed $previous_status Status the post had when it was trashed.
	 */
	public static function untrash_status($new_status, $post_id, $previous_status): string
	{
		return 'publish' === $previous_status && self::is_ours( (int) $post_id) ? 'publish' : (string) $new_status;
	}

	/**
	 * A booking without a vehicle that is about to be published, from the Trash
	 * or from a draft, takes its places with it. It is published here, under
	 * the lock, when they are still free; else it is saved as a draft. It is
	 * never scheduled: until then it would hold nothing, and core publishes a
	 * scheduled post straight in the database, where nobody is asked.
	 *
	 * @param mixed                $data    What core is about to store.
	 * @param array<string, mixed> $postarr What it was asked to store.
	 * @param mixed                $unused  The same before sanitizing.
	 * @param bool                 $update  Whether the post exists.
	 * @return mixed
	 */
	public static function ask_before_publish($data, $postarr, $unused = array(), $update = false)
	{
		$booking_id = (int) ( $postarr['ID'] ?? 0 );
		if (true !== $update || ! is_array($data) || ! in_array($data['post_status'] ?? '', array( 'publish', 'future' ), true) || ! self::is_ours($booking_id)) {
			return $data;
		}

		$data['post_status'] = 'publish';

		$refusal = 'publish' === get_post_status($booking_id) ? '' : self::publish($booking_id);
		if ('' !== $refusal) {
			$data['post_status'] = 'draft';
			self::tell($booking_id, $refusal);
		}

		return $data;
	}

	/** @return string '' when the booking is published, else why it is not. */
	private static function publish(int $booking_id): string
	{
		$unknown = __('Whether there is room for this booking could not be checked, so it stays a draft and takes no places. Open it and publish it again in a moment.', 'mhm-rentiva');
		if (Locker::isTransactionOpen()) {
			return $unknown;
		}

		$room  = BookingResource::UNKNOWN;
		$label = '';
		try {
			$done = BookingMutex::run(
				$booking_id,
				static function () use ($booking_id, &$room, &$label): bool {
					$resource = BookingResources::for_booking($booking_id);
					$label    = BookingResources::name_of($resource, __('Booked service', 'mhm-rentiva'));
					$locked   = false;
					$resource->lock(
						static function () use ($booking_id, $resource, &$room): void {
							$room = self::publish_locked($booking_id, $resource);
							if (BookingResources::FREE !== $room) {
								throw new \RuntimeException('mhmrentiva_booking_stays_a_draft');
							}
						},
						$locked
					);

					return true === $locked;
				},
				BookingMutex::waitSeconds($booking_id)
			);
		} catch (\Throwable $e) {
			$done = false;
			self::message_of($booking_id, $e);
		} finally {
			clean_post_cache($booking_id);
		}
		if ($done) {
			return '';
		}

		return match ($room) {
			BookingResources::TAKEN => sprintf(
				/* translators: %s: what was booked, e.g. "Airport - City centre". */
				__('There is not enough room left on "%s" for this booking, so it stays a draft and takes no places. Cancel and refund it, or publish it again when there is room.', 'mhm-rentiva'),
				$label
			),
			BookingResource::GONE => __('What this booking was made for has been called off, so it stays a draft and takes no places. Cancel and refund it.', 'mhm-rentiva'),
			default => $unknown,
		};
	}

	/**
	 * The booking is published first: a draft holds nothing, whatever its status.
	 *
	 * @return string FREE when it may stay published; anything else is rolled back.
	 */
	private static function publish_locked(int $booking_id, BookingResource $resource): string
	{
		global $wpdb;

		if ('publish' === BookingMetaReader::lockedPostStatus($booking_id)) {
			return BookingResources::FREE;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Inside the resource's transaction; core stores the same status next, and the caller cleans the cache.
		$wpdb->update($wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $booking_id ));

		$own = BookingResources::state_of_booking($booking_id);
		$end = (int) BookingMetaReader::one($booking_id, '_mhmrentiva_end_ts', true);
		// It takes nothing: it was cancelled, was not paid in time, or is over.
		if (BookingResource::LOST === $own || ( BookingResource::HOLDS === $own && $end > 0 && $end <= time() )) {
			return BookingResources::FREE;
		}

		$state = BookingResource::HOLDS === $own ? BookingResources::state($resource, $booking_id) : BookingResource::UNKNOWN;
		if (BookingResource::HOLDS !== $state) {
			return $state;
		}

		return BookingResources::room($resource, (int) BookingMetaReader::one($booking_id, '_mhmrentiva_start_ts', true), $end, $booking_id);
	}

	/** What kept restored or published bookings a draft, once, on the list or on the booking's own screen. */
	public static function render_notices(): void
	{
		$screen = function_exists('get_current_screen') ? get_current_screen() : null;
		if (! $screen || ! in_array($screen->id, array( 'edit-' . self::POST_TYPE, self::POST_TYPE ), true)) {
			return;
		}
		$waiting = self::waiting();
		if (array() === $waiting) {
			return;
		}
		delete_transient(self::notice_key());

		foreach ($waiting as $booking_id => $message) {
			$booking_id = (int) $booking_id;
			// Published or removed since: nothing to say any more.
			if (self::POST_TYPE !== get_post_type($booking_id) || 'draft' !== get_post_status($booking_id) || ! current_user_can('edit_post', $booking_id)) {
				continue;
			}
			printf(
				'<div class="notice notice-warning is-dismissible"><p><a href="%1$s">#%2$s</a>: %3$s</p></div>',
				esc_url(admin_url('post.php?post=' . $booking_id . '&action=edit')),
				esc_html( (string) $booking_id),
				esc_html( (string) $message)
			);
		}
	}

	private static function tell(int $booking_id, string $message): void
	{
		BookingMeta::add_history_note($booking_id, $message, 'system');
		if (get_current_user_id() <= 0) {
			return;
		}
		set_transient(self::notice_key(), array( $booking_id => $message ) + self::waiting(), 10 * MINUTE_IN_SECONDS);

		// Core would say "Booking published." next to it.
		add_filter(
			'redirect_post_location',
			static fn($location, $post_id = 0) => (int) $post_id === $booking_id ? remove_query_arg('message', (string) $location) : $location,
			10,
			2
		);
	}

	/** @return array<int, string> Booking => why it stayed a draft. */
	private static function waiting(): array
	{
		$waiting = get_transient(self::notice_key());

		return is_array($waiting) ? $waiting : array();
	}

	private static function notice_key(): string
	{
		return 'mhmrentiva_booking_stays_draft_' . get_current_user_id();
	}

	private static function is_ours(int $booking_id): bool
	{
		return self::POST_TYPE === get_post_type($booking_id) && BookingResources::is_named_booking($booking_id);
	}

	/** An add-on may fail in a way of its own: no answer, and its error is logged. Ours name themselves. */
	private static function message_of(int $booking_id, \Throwable $e): string
	{
		if (! str_starts_with($e->getMessage(), 'mhmrentiva_')) {
			AdvancedLogger::error(
				'The resource of a booking failed while it was asked for room.',
				array(
					'booking_id' => $booking_id,
					'error'      => $e->getMessage(),
				),
				AdvancedLogger::CATEGORY_BOOKING
			);
		}

		return match ($e->getMessage()) {
			'mhmrentiva_booking_busy'         => RequestGate::busy_message(),
			'mhmrentiva_booking_write_failed' => RequestGate::not_written_message(),
			default                           => RequestGate::unknown_message(),
		};
	}

	private static function refuse(int $booking_id, string $message): bool
	{
		self::$refusals[ $booking_id ] = $message;

		return false;
	}
}
