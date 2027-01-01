<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Emails;

use MHMRentiva\Admin\Emails\Notifications\BookingNotifications;
use WP_UnitTestCase;

/**
 * A guest who creates an account at checkout got two welcome e-mails:
 * WooCommerce's "Your account has been created" (with the set-password link)
 * and Rentiva's own "Welcome to ...". Product decision 2026-11-18: when the
 * account was opened by WooCommerce, Rentiva's welcome is skipped -- unless
 * the shop switched WooCommerce's new-account e-mail off, in which case
 * Rentiva's is the only welcome the customer would get.
 *
 * @covers \MHMRentiva\Admin\Emails\Notifications\BookingNotifications
 */
final class WelcomeAfterWooCommerceAccountTest extends WP_UnitTestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $mails = array();

    public function setUp(): void
    {
        parent::setUp();
        if ( ! function_exists( 'WC' ) ) {
            $this->markTestSkipped( 'WooCommerce is not loaded in this run.' );
        }
        $this->mails = array();
        add_filter(
            'pre_wp_mail',
            function ( $short, array $atts ) {
                $this->mails[] = $atts;
                return true;
            },
            10,
            2
        );
    }

    private function customerWithBooking( string $email ): array
    {
        $user_id = self::factory()->user->create( array( 'role' => 'customer', 'user_email' => $email ) );
        $booking = self::factory()->post->create( array( 'post_type' => 'mhmrentiva_booking' ) );
        update_post_meta( $booking, '_mhmrentiva_customer_email', $email );
        update_post_meta( $booking, '_mhmrentiva_customer_first_name', 'Emma' );
        update_post_meta( $booking, '_mhmrentiva_customer_last_name', 'Thompson' );
        update_post_meta( $booking, '_mhmrentiva_customer_user_id', $user_id );
        return array( $user_id, $booking );
    }

    private function sendWelcome( int $booking_id ): void
    {
        $method = new \ReflectionMethod( BookingNotifications::class, 'send_welcome_if_applicable' );
        $method->invoke( null, $booking_id );
    }

    private function welcomeMailsTo( string $email ): int
    {
        return count(
            array_filter(
                $this->mails,
                static fn( array $m ) => in_array( $email, (array) $m['to'], true ) || $m['to'] === $email
            )
        );
    }

    public function test_the_hook_is_registered(): void
    {
        remove_all_actions( 'woocommerce_created_customer' );
        BookingNotifications::register();
        $this->assertNotFalse( has_action( 'woocommerce_created_customer', array( BookingNotifications::class, 'skip_welcome_for_woocommerce_account' ) ) );
    }

    public function test_no_rentiva_welcome_after_woocommerce_opened_the_account(): void
    {
        list( $user_id, $booking ) = $this->customerWithBooking( 'emma.thompson@example.com' );

        BookingNotifications::skip_welcome_for_woocommerce_account( $user_id );
        $this->sendWelcome( $booking );

        $this->assertSame( 0, $this->welcomeMailsTo( 'emma.thompson@example.com' ) );
    }

    public function test_rentiva_welcome_still_goes_when_woocommerce_new_account_mail_is_off(): void
    {
        add_filter( 'woocommerce_email_enabled_customer_new_account', '__return_false' );
        list( $user_id, $booking ) = $this->customerWithBooking( 'lucas.martin@example.com' );

        BookingNotifications::skip_welcome_for_woocommerce_account( $user_id );
        $this->sendWelcome( $booking );

        remove_filter( 'woocommerce_email_enabled_customer_new_account', '__return_false' );
        $this->assertSame( 1, $this->welcomeMailsTo( 'lucas.martin@example.com' ) );
    }

    public function test_a_member_is_welcomed_also_at_another_billing_address(): void
    {
        list( $user_id, $booking ) = $this->customerWithBooking( 'ada@example.com' );
        update_post_meta( $booking, '_mhmrentiva_customer_email', 'ada.work@example.com' );

        $this->sendWelcome( $booking );
        $this->sendWelcome( $booking );

        $this->assertSame( 1, $this->welcomeMailsTo( 'ada.work@example.com' ) );
        $this->assertSame( '1', get_user_meta( $user_id, '_mhmrentiva_welcome_sent', true ) );
    }

    public function test_the_welcome_is_counted_for_the_member_it_is_written_to(): void
    {
        list( $ada, $booking ) = $this->customerWithBooking( 'ada@example.com' );
        list( $ben )           = $this->customerWithBooking( 'ben@example.com' );
        update_post_meta( $booking, '_mhmrentiva_customer_email', 'ben@example.com' );

        $this->sendWelcome( $booking );

        $this->assertSame( 1, $this->welcomeMailsTo( 'ben@example.com' ) );
        $this->assertSame( '1', get_user_meta( $ben, '_mhmrentiva_welcome_sent', true ) );
        $this->assertSame( '', get_user_meta( $ada, '_mhmrentiva_welcome_sent', true ) );
    }

    /**
     * WooCommerce decides "is the new-account e-mail on?" with the new customer
     * set on the e-mail (woocommerce_email_enabled_customer_new_account gets
     * $this->object). A shop that switches it off for some customers must not
     * have them marked as welcomed by an answer asked without that customer:
     * they would get neither e-mail.
     */
    public function test_a_per_customer_switch_off_is_honoured(): void
    {
        list( $user_id, $booking ) = $this->customerWithBooking( 'olivia.brown@example.com' );
        $off_for_this_customer = static function ( $enabled, $object ) use ( $user_id ) {
            return ( $object instanceof \WP_User && $object->ID === $user_id ) ? false : $enabled;
        };
        add_filter( 'woocommerce_email_enabled_customer_new_account', $off_for_this_customer, 10, 2 );

        BookingNotifications::skip_welcome_for_woocommerce_account( $user_id );
        $this->sendWelcome( $booking );

        remove_filter( 'woocommerce_email_enabled_customer_new_account', $off_for_this_customer, 10 );
        $this->assertSame( 1, $this->welcomeMailsTo( 'olivia.brown@example.com' ) );
    }

    /**
     * WooCommerce sends only when the e-mail is enabled AND has a recipient
     * (WC_Email::send_notification()). A shop that empties the recipient for
     * a customer sends them nothing, so Rentiva's welcome must still go.
     */
    public function test_an_emptied_recipient_is_honoured(): void
    {
        list( $user_id, $booking ) = $this->customerWithBooking( 'daniel.weber@example.com' );
        $no_recipient = static function ( $recipient, $object ) use ( $user_id ) {
            return ( $object instanceof \WP_User && $object->ID === $user_id ) ? '' : $recipient;
        };
        add_filter( 'woocommerce_email_recipient_customer_new_account', $no_recipient, 10, 2 );

        BookingNotifications::skip_welcome_for_woocommerce_account( $user_id );
        $this->sendWelcome( $booking );

        remove_filter( 'woocommerce_email_recipient_customer_new_account', $no_recipient, 10 );
        $this->assertSame( 1, $this->welcomeMailsTo( 'daniel.weber@example.com' ) );
    }

    public function test_the_probe_leaves_woocommerces_own_email_object_untouched(): void
    {
        list( $user_id ) = $this->customerWithBooking( 'mateo.garcia@example.com' );
        $email  = WC()->mailer()->get_emails()['WC_Email_Customer_New_Account'];
        $before = $email->object;

        BookingNotifications::skip_welcome_for_woocommerce_account( $user_id );

        $this->assertSame( $before, $email->object );
    }

    public function test_a_customer_whose_account_woocommerce_did_not_open_is_welcomed(): void
    {
        list( , $booking ) = $this->customerWithBooking( 'sofia.rossi@example.com' );

        $this->sendWelcome( $booking );

        $this->assertSame( 1, $this->welcomeMailsTo( 'sofia.rossi@example.com' ) );
    }

    /** "Manage your bookings from your account" is no sentence for a guest. */
    public function test_a_guest_without_an_account_gets_no_welcome(): void
    {
        $booking = self::factory()->post->create( array( 'post_type' => 'mhmrentiva_booking' ) );
        update_post_meta( $booking, '_mhmrentiva_customer_email', 'guest.jones@example.com' );
        update_post_meta( $booking, '_mhmrentiva_customer_first_name', 'Grace' );

        $this->sendWelcome( $booking );

        $this->assertSame( 0, $this->welcomeMailsTo( 'guest.jones@example.com' ) );
    }
}
