<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Resource;

use MHMRentiva\Admin\Booking\Handover\HandoverMetaBox;
use MHMRentiva\Admin\Booking\Helpers\CancellationHandler;
use MHMRentiva\Admin\Booking\Legal\AgreementSeal;
use MHMRentiva\Admin\Booking\Legal\LegalDocRenderer;
use MHMRentiva\Admin\Booking\ListTable\BookingColumns;
use MHMRentiva\Admin\Booking\Meta\BookingEditMetaBox;
use MHMRentiva\Admin\Booking\Meta\BookingMeta;
use MHMRentiva\Admin\Booking\Meta\BookingStatusBox;
use MHMRentiva\Admin\Booking\Resource\BookingResources;
use MHMRentiva\Admin\ContactMessages\REST\ContactMessagesRestController;
use MHMRentiva\Admin\Customers\CustomersOptimizer;
use MHMRentiva\Admin\Emails\Core\EmailTemplates;
use MHMRentiva\Admin\Emails\Core\Mailer;
use MHMRentiva\Admin\Frontend\Account\AccountDashboardView;
use MHMRentiva\Admin\Frontend\Account\AccountRenderer;
use MHMRentiva\Admin\Frontend\Account\BookingSummaryPage;
use MHMRentiva\Admin\Frontend\Shortcodes\ContactForm;
use MHMRentiva\Admin\Payment\Pickup\PickupView;
use MHMRentiva\Admin\Payment\WooCommerce\CheckoutJourney;
use MHMRentiva\Admin\Payment\WooCommerce\RemainingPaymentHandler;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Admin\PostTypes\Logs\PostType;
use MHMRentiva\Admin\Privacy\BookingExporter;
use MHMRentiva\Admin\Reports\Repository\ReportRepository;
use MHMRentiva\Admin\Utilities\Dashboard\DashboardService;
use MHMRentiva\Core\Repository\BookingEnricher;
use MHMRentiva\Tests\Support\FakeBookingResource;
use MHMRentiva\Tests\Support\NestedTransactions;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * Every screen, e-mail and order line that names a booking's vehicle names
 * what was booked instead when the booking takes no vehicle. A vehicle's
 * booking reads as it did, and so does one whose add-on is switched off.
 *
 * @covers \MHMRentiva\Admin\Booking\Resource\BookingResources::label_of
 * @covers \MHMRentiva\Admin\Booking\Resource\BookingResources::label_of_data
 */
final class ResourceNameTest extends WP_UnitTestCase
{
	use NestedTransactions;
	use WooCommerceFixtures;

	private const KEY   = 'run:7';
	private const LABEL = 'Airport <Centre> & 10:00';
	private const EMAIL = 'seat@example.test';
	private const TEXT  = 'The accepted text.';

	private FakeBookingResource $resource;

	private int $customer;

