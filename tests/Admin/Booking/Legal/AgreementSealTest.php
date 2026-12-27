<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Legal;

use MHMRentiva\Admin\Booking\Legal\AgreementSeal;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * The text the renter accepted online is sealed on the booking as a
 * `rental_agreement` document when the booking is made, on every path that
 * makes one; a seal that fails leaves the checkout alone and can be redone.
 *
 * @covers \MHMRentiva\Admin\Booking\Legal\AgreementSeal
 */
final class AgreementSealTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;

	private const TEXT = "# Kira sözleşmesi\n\n- Araç **temiz** teslim edilir.\n- Yol: C:\\kayıt\\ dosyası";

	private int $vehicle;

	private ?\WC_Product $product = null;

	/** @var array<int, array> */
	private array $frozen = array();

	public function setUp(): void
	{
		parent::setUp();
		$this->vehicle = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish', 'post_title' => 'Fiat Egea' ));
		update_post_meta($this->vehicle, '_mhmrentiva_license_plate', '34 ABC 123');
		update_post_meta($this->vehicle, '_mhmrentiva_price_per_day', '1000');
		update_post_meta($this->vehicle, '_mhmrentiva_vehicle_status', 'active');
		add_action('mhmrentiva_agreement_frozen', function (int $booking_id, array $doc): void {
			$this->frozen[] = array( $booking_id, $doc );
		}, 10, 2);
	}

	public function tearDown(): void
	{
		remove_all_actions('mhmrentiva_agreement_frozen');
		remove_all_filters('add_post_metadata');
		parent::tearDown();
	}

	private function accepted_booking(bool $with_text = true): int
	{
		$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($id, '_mhmrentiva_vehicle_id', $this->vehicle);
		update_post_meta($id, '_mhmrentiva_customer_name', 'Ayşe Kiracıoğlu');
		update_post_meta($id, '_mhmrentiva_customer_email', 'ayse@example.com');
		update_post_meta($id, '_mhmrentiva_customer_phone', '+90 555 111 22 33');
		update_post_meta($id, '_mhmrentiva_start_ts', 1798772400);
		update_post_meta($id, '_mhmrentiva_end_ts', 1798945200);
		update_post_meta($id, '_mhmrentiva_total_price', '2000.00');
		update_post_meta($id, '_mhmrentiva_deposit_amount', '600.00');
		update_post_meta($id, '_mhmrentiva_remaining_amount', '1400.00');
		update_post_meta($id, '_mhmrentiva_terms_accepted_at', '2026-12-03 09:50:00');
		update_post_meta($id, '_mhmrentiva_terms_version', hash('sha256', self::TEXT));
		if ($with_text) {
			update_post_meta($id, '_mhmrentiva_terms_text', wp_slash(self::TEXT));
		}

		return $id;
	}

	public function test_online_acceptance_seals_frozen_text(): void
	{
		$id  = $this->accepted_booking();
		$doc = AgreementSeal::seal_online($id);

		$this->assertIsArray($doc);
		$this->assertSame('rental_agreement', $doc['doc_type']);
		$this->assertSame(self::TEXT, $doc['payload']['text_source'], 'The accepted text, backslashes and all.');
		$this->assertSame('online_checkbox', $doc['payload']['acceptance']['method']);
		$this->assertSame(strtotime('2026-12-03 09:50:00 UTC'), $doc['payload']['acceptance']['at']);
		$this->assertSame(hash('sha256', self::TEXT), $doc['payload']['acceptance']['terms_version']);
		$this->assertSame('accepted', $doc['payload']['status']);
		$this->assertSame($this->vehicle, $doc['payload']['vehicle']['id']);
		$this->assertSame('34 ABC 123', $doc['payload']['vehicle']['plate']);
		$this->assertSame('Ayşe Kiracıoğlu', $doc['payload']['renter']['name']);
		$this->assertSame(1798772400, $doc['payload']['rental']['start_ts']);
		$this->assertSame('2000.00', $doc['payload']['total']);
		$this->assertTrue(LegalRecord::verify(LegalRecord::latest($id, 'rental_agreement')));
		$this->assertCount(1, $this->frozen);
		$this->assertSame($doc['doc_id'], $this->frozen[0][1]['doc_id']);
	}

	/**
	 * A booking switched to the full amount may still carry the deposit it was
	 * offered: the agreement names what is paid now, so total = now + left.
	 */
	public function test_a_full_payment_is_sealed_with_the_total_as_its_prepayment(): void
	{
		$id = $this->accepted_booking();
		update_post_meta($id, '_mhmrentiva_payment_type', 'full');
		update_post_meta($id, '_mhmrentiva_remaining_amount', '0');

		$payload = AgreementSeal::seal_online($id)['payload'];
		$this->assertSame('2000.00', $payload['prepayment']);
		$this->assertSame('0', $payload['remaining']);

		$deposit = $this->accepted_booking();
		update_post_meta($deposit, '_mhmrentiva_payment_type', 'deposit');
		$this->assertSame('600.00', AgreementSeal::seal_online($deposit)['payload']['prepayment']);
	}

	public function test_the_sealed_agreement_says_everything_is_due_at_pickup(): void
	{
		$id = $this->accepted_booking();
		update_post_meta($id, PayAtPickup::META, PayAtPickup::VALUE);
		update_post_meta($id, '_mhmrentiva_payment_type', 'full');
		update_post_meta($id, '_mhmrentiva_deposit_amount', '0');
		update_post_meta($id, '_mhmrentiva_remaining_amount', '0');

		$payload = AgreementSeal::seal_online($id)['payload'];
		$this->assertSame(array( '2000.00', '0', '2000.00' ), array( $payload['total'], $payload['prepayment'], $payload['remaining'] ));
	}

	public function test_sealing_twice_keeps_one_row(): void
	{
		$id    = $this->accepted_booking();
		$first = AgreementSeal::seal_online($id);
		$again = AgreementSeal::seal_online($id);

		$this->assertSame($first['doc_id'], $again['doc_id']);
		$this->assertCount(1, LegalRecord::all($id, 'rental_agreement'));
	}

	public function test_no_acceptance_no_doc(): void
	{
		$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));

		$this->assertNull(AgreementSeal::seal_online($id));
		$this->assertSame(array(), LegalRecord::all($id));
		$this->assertSame(AgreementSeal::COPY_NONE, AgreementSeal::text_copy($id));
	}

	public function test_old_booking_without_text_says_no_copy(): void
	{
		$id = $this->accepted_booking(false);

		$this->assertNull(AgreementSeal::seal_online($id));
		$this->assertSame(array(), LegalRecord::all($id));
		$this->assertSame(AgreementSeal::COPY_MISSING, AgreementSeal::text_copy($id));
		$this->assertSame(AgreementSeal::COPY_KEPT, AgreementSeal::text_copy($this->accepted_booking()));
	}

	public function test_seal_failure_does_not_break_checkout_and_is_recoverable(): void
	{
		$id    = $this->accepted_booking();
		$block = static fn ($check, $object_id, $meta_key) => LegalRecord::META === $meta_key ? false : $check;
		add_filter('add_post_metadata', $block, 10, 3);

		$this->assertNull(AgreementSeal::seal_online($id), 'No exception reaches the checkout.');
		$failed = get_post_meta($id, AgreementSeal::FAILED_META, true);
		$this->assertIsArray($failed);
		$this->assertSame('mhmrentiva_legal_write_failed', $failed['code']);
		$this->assertGreaterThan(0, $failed['at']);
		$this->assertSame(array(), $this->frozen);

		remove_filter('add_post_metadata', $block, 10);
		$doc = AgreementSeal::seal_online($id);

		$this->assertIsArray($doc, 'Sealed later from the accepted text.');
		$this->assertSame(self::TEXT, $doc['payload']['text_source']);
		$this->assertSame('', get_post_meta($id, AgreementSeal::FAILED_META, true), 'The failure mark is cleared.');
	}

	public function test_a_throwing_listener_does_not_reach_the_checkout(): void
	{
		$id = $this->accepted_booking();
		add_action('mhmrentiva_agreement_frozen', static function (): void {
			throw new \RuntimeException('listener failed');
		}, 20);

		$doc = AgreementSeal::seal_online($id);

		$this->assertIsArray($doc, 'The document is sealed; the listener\'s failure is only logged.');
		$this->assertSame('', get_post_meta($id, AgreementSeal::FAILED_META, true));
	}

	/**
	 * Classic checkout, the Store API and the thank-you fallback all make
	 * their bookings through the same writer; each booking gets its seal.
	 */
	public function test_all_three_booking_birth_paths_seal(): void
	{
		$this->require_woocommerce();
		$this->product = $this->ensure_booking_product('1');

		$classic = $this->order(1);
		WooCommerceBridge::create_booking_from_order($classic->get_id());

		$store = $this->order(5);
		WooCommerceBridge::store_api_order_processed(wc_get_order($store->get_id()));

		$fallback = $this->order(9, 'processing');
		WooCommerceBridge::create_booking_from_order_fallback($fallback->get_id());

		foreach (array( 'classic' => $classic, 'store api' => $store, 'fallback' => $fallback ) as $path => $order) {
			$booking = (int) wc_get_order($order->get_id())->get_meta('_mhmrentiva_booking_id');
			$this->assertGreaterThan(0, $booking, $path . ': booked');
			$doc = LegalRecord::latest($booking, 'rental_agreement');
			$this->assertIsArray($doc, $path . ': sealed');
			$this->assertSame(self::TEXT, $doc['payload']['text_source'], $path);
		}
	}

	private function order(int $offset, string $status = 'pending'): \WC_Order
	{
		$day   = static fn (int $d): string => wp_date('Y-m-d', time() + $d * DAY_IN_SECONDS);
		$order = wc_create_order();
		$item  = new \WC_Order_Item_Product();
		$item->set_product($this->product);
		$item->set_quantity(1);
		$item->set_subtotal(2000.0);
		$item->set_total(2000.0);
		$item->add_meta_data('_mhmrentiva_booking_data', array(
			'vehicle_id'          => $this->vehicle,
			'pickup_date'         => $day($offset + 30),
			'pickup_time'         => '10:00',
			'dropoff_date'        => $day($offset + 32),
			'dropoff_time'        => '10:00',
			'guests'              => 1,
			'customer_user_id'    => 0,
			'customer_name'       => 'Jane Doe',
			'customer_first_name' => 'Jane',
			'customer_last_name'  => 'Doe',
			'customer_email'      => 'jane@example.com',
			'customer_phone'      => '5551112233',
			'payment_type'        => 'full',
			'deposit_amount'      => 2000.0,
			'remaining_amount'    => 0.0,
			'payment_display'     => 'Full',
			'total_price'         => 2000.0,
			'rental_days'         => 2,
			'selected_addons'     => array(),
			'terms_accepted_at'   => '2026-12-03 09:50:00',
			'terms_version'       => hash('sha256', self::TEXT),
			'terms_text'          => self::TEXT,
		));
		$item->add_meta_data('_mhmrentiva_booking_pending', true);
		$item->add_meta_data('_mhmrentiva_booking_price', 2000.0);
		$order->add_item($item);
		$order->set_payment_method('bacs');
		$order->calculate_totals();
		$order->set_status($status);
		$order->save();

		return $order;
	}
}
