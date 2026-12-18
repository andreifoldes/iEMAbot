<?php

namespace backend\sqlite;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../autoload.php';

/** The SQLite statements are rewritten for MySQL as text; no server is needed to prove the shape. */
class MysqlInsertIgnoreRewriteTest extends TestCase {
	function test_a_bare_and_a_quoted_table_are_rewritten_into_a_no_op_upsert_not_insert_ignore() {
		$dialect = new MysqlDialect();
		$this->assertSame(
			'INSERT INTO web_access (study_id, page) VALUES (?, ?) ON DUPLICATE KEY UPDATE web_access.study_id = web_access.study_id',
			$dialect->insertIgnore('INSERT OR IGNORE INTO web_access (study_id, page) VALUES (?, ?)')
		);
		$this->assertSame(
			'INSERT INTO `responses` (`id`, `data`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `responses`.`id` = `responses`.`id`',
			$dialect->insertIgnore('INSERT OR IGNORE INTO `responses` (`id`, `data`) VALUES (?, ?)')
		);
		$this->assertStringNotContainsString('INSERT IGNORE', $dialect->insertIgnore('INSERT OR IGNORE INTO t (a) VALUES (?)'));
	}

	function test_other_statements_pass_through_and_an_unrecognised_ignore_insert_is_an_error_not_sqlite_sql_sent_to_mysql() {
		$dialect = new MysqlDialect();
		$this->assertSame('SELECT 1', $dialect->insertIgnore('SELECT 1'));
		$this->assertSame('INSERT INTO t (a) VALUES (?)', $dialect->insertIgnore('INSERT INTO t (a) VALUES (?)'));
		$this->expectException(\InvalidArgumentException::class);
		$dialect->insertIgnore('INSERT OR IGNORE INTO t SELECT * FROM u');
	}
}
