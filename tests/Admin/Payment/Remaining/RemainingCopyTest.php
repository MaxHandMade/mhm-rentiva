<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Remaining;

use MHMRentiva\Admin\Booking\Pricing\RentalQuote;
use MHMRentiva\Admin\Frontend\Shortcodes\Rvs\RvsBreakdown;
use MHMRentiva\Admin\Payment\Remaining\RemainingCopy;
use MHMRentiva\Admin\Payment\Remaining\RemainingFreeze;
use MHMRentiva\Admin\Payment\Remaining\RemainingPolicy;
use MHMRentiva\Admin\Payment\WooCommerce\CheckoutJourney;
use MHMRentiva\Admin\Core\Utilities\Templates;
use WP_UnitTestCase;

/**
 * An online remainder reads "Online by {date}" and carries the loss sentence on
 * every customer surface; a pickup booking prints exactly what it always did.
 *
 * @covers \MHMRentiva\Admin\Payment\Remaining\RemainingCopy
 * @covers \MHMRentiva\Admin\Frontend\Shortcodes\Rvs\RvsBreakdown
 */
final class RemainingCopyTest extends WP_UnitTestCase
{
	private const DEADLINE_GMT = '2031-03-09 10:00:00';

	private int $vehicle_id;

	/** @var list<int> */
	private array $online_vehicles = array();

	public function setUp(): void
	{
		parent::setUp();
		$this->vehicle_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish' ));
		add_filter('mhmrentiva_vehicle_remaining_policy', array( $this, 'policy_filter' ), 10, 2);
	}

	public function tearDown(): void
	{
		remove_filter('mhmrentiva_vehicle_remaining_policy', array( $this, 'policy_filter' ), 10);
		parent::tearDown();
	}

	/**
	 * @param mixed $policy
	 * @return mixed
	 */
	public function policy_filter($policy, $vehicle_id)
	{
		return in_array( (int) $vehicle_id, $this->online_vehicles, true) ? 'online' : $policy;
	}

	private function booking(bool $online): int
	{
		$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($id, '_mhmrentiva_total_price', '1000');
		update_post_meta($id, '_mhmrentiva_deposit_amount', '100');
		update_post_meta($id, '_mhmrentiva_remaining_amount', '900');
		update_post_meta($id, '_mhmrentiva_payment_type', 'deposit');
		update_post_meta($id, '_mhmrentiva_rental_days', '2');
		if ($online) {
			update_post_meta($id, RemainingPolicy::BOOKING_META, RemainingPolicy::ONLINE);
			update_post_meta($id, RemainingFreeze::DEADLINE_META, self::DEADLINE_GMT);
		}

		return $id;
	}

