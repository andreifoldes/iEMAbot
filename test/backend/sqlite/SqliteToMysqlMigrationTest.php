<?php

namespace backend\sqlite;

use PDO;
use testConfigs\BaseDataFolderTestSetup;
use testConfigs\TestDb;

require_once __DIR__ . '/../../autoload.php';

/**
 * The one-time move from the SQLite file to MySQL. Needs a MySQL server (ESMIRA_TEST_DB=mysql); the source is a separate SQLite file
 * built here, so the data folder's own database is the target.
 */
class SqliteToMysqlMigrationTest extends BaseDataFolderTestSetup {
	const STUDY = 7070;
	private string $sourceFile;

	protected function setUp(): void {
		if(!TestDb::isMysql())
			$this->markTestSkipped('MySQL only');
		self::setUpBeforeClass();
		CollectedDataDb::reset();
		$this->sourceFile = sys_get_temp_dir() . '/migration-source-' . uniqid() . '.sqlite';
	}

	protected function tearDown(): void {
		foreach([$this->sourceFile, $this->sourceFile . '-wal', $this->sourceFile . '-shm'] as $f)
			if(is_file($f))
				unlink($f);
		self::tearDownAfterClass();
	}

	/** A SQLite database as the live server has it, with a bit of everything in it. */
	private function buildSource(): PDO {
		$pdo = new PDO('sqlite:' . $this->sourceFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
		$pdo->exec('PRAGMA journal_mode = WAL');
		SqliteSchema::apply($pdo, CollectedDataDb::SCHEMA_VERSION);
		CollectedDataDb::insertResponses($pdo, self::STUDY, 'questionnaire', 3, [
			['userId' => 'u1', 'responseTime' => '1000', 'q' => "😀 \"quoted\" ü\nline"],
			['userId' => 'u2', 'responseTime' => '2000', 'q' => 'plain'],
		]);
		CollectedDataDb::insertWebAccess($pdo, self::STUDY, 5, '/p', '', 'ua');
		CollectedDataDb::insertParticipantMessage($pdo, self::STUDY, 'Abc', 'p', 'one', 1000);
		CollectedDataDb::insertParticipantMessage($pdo, self::STUDY, 'abc ', 'p', 'two', 1000);
		CollectedDataDb::upsertClientInfo($pdo, self::STUDY, 'u1', true, 'phone', 100);
		foreach([0, 1] as $ignored)
			CollectedDataDb::insertPushEvent($pdo, self::STUDY, 'u1', 'sent', 1000);
		CollectedDataDb::insertWearableMeasurements($pdo, self::STUDY, 'u1', 'withings', [[1700000000, 'steps', 42.5, 1700000100]]);
		$media = tempnam(sys_get_temp_dir(), 'media');
		file_put_contents($media, "bytes\x00\xff\x10 of a file");
		CollectedDataDb::insertMedia($pdo, self::STUDY, 'u1', 11, $media, 1234);
		unlink($media);
		return $pdo;
	}

	private function counts(PDO $pdo): array {
		$counts = [];
		foreach(DatabaseCopier::TABLES as $table)
			$counts[$table] = (int) $pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
		return $counts;
	}

	function test_a_dry_run_reports_the_counts_and_writes_nothing() {
		$this->buildSource();
		$target = CollectedDataDb::connection();
		$report = SqliteToMysqlMigration::run(SqliteToMysqlMigration::openSource($this->sourceFile), $target, false);

		$this->assertTrue($report['ok'], implode('; ', $report['problems']));
		$this->assertFalse($report['applied']);
		$this->assertSame(2, $report['tables']['responses']['source']);
		$this->assertSame(2, $report['tables']['participant_messages']['source']);
		$this->assertSame(array_fill_keys(DatabaseCopier::TABLES, 0), $this->counts($target), 'MySQL is still empty');
	}

	function test_applying_copies_every_row_exactly_and_the_counts_match() {
		$source = $this->buildSource();
		$target = CollectedDataDb::connection();
		$report = SqliteToMysqlMigration::run(SqliteToMysqlMigration::openSource($this->sourceFile), $target, true);

		$this->assertTrue($report['ok'], implode('; ', $report['problems']));
		$this->assertSame($this->counts($source), $this->counts($target));
		foreach($report['tables'] as $table => $t)
			$this->assertSame([$t['source'], $t['source']], [$t['written'], $t['target_after']], $table);

		$this->assertSame(
			$source->query('SELECT id, row_hash, data FROM responses ORDER BY id')->fetchAll(),
			$target->query('SELECT id, row_hash, data FROM responses ORDER BY id')->fetchAll(),
			'ids and text (emoji, quotes, newline) are unchanged'
		);
		$this->assertSame(
			['Abc', 'abc '],
			$target->query('SELECT user_id FROM participant_messages ORDER BY id')->fetchAll(PDO::FETCH_COLUMN),
			'participant ids that differ by case or a trailing space stay two participants'
		);
		$this->assertSame(
			bin2hex((string) $source->query('SELECT content FROM media')->fetchColumn()),
			bin2hex((string) $target->query('SELECT content FROM media')->fetchColumn()),
			'media bytes, including NUL and 0xFF, are unchanged'
		);
		$this->assertSame(
			$source->query('SELECT sha256 FROM media')->fetchColumn(),
			hash('sha256', (string) $target->query('SELECT content FROM media')->fetchColumn())
		);
		$this->assertSame([0, 1], array_map('intval', $target->query('SELECT seq FROM push_events ORDER BY seq')->fetchAll(PDO::FETCH_COLUMN)));
	}

	function test_new_rows_after_the_copy_get_ids_above_the_copied_ones() {
		$this->buildSource();
		$target = CollectedDataDb::connection();
		SqliteToMysqlMigration::run(SqliteToMysqlMigration::openSource($this->sourceFile), $target, true);
		$max = (int) $target->query('SELECT MAX(id) FROM participant_messages')->fetchColumn();
		CollectedDataDb::insertParticipantMessage($target, self::STUDY, 'new', 'p', 'after', 9);
		$this->assertGreaterThan($max, (int) $target->query("SELECT id FROM participant_messages WHERE user_id = 'new'")->fetchColumn());
	}

	function test_the_source_file_is_not_changed() {
		$this->buildSource();
		$source = SqliteToMysqlMigration::openSource($this->sourceFile);
		$source->exec('PRAGMA wal_checkpoint(TRUNCATE)');
		$before = hash_file('sha256', $this->sourceFile);
		SqliteToMysqlMigration::run($source, CollectedDataDb::connection(), true);
		$this->assertSame($before, hash_file('sha256', $this->sourceFile));
	}

	function test_a_target_that_already_holds_rows_is_refused_and_left_alone() {
		$this->buildSource();
		$target = CollectedDataDb::connection();
		CollectedDataDb::insertWebAccess($target, self::STUDY, 1, '/already', '', 'ua');
		$report = SqliteToMysqlMigration::run(SqliteToMysqlMigration::openSource($this->sourceFile), $target, true);

		$this->assertFalse($report['ok']);
		$this->assertStringContainsString('already holds 1 row', implode(' ', $report['problems']));
		$this->assertSame(1, $this->counts($target)['web_access']);
		$this->assertSame(0, $this->counts($target)['responses'], 'nothing was copied');
	}

	function test_a_second_run_with_allow_non_empty_adds_only_what_is_new() {
		$source = $this->buildSource();
		$target = CollectedDataDb::connection();
		SqliteToMysqlMigration::run(SqliteToMysqlMigration::openSource($this->sourceFile), $target, true);
		CollectedDataDb::insertParticipantMessage($source, self::STUDY, 'late', 'p', 'arrived during the switch', 5000);

		$report = SqliteToMysqlMigration::run(SqliteToMysqlMigration::openSource($this->sourceFile), $target, true, true);
		$this->assertTrue($report['ok'], implode('; ', $report['problems']));
		$this->assertSame(1, $report['tables']['participant_messages']['written']);
		$this->assertSame(0, $report['tables']['responses']['written'], 'rows already there are skipped, not duplicated');
		$this->assertSame($this->counts($source), $this->counts($target));
	}

	function test_a_source_column_that_mysql_does_not_have_stops_the_copy_before_anything_is_written() {
		$source = $this->buildSource();
		$source->exec('ALTER TABLE responses ADD COLUMN extra TEXT');
		$target = CollectedDataDb::connection();
		$report = SqliteToMysqlMigration::run(SqliteToMysqlMigration::openSource($this->sourceFile), $target, true);

		$this->assertFalse($report['ok']);
		$this->assertStringContainsString('responses: the source has column(s) extra', implode(' ', $report['problems']));
		$this->assertSame(array_fill_keys(DatabaseCopier::TABLES, 0), $this->counts($target));
	}

	function test_a_source_from_before_a_table_existed_copies_the_rest() {
		$source = $this->buildSource();
		$source->exec('DROP TABLE sensor_chunks');
		$target = CollectedDataDb::connection();
		$report = SqliteToMysqlMigration::run(SqliteToMysqlMigration::openSource($this->sourceFile), $target, true);

		$this->assertTrue($report['ok'], implode('; ', $report['problems']));
		$this->assertSame(0, $report['tables']['sensor_chunks']['source']);
		$this->assertSame(2, $this->counts($target)['responses']);
	}

	function test_a_missing_source_file_is_an_error_not_a_new_empty_database() {
		$this->expectException(\RuntimeException::class);
		SqliteToMysqlMigration::openSource($this->sourceFile . '.missing');
	}
}
