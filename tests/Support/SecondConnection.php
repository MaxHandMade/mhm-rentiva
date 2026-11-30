<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Support;

/**
 * A second database session, for tests about two requests meeting on one
 * booking.
 *
 * A named lock (GET_LOCK) can be taken again by the session that holds it, and
 * a session never waits for its own row locks, so a test with one connection
 * cannot make either of them refuse or wait: it passes whatever the code does.
 *
 * This session autocommits, like a WordPress request. It cannot see what the
 * test's own connection has written and not committed: a test that uses it
 * commits its fixtures and removes them by hand.
 */
final class SecondConnection
{
	private \mysqli $db;

	public function __construct()
	{
		$host = (string) DB_HOST;
		$port = 3306;
		if (1 === preg_match('/^(.+):(\d+)$/', $host, $m)) {
			$host = $m[1];
			$port = (int) $m[2];
		}

		// The reporting mode is process-wide and wpdb relies on its own: it is
		// left as it is, and every statement here is checked by hand.
		$this->db = new \mysqli($host, (string) DB_USER, (string) DB_PASSWORD, (string) DB_NAME, $port);
		if (0 !== $this->db->connect_errno) {
			throw new \RuntimeException('Second connection failed: ' . $this->db->connect_error);
		}
		$this->db->set_charset('utf8mb4');
	}

	/**
	 * @return \mysqli_result|bool
	 */
	private function query(string $sql)
	{
		$result = $this->db->query($sql);
		if (false === $result) {
			throw new \RuntimeException('Second connection: ' . $this->db->error . ' in: ' . $sql);
		}

		return $result;
	}

	/** Run one statement. */
	public function run(string $sql): void
	{
		$result = $this->query($sql);
		if ($result instanceof \mysqli_result) {
			$result->free();
		}
	}

	/** The first column of the first row, or null. */
	public function value(string $sql): ?string
	{
		$result = $this->query($sql);
		if (! $result instanceof \mysqli_result) {
			return null;
		}
		$row = $result->fetch_row();
		$result->free();

		return is_array($row) && null !== $row[0] ? (string) $row[0] : null;
	}

	public function begin(): void
	{
		$this->run('START TRANSACTION');
	}

	public function commit(): void
	{
		$this->run('COMMIT');
	}

	public function rollback(): void
	{
		$this->run('ROLLBACK');
	}

	/**
	 * Commit the open transaction $seconds from now, without this process
	 * having to come back: the server runs the three statements one after the
	 * other on its own, so the test's main connection can sit waiting on a row
	 * this transaction holds and be let through when it ends. Call drain()
	 * before using this connection again.
	 */
	public function commitAfter(int $seconds): void
	{
		// The first statement answers at once, so this call returns at once.
		if (! $this->db->multi_query('DO 0; DO SLEEP(' . max(1, $seconds) . '); COMMIT')) {
			throw new \RuntimeException('Second connection: ' . $this->db->error);
		}
	}

	/**
	 * Run $sql $seconds from now, without this process having to come back
	 * (see commitAfter()): the statement may then sit waiting for a lock the
	 * test's main connection holds. Call drain() before using this connection
	 * again.
	 */
	public function thenAfter(int $seconds, string $sql): void
	{
		if (! $this->db->multi_query('DO 0; DO SLEEP(' . max(1, $seconds) . '); ' . $sql)) {
			throw new \RuntimeException('Second connection: ' . $this->db->error);
		}
	}

	/** Read what commitAfter() or thenAfter() left on the wire. */
	public function drain(): void
	{
		while ($this->db->more_results()) {
			$this->db->next_result();
			$result = $this->db->store_result();
			if ($result instanceof \mysqli_result) {
				$result->free();
			}
		}
	}

	/** Take a named lock; false when somebody else holds it. */
	public function lock(string $name, int $timeout = 0): bool
	{
		return '1' === $this->value("SELECT GET_LOCK('" . $this->db->real_escape_string($name) . "', " . $timeout . ')');
	}

	public function unlock(string $name): void
	{
		$this->run("SELECT RELEASE_LOCK('" . $this->db->real_escape_string($name) . "')");
	}

	public function close(): void
	{
		try {
			$this->drain();
			$this->db->query('ROLLBACK');
		} catch (\Throwable $e) {
			unset($e);
		}
		$this->db->close();
	}
}
