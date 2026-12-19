<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Rules;

use MHMRentiva\Admin\Booking\Helpers\Util;
use MHMRentiva\Admin\Booking\Meta\BookingEditMetaBox;
use MHMRentiva\Admin\Booking\Meta\BookingMeta;
use MHMRentiva\Admin\Booking\Meta\ManualBookingMetaBox;
use MHMRentiva\Admin\Booking\Rules\RuleOverride;
use WP_Ajax_UnitTestCase;

/**
 * K3 PR 1 -- the rental duration rule on the admin paths (spec §4).
 *
 * The manual booking screen and the booking edit form refuse a rental that
 * breaks the minimum (or maximum) days unless the operator ticks "Save
 * outside the rental rules"; a save that used the box is noted in the
 * history. An edit is checked only when the vehicle, a date or a time
 * changed -- never on a note or status-only save, whatever the status.
 *
 * The save handlers are called directly and in hook order (prio 5, then 10):
 * the plugin's hooks are not registered under PHPUnit. START TRANSACTION /
 * COMMIT are neutralised so the test's own transaction survives
 * Locker::withLock() (same approach as ManualBookingBlockedDayTest).
 *
 * @covers \MHMRentiva\Admin\Booking\Rules\RuleOverride
 * @covers \MHMRentiva\Admin\Booking\Meta\BookingMeta::guard_edit_availability
 * @covers \MHMRentiva\Admin\Booking\Meta\BookingMeta::rental_window_changed
 * @covers \MHMRentiva\Admin\Booking\Meta\ManualBookingMetaBox::ajax_create_booking
 * @covers \MHMRentiva\Admin\Booking\Meta\ManualBookingMetaBox::ajax_calculate_price
 */
final class AdminMinDaysTest extends WP_Ajax_UnitTestCase
{
	protected $_last_response;

	private int $vehicle_id;

	private int $customer_id;

	/** @var list<callable> */
	private array $filters = array();

	/** @var mixed The settings option as it was: ROLLBACK is neutralised, so it is put back by hand. */
	private $saved_settings;

	public function setUp(): void
	{
		parent::setUp();

		$this->vehicle_id = $this->vehicle('Rule Sedan');

		ManualBookingMetaBox::register();
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator', 'display_name' => 'Rule Operator' )));
		$this->customer_id = (int) self::factory()->user->create(array( 'role' => 'customer' ));

		$this->saved_settings = get_option('mhmrentiva_settings', null);
		$this->set_rules(3, 30);
		BookingMeta::reset_edit_availability_verdicts();
		$_POST = array();

		add_filter('query', static function ($query) {
			return preg_match('/^\s*(START TRANSACTION|COMMIT|ROLLBACK)\b/i', (string) $query) ? 'SELECT 1' : $query;
		});
	}

	public function tearDown(): void
	{
		foreach ($this->filters as $filter) {
			remove_filter('mhm_rentiva_min_rental_days', $filter, 10);
		}
		$this->filters = array();
		if (null === $this->saved_settings) {
			delete_option('mhmrentiva_settings');
		} else {
			update_option('mhmrentiva_settings', $this->saved_settings);
		}
		delete_transient('mhmrentiva_booking_notice_' . get_current_user_id());
		delete_transient('mhmrentiva_admin_blocked_day_notice_' . get_current_user_id());
		BookingMeta::reset_edit_availability_verdicts();
		$_POST = array();
		parent::tearDown();
	}

