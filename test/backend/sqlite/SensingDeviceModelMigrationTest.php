<?php

namespace backend\sqlite;

use PDO;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../autoload.php';

/**
 * Schema v7 adds the phone model and Android version (`device_model`, `os_version`) to `sensor_batches` and
 * `sensor_device_state`. A database from before v7 has the old tables, so the columns are added in place, keeping
 * every row. Runs on a throw-away in-memory SQLite database.
 */
class SensingDeviceModelMigrationTest extends TestCase {
	private function columns(PDO $pdo, string $table): array {
		return array_column($pdo->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC), 'name');
	}

	/** A database as schema v6 left it: the two tables without the new columns, one row in each. */
	private function v6Database(): PDO {
		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->exec('CREATE TABLE schema_meta (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
		$pdo->exec("INSERT INTO schema_meta (key, value) VALUES ('schema_version', '6')");
		$pdo->exec("CREATE TABLE sensor_batches (
			study_id INTEGER NOT NULL, user_id TEXT NOT NULL, stream TEXT NOT NULL, batch_id TEXT NOT NULL,
			row_count INTEGER NOT NULL, received_at INTEGER NOT NULL,
			source TEXT NOT NULL DEFAULT '', app_version TEXT NOT NULL DEFAULT '', spec_version INTEGER NOT NULL DEFAULT 0, window_mode TEXT NOT NULL DEFAULT '',
			PRIMARY KEY (study_id, user_id, stream, batch_id)
		)");
		$pdo->exec("CREATE TABLE sensor_device_state (
			study_id INTEGER NOT NULL, user_id TEXT NOT NULL, unit TEXT NOT NULL, tier TEXT NOT NULL, permission TEXT NOT NULL,
			battery_opt TEXT NOT NULL, last_sample_at INTEGER NOT NULL, updated_at INTEGER NOT NULL,
			PRIMARY KEY (study_id, user_id, unit)
		)");
		$pdo->exec("INSERT INTO sensor_batches (study_id, user_id, stream, batch_id, row_count, received_at, source, app_version) VALUES (1, 'a', 'light', 'b1', 3, 1000, 'platform', '1.0')");
		$pdo->exec("INSERT INTO sensor_device_state (study_id, user_id, unit, tier, permission, battery_opt, last_sample_at, updated_at) VALUES (1, 'a', 'light', 'platform', 'granted', 'restricted', 900, 1000)");
		return $pdo;
	}

	function test_the_current_schema_version_includes_the_phone_columns() {
		$this->assertGreaterThanOrEqual(7, CollectedDataDb::SCHEMA_VERSION);
	}

	function test_a_v6_database_gets_the_phone_columns_and_keeps_its_rows() {
		$pdo = $this->v6Database();
		foreach(['sensor_batches', 'sensor_device_state'] as $table) {
			$this->assertNotContains('device_model', $this->columns($pdo, $table), "$table starts without the column");
		}

		SqliteSchema::apply($pdo, CollectedDataDb::SCHEMA_VERSION);

		foreach(['sensor_batches', 'sensor_device_state'] as $table) {
			$this->assertContains('device_model', $this->columns($pdo, $table), $table);
			$this->assertContains('os_version', $this->columns($pdo, $table), $table);
		}
		$batch = $pdo->query('SELECT batch_id, source, app_version, device_model, os_version FROM sensor_batches')->fetch(PDO::FETCH_ASSOC);
		$this->assertSame(['b1', 'platform', '1.0', '', ''], array_values($batch), 'the old batch is kept, with empty phone columns');
		$state = $pdo->query('SELECT tier, permission, battery_opt, device_model, os_version FROM sensor_device_state')->fetch(PDO::FETCH_ASSOC);
		$this->assertSame(['platform', 'granted', 'restricted', '', ''], array_values($state));
		$this->assertSame((string) CollectedDataDb::SCHEMA_VERSION, $pdo->query("SELECT value FROM schema_meta WHERE key = 'schema_version'")->fetchColumn());
	}

	function test_migrating_twice_changes_nothing() {
		$pdo = $this->v6Database();
		SqliteSchema::apply($pdo, CollectedDataDb::SCHEMA_VERSION);
		$before = $this->columns($pdo, 'sensor_batches');
		$pdo->exec("UPDATE schema_meta SET value = '6' WHERE key = 'schema_version'"); // run the migration again over the finished tables
		SqliteSchema::apply($pdo, CollectedDataDb::SCHEMA_VERSION);
		$this->assertSame($before, $this->columns($pdo, 'sensor_batches'));
		$this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM sensor_batches')->fetchColumn());
	}

	function test_a_new_database_has_the_phone_columns_from_the_start() {
		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		SqliteSchema::apply($pdo, CollectedDataDb::SCHEMA_VERSION);
		foreach(['sensor_batches', 'sensor_device_state'] as $table) {
			$this->assertContains('device_model', $this->columns($pdo, $table), $table);
			$this->assertContains('os_version', $this->columns($pdo, $table), $table);
		}
	}
}
