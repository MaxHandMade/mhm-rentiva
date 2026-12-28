<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Pickup;

use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickupGateway;
use MHMRentiva\Admin\Payment\Pickup\RequestMails;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use MHMRentiva\Tests\Support\PickupFixtures;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * Who asks "is this site taking requests without payment" and "was this booking
 * made that way", and what they are told.
 *
 * @covers \MHMRentiva\Admin\Payment\Pickup\PayAtPickup
 */
final class PayAtPickupTest extends WP_UnitTestCase
{
	use PickupFixtures;
	use WooCommerceFixtures;

	private \WC_Product $product;

	public function setUp(): void
	{
		parent::setUp();
		$this->lift_the_advance_limit();
		$this->require_woocommerce();
		$this->product = $this->ensure_booking_product('1');
		$this->use_pickup_settings();
		wc_load_cart();
		WC()->cart->empty_cart();
	}

	public function tearDown(): void
	{
		WC()->cart->empty_cart();
		wc_clear_notices();
		parent::tearDown();
	}

	/** @param array<string, mixed> ...$lines */
	private function cart(array ...$lines): void
	{
		$contents = array();
		foreach ($lines as $i => $line) {
			$contents[ 'line' . $i ] = $line + array( 'key' => 'line' . $i, 'quantity' => 1, 'data' => $this->product );
		}
		WC()->cart->set_cart_contents($contents);
	}

	/** @param array<string, mixed> $meta */
	private function order_line(\WC_Order $order, array $meta): void
	{
		$item = new \WC_Order_Item_Product();
		$item->set_product($this->product);
		$item->set_quantity(1);
		foreach ($meta as $key => $value) {
			$item->add_meta_data($key, $value);
		}
		$order->add_item($item);
		$order->save();
	}

	/** @param array<string, mixed> $data */
	private function pending_line(\WC_Order $order, array $data): void
	{
		$this->order_line($order, array( '_mhmrentiva_booking_data' => $data, '_mhmrentiva_booking_pending' => true ));
	}

	private function booking(bool $marked): int
	{
		$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		if ($marked) {
			update_post_meta($id, PayAtPickup::META, PayAtPickup::VALUE);
		}

		return $id;
	}

	/** Whoever installs or updates gets what the site has today, until the owner picks the mode. */
	public function test_a_fresh_site_and_an_upgraded_one_keep_todays_payment_type(): void
	{
		$vehicle = $this->pickup_vehicle();
		foreach (array( 'fresh' => array(), 'upgraded, deposit' => array( 'mhmrentiva_rental_deposit_type' => 'percentage' ), 'upgraded, full' => array( 'mhmrentiva_rental_deposit_type' => 'full_payment' ) ) as $site => $stored) {
			$this->pickup_settings = $stored;
			WC()->cart->empty_cart();
			$this->cart($this->line($this->rental_data($vehicle)));

			$this->assertFalse(PayAtPickup::active(), $site);
			$this->assertFalse(PayAtPickup::applies_to_vehicle($vehicle), $site);
			$this->assertFalse(PayAtPickup::covers_cart(), $site);
			$this->assertNotContains(PayAtPickupGateway::class, apply_filters('woocommerce_payment_gateways', array()), $site);
			$this->assertSame('', RequestMails::template_for($this->booking(false), '', 'pending'), $site);
		}
		$this->assertSame('percentage', SettingsCore::get_defaults()['mhmrentiva_rental_deposit_type']);

		$this->mode_on();
		$this->assertContains(PayAtPickupGateway::class, apply_filters('woocommerce_payment_gateways', array()), 'Sanity: the setting alone turns it on.');
		$this->assertTrue(PayAtPickup::covers_cart());
	}

	public function test_a_vendor_vehicle_is_outside_the_mode(): void
	{
		$this->mode_on();
		$site   = $this->pickup_vehicle();
		$vendor = $this->pickup_vehicle('Vendor Clio');
		$this->vendor_vehicles($vendor);

		$this->assertTrue(PayAtPickup::applies_to_vehicle($site));
		$this->assertFalse(PayAtPickup::applies_to_vehicle($vendor));
		$this->assertFalse(PayAtPickup::applies_to_vehicle(0));
	}

