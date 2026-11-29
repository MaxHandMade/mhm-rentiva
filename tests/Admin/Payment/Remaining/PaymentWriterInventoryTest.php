<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Remaining;

use PHPUnit\Framework\TestCase;

/**
 * Every writer of `_mhmrentiva_payment_status` and `_mhmrentiva_remaining_amount`,
 * counted and classified.
 *
 * On a booking whose remainder is collected online, "paid" means its orders
 * hold the total: the paid status and a zero remainder may be written only
 * from an order's payment. A writer that marks money as received without an
 * order would break that, silently. The list below is every function in the
 * free plugin's `src/` that writes one of the two keys -- a literal key or the
 * MetaKeys constant in an update/add call or a write_booking_meta helper, a
 * `meta_input` entry at creation -- with its class and what it does on an
 * online booking. The variable-key writers bin/check-payment-view-writers.php
 * lists as "generic" are each read and listed with the reason they cannot
 * write either key. A new writer fails this test until it is read and added.
 *
 * Begins from the write calls under `src/` (comments blanked): a write through
 * a key built at run time, or a direct SQL update of postmeta, is not seen.
 */
final class PaymentWriterInventoryTest extends TestCase
{
	/** Pays from a WooCommerce order: the order's own payment decides. */
	private const ORDER_PAYMENT = 'order payment';

	/** Writes without an order: a person's action, a cancellation, an offline refund. */
	private const ORDER_LESS = 'order-less';

	/** Creation: the booking's first payment view, before any money. */
	private const START = 'start';

	/** Re-pricing or a payment type change: derives the remainder again. */
	private const REPRICING = 'repricing';

	/** Settles money already moved: a refund, a cancellation. */
	private const SETTLEMENT = 'settlement';

	/** On an online booking: runs as it does on any other (an order paid). */
	private const ONLINE_AS_IS = 'as is';

	/** On an online booking: refused before any write (refuse_when_remainder_is_online()). */
	private const ONLINE_REFUSED = 'refused';

	/** On an online booking: the remainder is what its orders still owe (online_due_minor()). */
	private const ONLINE_ORDER_DUE = 'order due';

	/** On an online booking: writes neither "paid" nor a zero remainder. */
	private const ONLINE_NEVER_PAID = 'never paid';

	/**
	 * Class::function => [ class, on an online booking ].
	 *
	 * @var array<string, array{0: string, 1: string}>
	 */
	private const WRITERS = array(
		// Expiry sweep: payment status `cancelled` on the bookings it cancels.
		'AutoCancel::cancel_booking_with_orders'               => array( self::SETTLEMENT, self::ONLINE_NEVER_PAID ),
		// Edit-screen re-price; its online branch writes the order-channel due.
		'BookingMeta::recalculate_booking_costs'               => array( self::REPRICING, self::ONLINE_ORDER_DUE ),
		// "Remaining paid" by hand: remainder 0 and paid.
		'DepositManagementAjax::process_remaining_payment'     => array( self::ORDER_LESS, self::ONLINE_REFUSED ),
		// Bank receipt approval: paid.
		'DepositManagementAjax::approve_payment'               => array( self::ORDER_LESS, self::ONLINE_REFUSED ),
		// Manual booking: pending, remainder from the deposit rule.
		'ManualBookingMetaBox::ajax_create_booking'            => array( self::START, self::ONLINE_AS_IS ),
		// Offline refund channel: refunded / partially refunded.
		'Service::finish'                                      => array( self::SETTLEMENT, self::ONLINE_NEVER_PAID ),
		// Checkout payment-type switch, before any money; online full = order due.
		'WooCommerceBridge::ajax_update_payment_type'          => array( self::REPRICING, self::ONLINE_ORDER_DUE ),
		// WooCommerce refund on the order: refunded / partially refunded.
		'WooCommerceBridge::apply_order_refund_to_booking'     => array( self::SETTLEMENT, self::ONLINE_NEVER_PAID ),
		// Order status: processing full payment -> remainder 0; on-hold / failed -> pending.
		'WooCommerceBridge::apply_order_status_to_booking'     => array( self::ORDER_PAYMENT, self::ONLINE_AS_IS ),
		// Paid order, under the vehicle lock.
		'WooCommerceBridge::confirm_paid_booking'              => array( self::ORDER_PAYMENT, self::ONLINE_AS_IS ),
		// Checkout booking: pending, remainder from the cart.
		'WooCommerceBridge::create_booking_from_data'          => array( self::START, self::ONLINE_AS_IS ),
		// Paid order, unlocked path.
		'WooCommerceBridge::mark_paid_unlocked'                => array( self::ORDER_PAYMENT, self::ONLINE_AS_IS ),
		// The remaining order's payment: remainder 0.
		'WooCommerceBridge::settle_remaining_under_lock'       => array( self::ORDER_PAYMENT, self::ONLINE_AS_IS ),
	);

