<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Notice;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use MHMRentiva\Admin\Payment\Notice\PrepaymentNotice;
use MHMRentiva\Tests\Support\PrepaymentNoticeFixtures;
use WP_UnitTestCase;

/**
 * The Store API has no page that shows the notice (the plugin's checkout is
 * the classic one): a rental order placed there is recorded as unverified,
 * and with the tick required the request must carry it or is refused before
 * any payment.
 *
 * @covers \MHMRentiva\Admin\Payment\Notice\PrepaymentNotice
 */
final class PrepaymentNoticeStoreApiTest extends WP_UnitTestCase
{
	use PrepaymentNoticeFixtures;

	public function setUp(): void
	{
		parent::setUp();
		$this->set_up_notice();
		if (! class_exists(RouteException::class)) {
			$this->markTestSkipped('The Store API is not loaded.');
		}
	}

	public function tearDown(): void
	{
		$this->tear_down_notice();
		parent::tearDown();
	}

	/**
	 * @param array<string, mixed> $body
	 */
	private function request(array $body): \WP_REST_Request
	{
		$request = new \WP_REST_Request('POST', '/wc/store/v1/checkout');
		$request->set_header('content-type', 'application/json');
		$request->set_body((string) wp_json_encode($body));
		return $request;
	}

	public function test_the_tick_is_registered_with_the_checkout_schema(): void
	{
		$this->enable_notice();
		// Without the registration the Store API drops extensions.mhmrentiva
		// from the request before the order hook runs, and every ticked
		// request is refused (measured 12-04 on dev).
		PrepaymentNotice::register_store_api_data();
		PrepaymentNotice::register_store_api_data(); // Twice is harmless.

		$extend = \Automattic\WooCommerce\StoreApi\StoreApi::container()->get(\Automattic\WooCommerce\StoreApi\Schemas\ExtendSchema::class);
		$schema = (array) $extend->get_endpoint_schema(\Automattic\WooCommerce\StoreApi\Schemas\V1\CheckoutSchema::IDENTIFIER);

		$this->assertArrayHasKey('mhmrentiva', $schema);
		$json = (string) wp_json_encode($schema['mhmrentiva']);
		$this->assertStringContainsString('"prepayment_accepted"', $json);
		$this->assertStringContainsString('"boolean"', $json);
		$this->assertStringNotContainsString('"readonly":true', $json, 'A read-only property would be ignored on input.');
	}

	public function test_the_schema_is_not_registered_while_the_notice_is_off(): void
	{
		$this->assertFalse(PrepaymentNotice::register_store_api_data(), 'Off: nothing is added to the Store API.');

		$this->enable_notice();
		$this->assertTrue(PrepaymentNotice::register_store_api_data());
	}

	public function test_the_tick_is_read_from_the_request_extensions_param(): void
	{
		// What the Store API leaves on the request after validating it.
		$this->enable_notice('checkbox');
		$order   = $this->rental_order();
		$request = $this->request(array());
		$request->set_param('extensions', array( 'mhmrentiva' => array( 'prepayment_accepted' => true ) ));

		PrepaymentNotice::store_api_update_order($order, $request);

		$this->assertTrue($order->get_meta(PrepaymentNotice::META)['accepted']);
	}

	public function test_a_put_request_is_neither_held_nor_recorded(): void
	{
		// WooCommerce runs the same hook for PUT/PATCH form updates of a draft
		// order after a failed payment; only the POST that places the order counts.
		$this->enable_notice('checkbox');
		$order   = $this->rental_order();
		$request = $this->request(array());
		$request->set_method('PUT');

		PrepaymentNotice::store_api_update_order($order, $request);

		$this->assertSame('', $order->get_meta(PrepaymentNotice::META));
	}

	public function test_store_api_checkbox_enforced(): void
	{
		$this->enable_notice('checkbox');
		$order = $this->rental_order();

		try {
			PrepaymentNotice::store_api_update_order($order, $this->request(array( 'payment_method' => 'bacs' )));
			$this->fail('A missing tick must stop the request.');
		} catch (RouteException $e) {
			$this->assertSame(400, $e->getCode());
			$this->assertSame('mhmrentiva_prepayment_not_accepted', $e->getErrorCode());
		}

		$order = wc_get_order($order->get_id());
		$this->assertSame('pending', $order->get_status(), 'No payment was taken.');
		$this->assertFalse($order->is_paid());
		$this->assertSame('', $order->get_meta(PrepaymentNotice::META));
	}

	public function test_a_false_or_string_tick_is_not_a_tick(): void
	{
		$this->enable_notice('checkbox');
		$order = $this->rental_order();

		foreach (array( false, 'true', 1 ) as $value) {
			try {
				PrepaymentNotice::store_api_update_order($order, $this->request(array( 'extensions' => array( 'mhmrentiva' => array( 'prepayment_accepted' => $value ) ) )));
				$this->fail('Only true is a tick.');
			} catch (RouteException $e) {
				$this->assertSame(400, $e->getCode());
			}
		}
	}

	public function test_store_api_ticked_records_unverified_and_accepted(): void
	{
		$this->enable_notice('checkbox');
		$order = $this->rental_order();

		PrepaymentNotice::store_api_update_order($order, $this->request(array( 'extensions' => array( 'mhmrentiva' => array( 'prepayment_accepted' => true ) ) )));

		$row = $order->get_meta(PrepaymentNotice::META);
		$this->assertSame('store_api', $row['surface']);
		$this->assertSame('unverified', $row['shown']);
		$this->assertTrue($row['accepted']);
	}

	public function test_store_api_records_unverified(): void
	{
		$this->enable_notice();
		$order = $this->rental_order();

		PrepaymentNotice::store_api_update_order($order, $this->request(array()));

		$row = $order->get_meta(PrepaymentNotice::META);
		$this->assertSame('store_api', $row['surface']);
		$this->assertSame('unverified', $row['shown']);
	}

	public function test_a_shop_order_through_the_store_api_is_left_alone(): void
	{
		$this->enable_notice('checkbox');
		$product = new \WC_Product_Simple();
		$product->set_regular_price('25');
		$product->save();
		$order = wc_create_order();
		$order->add_product($product, 1);
		$order->save();

		PrepaymentNotice::store_api_update_order($order, $this->request(array()));

		$this->assertSame('', $order->get_meta(PrepaymentNotice::META));
	}
}
