<?php

namespace backend\sqlite;

use backend\Configs;
use testConfigs\BaseDataFolderTestSetup;
use testConfigs\TestDb;

require_once __DIR__ . '/../../autoload.php';

/** The check that runs against the real server before the data goes there. */
class MysqlPreflightTest extends BaseDataFolderTestSetup {
	protected function setUp(): void {
		if(!TestDb::isMysql())
			return;
		self::setUpBeforeClass();
		CollectedDataDb::reset();
	}

	protected function tearDown(): void {
		if(TestDb::isMysql())
			self::tearDownAfterClass();
	}

	private function needMysql(): void {
		if(!TestDb::isMysql())
			$this->markTestSkipped('MySQL only');
	}

	/** @return array<string, string> check name => status */
	private function statuses(array $report): array {
		return array_column($report['checks'], 'status', 'name');
	}

	function test_versions_are_judged_by_the_number_and_mariadb_is_refused() {
		$this->assertTrue(MysqlPreflight::versionAtLeast('8.4.5-azure', '8.0.19'));
		$this->assertTrue(MysqlPreflight::versionAtLeast('8.0.19', '8.0.19'));
		$this->assertTrue(MysqlPreflight::versionAtLeast('9.1.0', '8.0.19'));
		$this->assertFalse(MysqlPreflight::versionAtLeast('8.0.18', '8.0.19'));
		$this->assertFalse(MysqlPreflight::versionAtLeast('5.7.44', '8.0.19'));
		$this->assertFalse(MysqlPreflight::versionAtLeast('10.11.6-MariaDB', '8.0.19'));
		$this->assertFalse(MysqlPreflight::versionAtLeast('', '8.0.19'));
	}

	function test_a_healthy_server_passes_every_check_and_leaves_nothing_behind() {
		$this->needMysql();
		$pdo = (new MysqlDialect())->open();
		$before = $pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY 1')->fetchAll(\PDO::FETCH_COLUMN);

		$report = MysqlPreflight::run($pdo);

		$this->assertTrue($report['ok'], json_encode($report['checks']));
		$status = $this->statuses($report);
		foreach(['server version', 'encrypted connection', 'binary collation', 'strict mode', 'create table', 'text round trip', 'exact comparison', 'long text uniqueness', 'value too long is refused', '1 MB file', 'scratch table removed'] as $name)
			$this->assertSame('pass', $status[$name] ?? 'missing', $name);
		$after = $pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY 1')->fetchAll(\PDO::FETCH_COLUMN);
		$this->assertSame($before, $after, 'the check creates and drops only its own scratch table');
	}

	function test_an_account_that_cannot_create_tables_is_reported_as_not_ready() {
		$this->needMysql();
		$root = (new MysqlDialect())->open();
		$database = (string) Configs::get('mysql_database');
		$root->exec("DROP USER IF EXISTS 'pf_readonly'@'%'");
		$root->exec("CREATE USER 'pf_readonly'@'%' IDENTIFIED BY 'readonly-pass'");
		$root->exec("GRANT SELECT ON `$database`.* TO 'pf_readonly'@'%'");
		$original = getenv('ESMIRA_MYSQL_PASSWORD');
		try {
			putenv('ESMIRA_MYSQL_PASSWORD=readonly-pass');
			Configs::resetConfig(array_merge(Configs::getAll(), ['mysql_user' => 'pf_readonly']));
			$report = MysqlPreflight::run((new MysqlDialect())->open());
		}
		finally {
			putenv($original === false ? 'ESMIRA_MYSQL_PASSWORD' : "ESMIRA_MYSQL_PASSWORD=$original");
			$root->exec("DROP USER IF EXISTS 'pf_readonly'@'%'");
		}

		$this->assertFalse($report['ok']);
		$this->assertSame('fail', $this->statuses($report)['create table']);
	}

	function test_command_line_options_replace_the_configured_server_but_never_carry_a_password() {
		$this->needMysql();
		MysqlDialect::applyCliOptions(['mysql-host' => 'db.example.invalid', 'mysql-port' => '3310', 'mysql-database' => 'other', 'mysql-user' => 'someone', 'mysql-ssl' => 'verify']);
		$this->assertSame(['db.example.invalid', 3310, 'other', 'someone', 'verify'], array_map(fn($k) => Configs::get($k), ['mysql_host', 'mysql_port', 'mysql_database', 'mysql_user', 'mysql_ssl']));
		$this->assertNotContains('mysql-password:', MysqlDialect::CLI_OPTIONS);
		$this->assertNotContains('mysql-password', array_map(fn($o) => rtrim($o, ':'), MysqlDialect::CLI_OPTIONS));
	}
}