	private function vehicle(string $title): int
	{
		$id = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_vehicle',
			'post_status' => 'publish',
			'post_title'  => $title,
		));
		update_post_meta($id, '_mhmrentiva_vehicle_status', 'active');
		update_post_meta($id, '_mhmrentiva_price_per_day', '100');

		return $id;
	}

	private function set_rules(int $min, int $max): void
	{
		$settings                                       = get_option('mhmrentiva_settings', array());
		$settings                                       = is_array($settings) ? $settings : array();
		$settings['mhmrentiva_vehicle_min_rental_days'] = $min;
		$settings['mhmrentiva_vehicle_max_rental_days'] = $max;
		update_option('mhmrentiva_settings', $settings);
	}

	/**
	 * @param array<int, int> $by_vehicle Minimum days per vehicle ID.
	 */
	private function min_by_vehicle(array $by_vehicle): void
	{
		$filter = static function (int $min, int $vehicle_id) use ($by_vehicle): int {
			return $by_vehicle[ $vehicle_id ] ?? $min;
		};
		add_filter('mhm_rentiva_min_rental_days', $filter, 10, 2);
		$this->filters[] = $filter;
	}

	/**
	 * @param array<string, string> $meta
	 */
	private function booking(string $status, string $pickup, string $dropoff, array $meta = array()): int
	{
		$range = Util::parse_datetimes($pickup, '10:00', $dropoff, '10:00');

		return (int) self::factory()->post->create(
			array(
				'post_type'   => 'mhmrentiva_booking',
				'post_status' => 'publish',
				'meta_input'  => array_merge(
					array(
						'_mhmrentiva_vehicle_id'   => $this->vehicle_id,
						'_mhmrentiva_status'       => $status,
						'_mhmrentiva_payment_type' => 'deposit',
						'_mhmrentiva_pickup_date'  => $pickup,
						'_mhmrentiva_dropoff_date' => $dropoff,
						'_mhmrentiva_start_time'   => '10:00',
						'_mhmrentiva_end_time'     => '10:00',
						'_mhmrentiva_pickup_time'  => '10:00',
						'_mhmrentiva_dropoff_time' => '10:00',
						'_mhmrentiva_start_ts'     => $range['start_ts'],
						'_mhmrentiva_end_ts'       => $range['end_ts'],
					),
					$meta
				),
			)
		);
	}

	/**
	 * Both save handlers, the way one click on "Update" runs them.
	 *
	 * @param array<string, string> $fields
	 */
	private function admin_save(int $booking_id, array $fields): void
	{
		$_POST = array_merge(
			array(
				'_wpnonce'                      => wp_create_nonce('update-post_' . $booking_id),
				'mhmrentiva_edit_vehicle_id'    => (string) get_post_meta($booking_id, '_mhmrentiva_vehicle_id', true),
				'mhmrentiva_edit_pickup_date'   => (string) get_post_meta($booking_id, '_mhmrentiva_pickup_date', true),
				'mhmrentiva_edit_pickup_time'   => '10:00',
				'mhmrentiva_edit_dropoff_date'  => (string) get_post_meta($booking_id, '_mhmrentiva_dropoff_date', true),
				'mhmrentiva_edit_dropoff_time'  => '10:00',
				'mhmrentiva_edit_status'        => (string) get_post_meta($booking_id, '_mhmrentiva_status', true),
				'mhmrentiva_edit_special_notes' => '',
			),
			$fields
		);

		BookingEditMetaBox::save_booking_details($booking_id);
		BookingMeta::save_meta($booking_id, get_post($booking_id));
	}

	private function notice(): string
	{
		return (string) get_transient('mhmrentiva_booking_notice_' . get_current_user_id());
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function override_notes(int $booking_id): array
	{
		return array_values(array_filter(
			BookingMeta::history_sorted($booking_id),
			static fn(array $entry): bool => 'rule_override' === ( $entry['type'] ?? '' )
		));
	}

	/**
	 * @param array<string, string> $overrides
	 * @return array<string, mixed>
	 */
	private function ajax(string $action, array $overrides = array()): array
	{
		$_POST = array_merge(
			array(
				'nonce'        => wp_create_nonce('mhmrentiva_manual_booking_nonce'),
				'vehicle_id'   => (string) $this->vehicle_id,
				'customer_id'  => (string) $this->customer_id,
				'pickup_date'  => '2027-10-10',
				'pickup_time'  => '10:00',
				'dropoff_date' => '2027-10-11',
				'dropoff_time' => '10:00',
				'payment_type' => 'full',
				'status'       => 'confirmed',
			),
			$overrides
		);

		$this->_last_response = '';
		try {
			$this->_handleAjax($action);
		} catch (\WPAjaxDieContinueException $e) {
			// Expected exit path for WP_Ajax_UnitTestCase.
		}

		$decoded = json_decode((string) $this->_last_response, true);

		return is_array($decoded) ? $decoded : array();
	}

	private function manual_booking_count(): int
	{
		return count(get_posts(array(
			'post_type'   => 'mhmrentiva_booking',
			'post_status' => 'any',
			'numberposts' => -1,
			'fields'      => 'ids',
			'meta_key'    => '_mhmrentiva_created_via', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_query_meta_key
			'meta_value'  => 'admin_manual', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_query_meta_value
		)));
	}

	public function test_manual_booking_refused_without_override(): void
	{
		$response = $this->ajax('mhmrentiva_create_manual_booking');

		$this->assertFalse($response['success'] ?? true, (string) $this->_last_response);
		$this->assertSame('min_days', $response['data']['code'] ?? '');
		$this->assertStringContainsString('Save outside the rental rules', (string) ( $response['data']['message'] ?? '' ));
		$this->assertSame(0, $this->manual_booking_count(), 'Nothing is created.');
	}

	public function test_manual_booking_saved_with_override_and_noted(): void
	{
		$response = $this->ajax('mhmrentiva_create_manual_booking', array( RuleOverride::FIELD => '1' ));

		$this->assertTrue($response['success'] ?? false, (string) $this->_last_response);
		$booking_id = (int) $response['data']['booking_id'];

		$notes = $this->override_notes($booking_id);
		$this->assertCount(1, $notes);
		$this->assertSame(get_current_user_id(), (int) $notes[0]['user_id']);
		$this->assertStringContainsString('Rule Operator', (string) $notes[0]['note']);
		$this->assertStringContainsString('Minimum rental period is 3 days.', (string) $notes[0]['note']);
	}

	public function test_manual_booking_within_rules_writes_no_override_note(): void
	{
		$response = $this->ajax('mhmrentiva_create_manual_booking', array( 'dropoff_date' => '2027-10-14', RuleOverride::FIELD => '1' ));

		$this->assertTrue($response['success'] ?? false, (string) $this->_last_response);
		$this->assertSame(array(), $this->override_notes( (int) $response['data']['booking_id']));
	}

	public function test_manual_booking_over_max_is_refused_too(): void
	{
		$response = $this->ajax('mhmrentiva_create_manual_booking', array( 'dropoff_date' => '2027-12-01' ));

		$this->assertFalse($response['success'] ?? true);
		$this->assertSame('max_days', $response['data']['code'] ?? '');
	}

	public function test_calculate_price_returns_rule_warning(): void
	{
		$short = $this->ajax('mhmrentiva_calculate_manual_booking');
		$this->assertTrue($short['success'] ?? false, 'A quote is not refused: ' . (string) $this->_last_response);
		$this->assertSame('Minimum rental period is 3 days.', $short['data']['rule_warning'] ?? null);

		$ok = $this->ajax('mhmrentiva_calculate_manual_booking', array( 'dropoff_date' => '2027-10-14' ));
		$this->assertTrue($ok['success'] ?? false);
		$this->assertArrayHasKey('rule_warning', $ok['data']);
		$this->assertNull($ok['data']['rule_warning']);
	}

	public function test_edit_changing_dates_refused_without_override(): void
	{
		$booking_id = $this->booking('confirmed', '2027-03-10', '2027-03-14');

		$this->admin_save($booking_id, array( 'mhmrentiva_edit_dropoff_date' => '2027-03-11' ));

		$this->assertSame('2027-03-14', get_post_meta($booking_id, '_mhmrentiva_dropoff_date', true), 'Neither handler writes the refused dates.');
		$this->assertSame('min_days_refused', $this->notice());
		$this->assertFalse(BookingMeta::edit_availability_allowed($booking_id));
		$this->assertSame(array(), $this->override_notes($booking_id));
	}

	public function test_edit_changing_dates_saved_with_override_and_noted(): void
	{
		$booking_id = $this->booking('confirmed', '2027-03-10', '2027-03-14');

		$this->admin_save($booking_id, array( 'mhmrentiva_edit_dropoff_date' => '2027-03-11', RuleOverride::FIELD => '1' ));

		$this->assertSame('2027-03-11', get_post_meta($booking_id, '_mhmrentiva_dropoff_date', true));
		$this->assertSame('', $this->notice());
		$notes = $this->override_notes($booking_id);
		$this->assertCount(1, $notes, 'Noted once, though both savers ran.');
		$this->assertSame(get_current_user_id(), (int) $notes[0]['user_id']);
	}

	public function test_edit_over_max_is_refused_with_its_own_notice(): void
	{
		$booking_id = $this->booking('confirmed', '2027-03-10', '2027-03-14');

		$this->admin_save($booking_id, array( 'mhmrentiva_edit_dropoff_date' => '2027-05-10' ));

		$this->assertSame('2027-03-14', get_post_meta($booking_id, '_mhmrentiva_dropoff_date', true));
		$this->assertSame('max_days_refused', $this->notice());
	}

	public function test_edit_changing_vehicle_rechecks_rule(): void
	{
		$this->set_rules(1, 30);
		$strict = $this->vehicle('Strict Van');
		$this->min_by_vehicle(array( $strict => 5 ));
		$booking_id = $this->booking('confirmed', '2027-03-10', '2027-03-12');

		$this->admin_save($booking_id, array( 'mhmrentiva_edit_vehicle_id' => (string) $strict ));

		$this->assertSame($this->vehicle_id, (int) get_post_meta($booking_id, '_mhmrentiva_vehicle_id', true), 'The vehicle stays.');
		$this->assertSame('min_days_refused', $this->notice());
	}

	/**
	 * Only the vehicle changes on a booking already outside the rule (made before
	 * the minimum rose, or saved with the box): the edit does not put it there.
	 */
	public function test_vehicle_only_edit_of_rule_breaking_booking_saves_without_box(): void
	{
		$other      = $this->vehicle('Other Sedan');
		$booking_id = $this->booking('confirmed', '2027-03-10', '2027-03-11');

		$this->admin_save($booking_id, array( 'mhmrentiva_edit_vehicle_id' => (string) $other ));

		$this->assertSame($other, (int) get_post_meta($booking_id, '_mhmrentiva_vehicle_id', true));
		$this->assertSame('', $this->notice());
		$this->assertTrue(BookingMeta::edit_availability_allowed($booking_id));
		$this->assertSame(array(), $this->override_notes($booking_id));
	}

	public function test_vehicle_only_edit_old_and_new_vehicle_both_fail_saves_without_box(): void
	{
		$strict     = $this->vehicle('Strict Van');
		$this->min_by_vehicle(array( $strict => 5 ));
		$booking_id = $this->booking('confirmed', '2027-03-10', '2027-03-12');

		$this->admin_save($booking_id, array( 'mhmrentiva_edit_vehicle_id' => (string) $strict ));

		$this->assertSame($strict, (int) get_post_meta($booking_id, '_mhmrentiva_vehicle_id', true));
		$this->assertSame('', $this->notice());
	}

	public function test_vehicle_and_date_edit_of_rule_breaking_booking_still_checked(): void
	{
		$other      = $this->vehicle('Other Sedan');
		$booking_id = $this->booking('confirmed', '2027-03-10', '2027-03-11');

		$this->admin_save($booking_id, array(
			'mhmrentiva_edit_vehicle_id'   => (string) $other,
			'mhmrentiva_edit_dropoff_date' => '2027-03-12',
		));

		$this->assertSame($this->vehicle_id, (int) get_post_meta($booking_id, '_mhmrentiva_vehicle_id', true));
		$this->assertSame('min_days_refused', $this->notice());
	}

	/**
	 * Review Focus 2: a booking made before the minimum rose; only its note changes.
	 */
	public function test_note_only_edit_of_rule_breaking_booking_saves(): void
	{
		$booking_id = $this->booking('confirmed', '2027-03-10', '2027-03-11');

		$this->admin_save($booking_id, array( 'mhmrentiva_edit_special_notes' => 'Child seat at the desk' ));

		$this->assertSame('Child seat at the desk', get_post_meta($booking_id, '_mhmrentiva_special_notes', true));
		$this->assertSame('', $this->notice());
		$this->assertTrue(BookingMeta::edit_availability_allowed($booking_id));
	}

	public function test_status_only_transition_not_min_days_checked(): void
	{
		$booking_id = $this->booking('confirmed', '2027-03-10', '2027-03-11');

		$this->admin_save($booking_id, array( 'mhmrentiva_edit_status' => 'in_progress' ));

		$this->assertSame('in_progress', get_post_meta($booking_id, '_mhmrentiva_status', true));
		$this->assertSame('', $this->notice());
	}

	public function test_date_change_into_non_holding_status_still_checked(): void
	{
		$booking_id = $this->booking('confirmed', '2027-03-10', '2027-03-14');

		$this->admin_save(
			$booking_id,
			array(
				'mhmrentiva_edit_dropoff_date' => '2027-03-11',
				'mhmrentiva_edit_status'       => 'completed',
			)
		);

		$this->assertSame('2027-03-14', get_post_meta($booking_id, '_mhmrentiva_dropoff_date', true));
		$this->assertSame('confirmed', get_post_meta($booking_id, '_mhmrentiva_status', true));
		$this->assertSame('min_days_refused', $this->notice());
	}

	public function test_transfer_booking_edit_is_exempt(): void
	{
		$booking_id = $this->booking('confirmed', '2027-03-10', '2027-03-14', array( '_mhmrentiva_service_type' => 'transfer' ));

		$this->admin_save($booking_id, array( 'mhmrentiva_edit_dropoff_date' => '2027-03-11' ));

		$this->assertSame('2027-03-11', get_post_meta($booking_id, '_mhmrentiva_dropoff_date', true));
		$this->assertSame('', $this->notice());
		$this->assertSame(array(), $this->override_notes($booking_id));
	}

	public function test_rental_window_changed_ignores_status(): void
	{
		$booking_id = $this->booking('cancelled', '2027-03-10', '2027-03-12');

		$this->assertFalse(BookingMeta::rental_window_changed($booking_id, $this->vehicle_id, '2027-03-10', '10:00', '2027-03-12', '10:00'));
		$this->assertFalse(BookingMeta::rental_window_changed($booking_id, 0, '2027-03-10', '10:00', '2027-03-12', '10:00'), 'No vehicle posted: the stored one.');
		$this->assertTrue(BookingMeta::rental_window_changed($booking_id, $this->vehicle_id, '2027-03-10', '11:00', '2027-03-12', '10:00'));
		$this->assertTrue(BookingMeta::rental_window_changed($booking_id, $this->vehicle('Other'), '2027-03-10', '10:00', '2027-03-12', '10:00'));
	}

	public function test_refused_edit_notice_names_the_override(): void
	{
		$booking_id = $this->booking('confirmed', '2027-03-10', '2027-03-14');
		$this->admin_save($booking_id, array( 'mhmrentiva_edit_dropoff_date' => '2027-03-11' ));

		$saved_pagenow      = $GLOBALS['pagenow'] ?? null;
		$saved_post         = $GLOBALS['post'] ?? null;
		$GLOBALS['pagenow'] = 'post.php';
		$GLOBALS['post']    = get_post($booking_id);
		try {
			ob_start();
			BookingMeta::show_admin_notices();
			$html = (string) ob_get_clean();
		} finally {
			$GLOBALS['pagenow'] = $saved_pagenow;
			$GLOBALS['post']    = $saved_post;
		}

		$this->assertStringContainsString('notice-error', $html);
		$this->assertStringContainsString('Save outside the rental rules', $html);
	}

	public function test_override_checkbox_on_every_admin_form(): void
	{
		$booking = get_post($this->booking('confirmed', '2027-03-10', '2027-03-14'));

		foreach (array(
			'edit box'      => array( BookingEditMetaBox::class, 'render' ),
			'booking meta'  => array( BookingMeta::class, 'render_meta_box' ),
			'manual create' => array( ManualBookingMetaBox::class, 'render' ),
		) as $where => $render) {
			ob_start();
			call_user_func($render, $booking);
			$html = (string) ob_get_clean();

			$this->assertMatchesRegularExpression('/<input type="checkbox" id="mhmrentiva_rules_override" name="mhmrentiva_rules_override" value="1">/', $html, $where);
			$this->assertGreaterThan(strpos($html, 'dropoff_time'), strpos($html, 'mhmrentiva_rules_override'), $where . ': below the date fields.');
		}
	}

	public function test_posted_accepts_only_the_box_value(): void
	{
		$this->assertTrue(RuleOverride::posted(array( RuleOverride::FIELD => '1' )));
		$this->assertFalse(RuleOverride::posted(array( RuleOverride::FIELD => 'on' )));
		$this->assertFalse(RuleOverride::posted(array( RuleOverride::FIELD => array( '1' ) )));
		$this->assertFalse(RuleOverride::posted(array()));
	}

	public function test_history_labels_name_the_rule_entries(): void
	{
		$note = BookingMeta::get_history_type_label('note');

		$this->assertNotSame($note, BookingMeta::get_history_type_label('rule_override'));
		$this->assertNotSame($note, BookingMeta::get_history_type_label('rule_changed'));
	}
}
