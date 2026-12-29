<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Privacy;

use MHMRentiva\Admin\Core\Utilities\DatabaseCleaner;
use MHMRentiva\Admin\Emails\Core\Mailer;
use MHMRentiva\Admin\Privacy\AccountPersonalData;
use MHMRentiva\Admin\Privacy\BookingAnonymizer;
use MHMRentiva\Admin\Privacy\BookingExporter;
use MHMRentiva\Admin\Privacy\PrivacyRegistry;
use WP_UnitTestCase;

/**
 * The address a transfer passenger gave: exported, erased, in every copy.
 *
 * @covers \MHMRentiva\Admin\Privacy\BookingAnonymizer
 */
final class TransferAddressPrivacyTest extends WP_UnitTestCase
{
	private const GIVEN = array(
		'transfer_pickup_address'  => 'Caferaga Mah. Moda Cad. 42',
		'transfer_pickup_point'    => '40.9831,29.0256',
		'transfer_dropoff_address' => 'Belek Hotel 1204',
		'transfer_dropoff_point'   => '36.8575,31.0290',
	);

	private function booking(): int
	{
		$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($id, '_mhmrentiva_customer_email', 'guest@example.test');
		update_post_meta($id, '_mhmrentiva_customer_name', 'Guest');
		update_post_meta($id, '_mhmrentiva_status', 'completed');
		update_post_meta($id, '_mhmrentiva_service_type', 'transfer');
		foreach (self::GIVEN as $key => $value) {
			update_post_meta($id, '_mhmrentiva_' . $key, $value);
		}

		return $id;
	}

	/** @return array{0: \WC_Order, 1: int} The order and its line's ID. */
	private function order(int $booking_id): array
	{
		if (! function_exists('wc_create_order')) {
			$this->markTestSkipped('WooCommerce is not loaded.');
		}
		$order = wc_create_order();
		$item  = new \WC_Order_Item_Product();
		$item->set_name('Transfer');
		if ($booking_id > 0) {
			$item->add_meta_data('_mhmrentiva_booking_id', $booking_id, true);
		}
		$item->add_meta_data('_mhmrentiva_booking_data', self::GIVEN + array( 'customer_name' => 'Guest', 'customer_phone' => '+90 5', 'total_price' => '500.00' ), true);
		$order->add_item($item);
		$item->save();
		$order->save();

		return array( $order, (int) $item->get_id() );
	}

	/** @return array<string, mixed> */
	private function copy(int $item_id): array
	{
		wp_cache_flush();

		return (array) wc_get_order_item_meta($item_id, '_mhmrentiva_booking_data', true);
	}

	private function assert_clean(array $copy): void
	{
		foreach (array_keys(self::GIVEN) as $key) {
			$this->assertSame('', $copy[ $key ], $key);
		}
		$this->assertSame('', $copy['customer_phone']);
		$this->assertSame('500.00', $copy['total_price']);
	}

	public function test_an_erasure_removes_it_from_the_booking_and_its_order_line(): void
	{
		$id              = $this->booking();
		list( , $item ) = $this->order($id);

		$this->assertSame(array(), BookingAnonymizer::anonymize($id, 0));

		foreach (array_keys(self::GIVEN) as $key) {
			$this->assertFalse(metadata_exists('post', $id, '_mhmrentiva_' . $key), $key);
		}
		$this->assert_clean($this->copy($item));
	}

	public function test_an_address_that_stays_is_reported(): void
	{
		$id   = $this->booking();
		$keep = static fn($check, $object_id, $key) => '_mhmrentiva_transfer_dropoff_point' === $key ? false : $check;
		add_filter('delete_post_metadata', $keep, 10, 3);

		$left = BookingAnonymizer::anonymize($id, 0);
		remove_filter('delete_post_metadata', $keep, 10);

		$this->assertContains('transfer_address', $left);
		$this->assertSame('guest@example.test', get_post_meta($id, '_mhmrentiva_customer_email', true), 'Still findable for the next run.');
	}

	public function test_the_person_gets_their_addresses_in_the_export(): void
	{
		$this->booking();

		$pairs = array_column(BookingExporter::export('guest@example.test', 1)['data'][0]['data'], 'value', 'name');

		$this->assertSame(self::GIVEN['transfer_pickup_address'], $pairs['Pick-up address'] ?? null);
		$this->assertSame(self::GIVEN['transfer_pickup_point'], $pairs['Pick-up position'] ?? null);
		$this->assertSame(self::GIVEN['transfer_dropoff_address'], $pairs['Drop-off address'] ?? null);
		$this->assertSame(self::GIVEN['transfer_dropoff_point'], $pairs['Drop-off position'] ?? null);
	}

	/** An order nobody paid has no booking; its line still holds the person. */
	public function test_an_anonymised_order_cleans_a_line_with_no_booking(): void
	{
		PrivacyRegistry::register();
		list( $order, $item ) = $this->order(0);

		do_action('woocommerce_privacy_remove_order_personal_data', $order);

		$this->assert_clean($this->copy($item));
	}

	public function test_a_line_whose_booking_was_deleted_is_cleaned(): void
	{
		PrivacyRegistry::register();
		list( $order, $item ) = $this->order(99999999);

		do_action('woocommerce_privacy_remove_order_personal_data', $order);

		$this->assert_clean($this->copy($item));
	}

