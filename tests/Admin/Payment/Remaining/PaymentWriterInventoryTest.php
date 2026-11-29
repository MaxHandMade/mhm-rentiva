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
 * A function that puts one of the keys into a variable, a constant or an
 * array value (`$k = '_mhmrentiva_payment_status';`) is counted as a writer
 * too, since the write that follows names no key: it is listed with the
 * writers, or with the functions that only read through it. A call to one
 * of the write_booking_meta helpers with a key that is not a literal is
 * allowed only inside the helpers themselves.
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

	/**
	 * Functions that hold a payment key in a variable or an array value and
	 * only read through it => what they read. Each is checked to make no
	 * write call at all.
	 *
	 * @var array<string, string>
	 */
	private const KEY_HOLDERS = array(
		'CancellationHandler::decisive_state' => 'reads the decisive meta under the row lock (BookingMetaReader::one)',
	);

	/**
	 * Calls to a write_booking_meta helper whose key is not a literal: only
	 * the helpers passing their own `$key` on.
	 *
	 * @var list<string>
	 */
	private const HELPER_PASS_THROUGH = array(
		'WooCommerceBridge::write_booking_meta_alone',
		'WooCommerceBridge::write_booking_meta_or_roll_back',
	);

	/**
	 * A "never paid" writer's values that are not a single literal, read by
	 * hand => why none of them is "paid" or a zero remainder. Whitespace is
	 * collapsed to one space.
	 *
	 * @var array<string, array<string, string>>
	 */
	private const NEVER_PAID_EXPRESSIONS = array(
		'Service::finish' => array(
			"\$state->isFullyRefunded() ? 'refunded' : 'partially_refunded'" => 'refunded or partially refunded',
		),
	);

	/** Payment-status words that mean money received ('completed' is the legacy spelling of paid). */
	private const PAID_WORDS = array( 'paid', 'completed' );

	/** The write calls and the position of their key argument. */
	private const WRITE_CALLS = array(
		'update_post_meta'                => 1,
		'add_post_meta'                   => 1,
		'update_metadata'                 => 2,
		'add_metadata'                    => 2,
		'write_booking_meta'              => 1,
		'write_booking_meta_alone'        => 1,
		'write_booking_meta_or_roll_back' => 1,
	);

	/** Either key: a literal, or the MetaKeys constant (imported or fully qualified). */
	private const KEYS = "(?:'_mhmrentiva_(?:payment_status|remaining_amount)'|\"_mhmrentiva_(?:payment_status|remaining_amount)\"|(?:\\\\?(?:\\w+\\\\)+)?MetaKeys::BOOKING_(?:PAYMENT_STATUS|REMAINING_AMOUNT))";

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
		// A key handed to a variable, a constant or an array value: the write
		// that follows names no key.
		$hold     = '/(?:\$\w+|\bconst\s+\w+)\s*=\s*' . self::KEYS . '|=>\s*' . self::KEYS . '/';
		$found    = array();
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::plugin() . '/src', \FilesystemIterator::SKIP_DOTS));

		foreach ($iterator as $file) {
			if ('php' !== $file->getExtension()) {
				continue;
			}
			$raw       = (string) file_get_contents($file->getPathname());
			$source    = mhmrentiva_pvw_strip_comments($raw);
			$functions = mhmrentiva_pvw_functions($raw);
			foreach (array( $write, $create, $hold ) as $pattern) {
				if (! preg_match_all($pattern, $source, $m, PREG_OFFSET_CAPTURE)) {
					continue;
				}
				foreach ($m[0] as $hit) {
					if ($hold === $pattern && self::is_canonical_or_a_lookup($file->getBasename('.php'), $source, (string) $hit[0], (int) $hit[1])) {
						continue;
					}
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

	/**
	 * A `$hold` match that is not a key handed on: MetaKeys' own constant
	 * (named in KEYS already) or a meta query's `'key' =>` lookup.
	 */
	private static function is_canonical_or_a_lookup(string $class, string $source, string $match, int $offset): bool
	{
		if ('MetaKeys' === $class && 1 === preg_match('/^const\s/', $match)) {
			return true;
		}

		return 0 === strpos($match, '=>')
			&& 1 === preg_match('/[\'"]key[\'"]\s*$/', substr($source, max(0, $offset - 40), min(40, $offset)));
	}

	/**
	 * The top-level arguments of the call whose `(` is at $open.
	 *
	 * @return list<string>
	 */
	private static function call_arguments(string $source, int $open): array
	{
		$arguments = array();
		$depth     = 0;
		$start     = $open + 1;
		$quote     = '';
		$length    = strlen($source);
		for ($i = $open; $i < $length; $i++) {
			$c = $source[ $i ];
			if ('' !== $quote) {
				if ('\\' === $c) {
					++$i;
				} elseif ($quote === $c) {
					$quote = '';
				}
				continue;
			}
			if ("'" === $c || '"' === $c) {
				$quote = $c;
			} elseif ('(' === $c || '[' === $c || '{' === $c) {
				++$depth;
			} elseif (')' === $c || ']' === $c || '}' === $c) {
				--$depth;
				if (0 === $depth) {
					$arguments[] = trim(substr($source, $start, $i - $start));
					return $arguments;
				}
			} elseif (',' === $c && 1 === $depth) {
				$arguments[] = trim(substr($source, $start, $i - $start));
				$start       = $i + 1;
			}
		}

		return $arguments;
	}

	/**
	 * Every write call in $source (WRITE_CALLS), declarations left out.
	 *
	 * @return list<array{name: string, offset: int, key: string, value: string}>
	 */
	private static function write_calls(string $source): array
	{
		$names = array_keys(self::WRITE_CALLS);
		usort($names, static fn(string $a, string $b): int => strlen($b) - strlen($a));
		preg_match_all('/\b(' . implode('|', $names) . ')\s*\(/', $source, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);

		$calls = array();
		foreach ($m as $hit) {
			$offset = (int) $hit[0][1];
			if (1 === preg_match('/function\s+$/', substr($source, max(0, $offset - 20), min(20, $offset)))) {
				continue;
			}
			$name      = (string) $hit[1][0];
			$arguments = self::call_arguments($source, $offset + strlen((string) $hit[0][0]) - 1);
			$at        = self::WRITE_CALLS[ $name ];
			$calls[]   = array(
				'name'   => $name,
				'offset' => $offset,
				'key'    => $arguments[ $at ] ?? '',
				'value'  => (string) preg_replace('/\s+/', ' ', $arguments[ $at + 1 ] ?? ''),
			);
		}

		return $calls;
	}

	public function test_every_writer_of_the_two_keys_is_classified(): void
	{
		$names = array_merge(array_keys(self::WRITERS), array_keys(self::KEY_HOLDERS));
		sort($names);

		$this->assertSame(
			$names,
			array_keys(self::writers()),
			'A writer of _mhmrentiva_payment_status / _mhmrentiva_remaining_amount was added or removed, or a function now holds one of the keys in a variable. Read what it writes on a booking whose remainder is collected online (only an order payment may write "paid" or a zero remainder there) and update the list.'
		);
	}

	public function test_a_function_holding_a_key_only_reads_through_it(): void
	{
		$writers = self::writers();

		foreach (self::KEY_HOLDERS as $key => $reason) {
			$this->assertArrayHasKey($key, $writers);
			$body = self::function_source($writers[ $key ]['file'], $writers[ $key ]['function']);
			$this->assertNotSame('', $body, $key . ': the source was not found.');
			$this->assertSame(
				array(),
				self::write_calls($body),
				$key . ': listed as only reading through a payment key it holds (' . $reason . '), but makes a write call. Classify it with the writers.'
			);
		}
	}

	public function test_a_helper_write_with_a_variable_key_is_a_pass_through(): void
	{
		$found    = array();
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::plugin() . '/src', \FilesystemIterator::SKIP_DOTS));
		foreach ($iterator as $file) {
			if ('php' !== $file->getExtension()) {
				continue;
			}
			$raw    = (string) file_get_contents($file->getPathname());
			$source = mhmrentiva_pvw_strip_comments($raw);
			if (false === strpos($source, 'write_booking_meta')) {
				continue;
			}
			$functions = mhmrentiva_pvw_functions($raw);
			foreach (self::write_calls($source) as $call) {
				if (0 !== strpos($call['name'], 'write_booking_meta')) {
					continue;
				}
				if (1 === preg_match('/^(?:\'[^\']*\'|"[^"$]*"|' . self::KEYS . ')$/', $call['key'])) {
					continue;
				}
				$found[] = $file->getBasename('.php') . '::' . mhmrentiva_pvw_function_at($functions, $call['offset']);
			}
		}
		$found = array_values(array_unique($found));
		sort($found);

		$this->assertSame(
			self::HELPER_PASS_THROUGH,
			$found,
			'A write_booking_meta helper is called with a key that is not a literal: the payment keys can reach it unseen. Pass a literal key, or read the call and list it.'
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
		$seen    = array();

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

			if (self::ONLINE_NEVER_PAID !== $online) {
				continue;
			}

			// Every value written to a payment key, through any write call
			// and through a variable the function put a key in.
			preg_match_all('/(\$\w+)\s*=\s*' . self::KEYS . '/', $body, $held);
			foreach (self::write_calls($body) as $call) {
				if (1 !== preg_match('/^' . self::KEYS . '$/', $call['key']) && ! in_array($call['key'], $held[1], true)) {
					continue;
				}
				$value = $call['value'];
				$this->assertNotSame('', $value, $key . ': a write of a payment key whose value was not read.');

				if (1 === preg_match('/^(?:\'([^\'\\\\]*)\'|"([^"\\\\$]*)")$/', $value, $literal)) {
					$word = trim((string) ( '' !== ( $literal[1] ?? '' ) ? $literal[1] : ( $literal[2] ?? '' ) ));
					$this->assertFalse(
						in_array(strtolower($word), self::PAID_WORDS, true) || '' === $word || ( is_numeric($word) && 0.0 === (float) $word ),
						$key . ': listed as never writing "paid" or a zero remainder, but writes ' . $value . '.'
					);
					continue;
				}
				if (is_numeric($value)) {
					$this->assertNotSame(0.0, (float) $value, $key . ': listed as never writing a zero remainder, but writes ' . $value . '.');
					continue;
				}

				$this->assertArrayHasKey(
					$value,
					self::NEVER_PAID_EXPRESSIONS[ $key ] ?? array(),
					$key . ': listed as never writing "paid" or a zero remainder, but writes ' . $value . ', which is not a literal. Read what it can be and list it.'
				);
				$seen[ $key ][ $value ] = true;
			}
		}

		foreach (self::NEVER_PAID_EXPRESSIONS as $key => $expressions) {
			foreach (array_keys($expressions) as $expression) {
				$this->assertArrayHasKey($expression, $seen[ $key ] ?? array(), $key . ': the listed value ' . $expression . ' is no longer written. Remove it from the list.');
			}
		}
	}
}
