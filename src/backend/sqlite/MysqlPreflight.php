<?php
declare(strict_types=1);

namespace backend\sqlite;

use PDO;

/**
 * Checks a MySQL server before the collected data goes there: version, encryption, collation, packet size, speed, and that the
 * account can do what the app does, by trying it in a scratch table that is dropped again. Nothing of the app's own tables is
 * created, changed or read except row counts, so it is safe to run against the real database.
 *
 * Each check is ['name' => string, 'status' => 'pass'|'warn'|'fail', 'detail' => string]. A FAIL means the app would not work (or
 * would store something other than what it was given); a WARN means it works with a limit worth knowing.
 */
class MysqlPreflight {
	const MIN_VERSION = '8.0.19'; // the INSERT ... AS new ... ON DUPLICATE KEY UPDATE form
	const PACKET_WARN_BYTES = 16777216;
	const LATENCY_WARN_MS = 40.0;

	/** @var array<int, array{name: string, status: string, detail: string}> */
	private array $checks = [];

	/** @return array{ok: bool, checks: array<int, array{name: string, status: string, detail: string}>} */
	public static function run(PDO $pdo): array {
		$run = new self();
		$run->server($pdo);
		$run->latency($pdo);
		$run->existing($pdo);
		$run->scratch($pdo);
		foreach($run->checks as $check)
			if($check['status'] === 'fail')
				return ['ok' => false, 'checks' => $run->checks];
		return ['ok' => true, 'checks' => $run->checks];
	}

	/** Is $version (as the server reports it, e.g. "8.4.5-azure") at least $min? MariaDB is not accepted. */
	public static function versionAtLeast(string $version, string $min): bool {
		if(stripos($version, 'mariadb') !== false)
			return false;
		return preg_match('/^(\d+(?:\.\d+){0,2})/', $version, $m) === 1 && version_compare($m[1], $min, '>=');
	}

	private function add(string $name, string $status, string $detail): void {
		$this->checks[] = ['name' => $name, 'status' => $status, 'detail' => $detail];
	}

	private function server(PDO $pdo): void {
		$version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
		$this->add('server version', self::versionAtLeast($version, self::MIN_VERSION) ? 'pass' : 'fail', $version . ' (needs MySQL ' . self::MIN_VERSION . ' or newer; MariaDB is not supported)');

		$cipher = (string) ($pdo->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->fetch(PDO::FETCH_NUM)[1] ?? '');
		$this->add('encrypted connection', $cipher !== '' ? 'pass' : 'warn', $cipher !== '' ? "TLS, cipher $cipher" : 'this connection is NOT encrypted (mysql_ssl is off, or the server does not offer TLS)');

		$collation = $pdo->query("SELECT COUNT(*) FROM information_schema.collations WHERE collation_name = 'utf8mb4_0900_bin'")->fetchColumn();
		$this->add('binary collation', (int) $collation === 1 ? 'pass' : 'fail', (int) $collation === 1 ? 'utf8mb4_0900_bin is available (exact text comparison, like SQLite)' : 'utf8mb4_0900_bin is missing: names that differ only by case or a trailing space would be merged');

		$packet = (int) $pdo->query('SELECT @@max_allowed_packet')->fetchColumn();
		$this->add('max_allowed_packet', $packet >= self::PACKET_WARN_BYTES ? 'pass' : 'warn',
			round($packet / 1048576, 1) . ' MB' . ($packet >= self::PACKET_WARN_BYTES ? '' : '; uploaded files above ' . max(0, round(($packet - 1048576) / 1048576, 1)) . ' MB keep only their metadata and checksum in the database (the file itself stays on disk)'));

		$mode = (string) $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
		$this->add('strict mode', str_contains($mode, 'STRICT_ALL_TABLES') ? 'pass' : 'fail', str_contains($mode, 'STRICT_ALL_TABLES') ? 'a value that does not fit is an error, never silently cut' : 'the session is not strict');

		$this->add('table name case', 'pass', 'lower_case_table_names = ' . (string) $pdo->query('SELECT @@lower_case_table_names')->fetchColumn() . ' (the app uses lower case names only)');
	}

	private function latency(PDO $pdo): void {
		$start = microtime(true);
		for($i = 0; $i < 15; $i++)
			$pdo->query('SELECT 1')->fetchColumn();
		$ms = (microtime(true) - $start) * 1000 / 15;
		$this->add('round trip time', $ms <= self::LATENCY_WARN_MS ? 'pass' : 'warn', sprintf('%.1f ms per statement%s', $ms, $ms <= self::LATENCY_WARN_MS ? '' : '; an upload runs several, so uploads will be slow'));
	}

	/** What is already in the database (row counts only). */
	private function existing(PDO $pdo): void {
		$tables = $pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchAll(PDO::FETCH_COLUMN);
		$known = array_values(array_intersect(array_map('strtolower', $tables), array_merge(DatabaseCopier::TABLES, ['schema_meta'])));
		if(!$known) {
			$this->add('database contents', 'pass', 'empty: the app creates its tables on first use');
			return;
		}
		$rows = 0;
		$counts = [];
		foreach(DatabaseCopier::TABLES as $table) {
			if(!in_array($table, $known, true))
				continue;
			$n = (int) $pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
			$rows += $n;
			if($n > 0)
				$counts[] = "$table $n";
		}
		$version = in_array('schema_meta', $known, true) ? $pdo->query("SELECT value FROM schema_meta WHERE meta_key = 'schema_version'")->fetchColumn() : false;
		$this->add('database contents', 'pass', 'the app\'s tables exist (schema version ' . ($version === false ? 'unknown' : $version) . '), ' . ($rows === 0 ? 'no rows yet' : "$rows rows: " . implode(', ', $counts)));
	}

