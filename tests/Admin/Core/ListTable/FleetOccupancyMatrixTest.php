<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Core\ListTable;

use MHMRentiva\Admin\Core\ListTable\FleetOccupancyMatrix;
use MHMRentiva\Admin\Core\Utilities\OccupancyMapService;
use WP_UnitTestCase;

/**
 * Faz 2 Task 4 — the shared FleetOccupancyMatrix renderer both the Vehicles
 * Calendar face (this task) and, from Task 5, the Bookings Calendar face
 * paint through.
 *
 * @covers \MHMRentiva\Admin\Core\ListTable\FleetOccupancyMatrix
 */
final class FleetOccupancyMatrixTest extends WP_UnitTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        OccupancyMapService::reset_memo();
    }

    public function tearDown(): void
    {
        OccupancyMapService::reset_memo();
        OccupancyMapService::invalidate();
        parent::tearDown();
    }

    private function makeVehicle(): \WP_Post
    {
        $id = self::factory()->post->create( array( 'post_type' => 'mhmrentiva_vehicle' ) );
        return get_post( $id );
    }

    private function makeBooking( int $vehicle_id, string $status, string $pickup, string $dropoff ): int
    {
        $booking = self::factory()->post->create( array( 'post_type' => 'mhmrentiva_booking' ) );
        update_post_meta( $booking, '_mhmrentiva_status', $status );
        update_post_meta( $booking, '_mhmrentiva_vehicle_id', $vehicle_id );
        update_post_meta( $booking, '_mhmrentiva_pickup_date', $pickup );
        update_post_meta( $booking, '_mhmrentiva_dropoff_date', $dropoff );
        // Non-WC customer fields set directly so BookingQueryHelper never
        // reaches its WooCommerce fallback branch (declared query-budget
        // exception; these tests deliberately avoid it).
        update_post_meta( $booking, '_mhmrentiva_customer_first_name', 'Ada' );
        update_post_meta( $booking, '_mhmrentiva_customer_last_name', 'Lovelace' );
        update_post_meta( $booking, '_mhmrentiva_customer_email', 'ada@example.test' );
        update_post_meta( $booking, '_mhmrentiva_customer_phone', '+90 555 000 0000' );
        return $booking;
    }

    private function render( array $vehicles, int $month, int $year, array $opts = array() ): string
    {
        ob_start();
        FleetOccupancyMatrix::render( $vehicles, $month, $year, $opts );
        return (string) ob_get_clean();
    }

    // --- Test 1: filter-then-reduce (the spec-audit BLOCKER fix) ----------

    public function test_no_filter_the_stronger_status_wins_the_cell(): void
    {
        $vehicle = $this->makeVehicle();
        $month   = (int) gmdate( 'n' );
        $year    = (int) gmdate( 'Y' );
        $day     = sprintf( '%04d-%02d-15', $year, $month );

        $this->makeBooking( $vehicle->ID, 'pending', $day, $day );
        $this->makeBooking( $vehicle->ID, 'confirmed', $day, $day );

        $html = $this->render( array( $vehicle ), $month, $year );

        $this->assertMatchesRegularExpression( '/class="day-cell booked status-confirmed"/', $html );
    }

    public function test_filter_statuses_preserves_raw_data_pending_survives_the_filter(): void
    {
        $vehicle = $this->makeVehicle();
        $month   = (int) gmdate( 'n' );
        $year    = (int) gmdate( 'Y' );
        $day     = sprintf( '%04d-%02d-15', $year, $month );

        $this->makeBooking( $vehicle->ID, 'pending', $day, $day );
        $this->makeBooking( $vehicle->ID, 'confirmed', $day, $day );

        $html = $this->render( array( $vehicle ), $month, $year, array( 'filter_statuses' => array( 'pending' ) ) );

        // The raw pending entry survives the filter even though it lost the
        // unfiltered precedence race against 'confirmed' above — filtering
        // happens BEFORE reduce(), not the other way round.
        $this->assertMatchesRegularExpression( '/class="day-cell booked status-pending"/', $html );
        // The legend always lists every status (including 'confirmed'); the
        // assertion that matters is that no CELL is painted confirmed.
        $this->assertDoesNotMatchRegularExpression( '/class="day-cell booked status-confirmed"/', $html );
    }

    // --- Fix round 1, Critical #1: multi-booking popup payload --------------
    // Binding acceptance criterion: "on a day with multiple bookings, the
    // popup lists ALL of them." The cell still PAINTS the reduce() winner's
    // color, but the popup payload (the 'bookings' JSON attribute
    // booking-popup.js's showSingleBooking()/showMultiBooking() read) must
    // carry every booking touching that cell, post-filter.

    public function test_multi_booking_cell_payload_contains_every_booking_id(): void
    {
        $vehicle = $this->makeVehicle();
        $month   = (int) gmdate( 'n' );
        $year    = (int) gmdate( 'Y' );
        $day     = sprintf( '%04d-%02d-15', $year, $month );

        $pending_id   = $this->makeBooking( $vehicle->ID, 'pending', $day, $day );
        $confirmed_id = $this->makeBooking( $vehicle->ID, 'confirmed', $day, $day );

        $html = $this->render( array( $vehicle ), $month, $year );

        $this->assertStringContainsString( '&quot;booking_id&quot;:' . $pending_id, $html );
        $this->assertStringContainsString( '&quot;booking_id&quot;:' . $confirmed_id, $html );
    }

    public function test_multi_booking_cell_payload_is_filtered_by_filter_statuses(): void
    {
        $vehicle = $this->makeVehicle();
        $month   = (int) gmdate( 'n' );
        $year    = (int) gmdate( 'Y' );
        $day     = sprintf( '%04d-%02d-15', $year, $month );

        $pending_id   = $this->makeBooking( $vehicle->ID, 'pending', $day, $day );
        $confirmed_id = $this->makeBooking( $vehicle->ID, 'confirmed', $day, $day );

        $html = $this->render( array( $vehicle ), $month, $year, array( 'filter_statuses' => array( 'pending' ) ) );

        $this->assertStringContainsString( '&quot;booking_id&quot;:' . $pending_id, $html );
        $this->assertStringNotContainsString( '&quot;booking_id&quot;:' . $confirmed_id, $html );
    }

    // --- Popup values are display strings, not raw meta ---------------------
    //
    // The popup printed the stored meta as-is: a total of "237.6" with no
    // currency, ISO dates, and no pickup/return time at all (the times were
    // never put into the JSON the popup reads). Every value the popup shows
    // is formatted here, by the site's own date/time format and the shop's
    // price format, so the screen reads like every other admin screen.

    private function popupPayload( string $html ): array
    {
        $this->assertSame( 1, preg_match( '/data-bookings="([^"]*)"/', $html, $m ), 'the cell carries a bookings payload' );
        $decoded = json_decode( html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' ), true );
        $this->assertIsArray( $decoded );
        return $decoded[0];
    }

    public function test_popup_payload_carries_formatted_price_dates_and_times(): void
    {
        update_option( 'date_format', 'F j, Y' );
        update_option( 'time_format', 'g:i a' );

        $vehicle = $this->makeVehicle();
        $month   = (int) gmdate( 'n' );
        $year    = (int) gmdate( 'Y' );
        $pickup  = sprintf( '%04d-%02d-10', $year, $month );
        $dropoff = sprintf( '%04d-%02d-12', $year, $month );
        $booking = $this->makeBooking( $vehicle->ID, 'confirmed', $pickup, $dropoff );
        update_post_meta( $booking, '_mhmrentiva_total_price', '237.6' );
        update_post_meta( $booking, '_mhmrentiva_start_time', '09:00' );
        update_post_meta( $booking, '_mhmrentiva_end_time', '18:30' );

        wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
        $payload = $this->popupPayload( $this->render( array( $vehicle ), $month, $year ) );

        $this->assertSame( \MHMRentiva\Admin\Core\CurrencyHelper::format_price( 237.6, 2 ), $payload['total_price'] );
        $this->assertStringContainsString( '237', $payload['total_price'] );
        $this->assertNotSame( '237.6', $payload['total_price'] );
        $this->assertSame( mysql2date( 'F j, Y', $pickup ), $payload['start_date'] );
        $this->assertSame( mysql2date( 'F j, Y', $dropoff ), $payload['end_date'] );
        $this->assertSame( '9:00 am', $payload['start_time'] );
        $this->assertSame( '6:30 pm', $payload['end_time'] );
    }

    public function test_popup_payload_leaves_missing_time_and_price_empty(): void
    {
        $vehicle = $this->makeVehicle();
        $month   = (int) gmdate( 'n' );
        $year    = (int) gmdate( 'Y' );
        $day     = sprintf( '%04d-%02d-15', $year, $month );
        $this->makeBooking( $vehicle->ID, 'confirmed', $day, $day );

        wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
        $payload = $this->popupPayload( $this->render( array( $vehicle ), $month, $year ) );

        $this->assertSame( '', $payload['total_price'] );
        $this->assertSame( '', $payload['start_time'] );
        $this->assertSame( '', $payload['end_time'] );
    }

    /**
     * Impossible stored values (a zero date, a rolled-over day, a US-style
     * date, an out-of-range time) are shown as stored, never turned into a
     * real-looking but wrong date or time.
     *
     * @dataProvider impossibleValues
     */
    public function test_popup_formatters_show_impossible_values_as_stored( string $method, string $stored ): void
    {
        update_option( 'date_format', 'F j, Y' );
        update_option( 'time_format', 'g:i a' );

        $formatter = new \ReflectionMethod( FleetOccupancyMatrix::class, $method );

        $this->assertSame( $stored, $formatter->invoke( null, $stored ) );
    }

    public static function impossibleValues(): array
    {
        return array(
            'zero date'            => array( 'format_date', '0000-00-00' ),
            'february 31'          => array( 'format_date', '2026-02-31' ),
            'day-first date'       => array( 'format_date', '05/11/2026' ),
            'hour 25'              => array( 'format_time', '25:99' ),
            'hour 24'              => array( 'format_time', '24:00' ),
            'zero post date'       => array( 'format_datetime', '0000-00-00 00:00:00' ),
            'rolled-over datetime' => array( 'format_datetime', '2026-02-31 10:00:00' ),
        );
    }

    // --- Test 2: PII gate ---------------------------------------------------
    //
    // The gate is the BOOKING post type's own edit_others_posts capability,
    // which this plugin maps to `manage_options` — not core's
    // edit_others_posts, which a stock Editor holds. That distinction is not
    // academic: the Vehicles CPT uses the default `post` caps, so an Editor
    // can open edit.php?post_type=mhmrentiva_vehicle, switch to the Calendar
    // face and would otherwise read every customer's name/e-mail/phone out
    // of the HTML source (final review, finding I5).

    public function test_customer_fields_are_absent_for_an_editor(): void
    {
        $vehicle = $this->makeVehicle();
        $month   = (int) gmdate( 'n' );
        $year    = (int) gmdate( 'Y' );
        $day     = sprintf( '%04d-%02d-15', $year, $month );
        $this->makeBooking( $vehicle->ID, 'confirmed', $day, $day );

        $editor = self::factory()->user->create( array( 'role' => 'editor' ) );
        wp_set_current_user( $editor );

        // Premise: this role DOES hold core's edit_others_posts — the
        // capability the gate used to ask for — and does NOT hold the
        // booking type's mapping of it.
        $this->assertTrue( current_user_can( 'edit_others_posts' ) );
        $this->assertFalse( current_user_can( 'manage_options' ) );

        $html = $this->render( array( $vehicle ), $month, $year );

        $this->assertStringNotContainsString( 'data-customer-name', $html );
        $this->assertStringNotContainsString( 'data-customer-email', $html );
        $this->assertStringNotContainsString( 'data-customer-phone', $html );
        $this->assertStringNotContainsString( 'Ada', $html );
        $this->assertStringNotContainsString( 'ada@example.test', $html );
        // The badge/dates payload is still there.
        $this->assertStringContainsString( 'data-booking-id', $html );
        $this->assertStringContainsString( 'data-status=', $html );
        $this->assertStringContainsString( 'data-start-date', $html );
        $this->assertStringContainsString( 'data-end-date', $html );
    }

    public function test_customer_fields_are_absent_for_an_author(): void
    {
        $vehicle = $this->makeVehicle();
        $month   = (int) gmdate( 'n' );
        $year    = (int) gmdate( 'Y' );
        $day     = sprintf( '%04d-%02d-15', $year, $month );
        $this->makeBooking( $vehicle->ID, 'confirmed', $day, $day );

        wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
        $html = $this->render( array( $vehicle ), $month, $year );

        $this->assertStringNotContainsString( 'data-customer-name', $html );
        $this->assertStringNotContainsString( 'ada@example.test', $html );
    }

    public function test_customer_fields_are_present_for_an_administrator(): void
    {
        $vehicle = $this->makeVehicle();
        $month   = (int) gmdate( 'n' );
        $year    = (int) gmdate( 'Y' );
        $day     = sprintf( '%04d-%02d-15', $year, $month );
        $this->makeBooking( $vehicle->ID, 'confirmed', $day, $day );

        wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
        $html = $this->render( array( $vehicle ), $month, $year );

        $this->assertStringContainsString( 'data-customer-name="Ada Lovelace"', $html );
        $this->assertStringContainsString( 'data-customer-email="ada@example.test"', $html );
    }

    /**
     * I4: the boundary is "never read", not "read then drop". With the gate
     * closed the customer lookup must not run at all — so a booking whose
     * customer meta is absent (the shape that sends
     * BookingQueryHelper::getBookingCustomerInfo() into its wc_get_order()
     * / get_userdata() fallbacks) must cost no extra query per booking.
     */
    public function test_no_customer_lookup_queries_when_the_gate_is_closed(): void
    {
        global $wpdb;

        $vehicle = $this->makeVehicle();
        $month   = (int) gmdate( 'n' );
        $year    = (int) gmdate( 'Y' );
        $day     = sprintf( '%04d-%02d-15', $year, $month );

        // Bookings with NO customer meta at all: the fallback-triggering shape.
        for ( $i = 0; $i < 4; $i++ ) {
            $booking = self::factory()->post->create( array( 'post_type' => 'mhmrentiva_booking' ) );
            update_post_meta( $booking, '_mhmrentiva_status', 'confirmed' );
            update_post_meta( $booking, '_mhmrentiva_vehicle_id', $vehicle->ID );
            update_post_meta( $booking, '_mhmrentiva_pickup_date', $day );
            update_post_meta( $booking, '_mhmrentiva_dropoff_date', $day );
            update_post_meta( $booking, '_mhmrentiva_customer_user_id', self::factory()->user->create() );
            clean_post_cache( $booking );
        }

        wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

        OccupancyMapService::reset_memo();
        OccupancyMapService::invalidate();
        wp_cache_flush();
        $before = $wpdb->num_queries;
        $html   = $this->render( array( $vehicle ), $month, $year );
        $closed = $wpdb->num_queries - $before;

        $this->assertStringNotContainsString( 'data-customer-name', $html );

        wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
        OccupancyMapService::reset_memo();
        OccupancyMapService::invalidate();
        wp_cache_flush();
        $before = $wpdb->num_queries;
        $this->render( array( $vehicle ), $month, $year );
        $open = $wpdb->num_queries - $before;

        $this->assertLessThan(
            $open,
            $closed,
            "A closed PII gate must skip the customer lookup entirely (closed={$closed}, open={$open})."
        );
    }

    // --- Test 3: blocked beats booking --------------------------------------

    public function test_blocked_day_wins_over_a_booking_on_the_same_cell(): void
    {
        $vehicle = $this->makeVehicle();
        $month   = (int) gmdate( 'n' );
        $year    = (int) gmdate( 'Y' );
        $day     = sprintf( '%04d-%02d-15', $year, $month );

        $this->makeBooking( $vehicle->ID, 'confirmed', $day, $day );
        update_post_meta( $vehicle->ID, '_mhmrentiva_blocked_dates', wp_json_encode( array( $day ) ) );

        $html = $this->render( array( $vehicle ), $month, $year );

        $this->assertMatchesRegularExpression( '/class="day-cell blocked-day"[^>]*>/', $html );
        $this->assertDoesNotMatchRegularExpression( '/class="day-cell booked status-confirmed"/', $html );
    }

    // --- in_progress gets its own class, not a fallback to pending ---------

    public function test_in_progress_gets_its_own_status_class(): void
    {
        $vehicle = $this->makeVehicle();
        $month   = (int) gmdate( 'n' );
        $year    = (int) gmdate( 'Y' );
        $day     = sprintf( '%04d-%02d-15', $year, $month );
        $this->makeBooking( $vehicle->ID, 'in_progress', $day, $day );

        $html = $this->render( array( $vehicle ), $month, $year );

        $this->assertStringContainsString( 'status-in_progress', $html );
    }

    // --- Legend vocabulary --------------------------------------------------

    public function test_legend_carries_the_canonical_vocabulary(): void
    {
        $vehicle = $this->makeVehicle();
        $html    = $this->render( array( $vehicle ), (int) gmdate( 'n' ), (int) gmdate( 'Y' ) );

        $this->assertStringContainsString( '>Available<', $html );
        $this->assertStringContainsString( '>Pending<', $html );
        $this->assertStringContainsString( '>Confirmed<', $html );
        $this->assertStringContainsString( '>In Progress<', $html );
        $this->assertStringContainsString( '>Completed<', $html );
        $this->assertStringContainsString( '>Blocked Day<', $html );
    }

    // --- Test 4: month nav preserves view + filters -------------------------

    public function test_month_nav_links_preserve_the_calendar_view_and_current_filters(): void
    {
        $this->go_to( admin_url( 'edit.php?post_type=mhmrentiva_vehicle&mhmrentiva_view=calendar&mhmrentiva_lifecycle_filter=active' ) );

        $vehicle = $this->makeVehicle();
        $html    = $this->render( array( $vehicle ), 6, 2026 );

        $this->assertMatchesRegularExpression( '/href="[^"]*mhmrentiva_view=calendar[^"]*"[^>]*prev-btn/', $html );
        $this->assertMatchesRegularExpression( '/href="[^"]*mhmrentiva_lifecycle_filter=active[^"]*"[^>]*prev-btn/', $html );
        $this->assertMatchesRegularExpression( '/href="[^"]*mhmrentiva_view=calendar[^"]*"[^>]*next-btn/', $html );
        $this->assertStringContainsString( 'mhmrentiva_month=7', $html );
        $this->assertStringContainsString( 'mhmrentiva_month=5', $html );
    }

    public function test_month_nav_rolls_over_the_year_at_january_and_december(): void
    {
        $vehicle = $this->makeVehicle();
        $html    = $this->render( array( $vehicle ), 1, 2026 );

        $this->assertStringContainsString( 'mhmrentiva_month=12', $html );
        $this->assertStringContainsString( 'mhmrentiva_year=2025', $html );
    }

    // --- Test 5: query budget is constant, not O(n) -------------------------
    //
    // Fix round 1, Critical #2: the fixture factory's wp_insert_post() calls
    // incidentally warm the post OBJECT cache (as opposed to the meta cache
    // this class explicitly primes), which used to make this test pass even
    // though get_post_field('post_date', ...) in production hits a cold
    // cache -- one query per distinct booking. clean_post_cache() on every
    // booking id before measuring removes that false-green: the assertion
    // now actually exercises the cold-cache path _prime_post_caches() fixes.

    public function test_query_budget_does_not_scale_with_vehicle_count(): void
    {
        global $wpdb;

        $month = (int) gmdate( 'n' );
        $year  = (int) gmdate( 'Y' );
        $day   = sprintf( '%04d-%02d-15', $year, $month );

        $small           = array( $this->makeVehicle(), $this->makeVehicle() );
        $small_bookings  = array();
        foreach ( $small as $v ) {
            $small_bookings[] = $this->makeBooking( $v->ID, 'confirmed', $day, $day );
        }
        foreach ( $small_bookings as $bid ) {
            clean_post_cache( $bid );
        }

        OccupancyMapService::reset_memo();
        OccupancyMapService::invalidate();
        // invalidate() is a raw SQL DELETE on wp_options (documented limit
        // in its own docblock) -- it does not evict the in-memory
        // 'options' object-cache group get_transient()/get_option() read
        // from. Without a full flush, a second get_map() call for this
        // SAME date window (both scenarios share one calendar month) would
        // read the first scenario's now-stale cached transient instead of
        // re-querying, making the two measurements incomparable.
        wp_cache_flush();
        $before_small = $wpdb->num_queries;
        $this->render( $small, $month, $year );
        $queries_small = $wpdb->num_queries - $before_small;

        $large          = array();
        $large_bookings = array();
        for ( $i = 0; $i < 5; $i++ ) {
            $v                = $this->makeVehicle();
            $large[]          = $v;
            $large_bookings[] = $this->makeBooking( $v->ID, 'confirmed', $day, $day );
        }
        foreach ( $large_bookings as $bid ) {
            clean_post_cache( $bid );
        }

        OccupancyMapService::reset_memo();
        OccupancyMapService::invalidate();
        wp_cache_flush();
        $before_large = $wpdb->num_queries;
        $this->render( $large, $month, $year );
        $queries_large = $wpdb->num_queries - $before_large;

        $this->assertLessThanOrEqual(
            $queries_small + 1,
            $queries_large,
            "Query count must not scale with vehicle/booking count (small={$queries_small}, large={$queries_large})."
        );
    }

    // --- enable_block_toggle / show_plate opts -------------------------------

    public function test_block_toggle_data_attributes_are_withheld_when_disabled(): void
    {
        $vehicle = $this->makeVehicle();
        $html    = $this->render( array( $vehicle ), (int) gmdate( 'n' ), (int) gmdate( 'Y' ), array( 'enable_block_toggle' => false ) );

        $this->assertStringNotContainsString( 'data-vehicle-id', $html );
    }

    public function test_block_toggle_data_attributes_are_present_when_enabled(): void
    {
        $vehicle = $this->makeVehicle();
        $html    = $this->render( array( $vehicle ), (int) gmdate( 'n' ), (int) gmdate( 'Y' ), array( 'enable_block_toggle' => true ) );

        $this->assertStringContainsString( 'data-vehicle-id="' . $vehicle->ID . '"', $html );
    }

    public function test_plate_is_withheld_when_show_plate_is_false(): void
    {
        $vehicle = $this->makeVehicle();
        update_post_meta( $vehicle->ID, '_mhmrentiva_license_plate', '34 ZZ 999' );

        $html = $this->render( array( $vehicle ), (int) gmdate( 'n' ), (int) gmdate( 'Y' ), array( 'show_plate' => false ) );

        $this->assertStringNotContainsString( '34 ZZ 999', $html );
    }

    // --- Table marker class used by the negative-control test ---------------

    public function test_output_carries_the_matrix_table_marker_class(): void
    {
        $vehicle = $this->makeVehicle();
        $html    = $this->render( array( $vehicle ), (int) gmdate( 'n' ), (int) gmdate( 'Y' ) );

        $this->assertStringContainsString( 'mhm-occupancy-matrix', $html );
    }

    // --- Vehicles in use without a booking of their own -------------------

    private function hold( int $vehicle_id, string $day, string $label ): void
    {
        $start = (int) \MHMRentiva\Admin\Booking\Helpers\SiteTime::instant( $day, '10:00' );
        add_filter( 'mhmrentiva_vehicle_holds', static fn() => array( $vehicle_id => array( array( 'start' => $start, 'end' => $start + HOUR_IN_SECONDS, 'label' => $label ) ) ) );
    }

    public function test_a_held_day_names_its_use_and_opens_no_popup(): void
    {
        $vehicle = $this->makeVehicle();
        $this->hold( $vehicle->ID, '2027-05-15', 'Airport "line"' );
        // The global post must not leak into a cell that has no booking.
        $GLOBALS['post'] = get_post( self::factory()->post->create( array( 'post_date' => '2001-02-03 04:05:06' ) ) );

        $html = $this->render( array( $vehicle ), 5, 2027 );

        $this->assertSame( 1, preg_match_all( '/<td class="day-cell booked status-confirmed is-held"[^>]*>/', $html, $cells ) );
        $this->assertStringContainsString( 'title="Airport &quot;line&quot; · 15"', $cells[0][0] );
        $this->assertStringNotContainsString( 'data-booking', $cells[0][0] );
        $this->assertStringNotContainsString( '2001', $cells[0][0] );
    }

    public function test_a_held_day_without_a_label_shows_the_status(): void
    {
        $vehicle = $this->makeVehicle();
        $this->hold( $vehicle->ID, '2027-05-15', '' );

        $this->assertStringContainsString( 'is-held" title="Confirmed · 15"', $this->render( array( $vehicle ), 5, 2027 ) );
    }

    public function test_a_held_day_with_a_booking_opens_the_booking(): void
    {
        $vehicle = $this->makeVehicle();
        $booking = $this->makeBooking( $vehicle->ID, 'pending', '2027-05-15', '2027-05-15' );
        $this->hold( $vehicle->ID, '2027-05-15', 'Airport line' );

        $html = $this->render( array( $vehicle ), 5, 2027 );

        $this->assertSame( 1, preg_match( '/<td class="day-cell booked status-confirmed"[^>]*>/', $html, $cell ) );
        $this->assertStringContainsString( 'data-booking-id="' . $booking . '"', $cell[0] );
        $this->assertStringContainsString( 'data-booking-popup', $cell[0] );
        $this->assertStringContainsString( 'Airport line', $cell[0], 'The tooltip still says what else takes the day.' );
        $this->assertStringNotContainsString( '&quot;booking_id&quot;:0', $cell[0] );
    }

    public function test_a_status_filter_shows_bookings_only(): void
    {
        $vehicle = $this->makeVehicle();
        $this->hold( $vehicle->ID, '2027-05-15', 'Airport line' );

        $html = $this->render( array( $vehicle ), 5, 2027, array( 'filter_statuses' => array( 'confirmed' ) ) );

        $this->assertStringNotContainsString( 'is-held', $html );
    }

    public function test_a_use_that_wins_the_color_leaves_the_attrs_to_the_strongest_booking(): void
    {
        $vehicle = $this->makeVehicle();
        $this->makeBooking( $vehicle->ID, 'completed', '2027-05-15', '2027-05-15' );
        $pending = $this->makeBooking( $vehicle->ID, 'pending', '2027-05-15', '2027-05-15' );
        $this->hold( $vehicle->ID, '2027-05-15', 'Airport line' );

        $html = $this->render( array( $vehicle ), 5, 2027 );

        $this->assertSame( 1, preg_match( '/<td class="day-cell booked status-confirmed"[^>]*>/', $html, $cell ) );
        $this->assertStringContainsString( 'data-booking-id="' . $pending . '"', $cell[0] );
        $this->assertStringContainsString( 'data-status="pending"', $cell[0] );
        $this->assertStringContainsString( 'title="' . \MHMRentiva\Admin\Booking\Core\Status::get_label( 'pending' ) . ', Airport line · 15"', $cell[0] );
    }
}
