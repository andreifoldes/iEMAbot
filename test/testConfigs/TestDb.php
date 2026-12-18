<?php

namespace testConfigs;

/**
 * Lets the whole backend suite run against MySQL instead of SQLite: set ESMIRA_TEST_DB=mysql and ESMIRA_TEST_MYSQL_HOST / _PORT /
 * _DATABASE / _USER / _PASSWORD (the database is emptied before every test, use a scratch one). Without it nothing changes.
 */
class TestDb {
	static function isMysql(): bool {
		return getenv('ESMIRA_TEST_DB') === 'mysql';
	}

	/** @return array<string, mixed> config keys to merge into the injected test config */
	static function configs(): array {
		if(!self::isMysql())
			return [];
		putenv('ESMIRA_MYSQL_PASSWORD=' . (getenv('ESMIRA_TEST_MYSQL_PASSWORD') ?: ''));
		return [
			'db_driver' => 'mysql',
			'mysql_host' => getenv('ESMIRA_TEST_MYSQL_HOST') ?: '127.0.0.1',
			'mysql_port' => (int) (getenv('ESMIRA_TEST_MYSQL_PORT') ?: 3306),
			'mysql_database' => getenv('ESMIRA_TEST_MYSQL_DATABASE') ?: 'iema_test',
			'mysql_user' => getenv('ESMIRA_TEST_MYSQL_USER') ?: 'root',
			'mysql_ssl' => getenv('ESMIRA_TEST_MYSQL_SSL') ?: 'required',
		];
	}

	/** For tests of SQLite-only machinery (the database file, VACUUM, backups of the file). */
	static function skipUnlessSqlite(\PHPUnit\Framework\TestCase $test): void {
		if(self::isMysql())
			$test->markTestSkipped('Tests the SQLite database file; MySQL is backed up by Azure.');
	}

	/** Make writes of one kind fail, as a full disk or a crashed server would: every $event (INSERT, UPDATE, DELETE) on $table is refused. */
	static function failWrites(\PDO $pdo, string $name, string $event, string $table, ?string $when = null): void {
		if(self::isMysql()) {
			$cond = $when === null ? '' : "IF $when THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'disk I/O error'; END IF;";
			$body = $when === null ? "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'disk I/O error'" : "BEGIN $cond END";
			$pdo->exec("CREATE TRIGGER $name BEFORE $event ON $table FOR EACH ROW $body");
			return;
		}
		$pdo->exec("CREATE TRIGGER $name BEFORE $event ON $table" . ($when === null ? '' : " WHEN $when") . " BEGIN SELECT RAISE(ABORT, 'disk I/O error'); END");
	}

	static function restoreWrites(\PDO $pdo, string $name): void {
		$pdo->exec("DROP TRIGGER $name");
	}

	/** A new data folder means a new, empty database: drop every table (the schema is created again on the next connection). */
	static function dropAll(): void {
		if(!self::isMysql())
			return;
		\backend\sqlite\CollectedDataDb::reset();
		$pdo = \backend\sqlite\CollectedDataDb::connection();
		$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
		foreach($pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchAll(\PDO::FETCH_COLUMN) as $table)
			$pdo->exec('DROP TABLE `' . str_replace('`', '``', $table) . '`');
		\backend\sqlite\CollectedDataDb::reset();
	}
}
