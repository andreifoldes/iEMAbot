<?php
// Checks a MySQL server before the collected data goes there: version, encryption, collation, packet size, speed, and whether the
// account can do what the app does (in a scratch table that is dropped again). Creates none of the app's own tables and never
// prints the password.
//   docker exec -i -e ESMIRA_MYSQL_PASSWORD_FILE=php://stdin -u www-data <container> php /var/www/html/cli/mysql_check.php \
//     [--mysql-host=H] [--mysql-port=3306] [--mysql-database=D] [--mysql-user=U] [--mysql-ssl=required|verify|off] < password-file
// Without the --mysql-* options the mysql_* settings of the configuration are used.
// Exit code 0 = no check failed (warnings are limits to know about), 2 = something failed, 1 = could not connect. CLI-only.

if(php_sapi_name() !== 'cli') {
	http_response_code(403);
	exit('This script is CLI-only.');
}

require_once dirname(__FILE__, 2) . '/backend/autoload.php';

use backend\Configs;
use backend\sqlite\MysqlDialect;
use backend\sqlite\MysqlPreflight;

MysqlDialect::applyCliOptions(getopt('', MysqlDialect::CLI_OPTIONS));

printf("Server: %s:%s  database: %s  user: %s  ssl: %s\nPassword from: %s\n\n",
	Configs::get('mysql_host') ?: '(not set)', Configs::get('mysql_port') ?: 3306, Configs::get('mysql_database') ?: '(not set)',
	Configs::get('mysql_user') ?: '(not set)', Configs::get('mysql_ssl') ?: 'required', MysqlDialect::passwordSource());

try {
	$pdo = (new MysqlDialect())->open();
}
catch(Throwable $e) {
	// The message names the server's answer (access denied, unreachable, TLS refused), never the password.
	fwrite(STDERR, 'CANNOT CONNECT: ' . preg_replace('/\s+/', ' ', $e->getMessage()) . "\n");
	exit(1);
}

$report = MysqlPreflight::run($pdo);
foreach($report['checks'] as $check)
	printf("[%s] %-34s %s\n", strtoupper($check['status']), $check['name'], $check['detail']);
echo $report['ok'] ? "\nREADY: the app can use this database.\n" : "\nNOT READY: fix the FAIL lines first.\n";
exit($report['ok'] ? 0 : 2);
