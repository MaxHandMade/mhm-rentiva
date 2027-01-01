<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Frontend\Account;

use MHMRentiva\Admin\Booking\Helpers\SiteTime;
use MHMRentiva\Admin\Booking\Resource\BookingResources;
use MHMRentiva\Admin\Frontend\Account\AccountController;
use MHMRentiva\Admin\Frontend\Account\AccountDashboardView;
use MHMRentiva\Admin\Frontend\Account\AccountRenderer;
use MHMRentiva\Admin\Frontend\Account\BookingSummaryPage;
use MHMRentiva\Admin\Frontend\Account\BookingTimeline;
use MHMRentiva\Admin\Payment\Pickup\RequestPages;
use MHMRentiva\Admin\Payment\WooCommerce\CheckoutJourney;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\FakeBookingResource;
use MHMRentiva\Tests\Support\TransferRequestFixtures;
use WP_UnitTestCase;

/**
 * An add-on may promise a pick-up between two moments, and the booking's own
 * start may be another one (a flight lands before anybody is met). One filter
 * lets it say so; every page the customer reads then prints that span. With
 * nobody listening each prints what it printed before.
 *
 * @covers \MHMRentiva\Admin\Frontend\Account\PickupSpan
 */
final class PickupSpanTest extends WP_UnitTestCase
{
	use TransferRequestFixtures;

	private const FILTER = 'mhmrentiva_booking_pickup_span';

	private const NOTE = 'You leave by 13:30 at the latest.';

	private int $customer;

	public function setUp(): void
	{
		parent::setUp();
		$this->set_up_transfer_requests();
		CheckoutJourney::register();
		RequestPages::register();
		add_filter('pre_option_date_format', static fn (): string => 'd/m/Y');
		add_filter('pre_option_time_format', static fn (): string => 'H:i');
		add_filter('mhmrentiva_booking_resource', static fn ($resource, $key) => 'seat:7' === $key ? new FakeBookingResource('seat:7') : $resource, 10, 2);
		$this->customer = self::factory()->user->create(array( 'role' => 'customer', 'user_email' => $this->customer_email ));
		wp_set_current_user($this->customer);
	}

	public function tearDown(): void
	{
		$this->tear_down_requests();
		parent::tearDown();
	}

	/** Twelve o'clock is the booking's start; the passenger is met between 12:30 and 13:30. */
	private function promise(string $from = '2031-05-12 12:30', string $to = '2031-05-12 13:30', string $note = self::NOTE): void
	{
		$at = static fn (string $when): int => (int) SiteTime::instant(...explode(' ', $when));
		add_filter(self::FILTER, static fn (): array => array( 'from' => $at($from), 'to' => $at($to), 'note' => $note ));
	}

	private function seat_request(): int
	{
		list( $id ) = $this->transfer_request();
		update_post_meta($id, '_mhmrentiva_customer_user_id', $this->customer);
		$order = $this->order_of($id);
		$order->set_customer_id($this->customer);
		$order->save();

		return $id;
	}

	private function text(string $html): string
	{
		return trim( (string) preg_replace('/\s+/u', ' ', html_entity_decode(wp_strip_all_tags(str_replace('<', ' <', $html)), ENT_QUOTES)));
	}

	private function printable(int $id): string
	{
		$GLOBALS['wp_query']->init();
		$GLOBALS['wp_query']->set(BookingSummaryPage::QUERY_VAR, '1');
		$GLOBALS['wp_query']->set(AccountController::get_endpoint_slug('view_booking', 'view-vehicle-booking'), (string) $id);
		BookingSummaryPage::maybe_render();
		ob_start();
		include BookingSummaryPage::template_include('/theme/index.php');
		$html = (string) ob_get_clean();
		$GLOBALS['wp_query']->init();

		return $html;
	}

	private function received(int $id): string
	{
		ob_start();
		CheckoutJourney::render_thankyou($this->order_of($id)->get_id());

		return (string) ob_get_clean();
	}

	/** @return array<string, string> */
	private function pages(int $id): array
	{
		return array_map(
			$this->text(...),
			array(
				'detail'    => AccountRenderer::render_booking_detail($id),
				'dashboard' => AccountRenderer::render_dashboard(),
				'printable' => $this->printable($id),
				'received'  => $this->received($id),
			)
		);
	}

