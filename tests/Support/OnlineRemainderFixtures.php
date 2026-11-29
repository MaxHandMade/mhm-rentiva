<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Support;

use MHMRentiva\Admin\Payment\Remaining\RemainingFreeze;
use MHMRentiva\Admin\Payment\Remaining\RemainingPolicy;
use MHMRentiva\Admin\Payment\WooCommerce\RemainingPaymentHandler;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;

/**
 * Bookings whose remainder is collected online, for the tests of the reminder,
 * the expiry, the hold and the daily sweep.
 *
 * A cancellation opens its own transaction and some of these tests need a
 * second database session (SecondConnection), which cannot see uncommitted
 * rows: the tests leave the framework's transaction, commit what they create
 * and remove it by hand.
 *
 * Use together with WooCommerceFixtures.
 */
trait OnlineRemainderFixtures
{
	protected ?SecondConnection $other = null;

	private int $orf_posts_before = 0;

	private int $orf_comments_before = 0;

	private int $orf_options_before = 0;

	/** @var list<int> */
	protected array $orders = array();

	/** @var list<int> */
	protected array $users = array();

	/** @var list<array{0: string, 1: callable, 2: int}> */
	private array $orf_hooks = array();

	/** @var list<array{key: string, to: string, context: array<string, mixed>}> */
	protected array $mails = array();

	/** @var mixed */
	private $orf_request_time;

	protected function open_committed_fixtures(): void
	{
		global $wpdb;

		self::commit_transaction();
		$wpdb->query('SET autocommit = 1');

		$this->orf_posts_before    = (int) $wpdb->get_var("SELECT COALESCE(MAX(ID), 0) FROM {$wpdb->posts}");
		$this->orf_comments_before = (int) $wpdb->get_var("SELECT COALESCE(MAX(comment_ID), 0) FROM {$wpdb->comments}");
		$this->orf_options_before  = (int) $wpdb->get_var("SELECT COALESCE(MAX(option_id), 0) FROM {$wpdb->options}");
		$this->orf_request_time    = $_SERVER['REQUEST_TIME'] ?? null;
		$this->start_request(time());

		$this->other = new SecondConnection();
		$this->mails = array();
		$this->hook(
			'mhmrentiva_email_sent',
			function ($key, $to, $ok, $subject, $context): void {
				$this->mails[] = array(
					'key'     => (string) $key,
					'to'      => (string) $to,
					'subject' => (string) $subject,
					'context' => is_array($context) ? $context : array(),
				);
			},
			10,
			5
		);

		wc_load_cart();
		wc_clear_notices();
	}