	private int $asked = 0;

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();
		$this->resource        = new FakeBookingResource(self::KEY);
		$this->resource->label = self::LABEL;
		add_filter('mhmrentiva_booking_resource', array( $this, 'answer' ), 10, 2);
		$this->customer = self::factory()->user->create(array( 'role' => 'administrator', 'user_email' => self::EMAIL ));
		wp_set_current_user($this->customer);
		$this->nest_transactions();
	}

	public function tearDown(): void
	{
		$this->unnest_transactions();
		parent::tearDown();
	}

	/**
	 * @param mixed $resource
	 * @return mixed
	 */
	public function answer($resource, string $key)
	{
		++$this->asked;

		return self::KEY === $key ? $this->resource : $resource;
	}

	/** @param array<string, mixed> $meta */
	private function booking(array $meta = array()): int
	{
		$day = gmdate('Y-m-d', time() + 2 * DAY_IN_SECONDS);

		return (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_booking',
			'post_status' => 'publish',
			'post_title'  => 'Booking of nobody',
			'meta_input'  => $meta + array(
				BookingResources::META            => self::KEY,
				'_mhmrentiva_status'              => 'confirmed',
				'_mhmrentiva_payment_type'        => 'deposit',
				'_mhmrentiva_payment_status'      => 'partially_paid',
				'_mhmrentiva_deposit_amount'      => '50',
				'_mhmrentiva_remaining_amount'    => '150',
				'_mhmrentiva_total_price'         => '200',
				'_mhmrentiva_customer_user_id'    => $this->customer,
				'_mhmrentiva_customer_email'      => self::EMAIL,
				'_mhmrentiva_contact_email'       => self::EMAIL,
				'_mhmrentiva_customer_name'       => 'Sea Ter',
				'_mhmrentiva_pickup_date'         => $day,
				'_mhmrentiva_start_time'          => '10:00',
				'_mhmrentiva_pickup_time'         => '10:00',
				'_mhmrentiva_dropoff_date'        => $day,
				'_mhmrentiva_end_time'            => '11:00',
				'_mhmrentiva_dropoff_time'        => '11:00',
				'_mhmrentiva_start_ts'            => (int) strtotime($day . ' 10:00 UTC'),
				'_mhmrentiva_end_ts'              => (int) strtotime($day . ' 11:00 UTC'),
				'_mhmrentiva_terms_accepted_at'   => '2026-12-03 09:50:00',
				'_mhmrentiva_terms_version'       => hash('sha256', self::TEXT),
				'_mhmrentiva_terms_text'          => self::TEXT,
			),
		));
	}

	private function vehicle_booking(): int
	{
		return $this->booking(array(
			BookingResources::META    => '',
			'_mhmrentiva_vehicle_id'  => (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish', 'post_title' => 'Test Roadster' )),
		));
	}

	private function printed(callable $print): string
	{
		ob_start();
		try {
			$print();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	private function takes_a_vehicle(int $id): bool
	{
		return (int) get_post_meta($id, '_mhmrentiva_vehicle_id', true) > 0;
	}

	/** @param list<array<string, mixed>> $rows */
	private function row(array $rows, int $id): array
	{
		foreach ($rows as $row) {
			if ($id === (int) $row['id']) {
				return $row;
			}
		}
		$this->fail('The booking is not listed.');
	}

	private function private_call(string $class, string $method, ...$args)
	{
		return ( new \ReflectionMethod($class, $method) )->invoke(null, ...$args);
	}

	/** @return array<string, mixed> */
	private function data(int $id): array
	{
		return array(
			'vehicle_id'   => (int) get_post_meta($id, '_mhmrentiva_vehicle_id', true),
			'resource'     => (string) get_post_meta($id, BookingResources::META, true),
			'pickup_date'  => '2031-03-11',
			'pickup_time'  => '10:00',
			'dropoff_date' => '2031-03-11',
			'dropoff_time' => '11:00',
			'total_price'  => 200.0,
			'guests'       => 2,
		);
	}

	private function order_line(int $id): \WC_Order_Item_Product
	{
		$item = new \WC_Order_Item_Product();
		WooCommerceBridge::add_order_item_meta($item, 'k', array( 'mhmrentiva_booking_data' => $this->data($id) ), new \WC_Order());

		return $item;
	}

	private function summary_page(int $id): string
	{
		$GLOBALS['wp_query']->init();
		$GLOBALS['wp_query']->set(BookingSummaryPage::QUERY_VAR, (string) $id);
		BookingSummaryPage::maybe_render();
		$html = $this->printed(static function (): void {
			include BookingSummaryPage::template_include('/theme/index.php');
		});
		$GLOBALS['wp_query']->init();

		return $html;
	}

	private function agreement(int $id): array
	{
		$doc = AgreementSeal::seal_online($id);
		$this->assertIsArray($doc);

		return $doc['payload'];
	}

	private function read(string $reader, int $id): string
	{
		// As on a page: a reader that asks for post 0 is given this one.
		$GLOBALS['post'] = self::factory()->post->create_and_get(array( 'post_type' => 'page', 'post_title' => 'The page' ));
		$text            = $this->reader($reader, $id);
		$this->assertStringNotContainsString('The page', $text);

		return $text;
	}

	private function reader(string $reader, int $id): string
	{
		switch ($reader) {
			case 'mail context':
				return (string) Mailer::getBookingContext($id)['vehicle']['title'];
			case 'mail sent for a test':
				return (string) $this->private_call(EmailTemplates::class, 'build_context', 'booking_created_customer', $id)['vehicle']['title'];
			case 'cancellation copy':
				$mails = array();
				add_filter('pre_wp_mail', static function ($short, array $mail) use (&$mails): bool {
					$mails[] = $mail['message'];
					return true;
				}, 10, 2);
				$this->private_call(CancellationHandler::class, 'send_cancellation_email', $id, '', 0);
				return implode('', $mails);
			case 'agreement':
				return (string) $this->agreement($id)['vehicle']['title'];
			case 'bookings list':
				return $this->printed(static fn() => BookingColumns::render('mhmrentiva_booking_vehicle', $id));
			case 'status box':
				require_once ABSPATH . 'wp-admin/includes/meta-boxes.php';
				set_current_screen('post.php');
				$GLOBALS['post'] = get_post($id);
				return $this->printed(static fn() => BookingStatusBox::render(get_post($id)));
			case 'details box':
				return $this->printed(static fn() => BookingMeta::render_meta_box(get_post($id)));
			case 'edit box':
				return $this->printed(static fn() => BookingEditMetaBox::render(get_post($id)));
			case 'account, next booking':
				return AccountDashboardView::next_card($id)['vehicle'];
			case 'account, list':
				return (string) AccountRenderer::booking_view_row(get_post($id))['vehicle_title'];
			case 'account, payments':
				return (string) AccountRenderer::get_payment_history_data()['data']['payments'][0]['booking_title'];
			case 'account, detail':
				return AccountRenderer::render_booking_detail($id);
			case 'account, printable':
				return $this->summary_page($id);
			case 'request':
				return PickupView::vehicle_among($id, array());
			case 'remaining payment order':
				$this->ensure_booking_product('200');
				$order = RemainingPaymentHandler::get_or_create_remaining_order($id);
				$this->assertInstanceOf(\WC_Order::class, $order);
				return (string) current($order->get_items())->get_name();
			case 'checkout summary':
				return CheckoutJourney::cart_summary_vars($this->data($id))['summary']['title'];
			case 'cart line name':
				return WooCommerceBridge::booking_line_name(array( 'mhmrentiva_booking_data' => $this->data($id) ));
			case 'cart line name, booked':
				return WooCommerceBridge::booking_line_name(array( 'mhmrentiva_booking_id' => $id ));
			case 'cart details':
				return implode('|', array_map(static fn(array $row): string => $row['key'] . '=' . $row['value'], WooCommerceBridge::get_item_data(array(), array( 'mhmrentiva_booking_data' => $this->data($id) ))));
			case 'cart details, booked':
				return implode('|', array_map(static fn(array $row): string => $row['key'] . '=' . $row['value'], WooCommerceBridge::get_item_data(array(), array( 'mhmrentiva_booking_id' => $id ))));
			case 'order line':
				return (string) $this->order_line($id)->get_meta($this->takes_a_vehicle($id) ? 'Vehicle' : 'Booking');
			case 'personal data export':
				$pairs = array_column($this->private_call(BookingExporter::class, 'fields', $id), 'value', 'name');
				$this->assertArrayNotHasKey($this->takes_a_vehicle($id) ? 'Booked service' : 'Vehicle', $pairs);
				return $pairs[ $this->takes_a_vehicle($id) ? 'Vehicle' : 'Booked service' ] ?? '';
			case 'customer panel':
				return (string) $this->row(CustomersOptimizer::get_recent_bookings(self::EMAIL), $id)['vehicle'];
			case 'report, upcoming':
				return (string) $this->row(ReportRepository::get_upcoming_operations_paginated(1, 50)['items'], $id)['vehicle_title'];
			case 'dashboard, recent':
				delete_transient('mhmrentiva_dashboard_recent_bookings_v4');
				return (string) $this->row(DashboardService::get_recent_bookings(), $id)['vehicle_title'];
			case 'dashboard, list':
				return (string) $this->row(DashboardService::get_recent_bookings_paginated(1, 50)['items'], $id)['vehicle_title'];
			case 'contact message':
				return ContactMessagesRestController::booking($id)['vehicle_title'];
			case 'contact form':
				return $this->row($this->private_call(ContactForm::class, 'own_booking_rows'), $id)['vehicle'];
		}
		$this->fail('No such reader.');
	}

	/**
	 * Reader, whether it prints HTML, and what stands there while nobody knows
	 * the name.
	 *
	 * @return array<string, array{0: string, 1: bool, 2: string}>
	 */
	public static function readers(): array
	{
		return array(
			'mail context'            => array( 'mail context', false, '' ),
			'mail sent for a test'    => array( 'mail sent for a test', false, '' ),
			'cancellation copy'       => array( 'cancellation copy', true, 'Vehicle:' ),
			'agreement'               => array( 'agreement', false, '' ),
			'bookings list'           => array( 'bookings list', true, '—' ),
			'status box'              => array( 'status box', true, 'Booking summary' ),
			'details box'             => array( 'details box', true, 'Booking Summary' ),
			'edit box'                => array( 'edit box', true, '<strong>—</strong>' ),
			'account, next booking'   => array( 'account, next booking', false, 'N/A' ),
			'account, list'           => array( 'account, list', false, '' ),
			'account, payments'       => array( 'account, payments', false, 'N/A' ),
			'account, detail'         => array( 'account, detail', true, 'Unknown Vehicle' ),
			'account, printable'      => array( 'account, printable', true, 'Unknown Vehicle' ),
			'request'                 => array( 'request', false, '' ),
			'remaining payment order' => array( 'remaining payment order', false, 'Remaining Payment - Vehicle #' ),
			'checkout summary'        => array( 'checkout summary', false, '' ),
			'cart line name'          => array( 'cart line name', false, 'Vehicle Rental Booking' ),
			'cart line name, booked'  => array( 'cart line name, booked', false, 'Vehicle Rental Booking' ),
			'cart details'            => array( 'cart details', false, 'Payment Type' ),
			'cart details, booked'    => array( 'cart details, booked', false, 'Payment Type' ),
			'order line'              => array( 'order line', false, '' ),
			'personal data export'    => array( 'personal data export', false, '' ),
			'customer panel'          => array( 'customer panel', false, 'Booking of nobody' ),
			'report, upcoming'        => array( 'report, upcoming', false, '' ),
			'dashboard, recent'       => array( 'dashboard, recent', false, '' ),
			'dashboard, list'         => array( 'dashboard, list', false, '' ),
			'contact message'         => array( 'contact message', false, '' ),
			'contact form'            => array( 'contact form', false, '' ),
		);
	}

	/** @dataProvider readers */
	public function test_it_names_what_was_booked(string $reader, bool $html, string $unnamed): void
	{
		$text = $this->read($reader, $this->booking());

		$this->assertStringContainsString($html ? esc_html(self::LABEL) : self::LABEL, $text);
		$this->assertStringNotContainsString($html ? '<Centre>' : '&lt;', $text);
		foreach (array( 'Unknown Vehicle', 'N/A', 'Vehicle:', '>Vehicle<', 'Vehicle Rental Booking' ) as $wrong) {
			$this->assertStringNotContainsString($wrong, $text);
		}
	}

	/** @dataProvider readers */
	public function test_without_its_add_on_it_reads_as_it_did(string $reader, bool $html, string $unnamed): void
	{
		remove_filter('mhmrentiva_booking_resource', array( $this, 'answer' ), 10);
		$text = $this->read($reader, $this->booking());

		$this->assert_unnamed($reader, $text, $html, $unnamed);
	}

	/** @dataProvider readers */
	public function test_a_name_that_cannot_be_read_breaks_nothing(string $reader, bool $html, string $unnamed): void
	{
		$this->resource->label_fails = new \RuntimeException('no name');
		$text                        = $this->read($reader, $this->booking());

		$this->assert_unnamed($reader, $text, $html, $unnamed);
	}

	private function assert_unnamed(string $reader, string $text, bool $html, string $unnamed): void
	{
		$this->assertStringNotContainsString('Airport', $text);
		if ('edit box' !== $reader) {
			$this->assertStringNotContainsString('Booked service', $text);
		}
		if ($html || '' !== $unnamed) {
			$this->assertStringContainsString($unnamed, $text);
		} else {
			$this->assertSame('', $text);
		}
	}

	/** @dataProvider readers */
	public function test_a_vehicles_booking_is_named_after_it_and_asks_nobody(string $reader): void
	{
		$text = $this->read($reader, $this->vehicle_booking());

		$this->assertStringContainsString('Test Roadster', $text);
		$this->assertStringNotContainsString('Booked service', $text);
		$this->assertSame(0, $this->asked);
	}

	public function test_a_vehicles_booking_has_no_name_of_its_own(): void
	{
		$id = $this->vehicle_booking();

		$this->assertSame('', BookingResources::label_of($id));
		$this->assertSame('unnamed', BookingResources::label_of($id, 'unnamed'));
		$this->assertSame('', BookingResources::label_of_data($this->data($id)));
	}

	/** A name beside a vehicle would name something the booking does not take. */
	public function test_a_booking_with_both_keeps_the_vehicles_name(): void
	{
		$id = $this->both();

		$this->assertSame('', BookingResources::label_of($id));
		$this->assertSame('', BookingResources::label_of_data($this->data($id)));
		$this->assertSame('Test Roadster', $this->read('mail context', $id));
		$box = $this->read('edit box', $id);
		$this->assertStringContainsString('<strong>Test Roadster</strong>', $box);
		$this->assertStringNotContainsString('is not active', $box);
	}

	/** The add-on is said to be off when it is, not when only the name fails. */
	public function test_the_edit_box_tells_a_missing_name_from_a_missing_add_on(): void
	{
		$id  = $this->booking();
		$off = 'The add-on that sold this booking is not active';
		$this->assertStringNotContainsString($off, $this->read('edit box', $id));

		$this->resource->label_fails = new \RuntimeException('no name');
		$this->assertStringNotContainsString($off, $this->read('edit box', $id));

		remove_all_filters('mhmrentiva_booking_resource');
		$this->assertStringContainsString($off, $this->read('edit box', $id));
	}

	public function test_a_vehicle_without_a_title_is_no_service(): void
	{
		$vehicle = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_title' => '' ));

		$this->assertSame('', BookingResources::name_of(BookingResources::for_data(array( 'vehicle_id' => $vehicle )), 'Booked service'));
	}

	private function both(): int
	{
		$first   = gmdate('Y-m-d', time() + 2 * DAY_IN_SECONDS);
		$vehicle = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_title' => 'Test Roadster' ));
		update_post_meta($vehicle, '_mhmrentiva_booking_blocked_dates', array( $first, '2031-01-01' ));

		return $this->booking(array( '_mhmrentiva_vehicle_id' => $vehicle, '_mhmrentiva_dropoff_date' => gmdate('Y-m-d', time() + 3 * DAY_IN_SECONDS) ));
	}

	public function test_a_transfers_summary_is_titled_by_its_label_and_keeps_its_facts(): void
	{
		add_filter('mhmrentiva_location_by_id', static fn($none, $id) => (object) array( 'name' => 'Stop ' . $id ), 10, 2);
		$data    = array( 'booking_type' => 'transfer', 'transfer_origin_id' => 7, 'transfer_destination_id' => 8 ) + $this->data($this->booking());
		$summary = CheckoutJourney::cart_summary_vars($data)['summary'];

		$this->assertSame(self::LABEL, $summary['title']);
		$this->assertStringContainsString('2 passengers', $summary['dates']);
		$this->assertStringNotContainsString('Airport', $summary['dates'], 'Its name is said once.');
		$this->assertSame(self::LABEL, WooCommerceBridge::booking_line_name(array( 'mhmrentiva_booking_data' => $data )));
	}

	public function test_an_add_on_still_names_the_line_last(): void
	{
		add_filter('mhmrentiva_cart_item_name', static fn(string $name): string => $name . '!');

		$this->assertSame(self::LABEL . '!', WooCommerceBridge::booking_line_name(array( 'mhmrentiva_booking_data' => $this->data($this->booking()) )));
	}

	public function test_the_agreement_prints_it_as_a_service(): void
	{
		$id  = $this->booking();
		$doc = AgreementSeal::seal_online($id);

		$this->assertSame(0, $doc['payload']['vehicle']['id']);
		$html = LegalDocRenderer::html($doc, 'print');
		$this->assertStringContainsString(esc_html(self::LABEL), $html);
		$this->assertStringContainsString('Booked service', $html);
		$this->assertStringNotContainsString('>Vehicle<', $html);
	}

	public function test_a_row_that_has_a_name_or_no_number_is_left_alone(): void
	{
		$rows  = array( array( 'id' => (string) $this->booking(), 'vehicle_title' => 'Test Roadster' ), array( 'vehicle_title' => null ) );
		$given = $rows;
		BookingEnricher::name_what_was_booked($rows);

		$this->assertSame($given, $rows);
	}

	/** The report names the bookings of the page it shows, in their order. */
	public function test_the_report_asks_only_for_the_page_it_shows(): void
	{
		$ids = array();
		foreach (array( 4, 2, 5, 3 ) as $days) {
			$ids[ $days ] = $this->booking(array( '_mhmrentiva_pickup_date' => gmdate('Y-m-d', time() + $days * DAY_IN_SECONDS) ));
		}
		$this->asked = 0;
		$page        = ReportRepository::get_upcoming_operations_paginated(2, 2);

		$this->assertSame(4, $page['total']);
		$this->assertSame(array( self::LABEL, self::LABEL ), array_column($page['items'], 'vehicle_title'));
		$this->assertSame(array( $ids[4], $ids[5] ), array_map('intval', array_column($page['items'], 'id')));
		$this->assertSame(array( 0, 1 ), array_keys($page['items']));
		$this->assertSame(2, $this->asked);
	}

	/** A row of the transfer table may carry a booking's number. */
	public function test_the_report_leaves_the_transfer_tables_rows_alone(): void
	{
		$id    = $this->booking();
		$table = $GLOBALS['wpdb']->prefix . 'mhmrentiva_transfers';
		$day   = gmdate('Y-m-d', time() + 2 * DAY_IN_SECONDS);
		$row   = "SELECT {$id} AS id, 'Transfer guest' AS customer_name, NULL AS customer_phone, NULL AS vehicle_title, NULL AS vehicle_plate, '{$day}' AS start_date, 'A' AS origin, 'B' AS destination, 'confirmed' AS status, 'transfer' AS type";
		add_filter('query', static function ($query) use ($table, $row) {
			if (str_starts_with(ltrim( (string) $query), 'SHOW TABLES') && str_contains(stripslashes( (string) $query), $table)) {
				return "SELECT '{$table}'";
			}
			return str_contains( (string) $query, "FROM `{$table}`") ? $row : $query;
		});

		$titles = array_column(ReportRepository::get_upcoming_operations_paginated(1, 10)['items'], 'vehicle_title', 'customer_name');

		$this->assertCount(2, $titles);
		$this->assertNull($titles['Transfer guest']);
		unset($titles['Transfer guest']);
		$this->assertSame(array( self::LABEL ), array_values($titles));
	}

	public function test_the_dashboard_does_not_keep_an_old_name(): void
	{
		delete_transient('mhmrentiva_dashboard_recent_bookings_v4');
		$id = $this->booking();
		$this->assertSame(self::LABEL, $this->row(DashboardService::get_recent_bookings(), $id)['vehicle_title']);
		$this->resource->label = 'Harbour 11:00';

		$this->assertSame('Harbour 11:00', $this->row(DashboardService::get_recent_bookings(), $id)['vehicle_title']);
	}

	public function test_cancelling_it_logs_no_failure_to_free_a_vehicle(): void
	{
		$named   = $this->booking();
		$both    = $this->both();
		$missing = $this->booking(array( BookingResources::META => '' ));
		foreach (array( $named, $both, $missing ) as $id) {
			CancellationHandler::cancel_booking($id, $this->customer, 'called off', true);
			$this->assertSame('cancelled', get_post_meta($id, '_mhmrentiva_status', true));
		}

		$this->assertSame(0, $this->release_errors($named));
		$this->assertSame(0, $this->release_errors($both));
		$this->assertSame(array( '2031-01-01' ), get_post_meta( (int) get_post_meta($both, '_mhmrentiva_vehicle_id', true), '_mhmrentiva_booking_blocked_dates', true), 'Its vehicle is released.');
		$this->assertSame(1, $this->release_errors($missing), 'A booking whose vehicle is missing still says so.');
	}

	private function release_errors(int $id): int
	{
		return count(get_posts(array(
			'post_type'   => PostType::TYPE,
			'post_status' => 'any',
			'numberposts' => -1,
			's'           => 'availability was not released',
			'meta_key'    => '_mhmrentiva_log_booking_id',
			'meta_value'  => (string) $id,
		)));
	}

	public function test_only_a_vehicle_is_handed_over(): void
	{
		$this->assertFalse($this->has_handover_box($this->booking()));
		remove_filter('mhmrentiva_booking_resource', array( $this, 'answer' ), 10);
		$this->assertFalse($this->has_handover_box($this->booking()), 'Nor while its add-on is switched off.');
		$this->assertTrue($this->has_handover_box($this->vehicle_booking()));
		$this->assertTrue($this->has_handover_box($this->both()));
		$this->assertTrue($this->has_handover_box($this->booking(array( BookingResources::META => '' ))), 'A booking whose vehicle is missing keeps the box.');
	}

	private function has_handover_box(int $id): bool
	{
		global $wp_meta_boxes;
		unset($wp_meta_boxes['mhmrentiva_booking']);
		HandoverMetaBox::register();
		do_action('add_meta_boxes', 'mhmrentiva_booking', get_post($id));

		return isset($wp_meta_boxes['mhmrentiva_booking']['normal']['high']['mhmrentiva_handover']);
	}
}
