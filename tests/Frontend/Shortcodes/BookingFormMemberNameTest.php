<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Frontend\Shortcodes;

use MHMRentiva\Admin\Frontend\Shortcodes\BookingForm;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\PricingCalendarFixture;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use ReflectionMethod;
use WP_Ajax_UnitTestCase;

/**
 * A member whose profile has no full name is named by what they write at
 * checkout, not by their user name ("Dear ayse.yilmaz Öztürk").
 *
 * @covers \MHMRentiva\Admin\Frontend\Shortcodes\BookingForm
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge
 */
final class BookingFormMemberNameTest extends WP_Ajax_UnitTestCase
{
	use WooCommerceFixtures;

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();
		BookingForm::register();
		$this->ensure_booking_product('1');
		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		wc_load_cart();
		WC()->cart->empty_cart();
		wc_clear_notices();
	}

	public function tearDown(): void
	{
		WC()->cart->empty_cart();
		wc_clear_notices();
		wp_set_current_user(0);
		parent::tearDown();
	}

	/** @return array<string, array{0: array{0: string, 1: string}, 1: array{0: string, 1: string}}> Profile, name on the booking. */
	public function profiles(): array
	{
		return array(
			'no name'        => array( array( '', '' ), array( 'Ayşe', 'Öztürk' ) ),
			'last name only' => array( array( '', 'Yılmaz' ), array( 'Ayşe', 'Öztürk' ) ),
			'first only'     => array( array( 'Fatma', '' ), array( 'Ayşe', 'Öztürk' ) ),
			'whole name'     => array( array( 'Fatma', 'Yılmaz' ), array( 'Fatma', 'Yılmaz' ) ),
		);
	}

	/**
	 * @dataProvider profiles
	 * @param array{0: string, 1: string} $profile
	 * @param array{0: string, 1: string} $expected
	 */
	public function test_a_member_is_named_by_a_whole_profile_else_by_checkout(array $profile, array $expected): void
	{
		foreach (array( 'customer', 'administrator' ) as $role) {
			WC()->cart->empty_cart();
			$member = (int) self::factory()->user->create(array( 'role' => $role, 'user_login' => $role . '.yilmaz', 'display_name' => 'Ayşe Y.', 'first_name' => $profile[0], 'last_name' => $profile[1] ));
			wp_set_current_user($member);

			$snapshot = $this->submitted();
			$whole    = 'Fatma Yılmaz' === implode(' ', $profile) ? 'Fatma Yılmaz' : '';
			$this->assertSame(array( $whole, '' === $whole ? '' : 'Fatma' ), array( $snapshot['customer_name'], $snapshot['customer_first_name'] ), $role);

			$booking = $this->at_checkout($snapshot, $member, 'Ayşe', 'Öztürk');
			$this->assertSame(array( $expected[0], $expected[1], implode(' ', $expected) ), array( $booking['customer_first_name'], $booking['customer_last_name'], $booking['customer_name'] ), $role);
		}
	}

	public function test_a_cart_from_before_loses_its_user_name_at_checkout(): void
	{
		$member  = (int) self::factory()->user->create(array( 'display_name' => 'ayse.yilmaz' ));
		$booking = $this->at_checkout(array( 'customer_first_name' => 'ayse.yilmaz', 'customer_last_name' => '', 'customer_name' => 'ayse.yilmaz', 'customer_user_id' => $member ), $member, 'Ayşe', 'Öztürk');

		$this->assertSame('Ayşe Öztürk', $booking['customer_name']);
		$this->assertSame('Ayşe', $booking['customer_first_name']);
	}

	public function test_the_display_name_stands_in_when_checkout_asks_no_name(): void
	{
		$member = (int) self::factory()->user->create(array( 'display_name' => 'Ayşe Ö.' ));

		$this->assertSame('Ayşe Ö.', $this->at_checkout(array( 'customer_user_id' => $member ), $member, '', '')['customer_name']);
		$this->assertSame('', $this->at_checkout(array(), 0, '', '')['customer_name'], 'A guest has none.');
	}

	/**
	 * @param array<string, mixed> $snapshot
	 * @return array<string, mixed>
	 */
	private function at_checkout(array $snapshot, int $member, string $first, string $last): array
	{
		$order = wc_create_order(array( 'customer_id' => $member ));
		$order->set_billing_first_name($first);
		$order->set_billing_last_name($last);
		$order->save();

		return ( new ReflectionMethod(WooCommerceBridge::class, 'with_order_contact') )->invoke(null, $snapshot, $order->get_id());
	}

	/** @return array<string, mixed> The snapshot the booking form put in the cart. */
	private function submitted(): array
	{
		$vehicle = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish' ));
		update_post_meta($vehicle, '_mhmrentiva_price_per_day', '1000');
		// What the page itself sends along for a member.
		$form = BookingForm::render(array( 'vehicle_id' => (string) $vehicle ));
		$this->assertSame(1, preg_match('/name="customer_first_name" value="([^"]*)".*?name="customer_last_name" value="([^"]*)"/s', $form, $name));
		$_POST    = array(
			'customer_first_name' => html_entity_decode($name[1]),
			'customer_last_name'  => html_entity_decode($name[2]),
			'action'       => 'mhmrentiva_booking_form',
			'nonce'        => wp_create_nonce('mhmrentiva_booking_form_nonce'),
			'vehicle_id'   => (string) $vehicle,
			'pickup_date'  => gmdate('Y-m-d', strtotime('+10 days')),
			'pickup_time'  => '10:00',
			'dropoff_date' => gmdate('Y-m-d', strtotime('+12 days')),
			'dropoff_time' => '10:00',
			'payment_type' => 'full',
		);
		$_REQUEST = $_POST;

		$ob_level = ob_get_level();
		try {
			$this->_handleAjax('mhmrentiva_booking_form');
		} catch (\WPAjaxDieContinueException | \WPAjaxDieStopException $e) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The cart is what is under test.
			unset($e);
		} finally {
			while (ob_get_level() > $ob_level) {
				ob_end_clean();
			}
			while (ob_get_level() < $ob_level) {
				ob_start();
			}
		}
		$raw                  = (string) $this->_last_response;
		$this->_last_response = '';

		$lines = array_values(WC()->cart->get_cart());
		$this->assertCount(1, $lines, $raw);

		return $lines[0]['mhmrentiva_booking_data'];
	}
}
