<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Resource;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Helpers\BookingMutex;
use MHMRentiva\Admin\Booking\Helpers\Locker;
use MHMRentiva\Admin\Booking\Meta\BookingEditCancellation;
use MHMRentiva\Admin\Booking\Meta\BookingEditMetaBox;
use MHMRentiva\Admin\Booking\Meta\BookingEditNotice;
use MHMRentiva\Admin\Booking\Meta\BookingEditPriceFloor;
use MHMRentiva\Admin\Booking\Meta\BookingMeta;
use MHMRentiva\Admin\Booking\Resource\BookingResource;
use MHMRentiva\Admin\Booking\Resource\BookingResources;
use MHMRentiva\Admin\Booking\Resource\ResourceGate;
use MHMRentiva\Admin\Payment\Pickup\RequestGate;
use MHMRentiva\Tests\Support\FakeBookingResource;
use WP_UnitTestCase;

/**
 * Status changes, the edit screen and the way back from the Trash for a
 * booking that takes no vehicle: whoever lets it hold its places again asks
 * its resource first, under the resource's lock.
 *
 * @covers \MHMRentiva\Admin\Booking\Resource\ResourceGate
 * @covers \MHMRentiva\Admin\Booking\Core\Status::update_status
 */
final class ResourceStatusTest extends WP_UnitTestCase
{
	private const KEY    = 'run:7';
	private const START  = 1930989600; // 2031-03-11 10:00 UTC
	private const END    = 1930993200;
	private const LAPSED = '2020-01-01 00:00:00';

	private const TAKEN       = 'There is not enough room left on "Airport 10:00" for this booking, so nothing was changed. Move the booking to another time, or cancel and refund it.';
	private const CALLED_OFF  = 'What this booking was made for has been called off, or the booking itself was removed, so nothing was changed. Move the booking to another time, or cancel and refund it.';
	private const NOT_CHECKED = 'The availability of this booking could not be checked, so nothing was changed. Please try again in a moment.';

	private FakeBookingResource $resource;

	/** @var list<array{0: int, 1: string, 2: string}> */
	private array $changes = array();

	/** @var list<string> */
	private array $transactions = array();

	private bool $registered = false;

