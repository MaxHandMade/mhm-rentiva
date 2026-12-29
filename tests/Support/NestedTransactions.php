<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Support;

/**
 * Transactions that really roll back.
 *
 * Every test already runs inside the test case's own transaction, which a real
 * START TRANSACTION would commit. So the statements are turned into savepoints
 * of that outer transaction: a rollback undoes exactly what the code under test
 * wrote, and nothing leaks into the next test.
 */
trait NestedTransactions
{
	/** @var callable|null */
	private $nested_transactions = null;

	/** Somebody else's transaction is open on the connection. */
	private bool $somebody_elses = false;

	private function nest_transactions(): void
	{
		$this->somebody_elses      = false;
		$this->nested_transactions = function ($query) {
			switch (strtoupper(trim((string) $query))) {
				case 'RELEASE SAVEPOINT MHMRENTIVA_PROBE':
					// The test case's own transaction is not to be seen.
					return $this->somebody_elses ? $query : 'RELEASE SAVEPOINT rv_test_none';
				case 'START TRANSACTION':
					return 'SAVEPOINT rv_test_tx';
				case 'COMMIT':
					return 'RELEASE SAVEPOINT rv_test_tx';
				case 'ROLLBACK':
					return 'ROLLBACK TO SAVEPOINT rv_test_tx';
			}

			return $query;
		};
		// Last, so that a test's own filter still sees the real statement.
		add_filter('query', $this->nested_transactions, PHP_INT_MAX);

		// The way back is asked for even when nothing is open: a savepoint to land on.
		global $wpdb;
		$wpdb->query('START TRANSACTION');
	}

	private function unnest_transactions(): void
	{
		if (null !== $this->nested_transactions) {
			remove_filter('query', $this->nested_transactions, PHP_INT_MAX);
			$this->nested_transactions = null;
		}
	}
}