	/** Try what the app does, in a table of its own that is always dropped again. */
	private function scratch(PDO $pdo): void {
		$table = 'esmira_preflight_' . bin2hex(random_bytes(4));
		$o = MysqlSchema::OPTIONS;
		try {
			$pdo->exec("CREATE TABLE `$table` (
				id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
				k VARCHAR(255) NOT NULL,
				body LONGTEXT NULL,
				raw LONGBLOB NULL,
				row_key CHAR(64) GENERATED ALWAYS AS (SHA2(CONCAT_WS(CHAR(31), k, body), 256)) STORED,
				UNIQUE KEY uq_row (row_key)
			) $o");
			$this->add('create table', 'pass', 'with a generated key column and a unique index');
		}
		catch(\Throwable $e) {
			$this->add('create table', 'fail', 'the account cannot create the app\'s kind of table: ' . $this->message($e));
			return;
		}

		try {
			$insert = $pdo->prepare("INSERT INTO `$table` (k, body, raw) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE `$table`.k = `$table`.k");
			$this->step('text round trip', function() use ($pdo, $table, $insert) {
				$text = "😀 \"quoted\" 'single' ; \\ \n line\tTab ü 日本語";
				$insert->execute(['round', $text, "bytes\x00\xff\x10"]);
				$row = $pdo->query("SELECT body, HEX(raw) AS h FROM `$table` WHERE k = 'round'")->fetch();
				if($row['body'] !== $text || strtolower((string) $row['h']) !== bin2hex("bytes\x00\xff\x10"))
					throw new \RuntimeException('text or bytes came back different');
				return 'emoji, quotes, new lines and binary bytes come back unchanged';
			});
			$this->step('exact comparison', function() use ($pdo, $table, $insert) {
				foreach(['Abc', 'abc', 'abc '] as $k)
					$insert->execute([$k, 'x', null]);
				$insert->execute(['abc', 'x', null]); // a true duplicate is skipped, not an error
				$n = (int) $pdo->query("SELECT COUNT(*) FROM `$table` WHERE k IN ('Abc', 'abc', 'abc ') AND body = 'x'")->fetchColumn();
				if($n !== 3)
					throw new \RuntimeException("expected 3 different rows, found $n");
				return 'case and trailing spaces make different values; an exact duplicate is skipped';
			});
			$this->step('long text uniqueness', function() use ($pdo, $table, $insert) {
				$long = str_repeat('a', 5000);
				$insert->execute(['long', $long . '1', null]);
				$insert->execute(['long', $long . '2', null]);
				$insert->execute(['long', $long . '2', null]);
				$n = (int) $pdo->query("SELECT COUNT(*) FROM `$table` WHERE k = 'long'")->fetchColumn();
				if($n !== 2)
					throw new \RuntimeException("expected 2 rows, found $n");
				return 'texts that differ only far into 5000 characters stay two rows';
			});
			$this->step('value too long is refused', function() use ($insert) {
				try {
					$insert->execute([str_repeat('x', 300), 'x', null]);
				}
				catch(\PDOException $e) {
					return 'a 300 character value for a 255 character column is an error, not a cut';
				}
				throw new \RuntimeException('the value was accepted (silently shortened?)');
			});
			$this->step('1 MB file', function() use ($pdo, $table, $insert) {
				$bytes = random_bytes(1048576);
				$insert->execute(['file', null, $bytes]);
				$back = $pdo->query("SELECT raw FROM `$table` WHERE k = 'file'")->fetchColumn();
				if(!is_string($back) || !hash_equals(hash('sha256', $bytes), hash('sha256', $back)))
					throw new \RuntimeException('the bytes came back different');
				return '1 MB of random bytes stored and read back identical';
			});
			$this->step('change table (later schema updates)', function() use ($pdo, $table) {
				$pdo->exec("ALTER TABLE `$table` ADD COLUMN later INT NULL");
				return 'ALTER TABLE works';
			}, 'warn');
		}
		finally {
			try {
				$pdo->exec("DROP TABLE IF EXISTS `$table`");
				$gone = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = '$table'")->fetchColumn() === 0;
				$this->add('scratch table removed', $gone ? 'pass' : 'fail', $gone ? "$table dropped" : "$table could not be dropped; remove it by hand");
			}
			catch(\Throwable $e) {
				$this->add('scratch table removed', 'fail', "$table could not be dropped ({$this->message($e)}); remove it by hand");
			}
		}
	}

	/** @param callable(): string $work returns the detail of a pass; throws on a problem */
	private function step(string $name, callable $work, string $failStatus = 'fail'): void {
		try {
			$this->add($name, 'pass', $work());
		}
		catch(\Throwable $e) {
			$this->add($name, $failStatus, $this->message($e));
		}
	}

	private function message(\Throwable $e): string {
		return preg_replace('/\s+/', ' ', $e->getMessage()) ?? $e->getMessage();
	}
}