	public function setUp(): void
	{
		parent::setUp();
		$this->registered = 10 === has_filter('wp_untrash_post_status', array( ResourceGate::class, 'untrash_status' ))
			&& 10 === has_filter('wp_insert_post_data', array( ResourceGate::class, 'ask_before_publish' ))
			&& 10 === has_action('admin_notices', array( ResourceGate::class, 'render_notices' ));

		$this->resource = new FakeBookingResource(self::KEY);
		add_filter('mhmrentiva_booking_resource', array( $this, 'answer' ), 10, 2);
		add_action('mhmrentiva_booking_status_changed', array( $this, 'changed' ), 10, 3);
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));
		ResourceGate::register();
		$this->forget();

		// A nested START TRANSACTION would commit the test's own transaction.
		$this->transactions = array();
		add_filter('query', function ($query) {
			if (preg_match('/^\s*(START TRANSACTION|COMMIT|ROLLBACK)\b/i', (string) $query, $m)) {
				$this->transactions[] = strtoupper($m[1]);
				return 'SELECT 1';
			}
			return 0 === strpos((string) $query, 'SAVEPOINT mhmrentiva_probe') ? 'SELECT 1' : $query;
		});
	}

	public function tearDown(): void
	{
		$_POST = array();
		$this->forget();
		// Or the test's own ROLLBACK would be neutralised with the others.
		remove_all_filters('query');
		parent::tearDown();
	}

	private function forget(): void
	{
		BookingMeta::reset_edit_availability_verdicts();
		BookingEditPriceFloor::reset();
		BookingEditCancellation::reset();
		BookingEditNotice::reset();
	}

	/**
	 * @param mixed $resource
	 * @return mixed
	 */
	public function answer($resource, string $key)
	{
		return self::KEY === $key ? $this->resource : $resource;
	}

	public function changed(int $booking_id, string $from, string $to): void
	{
		$this->assertFalse(BookingMutex::isHeld($booking_id), 'Listeners run outside the lock.');
		$this->changes[] = array( $booking_id, $from, $to );
	}

	/** @param array<string, mixed> $meta */
	private function booking(array $meta = array(), string $post_status = 'publish'): int
	{
		return (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_booking',
			'post_status' => $post_status,
			'meta_input'  => $meta + array(
				BookingResources::META         => self::KEY,
				'_mhmrentiva_status'           => 'pending',
				'_mhmrentiva_payment_status'   => 'pending',
				'_mhmrentiva_payment_type'     => 'full',
				'_mhmrentiva_total_price'      => '200',
				'_mhmrentiva_payment_deadline' => gmdate('Y-m-d H:i:s', time() + HOUR_IN_SECONDS),
				'_mhmrentiva_pickup_date'      => '2031-03-11',
				'_mhmrentiva_start_time'       => '10:00',
				'_mhmrentiva_pickup_time'      => '10:00',
				'_mhmrentiva_dropoff_date'     => '2031-03-11',
				'_mhmrentiva_end_time'         => '11:00',
				'_mhmrentiva_dropoff_time'     => '11:00',
				'_mhmrentiva_start_ts'         => self::START,
				'_mhmrentiva_end_ts'           => self::END,
			),
		));
	}

	private function status(int $id): string
	{
		wp_cache_delete($id, 'post_meta');

		return (string) get_post_meta($id, '_mhmrentiva_status', true);
	}

	private function refused(int $id, string $to, string $why): void
	{
		$from = $this->status($id);

		$this->assertFalse(Status::update_status($id, $to));
		$this->assertSame($from, $this->status($id));
		$this->assertSame($why, ResourceGate::refusal($id));
		$this->assertSame(array(), $this->changes, 'Nobody is told of a change that was not made.');
	}

	public function test_the_whole_booking_path_asks_the_resource(): void
	{
		$this->assertSame(1, BookingResources::CONTRACT);
		$this->assertTrue($this->registered, 'The plugin itself listens to the Trash and to "Publish".');
	}

	/** @return array<string, array{0: array<string, string>, 1: string}> */
	public static function let_go(): array
	{
		return array(
			'lapsed, approved'         => array( array( '_mhmrentiva_payment_deadline' => self::LAPSED ), 'confirmed' ),
			'lapsed, handed back'      => array( array( '_mhmrentiva_payment_deadline' => self::LAPSED ), 'completed' ),
			'unpaid, lapsed, approved' => array( array( '_mhmrentiva_status' => 'pending_payment', '_mhmrentiva_payment_deadline' => self::LAPSED ), 'confirmed' ),
			'cancelled, confirmed'     => array( array( '_mhmrentiva_status' => 'cancelled' ), 'confirmed' ),
			'cancelled, waits again'   => array( array( '_mhmrentiva_status' => 'cancelled' ), 'pending' ),
			'cancelled, to be paid'    => array( array( '_mhmrentiva_status' => 'cancelled' ), 'pending_payment' ),
			'draft, to be paid'        => array( array( '_mhmrentiva_status' => 'draft' ), 'pending_payment' ),
			'no known status'          => array( array( '_mhmrentiva_status' => 'nonsense' ), 'confirmed' ),
		);
	}

	/**
	 * @dataProvider let_go
	 * @param array<string, string> $meta
	 */
	public function test_a_booking_that_let_go_is_refused_when_its_places_went(array $meta, string $to): void
	{
		$id                        = $this->booking($meta);
		$this->resource->conflicts = 2;

		$this->refused($id, $to, self::TAKEN);
		$this->assertSame(array( array( self::START, self::END, 3, array( $id ), true ) ), $this->resource->counted, 'Counted once, under the lock, without its own places.');
	}

	public function test_a_name_that_cannot_be_read_does_not_hide_the_refusal(): void
	{
		$id                          = $this->booking(array( '_mhmrentiva_status' => 'cancelled' ));
		$this->resource->conflicts   = 2;
		$this->resource->label_fails = new \RuntimeException('no name');

		$this->refused($id, 'confirmed', str_replace('Airport 10:00', 'Booked service', self::TAKEN));
	}

	/**
	 * @dataProvider let_go
	 * @param array<string, string> $meta
	 */
	public function test_a_booking_that_let_go_comes_back_when_there_is_room(array $meta, string $to): void
	{
		$id   = $this->booking($meta);
		$from = Status::get($id);

		$this->assertTrue(Status::update_status($id, $to));

		$this->assertSame($to, $this->status($id));
		$this->assertSame(array( array( $id, $from, $to ) ), $this->changes);
		$this->assertSame('', ResourceGate::refusal($id));
	}

	/** Staff may have sold more places than there are. */
	public function test_a_booking_that_holds_its_places_is_not_counted_again(): void
	{
		$id                        = $this->booking();
		$this->resource->conflicts = 2;

		$this->assertTrue(Status::update_status($id, 'confirmed'));
		$this->assertSame(array(), $this->resource->counted);
		$this->assertSame(array( $id ), $this->resource->asked);
	}

	public function test_a_booking_whose_run_is_called_off_is_not_approved(): void
	{
		$id                   = $this->booking();
		$this->resource->runs = false;

		$this->refused($id, 'confirmed', self::CALLED_OFF);
	}

	/** @return array<string, array{0: callable(self): void}> */
	public static function no_answer(): array
	{
		return array(
			'nobody answers for it'  => array( static fn (self $t) => remove_filter('mhmrentiva_booking_resource', array( $t, 'answer' ), 10) ),
			'it could not be locked' => array( static function (self $t): void {
				$t->resource->lockable = false;
			} ),
			'the count is unknown'   => array( static function (self $t): void {
				$t->resource->conflicts = null;
			} ),
			'the count fails'        => array( static function (self $t): void {
				$t->resource->count_fails = new \RuntimeException('down');
			} ),
		);
	}

	/** @dataProvider no_answer */
	public function test_no_answer_is_not_yes(callable $break): void
	{
		$id = $this->booking(array( '_mhmrentiva_payment_deadline' => self::LAPSED ));
		$break($this);

		$this->refused($id, 'confirmed', self::NOT_CHECKED);
	}

	public function test_a_booking_that_changed_before_the_lock_is_left_alone(): void
	{
		$id                      = $this->booking(array( '_mhmrentiva_status' => 'cancelled' ));
		$this->resource->on_lock = static function () use ($id): void {
			global $wpdb;
			$wpdb->update($wpdb->postmeta, array( 'meta_value' => 'refunded' ), array( 'post_id' => $id, 'meta_key' => '_mhmrentiva_status' ));
		};

		$this->assertFalse(Status::update_status($id, 'confirmed'));
		$this->assertSame('refunded', $this->status($id));
		$this->assertSame(array(), $this->resource->counted);
	}

	public function test_a_write_that_does_not_hold_is_no_change(): void
	{
		$id = $this->booking();
		add_filter('update_post_metadata', static fn ($check, $object, $key, $value) => '_mhmrentiva_status' === $key && 'confirmed' === $value ? true : $check, 10, 4);

		$this->refused($id, 'confirmed', 'The booking could not be updated, so nothing was changed. Please try again in a moment.');
		$this->assertSame(array( 'START TRANSACTION', 'ROLLBACK' ), $this->transactions);
	}

	/** @return array<string, array{0: array<string, mixed>, 1: string}> */
	public static function takes_nothing(): array
	{
		return array(
			'cancelled'           => array( array(), 'cancelled' ),
			'on its way'          => array( array( '_mhmrentiva_status' => 'confirmed' ), 'in_progress' ),
			'over'                => array( array( '_mhmrentiva_status' => 'confirmed' ), 'completed' ),
			'not there'           => array( array( '_mhmrentiva_status' => 'confirmed' ), 'no_show' ),
			'waits again'         => array( array( '_mhmrentiva_status' => 'confirmed' ), 'pending' ),
			'lapsed, long passed' => array(
				array(
					'_mhmrentiva_payment_deadline' => self::LAPSED,
					'_mhmrentiva_start_ts'         => 1577836800,
					'_mhmrentiva_end_ts'           => 1577840400,
				),
				'completed',
			),
		);
	}

	/**
	 * @dataProvider takes_nothing
	 * @param array<string, mixed> $meta
	 */
	public function test_a_change_that_takes_no_places_asks_nobody(array $meta, string $to): void
	{
		$id = $this->booking($meta);
		remove_filter('mhmrentiva_booking_resource', array( $this, 'answer' ), 10);

		$this->assertTrue(Status::update_status($id, $to));
		$this->assertSame($to, $this->status($id));
		$this->assertSame(array(), $this->transactions);
	}

	public function test_a_vehicle_s_booking_changes_as_before(): void
	{
		$vehicle = self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle' ));
		$id      = $this->booking(array(
			BookingResources::META         => '',
			'_mhmrentiva_vehicle_id'       => $vehicle,
			'_mhmrentiva_payment_deadline' => self::LAPSED,
		));

		$this->assertTrue(Status::update_status($id, 'confirmed'));
		$this->assertSame(array(), $this->transactions);
	}

	/** @return array<string, array{0: array<string, mixed>}> */
	public static function named_or_not(): array
	{
		return array(
			'without a vehicle' => array( array() ),
			'with a vehicle'    => array( array( BookingResources::META => '', '_mhmrentiva_vehicle_id' => 5 ) ),
		);
	}

	/**
	 * Cancelled by someone else after this request read "confirmed": what it let
	 * go of may have been sold.
	 *
	 * @dataProvider named_or_not
	 * @param array<string, mixed> $meta
	 */
	public function test_a_change_does_not_bring_back_a_booking_cancelled_meanwhile(array $meta): void
	{
		global $wpdb;
		$id = $this->booking($meta + array( '_mhmrentiva_status' => 'confirmed' ));
		$this->assertSame('confirmed', $this->status($id));
		$wpdb->update($wpdb->postmeta, array( 'meta_value' => 'cancelled' ), array( 'post_id' => $id, 'meta_key' => '_mhmrentiva_status' ));

		$this->assertFalse(Status::update_status($id, 'in_progress'));
		$this->assertSame('cancelled', $this->status($id));
		$this->assertSame(array(), $this->changes);
	}

	/** Letting go can sell nothing twice; a cancelled or refunded order must not leave its booking in force. */
	public function test_a_cancellation_is_written_over_whatever_changed_meanwhile(): void
	{
		global $wpdb;
		$id = $this->booking(array( '_mhmrentiva_status' => 'confirmed' ));
		$this->assertSame('confirmed', $this->status($id));
		$wpdb->update($wpdb->postmeta, array( 'meta_value' => 'in_progress' ), array( 'post_id' => $id, 'meta_key' => '_mhmrentiva_status' ));

		$this->assertTrue(Status::update_status($id, 'cancelled'));
		$this->assertSame('cancelled', $this->status($id));
	}

	/** Two rows of the status: calendars count both, so both are closed. */
	public function test_a_doubled_status_is_cancelled_whole(): void
	{
		$id = $this->booking(array( BookingResources::META => '', '_mhmrentiva_vehicle_id' => 5, '_mhmrentiva_status' => 'confirmed' ));
		add_post_meta($id, '_mhmrentiva_status', 'pending');

		$this->assertTrue(Status::update_status($id, 'cancelled'));
		wp_cache_delete($id, 'post_meta');
		$this->assertSame(array( 'cancelled', 'cancelled' ), get_post_meta($id, '_mhmrentiva_status'));
	}

	public function test_a_doubled_status_goes_on_whole(): void
	{
		$id = $this->booking(array( BookingResources::META => '', '_mhmrentiva_vehicle_id' => 5, '_mhmrentiva_status' => 'confirmed' ));
		add_post_meta($id, '_mhmrentiva_status', 'pending');

		$this->assertTrue(Status::update_status($id, 'in_progress'));
		wp_cache_delete($id, 'post_meta');
		$this->assertSame(array( 'in_progress', 'in_progress' ), get_post_meta($id, '_mhmrentiva_status'));
	}

	/** @return array<string, array{0: string|null}> */
	public static function unreadable(): array
	{
		return array( 'missing' => array( null ), 'unknown' => array( 'nonsense' ) );
	}

	/**
	 * It reads as pending, and can be closed as such.
	 *
	 * @dataProvider unreadable
	 */
	public function test_a_booking_without_a_known_status_can_still_be_cancelled(?string $stored): void
	{
		$id = $this->booking(array( BookingResources::META => '', '_mhmrentiva_vehicle_id' => 5, '_mhmrentiva_status' => (string) $stored ));
		if (null === $stored) {
			delete_post_meta($id, '_mhmrentiva_status');
		}

		$this->assertTrue(Status::update_status($id, 'cancelled'));
		$this->assertSame('cancelled', $this->status($id));
	}

	public function test_a_status_nobody_knows_holds_nothing(): void
	{
		$this->assertSame(BookingResource::LOST, BookingResources::state_of_booking($this->booking(array( '_mhmrentiva_status' => 'nonsense' ))));
	}

	/** @param array<string, string> $fields */
	private function admin_save(int $id, array $fields): void
	{
		$_POST = $fields + array(
			'_wpnonce'                      => wp_create_nonce('update-post_' . $id),
			'mhmrentiva_edit_pickup_date'   => '2031-03-11',
			'mhmrentiva_edit_pickup_time'   => '10:00',
			'mhmrentiva_edit_dropoff_date'  => '2031-03-11',
			'mhmrentiva_edit_dropoff_time'  => '11:00',
			'mhmrentiva_edit_status'        => $this->status($id),
			'mhmrentiva_edit_special_notes' => 'Two suitcases',
		);
		BookingEditMetaBox::save_booking_details($id);
		BookingMeta::save_meta($id, get_post($id));
		wp_cache_delete($id, 'post_meta');
	}

	public function test_the_edit_screen_gives_it_neither_a_vehicle_nor_other_times(): void
	{
		$vehicle = self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle' ));
		$id      = $this->booking(array( '_mhmrentiva_status' => 'confirmed' ));

		$this->admin_save($id, array(
			'mhmrentiva_edit_vehicle_id'   => (string) $vehicle,
			'mhmrentiva_edit_pickup_date'  => '2031-04-01',
			'mhmrentiva_edit_dropoff_date' => '2031-04-02',
		));
		$this->forget();
		$this->admin_save($id, array( 'mhmrentiva_edit_dropoff_date' => '2031-03-01' ));
		$this->assertSame('', BookingEditNotice::peek($id), 'Nothing was asked of its times, so nothing is refused.');

		$this->assertSame('', get_post_meta($id, '_mhmrentiva_vehicle_id', true));
		$this->assertSame('', get_post_meta($id, '_mhmrentiva_booking_vehicle_id', true));
		$this->assertSame('2031-03-11', get_post_meta($id, '_mhmrentiva_pickup_date', true));
		$this->assertSame('2031-03-11', get_post_meta($id, '_mhmrentiva_dropoff_date', true));
		$this->assertSame( (string) self::START, get_post_meta($id, '_mhmrentiva_start_ts', true));
		$this->assertSame( (string) self::END, get_post_meta($id, '_mhmrentiva_end_ts', true));
		$this->assertSame('200', get_post_meta($id, '_mhmrentiva_total_price', true));
		$this->assertSame('Two suitcases', get_post_meta($id, '_mhmrentiva_special_notes', true), 'The rest of the Update is saved.');
	}

	/** Its places are counted by its resource's instants, whatever its date fields say. */
	public function test_an_update_leaves_the_instants_of_the_run(): void
	{
		$id = $this->booking(array( '_mhmrentiva_status' => 'confirmed', '_mhmrentiva_start_ts' => self::START + 900 ));

		$this->admin_save($id, array());

		$this->assertSame( (string) ( self::START + 900 ), get_post_meta($id, '_mhmrentiva_start_ts', true));
	}

	/** Fields that are not posted must not empty the stored times. */
	public function test_an_update_without_the_time_fields_keeps_the_times(): void
	{
		$id = $this->booking(array( '_mhmrentiva_status' => 'confirmed' ));

		$this->admin_save($id, array(
			'mhmrentiva_edit_pickup_date'  => '',
			'mhmrentiva_edit_pickup_time'  => '',
			'mhmrentiva_edit_dropoff_date' => '',
			'mhmrentiva_edit_dropoff_time' => '',
		));

		$this->assertSame('2031-03-11', get_post_meta($id, '_mhmrentiva_pickup_date', true));
		$this->assertSame('10:00', get_post_meta($id, '_mhmrentiva_start_time', true));
	}

	public function test_the_edit_screen_says_why_it_was_not_opened_again(): void
	{
		$id                        = $this->booking(array( '_mhmrentiva_status' => 'cancelled' ));
		$this->resource->conflicts = 1;

		$this->admin_save($id, array( 'mhmrentiva_edit_status' => 'confirmed' ));

		$this->assertSame('cancelled', $this->status($id));
		$this->assertSame(self::TAKEN, BookingEditNotice::peek($id));
	}

	/** Two savers run per Update: what the screen was told of the first stands. */
	public function test_a_refused_change_is_not_tried_again_by_the_second_saver(): void
	{
		$id                        = $this->booking(array( '_mhmrentiva_status' => 'cancelled' ));
		$this->resource->conflicts = 1;
		add_filter('update_post_metadata', function ($check, $object, $key) {
			if ('_mhmrentiva_booking_dropoff_time' === $key) {
				$this->resource->conflicts = 0;
			}
			return $check;
		}, 10, 3);

		$this->admin_save($id, array( 'mhmrentiva_edit_status' => 'confirmed' ));

		$this->assertSame(self::TAKEN, BookingEditNotice::peek($id));
		$this->assertSame('cancelled', $this->status($id));
	}

	public function test_the_edit_screen_says_when_someone_else_changed_it_meanwhile(): void
	{
		global $wpdb;
		$id = $this->booking(array( '_mhmrentiva_status' => 'confirmed' ));
		add_filter('update_post_metadata', static function ($check, $object, $key) use ($id, $wpdb) {
			static $done = false;
			if (! $done && (int) $object === $id && '_mhmrentiva_status' === $key) {
				$done = true;
				$wpdb->update($wpdb->postmeta, array( 'meta_value' => 'cancelled' ), array( 'post_id' => $id, 'meta_key' => '_mhmrentiva_status' ));
			}
			return $check;
		}, 10, 3);

		$this->admin_save($id, array( 'mhmrentiva_edit_status' => 'in_progress' ));

		$this->assertSame('cancelled', $this->status($id));
		$this->assertSame(RequestGate::changed_message(), BookingEditNotice::peek($id));
	}

	public function test_the_edit_screen_opens_it_again_when_there_is_room(): void
	{
		$id = $this->booking(array( '_mhmrentiva_status' => 'cancelled' ));

		$this->admin_save($id, array( 'mhmrentiva_edit_status' => 'confirmed' ));

		$this->assertSame('confirmed', $this->status($id));
		$this->assertSame(array( array( $id, 'cancelled', 'confirmed' ) ), $this->changes);
		$this->assertSame('', BookingEditNotice::peek($id));
	}

	public function test_the_edit_form_names_it_and_offers_no_vehicle(): void
	{
		self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_title' => 'Some car' ));

		ob_start();
		BookingEditMetaBox::render(get_post($this->booking()));
		$html = (string) ob_get_clean();

		$this->assertStringContainsString('Airport 10:00', $html);
		$this->assertStringNotContainsString('mhmrentiva_edit_vehicle_id', $html);
		$this->assertStringNotContainsString('mhmrentiva_rules_override', $html);
		$this->assertSame(4, preg_match_all('/<input type="(?:date|time)"[^>]* readonly=\'readonly\'>/', $html));
	}

	public function test_the_edit_form_of_a_vehicle_s_booking_is_the_one_it_was(): void
	{
		ob_start();
		BookingEditMetaBox::render(get_post($this->booking(array( BookingResources::META => '' ))));
		$html = (string) ob_get_clean();

		$this->assertStringContainsString('mhmrentiva_edit_vehicle_id', $html);
		$this->assertStringContainsString('mhmrentiva_rules_override', $html);
		$this->assertStringNotContainsString('readonly', $html);
	}

	/** Trashed and restored, as the list does it. */
	private function back_from_trash(int $id, ?callable $meanwhile = null): string
	{
		wp_trash_post($id);
		if (null !== $meanwhile) {
			$meanwhile();
		}
		wp_untrash_post($id);
		clean_post_cache($id);

		return (string) get_post_status($id);
	}

	private function notices(string $screen = 'edit-mhmrentiva_booking'): string
	{
		set_current_screen($screen);
		ob_start();
		ResourceGate::render_notices();

		return html_entity_decode(wp_strip_all_tags( (string) ob_get_clean()), ENT_QUOTES);
	}

	public function test_restored_from_the_trash_it_holds_its_places_again(): void
	{
		$id = $this->booking(array( '_mhmrentiva_status' => 'confirmed' ));

		$this->assertSame('publish', $this->back_from_trash($id));

		$this->assertSame('confirmed', $this->status($id));
		$this->assertSame(array( array( self::START, self::END, 3, array( $id ), true ) ), $this->resource->counted);
		$this->assertSame(BookingResource::HOLDS, BookingResources::state_of_booking($id));
		$this->assertSame('', $this->notices());
		$this->assertSame(array(), $this->changes, 'Its status is the one it had.');
	}

	public function test_restored_without_a_readable_name_it_says_why_it_stays_a_draft(): void
	{
		$id = $this->booking(array( '_mhmrentiva_status' => 'confirmed' ));

		$this->assertSame('draft', $this->back_from_trash($id, function (): void {
			$this->resource->conflicts   = 1;
			$this->resource->label_fails = new \RuntimeException('no name');
		}));

		$this->assertStringContainsString('There is not enough room left on "Booked service" for this booking, so it stays a draft', $this->notices());
	}

	public function test_restored_after_its_places_went_it_stays_a_draft(): void
	{
		$id = $this->booking(array( '_mhmrentiva_status' => 'confirmed' ));

		$this->assertSame('draft', $this->back_from_trash($id, function (): void {
			$this->resource->conflicts = 1;
		}));

		$this->assertSame('confirmed', $this->status($id), 'It is as it was, only not in force.');
		$this->assertSame(BookingResource::GONE, BookingResources::state_of_booking($id));
		$notices = $this->notices();
		$this->assertStringContainsString('#' . $id, $notices);
		$this->assertStringContainsString('There is not enough room left on "Airport 10:00" for this booking, so it stays a draft and takes no places.', $notices);
		$this->assertSame('', $this->notices(), 'Said once.');
	}

	public function test_a_booking_published_meanwhile_is_not_reported(): void
	{
		$id = $this->booking(array( '_mhmrentiva_status' => 'confirmed' ));
		$this->back_from_trash($id, function (): void {
			$this->resource->conflicts = 1;
		});
		$this->resource->conflicts = 0;
		wp_update_post(array( 'ID' => $id, 'post_status' => 'publish' ));

		$this->assertSame('', $this->notices());
	}

	public function test_restored_for_a_run_that_is_called_off_it_stays_a_draft(): void
	{
		$id = $this->booking();

		$this->assertSame('draft', $this->back_from_trash($id, function (): void {
			$this->resource->runs = false;
		}));
		$this->assertStringContainsString('has been called off, so it stays a draft', $this->notices());
	}

	/** @dataProvider no_answer */
	public function test_restored_without_an_answer_it_stays_a_draft(callable $break): void
	{
		$id = $this->booking();

		$this->assertSame('draft', $this->back_from_trash($id, fn () => $break($this)));
		$this->assertStringContainsString('could not be checked, so it stays a draft', $this->notices());
	}

	/** A second transaction would commit the open one, half done. */
	public function test_inside_someone_else_s_transaction_nothing_is_decided(): void
	{
		$id    = $this->booking(array( '_mhmrentiva_status' => 'cancelled' ));
		$draft = $this->booking(array( '_mhmrentiva_status' => 'confirmed' ), 'draft');

		$before = Locker::enterForeignTransaction();
		try {
			$this->refused($id, 'confirmed', RequestGate::busy_message());
			wp_update_post(array( 'ID' => $draft, 'post_status' => 'publish' ));
		} finally {
			Locker::leaveForeignTransaction($before);
		}

		$this->assertSame('draft', get_post_status($draft));
		$this->assertSame(array(), $this->transactions);
	}

	/** An add-on that fails in a way of its own must not end the request half-way through a bulk restore. */
	public function test_an_add_on_that_breaks_is_no_answer_either(): void
	{
		$id                          = $this->booking(array( '_mhmrentiva_status' => 'cancelled' ));
		$draft                       = $this->booking(array( '_mhmrentiva_status' => 'confirmed' ), 'draft');
		$this->resource->count_fails = new \LogicException('broken');

		$this->refused($id, 'confirmed', self::NOT_CHECKED);
		wp_update_post(array( 'ID' => $draft, 'post_status' => 'publish' ));

		$this->assertSame('draft', get_post_status($draft));
		$this->assertStringContainsString('could not be checked, so it stays a draft', $this->notices());
		$logged = wp_list_pluck(get_posts(array( 'post_type' => 'mhmrentiva_app_log', 'post_status' => 'any', 'numberposts' => -1 )), 'post_title');
		$this->assertCount(2, preg_grep('/resource of a booking failed/', $logged), implode(' | ', $logged));
	}

	/** @return array<string, array{0: array<string, mixed>}> */
	public static function holds_nothing(): array
	{
		return array(
			'cancelled' => array( array( '_mhmrentiva_status' => 'cancelled' ) ),
			'refunded'  => array( array( '_mhmrentiva_status' => 'refunded' ) ),
			'lapsed'    => array( array( '_mhmrentiva_payment_deadline' => self::LAPSED ) ),
			'over'      => array( array( '_mhmrentiva_status' => 'completed', '_mhmrentiva_start_ts' => 1577836800, '_mhmrentiva_end_ts' => 1577840400 ) ),
		);
	}

	/**
	 * @dataProvider holds_nothing
	 * @param array<string, mixed> $meta
	 */
	public function test_one_that_holds_nothing_is_restored_whatever_became_of_the_run(array $meta): void
	{
		$id = $this->booking($meta);

		$this->assertSame('publish', $this->back_from_trash($id, function (): void {
			$this->resource->runs      = false;
			$this->resource->conflicts = 1;
		}));
	}

	/** After its places went, a restored booking whose time ran out is not approved either. */
	public function test_a_lapsed_one_is_not_approved_after_it_is_restored(): void
	{
		$id                        = $this->booking(array( '_mhmrentiva_payment_deadline' => self::LAPSED ));
		$this->resource->conflicts = 1;
		$this->back_from_trash($id);

		$this->refused($id, 'confirmed', self::TAKEN);
	}

	public function test_a_draft_is_published_only_when_there_is_room(): void
	{
		$id                        = $this->booking(array( '_mhmrentiva_status' => 'confirmed' ), 'draft');
		$this->resource->conflicts = 1;

		wp_update_post(array( 'ID' => $id, 'post_status' => 'publish' ));
		$this->assertSame('draft', get_post_status($id));
		$this->assertStringContainsString('so it stays a draft', $this->notices('mhmrentiva_booking'));
		$this->assertStringNotContainsString('message=', apply_filters('redirect_post_location', 'http://example.org/wp-admin/post.php?post=' . $id . '&message=6', $id));

		$this->resource->conflicts = 0;
		wp_update_post(array( 'ID' => $id, 'post_status' => 'publish' ));
		$this->assertSame('publish', get_post_status($id));
	}

	/**
	 * Core publishes a scheduled post by itself, straight in the database: nobody
	 * would ask then, so such a booking is published now or stays a draft.
	 */
	public function test_it_is_not_scheduled(): void
	{
		$id                        = $this->booking(array( '_mhmrentiva_status' => 'confirmed' ), 'draft');
		$this->resource->conflicts = 1;
		$later                     = array( 'ID' => $id, 'post_status' => 'publish', 'post_date' => '2031-01-01 10:00:00', 'post_date_gmt' => '2031-01-01 10:00:00', 'edit_date' => true );

		wp_update_post($later);
		$this->assertSame('draft', get_post_status($id));
		$this->assertStringContainsString('so it stays a draft', $this->notices());

		$this->resource->conflicts = 0;
		wp_update_post($later);
		$this->assertSame('publish', get_post_status($id));
	}

	/** Dated into the future, a booking in force would silently let go of its places. */
	public function test_a_booking_in_force_is_not_scheduled_either(): void
	{
		$id = $this->booking(array( '_mhmrentiva_status' => 'confirmed' ));

		wp_update_post(array( 'ID' => $id, 'post_date' => '2031-01-01 10:00:00', 'post_date_gmt' => '2031-01-01 10:00:00', 'edit_date' => true ));

		$this->assertSame('publish', get_post_status($id));
		$this->assertSame(array(), $this->transactions);
	}

	public function test_a_refused_restore_leaves_nothing_written(): void
	{
		$id                        = $this->booking(array( '_mhmrentiva_status' => 'confirmed' ), 'draft');
		$this->resource->conflicts = 1;

		wp_update_post(array( 'ID' => $id, 'post_status' => 'publish' ));

		$this->assertSame(array( 'START TRANSACTION', 'ROLLBACK' ), $this->transactions);
	}

	public function test_a_new_booking_and_an_ordinary_save_are_not_asked_about(): void
	{
		$id = $this->booking();
		wp_update_post(array( 'ID' => $id, 'post_title' => 'Another title' ));

		$this->assertSame('publish', get_post_status($id));
		$this->assertSame(array(), $this->transactions);
	}

	public function test_a_vehicle_s_booking_comes_back_from_the_trash_as_before(): void
	{
		$id = $this->booking(array( BookingResources::META => '', '_mhmrentiva_vehicle_id' => 5 ));

		$this->assertSame('draft', $this->back_from_trash($id));
		$this->assertSame(array(), $this->transactions);
	}
}
