<?php

namespace backend\sqlite;

use testConfigs\BaseDataFolderTestSetup;
use testConfigs\TestDb;

require_once __DIR__ . '/../../autoload.php';

/**
 * What differs between MySQL and SQLite and could silently change data: text comparison, unique keys over long text, and
 * values that do not fit. Runs only with ESMIRA_TEST_DB=mysql; the rest of the suite proves the same behaviour on both engines.
 */
class MysqlDialectTest extends BaseDataFolderTestSetup {
	const STUDY = 8181;

	protected function setUp(): void {
		if(!TestDb::isMysql())
			$this->markTestSkipped('MySQL only');
		self::setUpBeforeClass();
		CollectedDataDb::reset();
	}

	protected function tearDown(): void {
		self::tearDownAfterClass();
	}

	function test_participant_ids_are_compared_exactly_like_sqlite_does() {
		$pdo = CollectedDataDb::connection();
		CollectedDataDb::insertParticipantMessage($pdo, self::STUDY, 'Abc', 'p', 'one', 1000);
		CollectedDataDb::insertParticipantMessage($pdo, self::STUDY, 'abc', 'p', 'two', 1000);
		CollectedDataDb::insertParticipantMessage($pdo, self::STUDY, 'abc ', 'p', 'three', 1000);
		$count = (int) $pdo->query('SELECT COUNT(*) FROM participant_messages')->fetchColumn();
		$this->assertSame(3, $count, 'case and trailing spaces make different participants');
	}

	function test_a_repeated_row_is_skipped_but_a_value_that_does_not_fit_is_an_error_not_a_truncation() {
		$pdo = CollectedDataDb::connection();
		$this->assertSame(1, CollectedDataDb::insertWebAccess($pdo, self::STUDY, 5, '/p', '', 'ua'));
		$this->assertSame(0, CollectedDataDb::insertWebAccess($pdo, self::STUDY, 5, '/p', '', 'ua'), 'duplicate skipped');
		$this->expectException(\PDOException::class);
		CollectedDataDb::insertParticipantMessage($pdo, self::STUDY, str_repeat('x', 300), 'p', 'too long id', 1);
	}

	function test_rows_that_differ_only_far_into_a_long_text_are_different_rows() {
		$pdo = CollectedDataDb::connection();
		$long = str_repeat('a', 5000);
		$this->assertSame(1, CollectedDataDb::insertWebAccess($pdo, self::STUDY, 7, '/x', $long . '1', 'ua'));
		$this->assertSame(1, CollectedDataDb::insertWebAccess($pdo, self::STUDY, 7, '/x', $long . '2', 'ua'));
		$this->assertSame(0, CollectedDataDb::insertWebAccess($pdo, self::STUDY, 7, '/x', $long . '2', 'ua'));
	}

	function test_text_with_emoji_and_quotes_comes_back_unchanged() {
		$pdo = CollectedDataDb::connection();
		$text = "😀 \"quoted\" 'single' ; \\ \n line\tTab ü";
		CollectedDataDb::insertParticipantMessage($pdo, self::STUDY, 'u', 'p', $text, 9);
		$this->assertSame($text, $pdo->query('SELECT content FROM participant_messages')->fetchColumn());
	}

	function test_client_info_keeps_the_newest_information() {
		$pdo = CollectedDataDb::connection();
		$this->assertSame(1, CollectedDataDb::upsertClientInfo($pdo, self::STUDY, 'u', true, 'phone A', 100));
		$this->assertSame(0, CollectedDataDb::upsertClientInfo($pdo, self::STUDY, 'u', false, 'older', 50), 'an older report changes nothing');
		$this->assertSame(1, CollectedDataDb::upsertClientInfo($pdo, self::STUDY, 'u', false, 'phone B', 200));
		$this->assertSame(0, CollectedDataDb::upsertClientInfo($pdo, self::STUDY, 'u', false, 'phone B', 200), 'the same report again changes nothing');
		$row = $pdo->query('SELECT installed, device, updated_at FROM client_info')->fetch();
		$this->assertSame(['installed' => 0, 'device' => 'phone B', 'updated_at' => 200], $row);
	}

	function test_identical_push_events_get_their_own_sequence_numbers() {
		$pdo = CollectedDataDb::connection();
		foreach([0, 1, 2] as $i)
			$this->assertSame(1, CollectedDataDb::insertPushEvent($pdo, self::STUDY, 'u', 'sent', 1000));
		$this->assertSame(3, CollectedDataDb::countPushEvents($pdo, self::STUDY, 'u', 'sent', 1000));
		$this->assertSame([0, 1, 2], array_map('intval', $pdo->query('SELECT seq FROM push_events ORDER BY seq')->fetchAll(\PDO::FETCH_COLUMN)));
	}

	function test_the_connection_is_encrypted_and_strict() {
		$pdo = CollectedDataDb::connection();
		$this->assertNotSame('', (string) $pdo->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->fetch(\PDO::FETCH_NUM)[1], 'TLS in use');
		$this->assertStringContainsString('STRICT_ALL_TABLES', (string) $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn());
	}

	function test_a_deadlock_is_retried_and_other_errors_are_not() {
		$dialect = new MysqlDialect();
		$deadlock = new \PDOException('deadlock');
		$deadlock->errorInfo = ['40001', 1213, 'Deadlock found'];
		$this->assertTrue($dialect->isRetryable($deadlock));
		$this->assertFalse($dialect->isRetryable(new \RuntimeException('x')));

		$pdo = CollectedDataDb::connection();
		$attempts = 0;
		$result = CollectedDataDb::transact($pdo, function() use (&$attempts, $deadlock) {
			if(++$attempts < 3)
				throw $deadlock;
			return 'done';
		});
		$this->assertSame(['done', 3], [$result, $attempts]);
	}
}