	/**
	 * Variable-key writers (the gate's "generic" list) => why neither key reaches it.
	 *
	 * @var array<string, string>
	 */
	private const GENERIC = array(
		'AbstractMetaBox::save_field'                    => 'meta box field keys; no box declares either key',
		'AbstractMetaBox::save_meta_values'              => 'no caller in either tree',
		'AtomicImporter::restore_meta'                   => 'layout posts, not bookings',
		'BookingAnonymizer::set_every_row'               => 'personal-data keys only',
		'BookingPricingInputs::adopt_legacy_keys'        => 'vehicle, date and time keys (LEGACY_KEYS)',
		'LayoutRollbackService::restore_snapshot'        => 'layout posts, not bookings',
		'QueueManager::process_bulk_booking_update'      => 'no caller in either tree',
		'QueueManager::process_bulk_vehicle_update'      => 'vehicles, not bookings',
		'VehicleMeta::save_meta'                         => 'vehicles, not bookings',
		'VehicleMeta::save_vehicle_meta'                 => 'vehicles, not bookings',
		'WooCommerceBridge::write_booking_meta'          => 'the helper; its callers with a payment key are counted by name above',
	);

	private const KEYS = "(?:'_mhmrentiva_(?:payment_status|remaining_amount)'|\"_mhmrentiva_(?:payment_status|remaining_amount)\"|MetaKeys::BOOKING_(?:PAYMENT_STATUS|REMAINING_AMOUNT))";

	private static function plugin(): string
	{
		return dirname(__DIR__, 4);
	}

	public static function setUpBeforeClass(): void
	{
		require_once self::plugin() . '/bin/check-payment-view-writers.php';
	}

