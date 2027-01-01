<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Support;

/**
 * Dates a customer can still book, whatever day the suite runs.
 *
 * A date written into a test is refused once it has passed, and the test fails
 * on a day nothing changed. These are counted from today instead.
 */
final class RentalDates
{
	private static ?\DateTimeImmutable $monday = null;

	/**
	 * $offset days after a Monday that is 35 to 74 days away.
	 *
	 * It is the second Monday of its month (the 8th to the 14th): an offset
	 * from -7 to 14 stays in that month, and the weekday is always known.
	 */
	public static function day(int $offset = 0): string
	{
		// Kept, so that midnight inside a run cannot split a test's dates.
		self::$monday ??= ( new \DateTimeImmutable('first day of +2 months', new \DateTimeZone('UTC')) )->modify('second monday of this month');

		return self::$monday->modify($offset . ' days')->format('Y-m-d');
	}
}