	/** The screen's own post must not answer for a line without a booking. */
	public function test_a_line_with_no_booking_is_cleaned_on_a_bookings_screen(): void
	{
		PrivacyRegistry::register();
		list( $order, $item ) = $this->order(0);
		$GLOBALS['post']      = get_post($this->booking());

		do_action('woocommerce_privacy_remove_order_personal_data', $order);
		unset($GLOBALS['post']);

		$this->assert_clean($this->copy($item));
	}

	/** WooCommerce keeps a signed-in customer's cart on the account, with no end date. */
	public function test_the_saved_cart_loses_its_rental_lines_only(): void
	{
		$user = (int) self::factory()->user->create(array( 'user_email' => 'guest@example.test' ));
		$key  = '_woocommerce_persistent_cart_' . get_current_blog_id();
		$soap = array( 'product_id' => 5, 'quantity' => 2, 'note' => 'a \\ b' );
		update_user_meta($user, $key, wp_slash(array( 'cart' => array(
			'aa' => array( 'product_id' => 9, 'quantity' => 1, 'mhmrentiva_booking_data' => self::GIVEN ),
			'bb' => $soap,
		) )));

		$result = AccountPersonalData::erase('guest@example.test');

		$this->assertTrue($result['items_removed']);
		$this->assertFalse($result['items_retained']);
		$this->assertSame(array( 'cart' => array( 'bb' => $soap ) ), get_user_meta($user, $key, true));
	}

	/** The customer adds a product while the eraser is at work. */
	public function test_a_cart_changed_meanwhile_is_not_overwritten(): void
	{
		global $wpdb;
		$user  = (int) self::factory()->user->create(array( 'user_email' => 'guest@example.test' ));
		$key   = '_woocommerce_persistent_cart_' . get_current_blog_id();
		$newer = array( 'cart' => array( 'aa' => array( 'mhmrentiva_booking_data' => self::GIVEN ), 'cc' => array( 'product_id' => 6 ) ) );
		update_user_meta($user, $key, array( 'cart' => array( 'aa' => array( 'mhmrentiva_booking_data' => self::GIVEN ) ) ));
		$other = static function ($check, $object_id, $meta_key) use ($wpdb, $user, $key, $newer) {
			if ($key === $meta_key) {
				$wpdb->update($wpdb->usermeta, array( 'meta_value' => serialize($newer) ), array( 'user_id' => $user, 'meta_key' => $key ));
			}
			return $check;
		};
		add_filter('update_user_metadata', $other, 10, 3);

		$result = AccountPersonalData::erase('guest@example.test');
		remove_filter('update_user_metadata', $other, 10);
		wp_cache_flush();

		$this->assertTrue($result['items_retained']);
		$this->assertSame($newer, get_user_meta($user, $key, true));
	}

	public function test_a_line_that_stays_is_logged(): void
	{
		PrivacyRegistry::register();
		list( $order ) = $this->order(0);
		$logged        = array();
		$watch         = static function ($data) use (&$logged) {
			$logged[] = (string) ( $data['post_title'] ?? '' ) . ( $data['post_content'] ?? '' );
			return $data;
		};
		add_filter('wp_insert_post_data', $watch);
		add_filter('update_order_item_metadata_by_mid', '__return_false');

		do_action('woocommerce_privacy_remove_order_personal_data', $order);
		remove_filter('update_order_item_metadata_by_mid', '__return_false');
		remove_filter('wp_insert_post_data', $watch);

		$all = implode("\n", $logged);
		$this->assertStringContainsString('could not be erased', $all);
		$this->assertStringNotContainsString(self::GIVEN['transfer_pickup_address'], $all);
	}

	public function test_a_saved_cart_without_rentals_is_left_alone(): void
	{
		$user = (int) self::factory()->user->create(array( 'user_email' => 'guest@example.test' ));
		$key  = '_woocommerce_persistent_cart_' . get_current_blog_id();
		$cart = array( 'cart' => array( 'bb' => array( 'product_id' => 5 ) ) );
		update_user_meta($user, $key, $cart);

		$result = AccountPersonalData::erase('guest@example.test');

		$this->assertFalse($result['items_removed']);
		$this->assertSame($cart, get_user_meta($user, $key, true));
	}

	/** The booking's own erasure decides about it (it may be kept by law). */
	public function test_an_anonymised_order_leaves_the_line_of_a_booking(): void
	{
		PrivacyRegistry::register();
		list( $order, $item ) = $this->order($this->booking());

		do_action('woocommerce_privacy_remove_order_personal_data', $order);

		$this->assertSame(self::GIVEN['transfer_pickup_address'], $this->copy($item)['transfer_pickup_address']);
	}

	/** The mail context is stored in the e-mail log and handed to vendors. */
	public function test_the_mail_context_does_not_carry_the_address(): void
	{
		$context = (string) wp_json_encode(Mailer::getBookingContext($this->booking()), JSON_UNESCAPED_UNICODE);

		foreach (self::GIVEN as $value) {
			$this->assertStringNotContainsString($value, $context);
		}
	}

	public function test_the_cleaner_knows_the_keys(): void
	{
		$source = (string) file_get_contents( (string) ( new \ReflectionClass(DatabaseCleaner::class) )->getFileName());

		foreach (array_keys(self::GIVEN) as $key) {
			$this->assertStringContainsString("'_mhmrentiva_" . $key . "'", $source);
		}
	}
}
