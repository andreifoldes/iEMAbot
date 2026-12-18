<?php
// One-time copy of the collected data from the SQLite file into MySQL (Azure Database for MySQL). DRY RUN by default: it reads the
// SQLite file, connects to MySQL with the configured mysql_* settings and the ESMIRA_MYSQL_PASSWORD environment variable, and
// prints what would be copied; nothing is written (connecting creates the empty tables if MySQL has none yet).
//   docker exec -u www-data <container> php /var/www/html/cli/sqlite_to_mysql.php [--apply] [--allow-non-empty] [--source=/path/iemabot.sqlite]
//     [--mysql-host=H --mysql-port=3306 --mysql-database=D --mysql-user=U]   (instead of the mysql_* settings; the password is never an option)
// The SQLite file is only read. Switch the server over afterwards: db_driver = mysql, then run cli/sqlite_reconcile.php.
// Run it with the study uploads paused, or run it again with --allow-non-empty (it adds only what is missing) after the switch.
// Exit code 0 = ok, 2 = refused or a check failed (nothing is left half-trusted: read the problems), 1 = could not run. CLI-only.

if(php_sapi_name() !== 'cli') {
	http_response_code(403);
	exit('This script is CLI-only.');
}

require_once dirname(__FILE__, 2) . '/backend/autoload.php';

use backend\sqlite\CollectedDataDb;
use backend\sqlite\MysqlDialect;
use backend\sqlite\SqliteToMysqlMigration;

$options = getopt('', array_merge(['apply', 'allow-non-empty', 'source::'], MysqlDialect::CLI_OPTIONS));
MysqlDialect::applyCliOptions($options);
$apply = isset($options['apply']);
$source = isset($options['source']) && $options['source'] !== false ? (string) $options['source'] : CollectedDataDb::path();

try {
	$sqlite = SqliteToMysqlMigration::openSource($source);
	$mysql = (new MysqlDialect())->connect(CollectedDataDb::SCHEMA_VERSION);
}
catch(Throwable $e) {
	fwrite(STDERR, 'Cannot start: ' . $e->getMessage() . "\n");
	exit(1);
}

echo ($apply ? 'COPYING' : 'DRY RUN (nothing is written; add --apply to copy)') . "\nSource: SQLite file (read-only)\nTarget: MySQL " . \backend\Configs::get('mysql_database') . "\n\n";
try {
	$report = SqliteToMysqlMigration::run($sqlite, $mysql, $apply, isset($options['allow-non-empty']), $apply ? fn(string $line) => print("  $line\n") : null);
}
catch(Throwable $e) {
	fwrite(STDERR, 'FAILED: ' . $e->getMessage() . "\nA copy that stopped half way is safe to run again with --allow-non-empty.\n");
	exit(1);
}

printf("%-22s %10s %14s %9s %13s\n", 'table', 'sqlite', 'mysql before', 'written', 'mysql after');
foreach($report['tables'] as $table => $t)
	printf("%-22s %10d %14d %9d %13d\n", $table, $t['source'], $t['target_before'], $t['written'], $t['target_after']);
foreach($report['problems'] as $problem)
	echo "\nPROBLEM: $problem\n";
if($report['ok'])
	echo $apply ? "\nCopied and counted: every table matches. Next: set db_driver = mysql, then run cli/sqlite_reconcile.php.\n" : "\nDry run complete: nothing would be refused.\n";
exit($report['ok'] ? 0 : 2);
