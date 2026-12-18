<?php
declare(strict_types=1);

namespace backend\sqlite;

use PDO;

/** The default engine: one file in the data folder (esmira_data/iemabot.sqlite). */
class SqliteDialect extends SqlDialect {
	public function name(): string {
		return 'sqlite';
	}

	public function exists(): bool {
		return is_file(CollectedDataDb::path());
	}

	public function connect(int $schemaVersion): PDO {
		$pdo = new PDO('sqlite:' . CollectedDataDb::path(), null, null, [
			PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
			PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
		]);
		$pdo->exec('PRAGMA busy_timeout = 5000');
		$pdo->exec('PRAGMA journal_mode = WAL');
		// The database is the only copy of the answers: every commit must reach the disk (NORMAL can lose the last few after a power cut).
		$pdo->exec('PRAGMA synchronous = FULL');
		SqliteSchema::apply($pdo, $schemaVersion);
		return $pdo;
	}

	public function insertIgnore(string $sql): string {
		return $sql;
	}

	public function intType(): string {
		return 'INTEGER';
	}

	public function clientInfoUpsert(): string {
		return 'INSERT INTO client_info (study_id, user_id, installed, device, updated_at)
			 VALUES (?, ?, ?, ?, ?)
			 ON CONFLICT(study_id, user_id) DO UPDATE SET
			   installed = excluded.installed, device = excluded.device, updated_at = excluded.updated_at
			 WHERE excluded.updated_at >= client_info.updated_at
			   AND (excluded.installed != client_info.installed OR excluded.device != client_info.device
			        OR excluded.updated_at != client_info.updated_at)';
	}

	public function researcherMessageUpsert(): string {
		return 'INSERT INTO researcher_messages (study_id, user_id, sender, content, sent_at, state, delivered, read_at)
			 VALUES (?, ?, ?, ?, ?, ?, ?, ?)
			 ON CONFLICT (study_id, user_id, sent_at) DO UPDATE SET
			   state = excluded.state, delivered = excluded.delivered, read_at = excluded.read_at
			 WHERE state IS NOT excluded.state OR delivered IS NOT excluded.delivered OR read_at IS NOT excluded.read_at';
	}

	public function pushEventInsert(): string {
		// One statement, so the next sequence number cannot race with another request (SQLite serialises writers).
		return 'INSERT OR IGNORE INTO push_events (study_id, user_id, event, event_time, seq)
			 SELECT ?, ?, ?, ?, COALESCE(MAX(seq) + 1, 0) FROM push_events
			 WHERE study_id = ? AND user_id = ? AND event = ? AND event_time = ?';
	}

	public function participantTables(PDO $pdo): array {
		$tables = [];
		foreach($pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
			$columns = array_column($pdo->query('PRAGMA table_info("' . str_replace('"', '""', $table) . '")')->fetchAll(PDO::FETCH_ASSOC), 'name');
			if(in_array('study_id', $columns, true) && in_array('user_id', $columns, true))
				$tables[] = $table;
		}
		return $tables;
	}

	public function jsonField(string $column, string $path): string {
		return "json_extract($column, '$path')";
	}

	public function distinctResponseKeys(string $where): string {
		return "SELECT DISTINCT j.key AS k FROM responses r, json_each(r.data) j WHERE r.study_id = :study AND $where ORDER BY j.key";
	}

	public function insertableColumns(PDO $pdo, string $table): array {
		return array_map('strval', array_column($pdo->query('PRAGMA table_info(' . $this->quoteIdentifier($table) . ')')->fetchAll(PDO::FETCH_ASSOC), 'name'));
	}

	public function nullSafeEquals(): string {
		return 'IS';
	}

	public function quoteIdentifier(string $name): string {
		return '"' . str_replace('"', '""', $name) . '"';
	}

	public function beforeErase(PDO $pdo): void {
		$pdo->exec('PRAGMA secure_delete = ON'); // deleted content is overwritten, not just unlinked
	}

	public function afterErase(PDO $pdo): void {
		$pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)'); // and the write-ahead log is emptied
	}
}
