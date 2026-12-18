<?php
declare(strict_types=1);

namespace backend\sqlite;

use PDO;

/**
 * Copies every table of the collected-data database from one engine to another (SQLite to MySQL to switch a server over, or MySQL to a
 * throw-away SQLite file so the file-based tools can read it). Row ids are kept, so a copy is row for row the original. A row the target
 * already holds (same unique key) is skipped, which makes a repeated copy harmless. The source is only read.
 */
class DatabaseCopier {
	/** Copy order; every table of the schema except schema_meta. */
	const TABLES = [
		'responses', 'web_access', 'media', 'push_events', 'client_info', 'wearable_measurements', 'wearable_events',
		'researcher_messages', 'participant_messages', 'sensor_data', 'sensor_chunks', 'sensor_batches',
		'sensor_consent', 'sensor_device_state', 'sensor_windows',
	];
	const BATCH_ROWS = 500;
	const BATCH_BYTES = 8000000; // a batch is one transaction; keep media and sensor blobs from piling up in memory

	/** @var string[] tables whose primary key is not a single `id` column */
	private const COMPOSITE_KEY = ['client_info' => 'study_id, user_id', 'sensor_batches' => 'study_id, user_id, stream, batch_id',
		'sensor_device_state' => 'study_id, user_id, unit'];

	/**
	 * @param ?callable(string): void $log progress lines
	 * @return array<string, array{read: int, written: int}> per table: rows read from the source, rows newly written to the target
	 * @throws \PDOException when either database refuses something: nothing is skipped silently
	 */
	public static function copy(PDO $from, SqlDialect $fromDialect, PDO $to, SqlDialect $toDialect, ?callable $log = null): array {
		$report = [];
		foreach(self::TABLES as $table) {
			$columns = array_values(array_intersect($fromDialect->insertableColumns($from, $table), $toDialect->insertableColumns($to, $table)));
			if(!$columns) { // a table an older source never had
				$report[$table] = ['read' => 0, 'written' => 0];
				continue;
			}
			$report[$table] = self::copyTable($from, $fromDialect, $to, $toDialect, $table, $columns, $log);
			if($log !== null)
				$log(sprintf('%-22s read %d, written %d', $table, $report[$table]['read'], $report[$table]['written']));
		}
		return $report;
	}

	/** @return array{read: int, written: int} */
	private static function copyTable(PDO $from, SqlDialect $fromDialect, PDO $to, SqlDialect $toDialect, string $table, array $columns, ?callable $log): array {
		$quote = fn(string $name) => $fromDialect->quoteIdentifier($name);
		$list = implode(', ', array_map($quote, $columns));
		$composite = self::COMPOSITE_KEY[$table] ?? null;

		$insert = $to->prepare($toDialect->insertIgnore(
			'INSERT OR IGNORE INTO ' . $toDialect->quoteIdentifier($table) . ' (' . implode(', ', array_map([$toDialect, 'quoteIdentifier'], $columns)) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')'
		));

		$read = 0;
		$written = 0;
		$lastId = 0;
		$offset = 0;
		while(true) {
			if($composite === null)
				$select = $from->prepare("SELECT $list FROM " . $quote($table) . ' WHERE id > ? ORDER BY id LIMIT ' . self::BATCH_ROWS);
			else
				$select = $from->prepare("SELECT $list FROM " . $quote($table) . " ORDER BY $composite LIMIT " . self::BATCH_ROWS . ' OFFSET ' . $offset);
			if($composite === null)
				$select->bindValue(1, $lastId, PDO::PARAM_INT);
			$select->execute();
			$rows = $select->fetchAll(PDO::FETCH_NUM);
			if(!$rows)
				break;

			$to->beginTransaction();
			try {
				foreach($rows as $row) {
					foreach($row as $i => $value) {
						// Blobs travel as text/bytes; null stays null.
						$insert->bindValue($i + 1, $value, $value === null ? PDO::PARAM_NULL : (is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR));
					}
					$insert->execute();
					$written += min(1, $insert->rowCount());
				}
				$to->commit();
			}
			catch(\Throwable $e) {
				if($to->inTransaction())
					$to->rollBack();
				throw $e;
			}
			$read += count($rows);
			if($composite === null)
				$lastId = (int) $rows[count($rows) - 1][array_search('id', $columns, true)];
			else
				$offset += count($rows);
			if(count($rows) < self::BATCH_ROWS)
				break;
		}
		return ['read' => $read, 'written' => $written];
	}
}
