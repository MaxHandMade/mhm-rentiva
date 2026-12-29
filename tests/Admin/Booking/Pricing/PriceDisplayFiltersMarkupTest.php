<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Pricing;

use MHMRentiva\Admin\Booking\Pricing\PriceDisplay;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use WP_UnitTestCase;

/**
 * The calendar, the vehicle page and the booking form insert a price with
 * jQuery's .html(), so `wc_price` filter output has to be clean where the price
 * is made: these are the shared producer's two entry points.
 */
final class PriceDisplayFiltersMarkupTest extends WP_UnitTestCase
{
	private function hostile_price(): \Closure
	{
		$filter = static fn( string $html ): string => $html . '<img src=x onerror="alert(1)"><script>alert(2)</script>';
		add_filter('wc_price', $filter);

		return $filter;
	}

	public function test_a_hostile_price_filter_is_stripped_in_both_contexts(): void
	{
		$filter = $this->hostile_price();
		try {
			foreach (array( PriceDisplay::for_shop(1000.0), PriceDisplay::for_cart(1000.0) ) as $price) {
				$this->assertStringNotContainsString('onerror', $price['html']);
				$this->assertStringNotContainsString('<script', $price['html']);
				$this->assertStringContainsString('<bdi>', $price['html'], 'The price itself survives the filter.');
			}
		} finally {
			remove_filter('wc_price', $filter);
		}
	}

	public function test_a_normal_price_and_its_suffix_are_kept(): void
	{
		update_option('woocommerce_price_display_suffix', 'incl. test VAT');
		update_option('woocommerce_calc_taxes', 'yes');

		$price = PriceDisplay::for_shop(1000.0);

		$this->assertStringContainsString('<bdi>', $price['html']);
		$this->assertStringContainsString('woocommerce-Price-amount', $price['html']);
		$this->assertStringContainsString('woocommerce-Price-currencySymbol', $price['html']);
		$this->assertSame(html_entity_decode(wp_strip_all_tags(wc_price($price['amount']))), html_entity_decode(wp_strip_all_tags($price['html'])));
		$this->assertStringContainsString('incl. test VAT', $price['suffix']);
	}

	/**
	 * Before the first booking there is no booking product: the lookup is asked
	 * once, not once per price, and a product made later in the request counts.
	 */
	public function test_a_missing_booking_product_is_looked_up_once_until_one_is_saved(): void
	{
		global $wpdb;
		$existing = (int) wc_get_product_id_by_sku(WooCommerceBridge::PRODUCT_SKU);
		if ($existing > 0) {
			wp_delete_post($existing, true);
		}
		PriceDisplay::for_shop(1.0);
		$before = $wpdb->num_queries;
		PriceDisplay::for_shop(2.0);
		$this->assertSame($before, $wpdb->num_queries);

		update_option('woocommerce_calc_taxes', 'yes');
		update_option('woocommerce_tax_display_shop', 'excl');
		$this->assertNotSame('', PriceDisplay::for_shop(3.0)['tax_label']);
		add_filter('woocommerce_get_price_suffix', static fn( string $suffix, \WC_Product $product ): string => 'sku:' . $product->get_sku(), 10, 2);
		$this->assertStringNotContainsString(WooCommerceBridge::PRODUCT_SKU, PriceDisplay::for_shop(3.0)['suffix']);

		$product = new \WC_Product_Simple();
		$product->set_sku(WooCommerceBridge::PRODUCT_SKU);
		$product->save();
		$this->assertStringContainsString(WooCommerceBridge::PRODUCT_SKU, PriceDisplay::for_shop(3.0)['suffix']);
	}
}
