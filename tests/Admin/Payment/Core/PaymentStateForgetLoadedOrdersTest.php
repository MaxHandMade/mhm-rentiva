<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Core;

use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;
use Automattic\WooCommerce\Utilities\OrderUtil;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * forgetLoadedOrders() makes the next wc_get_order() read the order from the
 * database: an order another request changed since this one loaded it must
 * not read as it was.
 *
 * With WooCommerce's "HPOS Data Caching" feature on, the order tables'
 * data store keeps the order's row and meta in a cache of its own, beside
 * the order object cache.
 *
 * @covers \MHMRentiva\Admin\Payment\Core\PaymentState::forgetLoadedOrders
 */
final class PaymentStateForgetLoadedOrdersTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();
		if (! OrderUtil::custom_orders_table_usage_is_enabled()) {
			$this->markTestSkipped('The order tables store is not in use.');
		}
	}

	public function tearDown(): void
	{
		update_option(CustomOrdersTableController::HPOS_DATASTORE_CACHING_ENABLED_OPTION, 'no');
		parent::tearDown();
	}

	/**
	 * forgetLoadedOrders() reaches the order tables' own cache through these
	 * two WooCommerce methods, and skips that step quietly where they are
	 * missing. A WooCommerce that drops either must turn this red rather than
	 * let orders be read stale.
	 */
	public function test_the_woocommerce_methods_the_eviction_relies_on_exist(): void
	{
		$this->assertTrue(method_exists(OrderUtil::class, 'custom_orders_table_datastore_cache_enabled'));
		$this->assertTrue(method_exists(\Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore::class, 'clear_cached_data'));
	}

	/** @return array<string, array{0: string}> */
	public static function data_caching(): array
	{
		return array(
			'data caching off' => array( 'no' ),
			'data caching on'  => array( 'yes' ),
		);
	}

	/**
	 * @dataProvider data_caching
	 */
	public function test_a_status_changed_by_another_request_is_read_after_forgetting(string $caching): void
	{
		update_option(CustomOrdersTableController::HPOS_DATASTORE_CACHING_ENABLED_OPTION, $caching);
		$this->assertSame('yes' === $caching, OrderUtil::custom_orders_table_datastore_cache_enabled(), 'PREMISE');

		$product = $this->ensure_booking_product('300');
		$order   = wc_create_order(array( 'status' => 'pending' ));
		$item    = new \WC_Order_Item_Product();
		$item->set_product($product);
		$item->set_quantity(1);
		$item->set_total(300.0);
		$order->add_item($item);
		$order->calculate_totals();
		$order->save();
		$order_id = (int) $order->get_id();

		// Loaded in this request: every cache in front of the tables is warm.
		$this->assertSame('pending', wc_get_order($order_id)->get_status());

		// Another request takes the payment: written to the tables only.
		global $wpdb;
		$wpdb->update(
			OrderUtil::get_table_for_orders(),
			array(
				'status'               => 'wc-processing',
			),
			array( 'id' => $order_id )
		);
		$wpdb->update(
			$wpdb->prefix . 'wc_order_operational_data',
			array( 'date_paid_gmt' => gmdate('Y-m-d H:i:s') ),
			array( 'order_id' => $order_id )
		);

		PaymentState::forgetLoadedOrders(array( $order_id ));

		$fresh = wc_get_order($order_id);
		$this->assertSame('processing', $fresh->get_status(), 'the status the database holds');
		$this->assertNotNull($fresh->get_date_paid(), 'the payment date the database holds');
	}
}