	public function test_every_page_prints_the_span_instead_of_the_start(): void
	{
		$id = $this->seat_request();
		$this->promise();
		$pages = $this->pages($id);

		$this->assertStringContainsString('Pickup 12/05/2031 · 12:30 – 13:30 Taksim Square', $pages['detail']);
		$this->assertStringContainsString('(upcoming) 12/05/2031 · 12:30 – 13:30', $pages['detail'], 'The progress list.');
		$this->assertStringContainsString('Pickup 12/05/2031 · 12:30 – 13:30 Taksim Square', $pages['dashboard']);
		$this->assertStringContainsString('Pickup 12/05/2031 · 12:30 – 13:30', $pages['printable']);
		$this->assertStringContainsString('Pickup 12/05/2031 12:30 – 13:30 · Taksim Square', $pages['received']);
		foreach ($pages as $page => $text) {
			// The free cancellation limit still counts from the booking's own start, a day before.
			$this->assertDoesNotMatchRegularExpression('#12/05/2031( ·)? 12:00#u', $text, $page);
		}
	}

	public function test_only_the_booking_s_own_page_prints_the_note(): void
	{
		$id = $this->seat_request();
		$this->promise();
		$pages = $this->pages($id);

		$this->assertStringContainsString('Taksim Square ' . self::NOTE, $pages['detail']);
		$this->assertStringNotContainsString(self::NOTE, $pages['dashboard'] . $pages['printable'] . $pages['received']);
	}

	public function test_without_an_answer_the_start_stays(): void
	{
		$id     = $this->seat_request();
		$before = $this->pages($id);
		$this->assertStringContainsString('Pickup 12/05/2031 · 12:00 Taksim Square', $before['detail']);
		$this->assertStringContainsString('Pickup 12/05/2031 12:00 · Taksim Square', $before['received']);

		foreach (array( null, 'soon', array(), array( 'from' => 5 ), array( 'from' => 0, 'to' => 0 ), array( 'from' => 90, 'to' => 60 ), array( 'from' => '5', 'to' => '9' ) ) as $answer) {
			remove_all_filters(self::FILTER);
			add_filter(self::FILTER, static fn () => $answer);
			$this->assertSame($before, $this->pages($id), (string) wp_json_encode($answer));
		}
	}

	public function test_one_moment_is_printed_once_and_two_days_both(): void
	{
		$id = $this->seat_request();
		$this->promise('2031-05-12 12:30', '2031-05-12 12:30', '');
		$this->assertSame('12/05/2031 · 12:30', AccountDashboardView::next_card($id)['pickup']);

		remove_all_filters(self::FILTER);
		$this->promise('2031-05-12 23:30', '2031-05-13 00:30');
		$this->assertSame('12/05/2031 · 23:30 – 13/05/2031 · 00:30', AccountDashboardView::next_card($id)['pickup']);
	}

	public function test_the_filter_is_asked_about_the_booking(): void
	{
		$id    = $this->seat_request();
		$asked = array();
		add_filter(
			self::FILTER,
			static function ($span, $booking_id, $data) use (&$asked) {
				$asked[] = array( $span, $booking_id, $data );

				return $span;
			},
			10,
			3
		);
		AccountDashboardView::next_card($id);

		$this->assertSame(array( array( null, $id, array() ) ), $asked);
	}

	/** What decides whether a payment was forgotten, and the calendar, keep the booking's own start. */
	public function test_the_booking_s_own_start_does_not_move(): void
	{
		$id = $this->seat_request();
		$this->promise();

		$this->assertSame(SiteTime::instant('2031-05-12', '12:00'), BookingTimeline::planned($id)['pickup']);
	}

	public function test_the_checkout_asks_about_the_line_and_prints_its_span(): void
	{
		$this->transfers_on();
		$asked = array();
		add_filter(
			self::FILTER,
			static function ($span, $booking_id, $data) use (&$asked) {
				$asked[] = array( $booking_id, $data['pickup_time'] ?? '' );

				return array( 'from' => (int) SiteTime::instant('2031-05-12', '12:30'), 'to' => (int) SiteTime::instant('2031-05-12', '13:30') );
			},
			10,
			3
		);
		$summary = CheckoutJourney::cart_summary_vars($this->transfer_data($this->site_vehicle))['summary'];

		$this->assertSame(array( array( 0, '12:00' ) ), $asked);
		$this->assertStringStartsWith('12/05/2031 12:30 – 13:30 · ', $summary['dates']);
	}

	/** Once it is booked the booking answers, not the line it was made from. */
	public function test_an_answered_request_s_order_page_asks_about_the_booking(): void
	{
		$id = $this->seat_request();
		update_post_meta($id, '_mhmrentiva_status', 'confirmed');
		add_filter(
			self::FILTER,
			static fn ($span, $booking_id) => $booking_id === $id
				? array( 'from' => (int) SiteTime::instant('2031-05-12', '12:30'), 'to' => (int) SiteTime::instant('2031-05-12', '13:30') )
				: $span,
			10,
			2
		);
		$text = $this->text($this->received($id));

		$this->assertStringContainsString('12/05/2031 12:30 – 13:30 · ', $text);
		$this->assertStringNotContainsString('12:00', $text);
	}
}