	private function date_text(): string
	{
		return wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) strtotime(self::DEADLINE_GMT . ' UTC'));
	}

	private function loss(): string
	{
		return 'If the remainder is not paid by ' . $this->date_text() . ', the booking is cancelled and the deposit is not refunded.';
	}

	private function render_breakdown(array $breakdown): string
	{
		return (string) Templates::render('partials/rvs/breakdown', array( 'breakdown' => $breakdown ), true);
	}

	public function test_helper_copy_uses_the_site_date_format(): void
	{
		update_option('date_format', 'Y-m-d');
		update_option('time_format', 'H:i');
		$id = $this->booking(true);

		$this->assertSame('Online by 2031-03-09 10:00', RemainingCopy::due_label($id));
		$this->assertSame(
			'If the remainder is not paid by 2031-03-09 10:00, the booking is cancelled and the deposit is not refunded.',
			RemainingCopy::loss_sentence_for($id)
		);
	}

	public function test_helper_is_silent_for_a_pickup_booking(): void
	{
		$id = $this->booking(false);

		$this->assertNull(RemainingCopy::due_label($id));
		$this->assertNull(RemainingCopy::loss_sentence_for($id));
	}

	public function test_online_booking_breakdown_names_the_deadline(): void
	{
		$html = $this->render_breakdown(RvsBreakdown::from_booking($this->booking(true)));

		$this->assertStringContainsString('Online by ' . $this->date_text(), $html);
		$this->assertStringContainsString($this->loss(), $html);
		$this->assertStringNotContainsString('Due at pickup', $html);
	}

	public function test_pickup_booking_breakdown_is_todays_copy(): void
	{
		$breakdown = RvsBreakdown::from_booking($this->booking(false));
		$html      = $this->render_breakdown($breakdown);

		$this->assertStringContainsString('Due at pickup', $html);
		$this->assertStringNotContainsString('Online by', $html);
		$this->assertStringNotContainsString('not refunded', $html);
		$this->assertArrayNotHasKey('due_label', (array) $breakdown['on_pickup']);
		$this->assertArrayNotHasKey('loss', (array) $breakdown['on_pickup']);
	}

	public function test_form_and_checkout_summary_carry_the_loss_sentence_before_a_booking_exists(): void
	{
		$this->online_vehicles[] = $this->vehicle_id;
		$start                   = strtotime('2031-03-10 10:00:00 UTC');
		$deadline                = RemainingCopy::deadline_before_booking($this->vehicle_id, $start);
		$this->assertNotNull($deadline);

		$quote = new RentalQuote(2, array(), 500.0, 1.0, 1.0, 0, 0.0, 1000.0, 0.0, 1000.0);
		$html  = $this->render_breakdown(RvsBreakdown::from_quote($quote, 100.0, array(), 10.0, $deadline));

		$this->assertStringContainsString(RemainingCopy::due_label_at($deadline), $html);
		$this->assertStringContainsString(RemainingCopy::loss_sentence($deadline), $html);

		$snap = array(
			'vehicle_id'     => $this->vehicle_id,
			'pickup_date'    => '2031-03-10',
			'pickup_time'    => '10:00',
			'rental_days'    => 2,
			'total_price'    => 1000,
			'deposit_amount' => 100,
			'payment_type'   => 'deposit',
		);
		$summary = $this->render_breakdown(CheckoutJourney::breakdown_of($snap));
		$this->assertStringContainsString('If the remainder is not paid by', $summary);
		$this->assertStringContainsString('Online by', $summary);
	}

	public function test_pickup_vehicle_summary_is_unchanged(): void
	{
		$quote  = new RentalQuote(2, array(), 500.0, 1.0, 1.0, 0, 0.0, 1000.0, 0.0, 1000.0);
		$before = $this->render_breakdown(RvsBreakdown::from_quote($quote, 100.0, array(), 10.0));
		$null   = $this->render_breakdown(RvsBreakdown::from_quote($quote, 100.0, array(), 10.0, RemainingCopy::deadline_before_booking($this->vehicle_id, strtotime('2031-03-10 10:00:00 UTC'))));

		$this->assertSame($before, $null);
		$this->assertStringContainsString('Due at pickup', $null);
	}

	public function test_confirmation_email_carries_the_deadline_and_loss_sentence(): void
	{
		$id   = $this->booking(true);
		$data = array(
			'booking'  => array(
				'id'               => $id,
				'payment_type'     => 'deposit',
				'deposit_amount'   => 100,
				'remaining_amount' => 900,
				'total_price'      => 1000,
			),
			'customer' => array( 'name' => 'Jane' ),
		);

		$online = $this->render_email($data);
		$this->assertStringContainsString('Online by ' . $this->date_text(), $online);
		$this->assertStringContainsString($this->loss(), $online);

		$data['booking']['id'] = $this->booking(false);
		$pickup                = $this->render_email($data);
		$this->assertStringNotContainsString('Online by', $pickup);
		$this->assertStringNotContainsString('not refunded', $pickup);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function render_email(array $data): string
	{
		ob_start();
		include MHMRENTIVA_PLUGIN_DIR . 'templates/emails/booking-created-customer.html.php';

		return (string) ob_get_clean();
	}
}
