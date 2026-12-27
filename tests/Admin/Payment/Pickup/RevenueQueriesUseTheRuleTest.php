<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Pickup;

use PHPUnit\Framework\TestCase;

/**
 * Every query that adds up booking prices asks the one rule which bookings are
 * revenue. A new one that does not would show an unpaid request as money.
 *
 * @coversNothing
 */
final class RevenueQueriesUseTheRuleTest extends TestCase
{
	/** Functions that add up prices and are no revenue figure. */
	private const NOT_REVENUE = array(
		'ReportRepository.php::get_daily_cancelled_data' => 'The value of cancelled bookings.',
	);

	public function test_no_price_sum_in_src_skips_the_rule(): void
	{
		$sums = array();
		$tree = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 4) . '/src', \FilesystemIterator::SKIP_DOTS));
		foreach ($tree as $file) {
			if ('php' !== $file->getExtension()) {
				continue;
			}
			foreach (self::functions( (string) file_get_contents( (string) $file)) as $name => $body) {
				if (self::sums_prices($body)) {
					$sums[ $file->getBasename() . '::' . $name ] = self::asks($body);
				}
			}
		}

		$this->assertGreaterThanOrEqual(12, count($sums), 'The scan sees the queries it is about: ' . implode(', ', array_keys($sums)));
		$skipping = array_keys(array_filter($sums, static fn (bool $asks): bool => ! $asks));
		$this->assertSame(array_keys(self::NOT_REVENUE), $skipping, 'Use PayAtPickup::revenue_sql(), or say here why the sum is no revenue.');
	}

	public function test_the_customer_screen_rule_is_the_same_one(): void
	{
		$functions = self::functions( (string) file_get_contents(dirname(__DIR__, 4) . '/src/Admin/Customers/CustomersOptimizer.php'));

		$this->assertStringContainsString('PayAtPickup::revenue_sql(', $functions['sql_is_revenue']);
	}

	public function test_the_scan_tells_the_two_apart(): void
	{
		$functions = self::functions(
			'<?php class A { function skips() { return "SELECT SUM( x ) _mhmrentiva_total_price"; /* revenue_sql( */ }
			function asks() { $r = PayAtPickup::revenue_sql( "p.ID" ); return "SELECT AVG(x) {$r}" . MetaKeys::BOOKING_TOTAL_PRICE; }
			function other() { return "SELECT SUM(x) _mhmrentiva_deposit_amount"; } }'
		);

		$this->assertSame(array( 'skips' => true, 'asks' => true, 'other' => false ), array_map(array( self::class, 'sums_prices' ), $functions));
		$this->assertFalse(self::asks($functions['skips']), 'A comment is no answer.');
		$this->assertTrue(self::asks($functions['asks']));
	}

	private static function sums_prices(string $body): bool
	{
		return 1 === preg_match('/\b(SUM|AVG)\s*\(/i', $body)
			&& ( str_contains($body, '_mhmrentiva_total_price') || str_contains($body, 'BOOKING_TOTAL_PRICE') );
	}

	private static function asks(string $body): bool
	{
		return str_contains($body, 'revenue_sql(') || str_contains($body, 'sql_is_revenue(');
	}

	/** @return array<string, string> Name => code without comments. */
	private static function functions(string $code): array
	{
		$found = array();
		$name  = null;
		$depth = 0;
		$body  = '';
		$tokens = token_get_all($code);
		foreach ($tokens as $i => $token) {
			$text = is_array($token) ? $token[1] : $token;
			if (is_array($token) && in_array($token[0], array( T_COMMENT, T_DOC_COMMENT ), true)) {
				continue;
			}
			if (null === $name) {
				if (is_array($token) && T_FUNCTION === $token[0]) {
					$next = $tokens[ $i + 2 ] ?? '';
					$name = is_array($next) && T_STRING === $next[0] ? $next[1] : null;
					$body = '';
				}
				continue;
			}
			$body .= $text;
			if ('{' === $text || ( is_array($token) && in_array($token[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true) )) {
				++$depth;
			} elseif ('}' === $text && 0 === --$depth) {
				$found[ $name ] = $body;
				$name           = null;
			} elseif (';' === $text && 0 === $depth) {
				$name = null; // An abstract method.
			}
		}

		return $found;
	}
}
