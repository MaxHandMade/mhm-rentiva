<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Settings;

use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\RequestMails;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use MHMRentiva\Admin\Settings\Groups\PaymentSettings;
use MHMRentiva\Admin\Settings\Groups\PickupSettingsFields;

/**
 * "Pay at pickup" on the Payment tab: the choice, what it needs to work and
 * what the business should know before it relies on it.
 *
 * @covers \MHMRentiva\Admin\Settings\Groups\PickupSettingsFields
 */
final class PickupSettingsScreenTest extends \WP_Ajax_UnitTestCase
{
	private const ACTION   = 'mhmrentiva_create_checkout_page';
	private const PAGE_KEY = 'woocommerce_checkout_page_id';
	private const CONTENT  = '<!-- wp:shortcode -->[woocommerce_checkout]<!-- /wp:shortcode -->';

	/** @var string */
	protected $_last_response;

	public function setUp(): void
	{
		parent::setUp();
		PickupSettingsFields::register();
		foreach (get_posts(array( 'post_type' => 'page', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' )) as $page) {
			wp_delete_post($page, true);
		}
		delete_option(self::PAGE_KEY);
		$this->mode(PayAtPickup::VALUE);
	}

	public function tearDown(): void
	{
		delete_option('mhmrentiva_settings');
		parent::tearDown();
	}

	/** @param array<string, mixed> $more */
	private function mode(string $type, array $more = array()): void
	{
		remove_all_filters('sanitize_option_mhmrentiva_settings');
		update_option('mhmrentiva_settings', array_merge(SettingsCore::get_defaults(), array( PayAtPickup::TYPE_OPTION_KEY => $type ), $more));
	}

	private function tab(): \DOMXPath
	{
		global $wp_settings_fields, $wp_settings_sections;
		unset($wp_settings_fields[ SettingsCore::PAGE ], $wp_settings_sections[ SettingsCore::PAGE ]);
		PaymentSettings::register();
		ob_start();
		PaymentSettings::render_settings_section();
		$dom = new \DOMDocument();
		libxml_use_internal_errors(true);
		$dom->loadHTML('<?xml encoding="utf-8"?><body>' . (string) ob_get_clean() . '</body>');
		libxml_clear_errors();

		return new \DOMXPath($dom);
	}

	private function text(string $class): string
	{
		$node = $this->tab()->query('//*[contains(concat(" ", @class, " "), " ' . $class . ' ")]')->item(0);

		return $node instanceof \DOMNode ? trim( (string) preg_replace('/\s+/u', ' ', $node->textContent)) : '';
	}

	private function checkout_page(string $status): int
	{
		$id = (int) self::factory()->post->create(array( 'post_type' => 'page', 'post_status' => $status, 'post_content' => self::CONTENT, 'post_date' => 'future' === $status ? '2099-01-01 10:00:00' : '' ));
		update_option(self::PAGE_KEY, $id);

		return $id;
	}

	/** @return array<string, mixed> */
	private function press(?string $nonce = null): array
	{
		$_POST = array( 'nonce' => $nonce ?? wp_create_nonce(self::ACTION) );
		set_current_screen('ajax');
		$this->_last_response = '';
		try {
			$this->_handleAjax(self::ACTION);
		} catch (\WPAjaxDieContinueException $e) {
			unset($e);
		} catch (\WPAjaxDieStopException $e) {
			return array( 'success' => false );
		}

		return (array) json_decode($this->_last_response, true);
	}

	private function sign_in(string $role): void
	{
		wp_set_current_user( (int) self::factory()->user->create(array( 'role' => $role )));
	}

	public function test_the_third_choice_and_its_fields_are_drawn(): void
	{
		$this->mode(PayAtPickup::VALUE, array( PayAtPickup::HOURS_OPTION_KEY => 48 ));
		$tab = $this->tab();

		$choices = array();
		foreach ($tab->query('//select[@name="mhmrentiva_settings[mhmrentiva_rental_deposit_type]"]/option') as $option) {
			$choices[] = $option->getAttribute('value') . ( $option->hasAttribute('selected') ? '*' : '' );
		}
		$this->assertSame(array( 'full_payment', 'percentage', 'pay_at_pickup*' ), $choices);

		$hours = $tab->query('//input[@name="mhmrentiva_settings[mhmrentiva_booking_approval_hours]"]')->item(0);
		$this->assertInstanceOf(\DOMElement::class, $hours);
		$this->assertSame(array( 'number', '1', '720', '48' ), array( $hours->getAttribute('type'), $hours->getAttribute('min'), $hours->getAttribute('max'), $hours->getAttribute('value') ));
		$this->assertCount(1, $tab->query('//label[@for="' . $hours->getAttribute('id') . '"]'), 'The number has its label.');

		$this->assertStringContainsString('reaches you as a request', $this->text('mhm-pickup-about'));
		$this->assertCount(1, $tab->query('//input[@name="mhmrentiva_settings[mhmrentiva_rental_deposit_rate]"]'), 'The rate is sent, too, so its value stays.');
	}

	public function test_the_scope_line_needs_a_listener(): void
	{
		$this->assertSame('', $this->text('mhm-pickup-scope'));

		add_filter('mhmrentiva_pickup_scope_text', static fn (): string => 'Your own <b>vehicles</b>.');
		$this->assertSame('Your own <b>vehicles</b>.', $this->text('mhm-pickup-scope'), 'Text, not markup.');

		add_filter('mhmrentiva_pickup_scope_text', static fn (): array => array( 'x' ), 20);
		$this->assertSame('', $this->text('mhm-pickup-scope'));
	}

	public function test_the_page_alert_offers_the_right_way_out(): void
	{
		$offers = function (): string {
			$tab = $this->tab();

			return ( $tab->query('//button[@id="mhm-create-checkout-page"]')->length ? 'button' : '' )
				. ( $tab->query('//a[contains(@class, "mhm-edit-checkout-page")]')->length ? 'link' : '' );
		};
		$this->sign_in('administrator');

		$this->assertSame('missing', PickupSettingsFields::page_state());
		$this->assertSame('button', $offers());

		foreach (array( 'publish' => array( 'ready', '' ), 'draft' => array( 'hidden', 'link' ), 'pending' => array( 'hidden', 'link' ), 'private' => array( 'hidden', 'link' ), 'future' => array( 'hidden', 'link' ), 'trash' => array( 'missing', 'button' ) ) as $status => $expected) {
			$this->checkout_page($status);
			$this->assertSame($expected, array( PickupSettingsFields::page_state(), $offers() ), $status);
		}

		update_option(self::PAGE_KEY, 999999);
		$this->assertSame('missing', PickupSettingsFields::page_state(), 'A page that was deleted.');
	}

	public function test_the_button_makes_one_page_and_only_that(): void
	{
		$this->sign_in('administrator');
		$others = array( get_option('woocommerce_cart_page_id'), get_option('woocommerce_shop_page_id'), get_option('woocommerce_myaccount_page_id') );

		$this->assertSame(array( 'success' => true, 'data' => array( 'state' => 'ready' ) ), $this->press());
		$page = (int) get_option(self::PAGE_KEY);
		$this->assertSame('publish', get_post_status($page));
		$this->assertStringContainsString('[woocommerce_checkout]', (string) get_post($page)->post_content);

		$this->press();
		$this->assertSame($page, (int) get_option(self::PAGE_KEY));
		$this->assertCount(1, get_posts(array( 'post_type' => 'page', 'post_status' => 'any', 'numberposts' => -1 )));
		$this->assertSame($others, array( get_option('woocommerce_cart_page_id'), get_option('woocommerce_shop_page_id'), get_option('woocommerce_myaccount_page_id') ));
	}

	public function test_the_button_that_finds_a_draft_says_so(): void
	{
		$this->sign_in('administrator');
		$draft = $this->checkout_page('draft');
		delete_option(self::PAGE_KEY);

		$answer = $this->press();

		$this->assertSame($draft, (int) get_option(self::PAGE_KEY), 'Sanity: WooCommerce takes the draft that has the shortcode.');
		$this->assertTrue($answer['success']);
		$this->assertSame('hidden', $answer['data']['state']);
		$this->assertSame('draft', get_post_status($draft), 'Publishing it is the owner\'s to do.');
		$this->assertStringContainsString('post=' . $draft, $answer['data']['edit']);
	}

	public function test_the_button_needs_the_right_and_the_nonce(): void
	{
		$this->sign_in('administrator');
		$this->assertFalse($this->press('wrong')['success']);

		$this->sign_in('editor');
		$this->assertFalse($this->press()['success']);

		// A role that may write pages but not publish them: the button publishes one.
		$this->sign_in('administrator');
		wp_get_current_user()->add_cap('publish_pages', false);
		$this->assertFalse($this->press()['success']);
		$this->assertCount(0, $this->tab()->query('//button[@id="mhm-create-checkout-page"]'));

		$this->assertSame(0, (int) get_option(self::PAGE_KEY));
	}

	public function test_refusals_of_the_last_week_are_counted_on_the_screen(): void
	{
		$this->assertSame('', $this->text('mhm-pickup-refused'));

		update_option('mhmrentiva_pickup_request_refusals', array( gmdate('Y-m-d') => 2, gmdate('Y-m-d', time() - DAY_IN_SECONDS) => 1 ), false);
		$this->assertStringStartsWith('3 requests were refused in the last 7 days', $this->text('mhm-pickup-refused'));
	}

	public function test_the_screen_says_how_many_customer_mails_will_not_go(): void
	{
		$this->assertSame(array(), RequestMails::silenced());
		$this->assertSame('', $this->text('mhm-pickup-silenced'));

		// Each switch that stops all three, and the settings tab it is on.
		$switches = array(
			'mhmrentiva_email_send_enabled'               => 'email',
			'mhmrentiva_email_auto_send'                  => 'email',
			'mhmrentiva_customer_booking_notifications'   => 'email',
			'mhmrentiva_booking_send_confirmation_emails' => 'booking',
		);
		foreach ($switches as $switch => $tab) {
			$this->mode(PayAtPickup::VALUE, array( $switch => '0' ));
			$this->assertSame(RequestMails::KEYS, RequestMails::silenced(), $switch);
			$this->assertStringStartsWith('3 of the 3 customer e-mails', $this->text('mhm-pickup-silenced'));
			$this->assertStringEndsWith('&tab=' . $tab, $this->tab()->query('//div[contains(@class, "mhm-pickup-silenced")]//a')->item(0)->getAttribute('href'), $switch);
		}
		$this->mode(PayAtPickup::VALUE);

		foreach (array( 'received', 'approved', 'declined' ) as $index => $mail) {
			update_option('mhmrentiva_request_' . $mail . '_enabled', '0');
			$this->assertSame(array( RequestMails::KEYS[ $index ] ), RequestMails::silenced());
			$this->assertStringStartsWith('1 of the 3 customer e-mails', $this->text('mhm-pickup-silenced'));
			$this->assertStringContainsString('&tab=email-templates', $this->tab()->query('//div[contains(@class, "mhm-pickup-silenced")]//a')->item(0)->getAttribute('href'));
			delete_option('mhmrentiva_request_' . $mail . '_enabled');
		}
	}

	public function test_the_script_runs_on_the_two_tabs_with_a_payment_type(): void
	{
		$config = static function (string $tab): ?string {
			wp_deregister_script('mhm-rentiva-pickup-settings');
			$_GET['tab'] = $tab;
			PickupSettingsFields::enqueue_assets();
			unset($_GET['tab']);

			return wp_script_is('mhm-rentiva-pickup-settings') ? (string) wp_scripts()->get_data('mhm-rentiva-pickup-settings', 'data') : null;
		};

		$this->assertNull($config('booking'));
		$this->assertStringContainsString('"transfers":""', (string) $config('payment'));
		add_filter('mhmrentiva_transfer_pay_at_pickup', '__return_true');
		$this->assertStringContainsString('"transfers":"1"', (string) $config('payment'));
		$this->assertNotNull($config('transfer'));
		wp_dequeue_script('mhm-rentiva-pickup-settings');
	}
}
