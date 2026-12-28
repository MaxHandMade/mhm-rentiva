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
 * MetaKeys constant in an update/add call or a write_booking_meta helper, or
 * inside an array (a `KEY =>` entry such as `meta_input` at creation, or an
 * index assignment `$data['meta_input'][ KEY ] = ...`) -- with its class and
 * what it does on an online booking. The variable-key writers
 * bin/check-payment-view-writers.php lists as "generic" are each read and
 * listed with the reason they cannot write either key. A new writer fails this test until it is read and added.
 *
 * A function that puts one of the keys into a variable, a constant or an
 * array value (`$k = '_mhmrentiva_payment_status';`) is counted as a writer
 * too, since the write that follows names no key: it is listed with the
 * writers, or with the functions that only read through it. A function
 * that takes its key as a parameter and writes it (the write_booking_meta
 * helpers, BookingAnonymizer::set_every_row) is treated as a write call
 * itself; a call to one with a key that is neither a literal nor the
 * caller's own key parameter is read and listed.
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

	/** Money taken by the business itself on a booking marked as paid at pickup; such a booking has no remainder to collect online. */
	private const AT_PICKUP = 'at pickup';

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
		// Vehicle move of an unpaid booking onto an online vehicle: full, remainder 0,
		// as the manual screen books it; payment status untouched (nothing is paid).
		'BookingEditVehicleMove::reevaluate'                   => array( self::START, self::ONLINE_AS_IS ),
		// Edit-screen re-price; its online branch writes the order-channel due.
		'BookingMeta::recalculate_booking_costs'               => array( self::REPRICING, self::ONLINE_ORDER_DUE ),
		// Money received by hand, under the booking lock: "Remaining paid" (remainder 0
		// and paid) and bank receipt approval (paid). Both handlers refuse an online
		// booking first; the writer checks the policy again under the lock.
		'DepositManagementAjax::settle_under_lock'             => array( self::ORDER_LESS, self::ONLINE_REFUSED ),
		// Manual booking: pending, remainder from the deposit rule.
		'ManualBookingMetaBox::ajax_create_booking'            => array( self::START, self::ONLINE_AS_IS ),
		// A booking paid at pickup only (no remainder, no online policy): a refund,
		// the money received, the mark taken back. Each is under the booking lock.
		'PickupPayment::add_refund'                            => array( self::SETTLEMENT, self::ONLINE_NEVER_PAID ),
		'PickupPayment::collect'                               => array( self::AT_PICKUP, self::ONLINE_AS_IS ),
		// A refund deleted on the order: what it had taken off counts again.
		'PickupPayment::drop_refund'                           => array( self::AT_PICKUP, self::ONLINE_AS_IS ),
		'PickupPayment::withdraw'                              => array( self::SETTLEMENT, self::ONLINE_NEVER_PAID ),
		// A rental request nobody answered in time: payment status `cancelled`.
		'RequestGate::lapse'                                   => array( self::SETTLEMENT, self::ONLINE_NEVER_PAID ),
		// A rental request paid at pickup is opened again: a payment the expiry
		// closed waits again. RequestGate::store() writes it, under the locks.
		'RequestGate::reopened_values'                         => array( self::SETTLEMENT, self::ONLINE_NEVER_PAID ),
		// Offline refund channel: refunded / partially refunded.
		'Service::finish'                                      => array( self::SETTLEMENT, self::ONLINE_NEVER_PAID ),
		// WooCommerce refund on the order: refunded / partially refunded.
		'WooCommerceBridge::apply_order_refund_to_booking'     => array( self::SETTLEMENT, self::ONLINE_NEVER_PAID ),
		// Order status: processing full payment -> remainder 0; (on-hold / failed: reopen_payment()).
		'WooCommerceBridge::apply_order_status_to_booking'     => array( self::ORDER_PAYMENT, self::ONLINE_AS_IS ),
		// Checkout payment-type switch, before any money; online full = order due.
		'WooCommerceBridge::apply_payment_type'                => array( self::REPRICING, self::ONLINE_ORDER_DUE ),
		// Paid order, under the vehicle lock.
		'WooCommerceBridge::confirm_paid_booking'              => array( self::ORDER_PAYMENT, self::ONLINE_AS_IS ),
		// Checkout booking: pending, remainder from the cart.
		'WooCommerceBridge::create_booking_from_data'          => array( self::START, self::ONLINE_AS_IS ),
		// Paid order, unlocked path.
		'WooCommerceBridge::mark_paid_unlocked'                => array( self::ORDER_PAYMENT, self::ONLINE_AS_IS ),
		// The booking's own order failed or went on hold: pending, never paid.
		'WooCommerceBridge::reopen_payment'                    => array( self::ORDER_PAYMENT, self::ONLINE_NEVER_PAID ),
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
		'RemainingFreeze::carry_over'                    => 'the remainder policy, window and date keys only',
		'RequestGate::store'                             => 'the helper; its callers that name a payment key are counted by name above',
		'SampleVehicles::create'                         => 'a vehicle it has just made, and the vehicle keys of meta_of() only',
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
	 * Functions that pass one of their own parameters on as the key of a
	 * meta write (found by the scan, pinned here) => that parameter's
	 * position. A call to one of them is a write call like update_post_meta:
	 * a payment key in it makes the caller a writer, and the "never paid"
	 * check reads its value.
	 *
	 * @var array<string, int>
	 */
	private const KEY_WRAPPERS = array(
		'save_field'                      => 1, // AbstractMetaBox: a meta box field.
		'set_every_row'                   => 1, // BookingAnonymizer: every row of a personal-data key.
		'write_booking_meta'              => 1, // WooCommerceBridge: a locked write.
		'write_booking_meta_alone'        => 1,
		'write_booking_meta_or_roll_back' => 1,
	);

	/**
	 * Calls to a key wrapper whose key is neither a literal nor a parameter
	 * the caller passes on => where the key comes from.
	 *
	 * @var array<string, string>
	 */
	private const VARIABLE_KEY_CALLS = array(
		'AbstractMetaBox::save_fields'  => "each box's own field config; no box declares either key",
		'BookingAnonymizer::erase_fields' => 'EMAIL_KEYS: e-mail keys only',
	);

	/**
	 * A "never paid" writer's values that are not a single literal, read by
	 * hand => why none of them is "paid" or a zero remainder. Whitespace is
	 * collapsed to one space.
	 *
	 * @var array<string, array<string, string>>
	 */
	private const NEVER_PAID_EXPRESSIONS = array(
		'PickupPayment::add_refund' => array(
			'$payment' => "refunded or partially refunded: \$refunded >= \$collected ? 'refunded' : 'partially_refunded'",
		),
		'Service::finish' => array(
			"\$state->isFullyRefunded() ? 'refunded' : 'partially_refunded'" => 'refunded or partially refunded',
		),
	);

	/** Payment-status words that mean money received ('completed' is the legacy spelling of paid). */
	private const PAID_WORDS = array( 'paid', 'completed' );

	/** WordPress's meta writes and the position of their key argument. */
	private const CORE_WRITE_CALLS = array(
		'update_post_meta' => 1,
		'add_post_meta'    => 1,
		'update_metadata'  => 2,
		'add_metadata'     => 2,
	);

	/** Either key: a literal, or the MetaKeys constant (imported or fully qualified). */
	private const KEYS = "(?:'_mhmrentiva_(?:payment_status|remaining_amount)'|\"_mhmrentiva_(?:payment_status|remaining_amount)\"|(?:\\\\?(?:\\w+\\\\)+)?MetaKeys::BOOKING_(?:PAYMENT_STATUS|REMAINING_AMOUNT))";

	/**
	 * A payment key written inside an array: an index assignment `[ KEY ] =`
	 * or `[ KEY ] ??=` (a comparison `==` / `===` or a read `$x[ KEY ]` is
	 * not one), or an entry `KEY =>`. A `KEY =>` that only reads (a lookup
	 * map, a destructuring list) counts too: it is read and listed like any
	 * writer. A meta query's `'key' => KEY` is the other way round and is not
	 * matched here.
	 */
	private const ARRAY_WRITE = '\[\s*' . self::KEYS . '\s*\]\s*(?:\?\?)?=(?![=>])|' . self::KEYS . '\s*=>';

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
		$write    = '/\b(?:' . implode('|', array_keys(self::write_call_positions())) . ')\s*\(\s*[^;]{0,300}?' . self::KEYS . '/s';
		// A key inside an array, literal or MetaKeys: a `KEY =>` entry, or an
		// index assignment (`$data['meta_input'][ KEY ] = ...`).
		$create   = '/' . self::ARRAY_WRITE . '/';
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
	 * The write calls -- WordPress's and the pinned key wrappers -- and the
	 * position of their key argument.
	 *
	 * @return array<string, int>
	 */
	private static function write_call_positions(): array
	{
		$positions = self::CORE_WRITE_CALLS + self::KEY_WRAPPERS;
		uksort($positions, static fn(string $a, string $b): int => strlen($b) - strlen($a));

		return $positions;
	}

	/**
	 * The parameter names (without `$`) of the function declared at $offset,
	 * and the offset of its body's `{` (-1 for an abstract one).
	 *
	 * @return array{0: list<string>, 1: int}
	 */
	private static function signature(string $source, int $offset): array
	{
		$open = strpos($source, '(', $offset);
		if (false === $open) {
			return array( array(), -1 );
		}
		$names = array();
		foreach (self::call_arguments($source, $open) as $parameter) {
			$names[] = preg_match('/\$(\w+)/', $parameter, $m) ? $m[1] : '';
		}
		$brace = strpos($source, '{', $open);
		$semi  = strpos($source, ';', $open);

		return array( $names, false === $brace || ( false !== $semi && $semi < $brace ) ? -1 : $brace );
	}

	/**
	 * The function body whose `{` is at $open.
	 */
	private static function body_at(string $source, int $open): string
	{
		$depth  = 0;
		$length = strlen($source);
		for ($i = $open; $i < $length; $i++) {
			if ('{' === $source[ $i ]) {
				++$depth;
			} elseif ('}' === $source[ $i ]) {
				--$depth;
				if (0 === $depth) {
					return substr($source, $open, $i - $open + 1);
				}
			}
		}

		return '';
	}

	/**
	 * Every function under src/ that passes one of its own parameters on as
	 * the key of a meta write (directly or through another such function)
	 * => that parameter's position.
	 *
	 * @return array<string, int>
	 */
	private static function found_key_wrappers(): array
	{
		$functions = array();
		$iterator  = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::plugin() . '/src', \FilesystemIterator::SKIP_DOTS));
		foreach ($iterator as $file) {
			if ('php' !== $file->getExtension()) {
				continue;
			}
			$raw    = (string) file_get_contents($file->getPathname());
			$source = mhmrentiva_pvw_strip_comments($raw);
			foreach (mhmrentiva_pvw_functions($raw) as $declared) {
				list( $parameters, $open ) = self::signature($source, $declared[0]);
				if ($open >= 0 && array() !== $parameters) {
					$functions[] = array( $declared[1], $parameters, self::body_at($source, $open) );
				}
			}
		}

		$found = array();
		do {
			$before    = $found;
			$positions = self::CORE_WRITE_CALLS + $found;
			foreach ($functions as $function) {
				list( $name, $parameters, $body ) = $function;
				if (isset($positions[ $name ])) {
					continue;
				}
				foreach (self::write_calls($body, $positions) as $call) {
					$at = 1 === preg_match('/^\$(\w+)$/', $call['key'], $m) ? array_search($m[1], $parameters, true) : false;
					if (false !== $at) {
						$found[ $name ] = (int) $at;
						break;
					}
				}
			}
		} while ($found !== $before);
		ksort($found);

		return $found;
	}

	/**
	 * The values written to a payment key inside an array in $source
	 * (ARRAY_WRITE, and the same forms through a variable holding a key),
	 * whitespace collapsed.
	 *
	 * @param list<string> $held Variables (with `$`) the source put a payment key in.
	 * @return list<string>
	 */
	private static function array_values_written(string $source, array $held): array
	{
		$pattern = self::ARRAY_WRITE;
		if (array() !== $held) {
			$names    = implode('|', array_map(static fn(string $v): string => preg_quote($v, '/'), $held));
			$pattern .= '|\[\s*(?:' . $names . ')\s*\]\s*(?:\?\?)?=(?![=>])|(?:' . $names . ')\s*=>';
		}
		preg_match_all('/' . $pattern . '/', $source, $m, PREG_OFFSET_CAPTURE);

		$values = array();
		foreach ($m[0] as $hit) {
			$start  = (int) $hit[1] + strlen((string) $hit[0]);
			$entry  = '>' === substr((string) $hit[0], -1);
			$depth  = 0;
			$quote  = '';
			$length = strlen($source);
			for ($i = $start; $i < $length; $i++) {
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
					if (0 === $depth) {
						break; // The array the entry sits in closes.
					}
					--$depth;
				} elseif (0 === $depth && ( ';' === $c || ( $entry && ',' === $c ) )) {
					break;
				}
			}
			$values[] = (string) preg_replace('/\s+/', ' ', trim(substr($source, $start, $i - $start)));
		}

		return $values;
	}

	/**
	 * Every write call in $source, declarations left out.
	 *
	 * @param array<string, int>|null $positions Call name => key position; the pinned write calls by default.
	 * @return list<array{name: string, offset: int, key: string, value: string}>
	 */
	private static function write_calls(string $source, ?array $positions = null): array
	{
		$positions = $positions ?? self::write_call_positions();
		$names     = array_keys($positions);
		usort($names, static fn(string $a, string $b): int => strlen($b) - strlen($a));
		preg_match_all('/\b(' . implode('|', $names) . ')\s*\(/', $source, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);

		$calls = array();
		foreach ($m as $hit) {
			$offset = (int) $hit[0][1];
			if (1 === preg_match('/function\s+&?\s*$/', substr($source, max(0, $offset - 20), min(20, $offset)))) {
				continue;
			}
			$name      = (string) $hit[1][0];
			$arguments = self::call_arguments($source, $offset + strlen((string) $hit[0][0]) - 1);
			$at        = $positions[ $name ];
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

	public function test_every_function_passing_its_key_on_to_a_write_is_known(): void
	{
		$pinned = self::KEY_WRAPPERS;
		ksort($pinned);

		$this->assertSame(
			$pinned,
			self::found_key_wrappers(),
			'A function that takes a meta key as a parameter and writes it was added or removed: its callers can write a payment key through it unseen. Add it to the key wrappers with the key\'s position.'
		);
	}

	public function test_a_key_wrapper_called_with_a_variable_key_is_read(): void
	{
		$found    = array();
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::plugin() . '/src', \FilesystemIterator::SKIP_DOTS));
		foreach ($iterator as $file) {
			if ('php' !== $file->getExtension()) {
				continue;
			}
			$raw       = (string) file_get_contents($file->getPathname());
			$source    = mhmrentiva_pvw_strip_comments($raw);
			$functions = mhmrentiva_pvw_functions($raw);
			foreach (self::write_calls($source) as $call) {
				if (isset(self::CORE_WRITE_CALLS[ $call['name'] ])) {
					continue; // A variable key there is the gate's "generic" list.
				}
				if (1 === preg_match('/^(?:\'[^\']*\'|"[^"$]*"|' . self::KEYS . ')$/', $call['key'])) {
					continue;
				}
				$caller = mhmrentiva_pvw_function_at($functions, $call['offset']);
				// A wrapper passing its own key parameter on.
				if (isset(self::KEY_WRAPPERS[ $caller ]) && 1 === preg_match('/^\$(\w+)$/', $call['key'], $m)) {
					$parameters = array();
					foreach ($functions as $declared) {
						if ($declared[1] === $caller && $declared[0] <= $call['offset']) {
							$parameters = self::signature($source, $declared[0])[0];
						}
					}
					if (( $parameters[ self::KEY_WRAPPERS[ $caller ] ] ?? '' ) === $m[1]) {
						continue;
					}
				}
				$found[] = $file->getBasename('.php') . '::' . $caller;
			}
		}
		$found = array_values(array_unique($found));
		sort($found);
		$listed = array_keys(self::VARIABLE_KEY_CALLS);
		sort($listed);

		$this->assertSame(
			$listed,
			$found,
			'A key wrapper (write_booking_meta*, set_every_row, save_field ...) is called with a key that is neither a literal nor the caller\'s own key parameter: the payment keys can reach it unseen. Read where the key comes from and list it.'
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

			// Every value written to a payment key: through any write call,
			// inside an array, and through a variable the function put a key in.
			preg_match_all('/(\$\w+)\s*=\s*' . self::KEYS . '/', $body, $held);
			$values = self::array_values_written($body, $held[1]);
			foreach (self::write_calls($body) as $call) {
				if (1 === preg_match('/^' . self::KEYS . '$/', $call['key']) || in_array($call['key'], $held[1], true)) {
					$values[] = $call['value'];
				}
			}
			foreach ($values as $value) {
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
