<?php
declare(strict_types=1);

namespace backend\sqlite;

use PDO;

/**
 * One-time move of the collected data from the SQLite file to MySQL. The source is only read (opened read-only, never migrated,
 * and read inside one transaction so every table comes from the same moment). Nothing is written unless $apply is true.
 *
 * It refuses, before writing anything, when the copy could lose or merge data:
 *  - the source has a column the MySQL schema does not,
 *  - MySQL already holds rows (unless $allowNonEmpty, then rows it has are skipped, which also lets a second run catch up),
 * and after copying it reports a problem when a table in an empty target ends up with fewer rows than the source (rows that MySQL
 * treated as the same row), or when the source grew while it was copied.
 */
class SqliteToMysqlMigration {
	/** Open the SQLite file read-only. @throws \RuntimeException when it is not a readable database */
	public static function openSource(string $path): PDO {
		if(!is_file($path))
			throw new \RuntimeException("No SQLite database at $path");
		$flag = defined('Pdo\\Sqlite::ATTR_OPEN_FLAGS') ? constant('Pdo\\Sqlite::ATTR_OPEN_FLAGS') : 1000; // PDO::SQLITE_ATTR_OPEN_FLAGS
		$pdo = new PDO('sqlite:' . $path, null, null, [
			PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
			PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
			$flag => 1, // SQLITE_OPEN_READONLY
		]);
		$pdo->exec('PRAGMA busy_timeout = 5000');
		return $pdo;
	}

	/**
	 * @param ?callable(string): void $log
	 * @return array{applied: bool, ok: bool, problems: string[], tables: array<string, array{source: int, target_before: int, written: int, target_after: int}>}
	 */
	public static function run(PDO $sqlite, PDO $mysql, bool $apply, bool $allowNonEmpty = false, ?callable $log = null): array {
		$from = new SqliteDialect();
		$to = new MysqlDialect();
		$problems = [];
		$tables = [];

		$sqlite->beginTransaction();
		try {
			foreach(DatabaseCopier::TABLES as $table) {
				$sourceColumns = $from->insertableColumns($sqlite, $table);
				$lost = array_diff($sourceColumns, $to->insertableColumns($mysql, $table));
				if($lost)
					$problems[] = "$table: the source has column(s) " . implode(', ', $lost) . ' that the MySQL schema does not, copying would drop their data';
				$tables[$table] = [
					'source' => $sourceColumns ? self::count($sqlite, $table) : 0,
					'target_before' => self::count($mysql, $table),
					'written' => 0,
					'target_after' => 0,
				];
				if($tables[$table]['target_before'] > 0 && !$allowNonEmpty)
					$problems[] = "$table: MySQL already holds {$tables[$table]['target_before']} row(s); refusing to mix (use --allow-non-empty to add only what is missing)";
			}

			if($apply && !$problems) {
				$copied = DatabaseCopier::copy($sqlite, $from, $mysql, $to, $log);
				foreach($copied as $table => $r)
					$tables[$table]['written'] = $r['written'];
			}
		}
		finally {
			if($sqlite->inTransaction())
				$sqlite->rollBack();
		}

		foreach($tables as $table => &$t) {
			$t['target_after'] = self::count($mysql, $table);
			if(!$apply || $problems)
				continue;
			if($t['target_after'] !== $t['target_before'] + $t['written'])
				$problems[] = "$table: MySQL holds {$t['target_after']} row(s) but {$t['target_before']} + {$t['written']} were expected";
			elseif($t['target_before'] === 0 && $t['target_after'] !== $t['source'])
				$problems[] = "$table: the source has {$t['source']} row(s) but MySQL ended with {$t['target_after']}; rows were treated as the same row";
			elseif($t['target_before'] > 0 && $t['target_after'] < $t['source'])
				$problems[] = "$table: MySQL has {$t['target_after']} row(s), fewer than the source's {$t['source']}";
			$now = self::count($sqlite, $table);
			if($now !== $t['source'])
				$problems[] = "$table: the source changed while copying ({$t['source']} to $now rows); stop the writers and run again with --allow-non-empty";
		}
		unset($t);

		return ['applied' => $apply, 'ok' => !$problems, 'problems' => $problems, 'tables' => $tables];
	}

	private static function count(PDO $pdo, string $table): int {
		$quoted = CollectedDataDb::dialectFor($pdo)->quoteIdentifier($table);
		try {
			return (int) $pdo->query("SELECT COUNT(*) FROM $quoted")->fetchColumn();
		}
		catch(\PDOException $e) {
			return 0; // the table does not exist (an older source)
		}
	}
}