	/**
	 * Class::function => the source of every function that writes one of the keys.
	 *
	 * @return array<string, array{file: string, function: string}>
	 */
	private static function writers(): array
	{
		$write    = '/(?:(?:update|add)_(?:post_meta|metadata)|write_booking_meta_alone|write_booking_meta_or_roll_back|write_booking_meta)\s*\(\s*[^;]{0,300}?' . self::KEYS . '/s';
		// A `'key' =>` entry: a `meta_input` array, or one built for it.
		$create   = "/['\"]_mhmrentiva_(?:payment_status|remaining_amount)['\"]\s*=>/";
		$found    = array();
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::plugin() . '/src', \FilesystemIterator::SKIP_DOTS));

		foreach ($iterator as $file) {
			if ('php' !== $file->getExtension()) {
				continue;
			}
			$raw       = (string) file_get_contents($file->getPathname());
			$source    = mhmrentiva_pvw_strip_comments($raw);
			$functions = mhmrentiva_pvw_functions($raw);
			foreach (array( $write, $create ) as $pattern) {
				if (! preg_match_all($pattern, $source, $m, PREG_OFFSET_CAPTURE)) {
					continue;
				}
				foreach ($m[0] as $hit) {
					$name = mhmrentiva_pvw_function_at($functions, (int) $hit[1]);
					$found[ $file->getBasename('.php') . '::' . $name ] = array(
						'file'     => $file->getPathname(),
						'function' => $name,
					);
				}
			}
		}
		ksort($found);

		return $found;
	}

	/** The source of one function, signature to closing brace. */
	private static function function_source(string $file, string $function): string
	{
		$source = mhmrentiva_pvw_strip_comments((string) file_get_contents($file));
		if (! preg_match('/function\s+' . preg_quote($function, '/') . '\s*\(/', $source, $m, PREG_OFFSET_CAPTURE)) {
			return '';
		}
		$start = (int) $m[0][1];
		$open  = strpos($source, '{', $start);
		if (false === $open) {
			return '';
		}
		$depth  = 0;
		$length = strlen($source);
		for ($i = $open; $i < $length; $i++) {
			if ('{' === $source[ $i ]) {
				++$depth;
			} elseif ('}' === $source[ $i ]) {
				--$depth;
				if (0 === $depth) {
					return substr($source, $start, $i - $start + 1);
				}
			}
		}

		return '';
	}

	public function test_every_writer_of_the_two_keys_is_classified(): void
	{
		$names = array_keys(self::WRITERS);
		sort($names);

		$this->assertSame(
			$names,
			array_keys(self::writers()),
			'A writer of _mhmrentiva_payment_status / _mhmrentiva_remaining_amount was added or removed. Read what it writes on a booking whose remainder is collected online (only an order payment may write "paid" or a zero remainder there) and update the list.'
		);
	}

	public function test_every_variable_key_writer_is_read(): void
	{
		$generic = mhmrentiva_find_payment_view_writers(self::plugin() . '/src')['generic'];
		$names   = array_keys(self::GENERIC);
		sort($names);

		$this->assertSame(
			$names,
			$generic,
			'A post meta write through a variable key was added or removed. Read whether either payment key can reach it and update the list.'
		);
	}

	public function test_no_order_less_writer_marks_an_online_booking_paid(): void
	{
		$writers = self::writers();

		foreach (self::WRITERS as $key => $row) {
			list( $class, $online ) = $row;
			$this->assertArrayHasKey($key, $writers);
			$body = self::function_source($writers[ $key ]['file'], $writers[ $key ]['function']);
			$this->assertNotSame('', $body, $key . ': the writer\'s source was not found.');

			if (self::ORDER_LESS === $class || self::SETTLEMENT === $class) {
				$this->assertContains(
					$online,
					array( self::ONLINE_REFUSED, self::ONLINE_NEVER_PAID ),
					$key . ': a writer without an order must not run as is on a booking whose remainder is collected online.'
				);
			}

			if (self::ONLINE_REFUSED === $online) {
				$this->assertMatchesRegularExpression(
					'/refuse_when_remainder_is_online\s*\(/',
					$body,
					$key . ': listed as refused on an online booking, but does not call the refusal.'
				);
			}

			if (self::ONLINE_ORDER_DUE === $online) {
				$this->assertMatchesRegularExpression(
					'/online_due_minor\s*\(|remaining_after_retype\s*\(/',
					$body,
					$key . ': listed as writing the order-channel due on an online booking, but does not read it.'
				);
			}

			if (self::ONLINE_NEVER_PAID === $online) {
				preg_match_all('/(?:update|add)_post_meta\s*\(\s*[^;]{0,300}?' . self::KEYS . '\s*,\s*([^;]{0,200}?)\)\s*;/s', $body, $values);
				foreach ($values[1] as $value) {
					$this->assertDoesNotMatchRegularExpression(
						'/^\s*(?:[\'"]paid[\'"]|0|[\'"]0[\'"])\s*$/',
						$value,
						$key . ': listed as never writing "paid" or a zero remainder, but writes ' . trim($value) . '.'
					);
				}
			}
		}
	}
}
