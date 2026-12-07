<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Core;

use MHMRentiva\Admin\Payment\Core\RefundLock;
use MHMRentiva\Admin\Payment\Core\RefundReview;
use MHMRentiva\Admin\Payment\Core\RefundStatus;
use MHMRentiva\Admin\PostTypes\Logs\PostType;
use WP_UnitTestCase;

/**
 * The one function every surface uses to put a booking up for refund review.
 *
 * It owns three outcomes: the review is recorded and the operator is mailed
 * once; the booking is already somewhere in the refund flow and nothing is
 * written (logged unless the caller asks for silence); the write itself is
 * refused, which RefundStatus::transition() logs on its own -- so the caller
 * must not log it a second time.
 *
 * @covers \MHMRentiva\Admin\Payment\Core\RefundReview
 */
final class RefundReviewTest extends WP_UnitTestCase
{
    private int $booking_id = 0;

    private int $mails = 0;

    /** @var bool|null What pre_wp_mail answers; null lets the mail through to the counter. */
    private ?bool $mail_answer = true;

    public function setUp(): void
    {
        parent::setUp();

        $this->booking_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking' ));
        $this->mails      = 0;
        $this->mail_answer = true;

        add_filter('pre_wp_mail', array( $this, 'count_mail' ), 10, 2);
    }

    public function tearDown(): void
    {
        remove_filter('pre_wp_mail', array( $this, 'count_mail' ), 10);

        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'mhmrentiva_refund_lock_%'");

        parent::tearDown();
    }

    /**
     * @param null|bool $short
     * @param array<string, mixed> $atts
     */
    public function count_mail($short, $atts): bool
    {
        ++$this->mails;

        return (bool) $this->mail_answer;
    }

    public function test_park_records_needs_review_and_sends_one_mail(): void
    {
        $surfaces = array();
        $listener = static function (int $id, string $to, string $from, array $context) use (&$surfaces): void {
            $surfaces[] = $context['surface'] ?? '';
        };
        add_action('mhmrentiva_refund_status_changed', $listener, 10, 4);

        $parked = RefundReview::park($this->booking_id, 'wc_order_cancelled');

        remove_action('mhmrentiva_refund_status_changed', $listener, 10);

        $this->assertTrue($parked);
        $this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($this->booking_id));
        $this->assertSame(array( 'wc_order_cancelled' ), $surfaces);
        $this->assertSame(1, $this->mails);
        $this->assertSame(0, $this->error_count(), 'A successful park writes no error.');
        $this->assertFalse(RefundLock::isHeld($this->booking_id), 'park() releases the lock it took.');
    }

    public function test_second_park_is_refused_silently_when_asked(): void
    {
        $this->assertTrue(RefundReview::park($this->booking_id, 'auto_cancel', false));

        $this->assertFalse(RefundReview::park($this->booking_id, 'auto_cancel', false));

        $this->assertSame(1, $this->mails, 'The second attempt must not mail again.');
        $this->assertSame(0, $this->error_count(), 'A caller that asks for silence gets none.');
    }

    /**
     * @dataProvider states_outside_the_empty_one
     */
    public function test_matrix_refusal_logs_one_error_by_default(string $state): void
    {
        update_post_meta($this->booking_id, RefundStatus::META_KEY, $state);

        $this->assertFalse(RefundReview::park($this->booking_id, 'wc_order_cancelled'));

        $this->assertSame($state, RefundStatus::get($this->booking_id));
        $this->assertSame(1, $this->error_count('needs_review_not_recorded'));
        $this->assertSame(1, $this->error_count(), 'Exactly one error: the refusal, nothing else.');
        $this->assertSame(0, $this->mails);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function states_outside_the_empty_one(): array
    {
        return array(
            'pending'              => array( RefundStatus::PENDING ),
            'failed'               => array( RefundStatus::FAILED ),
            'partial failure'      => array( RefundStatus::PARTIAL_FAILURE ),
            'manual pending'       => array( RefundStatus::MANUAL_PENDING ),
            'needs review'         => array( RefundStatus::NEEDS_REVIEW ),
            'not required'         => array( RefundStatus::NOT_REQUIRED ),
            'completed'            => array( RefundStatus::COMPLETED ),
            'completed manually'   => array( RefundStatus::COMPLETED_MANUALLY ),
            'completed externally' => array( RefundStatus::COMPLETED_EXTERNALLY ),
        );
    }

    public function test_write_refusal_logs_exactly_one_error(): void
    {
        $refuse = static function ($check, $object_id, $meta_key) {
            return RefundStatus::META_KEY === $meta_key ? false : $check;
        };
        add_filter('update_post_metadata', $refuse, 10, 3);
        add_filter('add_post_metadata', $refuse, 10, 3);

        $parked = RefundReview::park($this->booking_id, 'wc_order_cancelled');

        remove_filter('update_post_metadata', $refuse, 10);
        remove_filter('add_post_metadata', $refuse, 10);

        $this->assertFalse($parked);
        $this->assertSame('', RefundStatus::get($this->booking_id));
        $this->assertSame(1, $this->error_count(), 'The database refusal is logged once, by the status writer itself.');
        $this->assertSame(0, $this->error_count('needs_review_not_recorded'), 'A refused write is not a refused transition.');
        $this->assertSame(0, $this->mails);
    }

    public function test_lock_refusal_logs_and_returns_false(): void
    {
        $this->plant_foreign_lock();

        $this->assertFalse(RefundReview::park($this->booking_id, 'wc_order_cancelled'));

        $this->assertSame('', RefundStatus::get($this->booking_id));
        $this->assertSame(1, $this->error_count('lock_refused'));
        $this->assertSame(0, $this->mails);
    }

    public function test_mail_failure_is_an_error_but_the_park_stands(): void
    {
        $this->mail_answer = false;

        $this->assertTrue(RefundReview::park($this->booking_id, 'wc_order_cancelled'));

        $this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($this->booking_id));
        $this->assertSame(1, $this->error_count('notification_failed'));
    }

    public function test_park_locked_needs_the_caller_to_hold_the_lock(): void
    {
        $this->assertFalse(RefundReview::park_locked($this->booking_id, 'wc_order_cancelled', true));
        $this->assertSame('', RefundStatus::get($this->booking_id));

        $this->assertTrue(RefundLock::acquire($this->booking_id));
        try {
            $this->assertTrue(RefundReview::park_locked($this->booking_id, 'wc_order_cancelled', true));
        } finally {
            RefundLock::release($this->booking_id);
        }
        $this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($this->booking_id));
    }

    private function plant_foreign_lock(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            'mhmrentiva_refund_lock_' . $this->booking_id,
            'someone-else:' . time()
        ));
    }

    /**
     * Error-level log entries linked to this booking; with $reason, only
     * those whose context names it.
     */
    private function error_count(string $reason = ''): int
    {
        $count = 0;
        $logs  = get_posts(array(
            'post_type'      => PostType::TYPE,
            'posts_per_page' => -1,
            'post_status'    => 'publish',
        ));

        foreach ($logs as $log) {
            if ('error' !== get_post_meta($log->ID, '_mhmrentiva_log_level', true)) {
                continue;
            }
            if ($this->booking_id !== (int) get_post_meta($log->ID, '_mhmrentiva_log_booking_id', true)) {
                continue;
            }
            if ('' !== $reason && ! str_contains($log->post_content, '"reason": "' . $reason . '"')) {
                continue;
            }
            ++$count;
        }

        return $count;
    }
}