	protected function remove_committed_fixtures(): void
	{
		global $wpdb;

		foreach ($this->orf_hooks as $hook) {
			remove_filter($hook[0], $hook[1], $hook[2]);
		}
		$this->orf_hooks = array();
		if (null !== $this->other) {
			$this->other->close();
			$this->other = null;
		}

		if (null === $this->orf_request_time) {
			unset($_SERVER['REQUEST_TIME']);
		} else {
			$_SERVER['REQUEST_TIME'] = $this->orf_request_time;
		}
		$this->forget_request_start();

		foreach (array( 'mhmrentiva_remaining_settle_retry', 'mhmrentiva_remaining_reminder', 'mhmrentiva_remaining_expire', 'mhmrentiva_remaining_sweep' ) as $cron) {
			wp_unschedule_hook($cron);
		}

		foreach ($this->orders as $order_id) {
			$order = wc_get_order($order_id);
			if ($order instanceof \WC_Order) {
				$order->delete(true);
			}
		}
		$this->orders = array();

		$post_ids = $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE ID > %d ORDER BY ID DESC", $this->orf_posts_before));
		foreach (array_map('intval', (array) $post_ids) as $post_id) {
			$product = 'product' === get_post_type($post_id) ? wc_get_product($post_id) : null;
			if ($product instanceof \WC_Product) {
				$product->delete(true);
				continue;
			}
			wp_delete_post($post_id, true);
		}
		$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->posts} WHERE ID > %d", $this->orf_posts_before));
		$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE post_id > %d", $this->orf_posts_before));
		$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->commentmeta} WHERE comment_id > %d", $this->orf_comments_before));
		$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->comments} WHERE comment_ID > %d", $this->orf_comments_before));
		foreach ($this->users as $user_id) {
			self::delete_user($user_id);
		}
		$this->users = array();
		$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_id > %d", $this->orf_options_before));
		wp_set_current_user(0);
		wp_cache_flush();

		wc_clear_notices();
	}

	protected function hook(string $name, callable $callback, int $priority = 10, int $args = 1): void
	{
		add_filter($name, $callback, $priority, $args);
		$this->orf_hooks[] = array( $name, $callback, $priority );
	}

	private function forget_request_start(): void
	{
		$memo = new \ReflectionProperty(WooCommerceBridge::class, 'request_started');
		$memo->setAccessible(true);
		$memo->setValue(null, null);
	}

	protected function start_request(int $at): void
	{
		$_SERVER['REQUEST_TIME'] = $at;
		$this->forget_request_start();
	}

	/** One second is the shortest a row lock can be told to wait. */
	protected function wait_one_second(): void
	{
		$this->hook('mhmrentiva_booking_lock_wait', static fn() => 1);
	}

	/** The keys of the e-mails sent so far. */
	protected function mailed(): array
	{
		return array_column($this->mails, 'key');
	}

	/**
	 * Put the booking's pickup so that its payment deadline (24 hours before)
	 * is $deadline_in seconds from now; returns that deadline.
	 */
	protected function set_deadline(int $booking_id, int $deadline_in): int
	{
		$pickup = (int) ( floor(( time() + $deadline_in + DAY_IN_SECONDS ) / MINUTE_IN_SECONDS) * MINUTE_IN_SECONDS );

		update_post_meta($booking_id, '_mhmrentiva_pickup_date', wp_date('Y-m-d', $pickup));
		update_post_meta($booking_id, '_mhmrentiva_start_time', wp_date('H:i', $pickup));
		update_post_meta($booking_id, '_mhmrentiva_dropoff_date', wp_date('Y-m-d', $pickup + 2 * DAY_IN_SECONDS));
		update_post_meta($booking_id, '_mhmrentiva_end_time', wp_date('H:i', $pickup));

		return $pickup - DAY_IN_SECONDS;
	}

	/**
	 * A confirmed booking of 1,500 with an online remainder: 500 paid through
	 * a WooCommerce order, 1,000 still due by a deadline $deadline_in seconds
	 * from now (in the past by default).
	 *
	 * @param array<string, mixed> $meta      Meta written over the defaults.
	 * @param string|null          $paid      The deposit paid by order; null pays nothing.
	 */
	protected function online_booking(int $deadline_in = -2 * HOUR_IN_SECONDS, array $meta = array(), ?string $paid = '500'): int
	{
		$customer      = (int) self::factory()->user->create(array( 'role' => 'customer' ));
		$this->users[] = $customer;
		$vehicle_id    = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_vehicle',
			'post_status' => 'publish',
		));
		$booking_id    = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_booking',
			'post_status' => 'publish',
		));

		$deadline = $this->set_deadline($booking_id, $deadline_in);

		foreach (array_merge(
			array(
				'_mhmrentiva_customer_user_id'       => $customer,
				'_mhmrentiva_vehicle_id'             => $vehicle_id,
				'_mhmrentiva_payment_type'           => 'deposit',
				'_mhmrentiva_payment_status'         => 'paid',
				'_mhmrentiva_status'                 => 'confirmed',
				'_mhmrentiva_total_price'            => '1500',
				'_mhmrentiva_deposit_amount'         => '500',
				'_mhmrentiva_remaining_amount'       => '1000',
				RemainingPolicy::BOOKING_META        => RemainingPolicy::ONLINE,
				'_mhmrentiva_remaining_window_hours' => '24',
				RemainingFreeze::DEADLINE_META       => gmdate('Y-m-d H:i:s', $deadline),
			),
			$meta
		) as $key => $value) {
			update_post_meta($booking_id, $key, $value);
		}

		if (null !== $paid) {
			$this->orders[] = (int) $this->create_paid_order_for_booking($booking_id, $paid)->get_id();
		}

		return $booking_id;
	}

	/** The booking's remaining-payment order, built and unpaid. */
	protected function link_for(int $booking_id): \WC_Order
	{
		$link = RemainingPaymentHandler::get_or_create_remaining_order($booking_id);
		$this->assertInstanceOf(\WC_Order::class, $link, is_wp_error($link) ? $link->get_error_message() : '');
		$this->orders[] = (int) $link->get_id();

		return $link;
	}

	/** The booking's status as the database has it. */
	protected function status_of(int $booking_id): string
	{
		wp_cache_delete($booking_id, 'post_meta');

		return (string) get_post_meta($booking_id, '_mhmrentiva_status', true);
	}

	protected function meta_of(int $booking_id, string $key): string
	{
		wp_cache_delete($booking_id, 'post_meta');

		return (string) get_post_meta($booking_id, $key, true);
	}
}
