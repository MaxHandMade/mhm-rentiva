<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Unit\REST;

use MHMRentiva\Admin\Booking\Helpers\BookingConflicts;
use MHMRentiva\Admin\Booking\Helpers\SiteTime;
use MHMRentiva\Admin\REST\BlockedDates;
use MHMRentiva\Admin\Vehicle\Meta\BlockedDatesMetaBox;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * WP.org T7 — the blocked-dates read used to live on `admin-ajax.php` behind a
 * `wp_ajax_nopriv_` registration, which meant the only thing that could describe
 * its "anyone may call this" intent was a `phpcs:ignore` comment on the `$_GET`
 * read. That is a suppression, not a design statement.
 *
 * The route below says the same thing in code a reviewer can read: an explicit
 * `__return_true` permission_callback with the reason next to it. These tests
 * pin that contract — the route exists, it is deliberately public, and the
 * removed AJAX actions do not come back.
 */
final class BlockedDatesTest extends WP_UnitTestCase
{
    private const ROUTE = '/mhm-rentiva/v1/vehicles/(?P<id>\d+)/blocked-dates';

    private static WP_REST_Server $server;

    public function setUp(): void
    {
        parent::setUp();

        add_action( 'rest_api_init', array( BlockedDates::class, 'register_routes' ) );
        global $wp_rest_server;
        $wp_rest_server = new WP_REST_Server();
        self::$server   = $wp_rest_server;
        do_action( 'rest_api_init', self::$server );
    }

    public function tearDown(): void
    {
        remove_action( 'rest_api_init', array( BlockedDates::class, 'register_routes' ) );
        global $wp_rest_server;
        $wp_rest_server = null;
        parent::tearDown();
    }

    public function test_blocked_dates_route_is_intentionally_public(): void
    {
        $routes = self::$server->get_routes();

        $this->assertArrayHasKey( self::ROUTE, $routes );
        $this->assertSame(
            '__return_true',
            $routes[ self::ROUTE ][0]['permission_callback'],
            'The public availability calendar depends on this route being reachable logged-out; the intent must be declared, not implied.'
        );
    }

    public function test_route_returns_the_vehicles_blocked_dates_to_a_logged_out_visitor(): void
    {
        $vehicle_id = self::factory()->post->create( array( 'post_type' => 'mhmrentiva_vehicle' ) );
        update_post_meta( $vehicle_id, '_mhmrentiva_blocked_dates', wp_json_encode( array( '2026-09-01', '2026-09-02' ) ) );
        wp_set_current_user( 0 );

        $response = self::$server->dispatch( new WP_REST_Request( 'GET', '/mhm-rentiva/v1/vehicles/' . $vehicle_id . '/blocked-dates' ) );

        $this->assertSame( 200, $response->get_status() );
        $this->assertSame(
            array(
                'success' => true,
                'data'    => array( '2026-09-01', '2026-09-02' ),
                // Both days are past: the day states start at the site's today.
                'states'  => array(),
            ),
            $response->get_data()
        );
    }

    /**
     * The booking form's calendar greys out what the vehicle page shows as taken:
     * the same day states (BookingConflicts::calendar_day_states), from the site's
     * today to the end of the advance-booking window.
     */
    public function test_route_serves_the_day_states_the_vehicle_page_shows(): void
    {
        $vehicle_id = $this->public_vehicle();
        $today      = wp_date( 'Y-m-d' );
        $day        = static fn ( int $n ): string => gmdate( 'Y-m-d', (int) strtotime( $today . ' +' . $n . ' days' ) );
        $this->booking( $vehicle_id, 'confirmed', $day( 5 ), '10:00', $day( 8 ), '10:00' );
        update_post_meta( $vehicle_id, '_mhmrentiva_blocked_dates', wp_json_encode( array( $day( 12 ) ) ) );
        wp_set_current_user( 0 );

        $states = $this->dispatch_states( $vehicle_id );

        $this->assertSame( BookingConflicts::calendar_day_states( $vehicle_id, $today, $day( 365 ) ), $states );
        $this->assertSame( 'booked', $states[ $day( 6 ) ]['state'] ?? null, 'A day inside the booking is taken.' );
        $this->assertSame( 'closed', $states[ $day( 12 ) ]['state'] ?? null, 'A day blocked by hand is closed.' );
        $this->assertArrayNotHasKey( $day( 3 ), $states, 'A free day is absent.' );
    }

    public function test_day_states_stop_at_the_advance_booking_window(): void
    {
        $vehicle_id = $this->public_vehicle();
        $today      = wp_date( 'Y-m-d' );
        $day        = static fn ( int $n ): string => gmdate( 'Y-m-d', (int) strtotime( $today . ' +' . $n . ' days' ) );
        update_option( 'mhmrentiva_settings', array( 'mhmrentiva_vehicle_advance_booking_days' => 30 ) );
        $this->booking( $vehicle_id, 'confirmed', $day( 20 ), '10:00', $day( 22 ), '10:00' );
        $this->booking( $vehicle_id, 'confirmed', $day( 40 ), '10:00', $day( 42 ), '10:00' );

        $states = $this->dispatch_states( $vehicle_id );

        $this->assertArrayHasKey( $day( 21 ), $states );
        $this->assertArrayNotHasKey( $day( 41 ), $states, 'Nothing past the window the form lets a customer pick.' );
        foreach ( array_keys( $states ) as $date ) {
            $this->assertGreaterThanOrEqual( $today, $date );
            $this->assertLessThanOrEqual( $day( 30 ), $date );
        }
    }

