<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Frontend;

use MHMRentiva\Admin\Booking\Helpers\Util;
use MHMRentiva\Admin\Core\SecurityHelper;
use MHMRentiva\Admin\Frontend\Account\AccountRenderer;
use MHMRentiva\Admin\Frontend\Shortcodes\Core\AbstractShortcode;
use MHMRentiva\Admin\Frontend\Shortcodes\VehicleDetails;
use MHMRentiva\Admin\Core\ShortcodeUrlManager;
use MHMRentiva\Admin\REST\BlockedDates;
use MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper;
use MHMRentiva\Tests\Support\PricingCalendarFixture;
use MHMRentiva\Tests\Support\VehiclePassword;
use WP_UnitTestCase;

/**
 * A vehicle with a password: its page asks for it, no list names it, and a
 * visitor who has entered it can read the price and rent the vehicle.
 */
final class PasswordProtectedVehicleTest extends WP_UnitTestCase
{
	use VehiclePassword;

	private const LOCKED = 'Lamborghini Reventon';
	private const OPEN   = 'Fiat Egea';

	private int $locked;

	private int $open;

	private int $page;

	public function setUp(): void
	{
		parent::setUp();
		$this->page   = (int) self::factory()->post->create(array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'Vehicle details',
			'post_content' => '[rentiva_vehicle_details]',
		));
		$this->locked = $this->vehicle(self::LOCKED, 'lamborghini-reventon', 'vitrin');
		$this->open   = $this->vehicle(self::OPEN, 'fiat-egea', '');
		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		wp_cache_flush();
		wp_set_current_user(0);
	}

	public function tearDown(): void
	{
		$this->forget_password();
		set_query_var('mhmrentiva_vehicle_slug', '');
		remove_all_filters('mhmrentiva_shortcode_html_cache_enabled');
		parent::tearDown();
	}

	private function vehicle(string $title, string $slug, string $password): int
	{
		$id = (int) self::factory()->post->create(array(
			'post_type'     => 'mhmrentiva_vehicle',
			'post_status'   => 'publish',
			'post_title'    => $title,
			'post_name'     => $slug,
			'post_password' => $password,
		));
		update_post_meta($id, '_mhmrentiva_price_per_day', '7431');
		update_post_meta($id, '_mhmrentiva_vehicle_status', 'active');
		update_post_meta($id, '_mhmrentiva_featured', '1');
		return $id;
	}

	private function routed(string $slug): string
	{
		$this->go_to((string) get_permalink($this->page));
		set_query_var('mhmrentiva_vehicle_slug', $slug);
		return do_shortcode('[rentiva_vehicle_details]');
	}

	private function own_page(int $vehicle): string
	{
		$this->go_to((string) get_permalink($vehicle));
		the_post();
		return do_shortcode('[rentiva_vehicle_details]');
	}

	private function assert_asks_for_the_password(string $html): void
	{
		$this->assertStringContainsString('post-password-form', $html);
		$this->assertStringContainsString('name="post_password"', $html);
		$this->assertStringNotContainsString(self::LOCKED, $html);
		$this->assertStringNotContainsString('7431', preg_replace('/\D/', '', $html) ?? '');
	}

	public function test_the_vehicle_page_asks_for_the_password(): void
	{
		$this->assert_asks_for_the_password($this->routed('lamborghini-reventon'));
		$this->assert_asks_for_the_password($this->own_page($this->locked));
	}

	public function test_the_vehicle_page_opens_once_the_password_is_entered(): void
	{
		$this->enter_password('vitrin');

		foreach (array( $this->routed('lamborghini-reventon'), $this->own_page($this->locked) ) as $html) {
			$this->assertStringNotContainsString('post-password-form', $html);
			$this->assertStringContainsString(self::LOCKED, $html);
			// The reviews block is its own shortcode with the vehicle's id.
			$this->assertStringNotContainsString('rvs-reviews--unavailable', $html);
		}
	}

	public function test_a_wrong_password_opens_nothing(): void
	{
		$this->enter_password('something-else');

		$this->assert_asks_for_the_password($this->routed('lamborghini-reventon'));
	}

	/**
	 * WordPress says "Invalid password." when the form was sent from the address
	 * it returns to; the permalink is not that address, it redirects here.
	 */
	public function test_a_wrong_password_is_said_and_the_rental_dates_stay(): void
	{
		$address = add_query_arg('mhmrentiva_pickup_date', '2027-01-10', ShortcodeUrlManager::vehicle_page_url($this->locked));
		$this->assertStringNotContainsString( (string) get_permalink($this->locked), $address, 'The vehicle has a page of its own.');

		$this->go_to($address);
		set_query_var('mhmrentiva_vehicle_slug', 'lamborghini-reventon');
		$first = do_shortcode('[rentiva_vehicle_details]');
		$this->assertStringContainsString('value="' . esc_attr($address) . '"', $first);
		$this->assertStringNotContainsString('post-password-form-invalid-password', $first);

		$this->enter_password('something-else');
		$_SERVER['HTTP_REFERER'] = $address;
		$second = do_shortcode('[rentiva_vehicle_details]');
		unset($_SERVER['HTTP_REFERER']);
		$this->assertStringContainsString('post-password-form-invalid-password', $second);
		$this->assert_asks_for_the_password($second);

		$this->assertStringNotContainsString('mhmrentiva_pickup_date', (string) get_permalink($this->locked), 'The permalink itself is as before.');
	}

	public function test_a_vehicle_without_a_password_asks_for_none(): void
	{
		$html = $this->routed('fiat-egea');

		$this->assertStringNotContainsString('post-password-form', $html);
		$this->assertStringContainsString(self::OPEN, $html);
	}

	public function test_an_opened_page_is_not_kept_for_the_next_visitor(): void
	{
		add_filter('mhmrentiva_shortcode_html_cache_enabled', '__return_true');

		$this->enter_password('vitrin');
		$this->assertStringContainsString(self::LOCKED, $this->routed('lamborghini-reventon'));

		$this->forget_password();
		$this->assert_asks_for_the_password($this->routed('lamborghini-reventon'));

		$this->enter_password('vitrin');
		$this->assertStringContainsString(self::LOCKED, $this->routed('lamborghini-reventon'), 'Nor is the form kept for a visitor who has the password.');
	}

	public function test_a_new_password_retires_the_pages_cached_without_it(): void
	{
		add_filter('mhmrentiva_shortcode_html_cache_enabled', static fn(): bool => ! is_user_logged_in());
		$this->assertStringContainsString(self::OPEN, $this->routed('fiat-egea'));
		$this->assertStringContainsString(self::OPEN, do_shortcode('[rentiva_vehicles_list]'));

		wp_set_current_user( (int) self::factory()->user->create(array( 'role' => 'administrator' )));
		wp_update_post(array( 'ID' => $this->open, 'post_password' => 'yeni' ));
		wp_set_current_user(0);

		$this->assertStringContainsString('post-password-form', $this->routed('fiat-egea'));
		$this->assertStringNotContainsString(self::OPEN, do_shortcode('[rentiva_vehicles_list]'));
	}

	public function test_the_routed_page_is_sent_uncached(): void
	{
		VehicleDetails::register();
		$this->go_to((string) get_permalink($this->page));

		set_query_var('mhmrentiva_vehicle_slug', 'fiat-egea');
		$this->assertArrayNotHasKey('Cache-Control', apply_filters('wp_headers', array( 'X-Test' => '1' )));

		set_query_var('mhmrentiva_vehicle_slug', 'lamborghini-reventon');
		$headers = apply_filters('wp_headers', array( 'X-Test' => '1' ));
		$this->assertStringContainsString('no-store', $headers['Cache-Control'] ?? '');
		$this->assertSame('1', $headers['X-Test']);

		VehicleDetails::refuse_unknown_vehicle();
		$this->assertFalse(is_404(), 'The address stays: it asks for the password.');
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function lists(): array
	{
		return array(
			'grid'          => array( '[rentiva_vehicles_grid]' ),
			'list'          => array( '[rentiva_vehicles_list]' ),
			'featured'      => array( '[rentiva_featured_vehicles]' ),
			'search'        => array( '[rentiva_search_results]' ),
			'booking form'  => array( '[rentiva_booking_form]' ),
			'contact form'  => array( '[rentiva_contact show_vehicle_selector="1"]' ),
		);
	}

	/**
	 * @dataProvider lists
	 */
	public function test_no_list_names_it(string $shortcode): void
	{
		$this->go_to(home_url('/'));
		foreach (array( false, true ) as $entered) {
			$entered ? $this->enter_password('vitrin') : $this->forget_password();
			$html = do_shortcode($shortcode);

			$this->assertStringContainsString(self::OPEN, $html, 'The list works.');
			$this->assertStringNotContainsString(self::LOCKED, $html);
		}
	}

	public function test_a_list_of_chosen_vehicles_leaves_it_out(): void
	{
		foreach (array( 'rentiva_vehicles_list', 'rentiva_featured_vehicles' ) as $tag) {
			$html = do_shortcode('[' . $tag . ' ids="' . $this->locked . ',' . $this->open . '"]');

			$this->assertStringContainsString(self::OPEN, $html, $tag);
			$this->assertStringNotContainsString(self::LOCKED, $html, $tag);
		}
	}

	public function test_saved_vehicles_leave_it_out(): void
	{
		$user = (int) self::factory()->user->create();
		wp_set_current_user($user);
		update_user_meta($user, 'mhmrentiva_favorites', array( $this->locked, $this->open ));

		foreach (array( do_shortcode('[rentiva_my_favorites]'), (string) AccountRenderer::render_favorites() ) as $html) {
			$this->assertStringContainsString(self::OPEN, $html);
			$this->assertStringNotContainsString(self::LOCKED, $html);
		}
	}

	public function test_its_reviews_are_not_quoted_elsewhere(): void
	{
		foreach (array( $this->locked => 'Kimse bilmesin', $this->open => 'Tertemiz araba' ) as $vehicle => $text) {
			$comment = (int) self::factory()->comment->create(array(
				'comment_post_ID'  => $vehicle,
				'comment_type'     => 'review',
				'comment_approved' => '1',
				'comment_content'  => $text . ' yorum',
				'comment_author'   => 'Deniz Kaya',
			));
			update_comment_meta($comment, 'mhmrentiva_rating', 5);
			$booking = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
			update_post_meta($booking, '_mhmrentiva_vehicle_id', $vehicle);
			update_post_meta($booking, '_mhmrentiva_customer_review', $text . ' rezervasyon');
			update_post_meta($booking, '_mhmrentiva_review_approved', '1');
			update_post_meta($booking, '_mhmrentiva_customer_rating', 5);
		}

		$html = do_shortcode('[rentiva_testimonials]');

		$this->assertStringContainsString('Tertemiz araba yorum', $html);
		$this->assertStringContainsString('Tertemiz araba rezervasyon', $html);
		$this->assertStringNotContainsString('Kimse bilmesin', $html);

		$count = new \ReflectionMethod(\MHMRentiva\Admin\Frontend\Shortcodes\Testimonials::class, 'get_testimonials_count');
		$this->assertSame(2, $count->invoke(null, array()), 'The total promises only what the list shows.');
	}

	public function test_it_is_not_suggested_in_place_of_another_vehicle(): void
	{
		$third = $this->vehicle('Renault Clio', 'renault-clio', '');
		$ids   = array_column(
			Util::get_alternative_vehicles(
				$third,
				gmdate('Y-m-d', strtotime('+20 days')),
				'10:00',
				gmdate('Y-m-d', strtotime('+22 days')),
				'10:00',
				10
			),
			'id'
		);

		$this->assertContains($this->open, array_map('intval', $ids));
		$this->assertNotContains($this->locked, array_map('intval', $ids));
	}

	public function test_the_booking_form_takes_it_from_the_address_only_with_the_password(): void
	{
		$this->go_to(home_url('/'));
		$tag = '[rentiva_booking_form vehicle_id="' . $this->locked . '"]';

		$this->assertStringNotContainsString(self::LOCKED, do_shortcode($tag));

		$this->enter_password('vitrin');
		$this->assertStringContainsString(self::LOCKED, do_shortcode($tag));
	}

	public function test_a_request_for_it_is_answered_only_with_the_password(): void
	{
		$this->assertFalse(VehicleDataHelper::is_readable_by_visitor($this->locked));
		try {
			SecurityHelper::validate_public_vehicle_id($this->locked);
			$this->fail('A visitor without the password was answered.');
		} catch (\InvalidArgumentException $e) {
			unset($e);
		}

		$this->enter_password('vitrin');
		$this->assertTrue(VehicleDataHelper::is_readable_by_visitor($this->locked));
		$this->assertSame($this->locked, SecurityHelper::validate_public_vehicle_id($this->locked));
		$this->assertFalse(VehicleDataHelper::is_publicly_readable($this->locked), 'The rule shared caches rely on does not move with the visitor.');
	}

	public function test_the_password_opens_no_unpublished_vehicle(): void
	{
		$this->enter_password('vitrin');
		wp_update_post(array( 'ID' => $this->locked, 'post_status' => 'draft' ));

		$this->assertFalse(VehicleDataHelper::is_readable_by_visitor($this->locked));
	}

	public function test_its_closed_days_are_read_only_with_the_password_and_never_cached(): void
	{
		$request = new \WP_REST_Request('GET', '/mhm-rentiva/v1/vehicles/' . $this->locked . '/blocked-dates');
		$request->set_param('id', $this->locked);
		$this->assertSame(404, BlockedDates::get_blocked_dates($request)->get_status());

		$this->enter_password('vitrin');
		$answer = BlockedDates::get_blocked_dates($request);
		$this->assertSame(200, $answer->get_status());
		$this->assertStringContainsString('no-store', (string) ( $answer->get_headers()['Cache-Control'] ?? '' ));

		$request->set_param('id', $this->open);
		$this->assertArrayNotHasKey('Cache-Control', BlockedDates::get_blocked_dates($request)->get_headers());
	}
}
