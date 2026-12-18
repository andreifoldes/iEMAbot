<?php

namespace backend\sqlite;

use testConfigs\BaseDataFolderTestSetup;
use testConfigs\TestDb;

require_once __DIR__ . '/../../autoload.php';

/**
 * The MySQL side of schema v7 (the phone model and Android version on `sensor_batches` and `sensor_device_state`): a MySQL database
 * from before v7 gets the columns in place and keeps its rows. A new database gets them from CREATE TABLE and is covered by the
 * other suites; this is the ALTER path. Runs only with ESMIRA_TEST_DB=mysql; the SQLite twin is SensingDeviceModelMigrationTest.
 */
class SensingDeviceModelMysqlMigrationTest extends BaseDataFolderTestSetup {
	protected function setUp(): void {
		if(!TestDb::isMysql())
			$this->markTestSkipped('MySQL only; SensingDeviceModelMigrationTest covers SQLite.');
		self::setUpBeforeClass();
		CollectedDataDb::reset();
	}

	private function has(\PDO $pdo, string $table, string $column): bool {
		return $pdo->query("SHOW COLUMNS FROM $table LIKE '$column'")->fetch() !== false;
	}

	/** The current schema, turned back into what v6 left: no phone columns, a row in each table, version 6. */
	private function v6Database(): \PDO {
		$pdo = CollectedDataDb::connection();
		foreach(['sensor_batches', 'sensor_device_state'] as $table)
			$pdo->exec("ALTER TABLE $table DROP COLUMN device_model, DROP COLUMN os_version");
		$pdo->exec("INSERT INTO sensor_batches (study_id, user_id, stream, batch_id, row_count, received_at, source, app_version) VALUES (1, 'a', 'light', 'b1', 3, 1000, 'platform', '1.0')");
		$pdo->exec("INSERT INTO sensor_device_state (study_id, user_id, unit, tier, permission, battery_opt, last_sample_at, updated_at) VALUES (1, 'a', 'light', 'platform', 'granted', 'restricted', 900, 1000)");
		$pdo->exec("UPDATE schema_meta SET value = '6' WHERE meta_key = 'schema_version'");
		return $pdo;
	}

	function test_a_v6_database_gets_the_phone_columns_and_keeps_its_rows() {
		$pdo = $this->v6Database();
		$this->assertFalse($this->has($pdo, 'sensor_batches', 'device_model'), 'starts without the column');

		MysqlSchema::apply($pdo, CollectedDataDb::SCHEMA_VERSION);

		foreach(['sensor_batches', 'sensor_device_state'] as $table) {
			$this->assertTrue($this->has($pdo, $table, 'device_model'), "$table.device_model");
			$this->assertTrue($this->has($pdo, $table, 'os_version'), "$table.os_version");
		}
		$batch = $pdo->query('SELECT batch_id, source, app_version, device_model, os_version FROM sensor_batches')->fetch(\PDO::FETCH_NUM);
		$this->assertSame(['b1', 'platform', '1.0', '', ''], $batch, 'the old batch is kept, with empty phone columns');
		$state = $pdo->query('SELECT tier, permission, battery_opt, device_model, os_version FROM sensor_device_state')->fetch(\PDO::FETCH_NUM);
		$this->assertSame(['platform', 'granted', 'restricted', '', ''], $state);
		$this->assertSame((string) CollectedDataDb::SCHEMA_VERSION, $pdo->query("SELECT value FROM schema_meta WHERE meta_key = 'schema_version'")->fetchColumn());
		// the widths match the SQLite side's limits (label() cuts to 64 and 32 characters)
		$width = fn(string $table, string $column) => $pdo->query("SHOW COLUMNS FROM $table LIKE '$column'")->fetch(\PDO::FETCH_ASSOC)['Type'];
		$this->assertSame('varchar(64)', $width('sensor_batches', 'device_model'));
		$this->assertSame('varchar(32)', $width('sensor_device_state', 'os_version'));
	}

	function test_migrating_twice_changes_nothing() {
		$pdo = $this->v6Database();
		MysqlSchema::apply($pdo, CollectedDataDb::SCHEMA_VERSION);
		$pdo->exec("UPDATE schema_meta SET value = '6' WHERE meta_key = 'schema_version'"); // run it again over the finished tables
		MysqlSchema::apply($pdo, CollectedDataDb::SCHEMA_VERSION);
		$this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM sensor_batches')->fetchColumn());
		$this->assertTrue($this->has($pdo, 'sensor_device_state', 'device_model'));
	}
}