    private function public_vehicle(): int
    {
        $id = (int) self::factory()->post->create( array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish' ) );
        update_post_meta( $id, '_mhmrentiva_vehicle_status', 'active' );
        return $id;
    }

    private function booking( int $vehicle_id, string $status, string $from, string $from_time, string $to, string $to_time ): void
    {
        $id = (int) self::factory()->post->create( array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ) );
        update_post_meta( $id, '_mhmrentiva_vehicle_id', $vehicle_id );
        update_post_meta( $id, '_mhmrentiva_status', $status );
        update_post_meta( $id, '_mhmrentiva_pickup_date', $from );
        update_post_meta( $id, '_mhmrentiva_pickup_time', $from_time );
        update_post_meta( $id, '_mhmrentiva_dropoff_date', $to );
        update_post_meta( $id, '_mhmrentiva_dropoff_time', $to_time );
        update_post_meta( $id, '_mhmrentiva_start_ts', (int) SiteTime::instant( $from, $from_time ) );
        update_post_meta( $id, '_mhmrentiva_end_ts', (int) SiteTime::instant( $to, $to_time ) );
    }

    /**
     * @return array<string, mixed>
     */
    private function dispatch_states( int $vehicle_id ): array
    {
        $response = self::$server->dispatch( new WP_REST_Request( 'GET', '/mhm-rentiva/v1/vehicles/' . $vehicle_id . '/blocked-dates' ) );
        $this->assertSame( 200, $response->get_status() );
        $data = $response->get_data();
        $this->assertArrayHasKey( 'states', $data );
        return (array) $data['states'];
    }

    public function test_route_rejects_an_id_that_is_not_a_vehicle(): void
    {
        $page_id = self::factory()->post->create( array( 'post_type' => 'page' ) );

        $response = self::$server->dispatch( new WP_REST_Request( 'GET', '/mhm-rentiva/v1/vehicles/' . $page_id . '/blocked-dates' ) );

        $this->assertSame( 404, $response->get_status() );
        $this->assertFalse( $response->get_data()['success'] );
    }

    /**
     * @return array<string, array{0: array<string, string>}>
     */
    public function nonPublicVehicleProvider(): array
    {
        return array(
            'draft'              => array( array( 'post_status' => 'draft' ) ),
            'pending'            => array( array( 'post_status' => 'pending' ) ),
            'private'            => array( array( 'post_status' => 'private' ) ),
            'trashed'            => array( array( 'post_status' => 'trash' ) ),
            // A scheduled post keeps post_status 'future' only when its date is
            // actually in the future; without that wp_insert_post() normalises it
            // to 'publish' and the case would pass while testing nothing.
            'future'             => array(
                array(
                    'post_status'   => 'future',
                    'post_date'     => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
                    'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
                ),
            ),
            'password protected' => array( array( 'post_status' => 'publish', 'post_password' => 'hunter2' ) ),
        );
    }

    /**
     * A vehicle with no page a logged-out visitor could read must not have its
     * schedule read either — otherwise the route's own "returns only what the
     * public vehicle page already shows" justification is false, and 200-vs-404
     * lets an anonymous caller enumerate unpublished vehicles.
     *
     * @dataProvider nonPublicVehicleProvider
     * @param array<string, string> $overrides
     */
    public function test_route_refuses_a_vehicle_with_no_public_page( array $overrides ): void
    {
        $vehicle_id = self::factory()->post->create( array_merge( array( 'post_type' => 'mhmrentiva_vehicle' ), $overrides ) );
        update_post_meta( $vehicle_id, '_mhmrentiva_blocked_dates', wp_json_encode( array( '2026-09-01' ) ) );
        wp_set_current_user( 0 );

        // Guard against a fixture that WordPress silently normalised into a
        // published post -- that would make the assertions below vacuous.
        $this->assertSame( $overrides['post_status'], get_post_status( $vehicle_id ) );

        $response = self::$server->dispatch( new WP_REST_Request( 'GET', '/mhm-rentiva/v1/vehicles/' . $vehicle_id . '/blocked-dates' ) );

        $this->assertSame( 404, $response->get_status() );
        $this->assertFalse( $response->get_data()['success'] );
        $this->assertStringNotContainsString( '2026-09-01', (string) wp_json_encode( $response->get_data() ) );
    }

    public function test_a_non_public_vehicle_is_refused_even_for_an_administrator(): void
    {
        // The gate is about what the route publishes, not about who is asking:
        // it has no permission_callback to fall back on, so it must not start
        // answering differently once a privileged session happens to exist.
        $vehicle_id = self::factory()->post->create( array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'draft' ) );
        wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

        $response = self::$server->dispatch( new WP_REST_Request( 'GET', '/mhm-rentiva/v1/vehicles/' . $vehicle_id . '/blocked-dates' ) );

        $this->assertSame( 404, $response->get_status() );
    }

    public function test_blocked_dates_are_no_longer_served_over_admin_ajax(): void
    {
        BlockedDatesMetaBox::register();

        $this->assertFalse(
            has_action( 'wp_ajax_mhmrentiva_get_blocked_dates' ),
            'The authenticated AJAX read was replaced by the REST route.'
        );
        $this->assertFalse(
            has_action( 'wp_ajax_nopriv_mhmrentiva_get_blocked_dates' ),
            'The nopriv AJAX read was replaced by the REST route; a nopriv action is the shape T7 objected to.'
        );
        $this->assertFalse(
            method_exists( BlockedDatesMetaBox::class, 'ajax_get_blocked_dates' ),
            'The AJAX callback must be gone, not merely unregistered.'
        );
    }
}