	public function test_a_cart_is_covered_only_when_every_line_is_a_request(): void
	{
		$this->mode_on();
		$vendor = $this->pickup_vehicle('Vendor Clio');
		$this->vendor_vehicles($vendor);
		$request = $this->line($this->rental_data($this->pickup_vehicle()));
		$second  = $this->line($this->rental_data($this->pickup_vehicle('Second')));

		$this->assertFalse(PayAtPickup::covers_cart(), 'An empty cart asks for nothing.');

		$this->cart($request);
		$this->assertTrue(PayAtPickup::covers_cart());
		$this->cart($request, $second);
		$this->assertTrue(PayAtPickup::covers_cart());

		$others = array(
			'shop product'     => array(),
			'transfer'         => $this->line($this->rental_data($this->pickup_vehicle('Van'), array( 'booking_type' => 'transfer' ))),
			'vendor vehicle'   => $this->line($this->rental_data($vendor)),
			'existing booking' => array( 'mhmrentiva_booking_id' => $this->booking(true) ),
		);
		foreach ($others as $name => $other) {
			$this->cart($request, $other);
			$this->assertFalse(PayAtPickup::covers_cart(), $name);
			$this->cart($other);
			$this->assertFalse(PayAtPickup::covers_cart(), $name . ' alone');
		}
	}

	public function test_an_order_is_read_from_its_own_lines(): void
	{
		$this->mode_on();
		$vehicle = $this->pickup_vehicle();
		$vendor  = $this->pickup_vehicle('Vendor Clio');
		$this->vendor_vehicles($vendor);

		$request = wc_create_order();
		$this->pending_line($request, $this->rental_data($vehicle));
		$this->assertSame(array( true, true ), array( PayAtPickup::holds_request($request), PayAtPickup::covers_order($request) ));

		$this->order_line($request, array());
		$this->assertSame(array( true, false ), array( PayAtPickup::holds_request($request), PayAtPickup::covers_order($request) ), 'A shop product beside it.');

		foreach (array( $this->rental_data($vendor), $this->rental_data($vehicle, array( 'transfer_origin_id' => 7 )) ) as $data) {
			$other = wc_create_order();
			$this->pending_line($other, $data);
			$this->assertSame(array( false, false ), array( PayAtPickup::holds_request($other), PayAtPickup::covers_order($other) ));
		}

		$this->assertFalse(PayAtPickup::covers_order(wc_create_order()), 'An order without lines.');
	}

	/** The order made the line's booking on an earlier attempt: the booking's own mark decides, not the line. */
	public function test_a_line_that_has_its_booking_follows_that_bookings_mark(): void
	{
		$this->mode_on();
		$vehicle = $this->pickup_vehicle();

		foreach (array( true, false ) as $marked) {
			$order = wc_create_order();
			$this->pending_line($order, $this->rental_data($vehicle));
			$booking = $this->booking($marked);
			update_post_meta($booking, '_mhmrentiva_woocommerce_order_id', $order->get_id());
			update_post_meta($booking, '_mhmrentiva_vehicle_id', $vehicle);
			update_post_meta($booking, '_mhmrentiva_start_ts', ( new \DateTimeImmutable('2031-05-12 10:00', wp_timezone()) )->getTimestamp());
			update_post_meta($booking, '_mhmrentiva_end_ts', ( new \DateTimeImmutable('2031-05-14 10:00', wp_timezone()) )->getTimestamp());

			$this->assertFalse(PayAtPickup::holds_request($order), 'Nothing new is asked for.');
			$this->assertSame($marked, PayAtPickup::covers_order($order));
		}
	}

	public function test_the_mark_is_read_from_the_booking_not_the_setting(): void
	{
		$marked = $this->booking(true);
		$this->assertTrue(PayAtPickup::is_marked($marked), 'The mode is off; the booking was still made that way.');

		$this->mode_on();
		$this->assertFalse(PayAtPickup::is_marked($this->booking(false)));
		$this->assertFalse(PayAtPickup::is_marked(0));
	}

	public function test_marked_sql_selects_only_marked_bookings(): void
	{
		global $wpdb;
		$marked = $this->booking(true);
		$plain  = $this->booking(false);
		$other  = $this->booking(false);
		update_post_meta($other, PayAtPickup::META, 'something_else');

		$sql = "SELECT p.ID FROM {$wpdb->posts} p WHERE p.ID IN ($marked, $plain, $other) AND " . PayAtPickup::marked_sql('p.ID');
		$this->assertSame(array( (string) $marked ), $wpdb->get_col($sql));

		$this->expectException(\InvalidArgumentException::class);
		PayAtPickup::marked_sql("p.ID) OR (1=1");
	}
}
