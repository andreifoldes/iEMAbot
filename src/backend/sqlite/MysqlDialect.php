<?php
declare(strict_types=1);

namespace backend\sqlite;

use backend\Configs;
use PDO;
use RuntimeException;

/**
 * Optional engine: a MySQL 8.4 server (Azure Database for MySQL). Selected with `db_driver` = 'mysql'; see docs "MySQL backend".
 *
 * Connection settings are config keys (mysql_host, mysql_port, mysql_database, mysql_user, mysql_ssl, mysql_ssl_ca). The password is
 * never a tracked file: it comes from the ESMIRA_MYSQL_PASSWORD environment variable, from the file named by ESMIRA_MYSQL_PASSWORD_FILE,
 * or (last resort) from the `mysql_password` key of the server's untracked configs.php.
 */
class MysqlDialect extends SqlDialect {
	const SSL_REQUIRED = 'required'; // encrypted, certificate and host name are not checked (a private endpoint reached by IP)
	const SSL_VERIFY = 'verify';     // encrypted and the certificate is checked against mysql_ssl_ca
	const SSL_OFF = 'off';

	public function name(): string {
		return 'mysql';
	}

	public function exists(): bool {
		return true;
	}

	public function connect(int $schemaVersion): PDO {
		$pdo = $this->open();
		MysqlSchema::apply($pdo, $schemaVersion);
		return $pdo;
	}

	/** A connection with the session settings and nothing else: no table is created or changed (used by cli/mysql_check.php). */
	public function open(): PDO {
		$host = (string) Configs::get('mysql_host');
		$database = (string) Configs::get('mysql_database');
		if($host === '' || $database === '')
			throw new RuntimeException('db_driver is mysql but mysql_host or mysql_database is not set');
		$port = (int) (Configs::get('mysql_port') ?: 3306);

		$pdo = new PDO(
			"mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4",
			(string) Configs::get('mysql_user'),
			self::password(),
			self::options()
		);
		// Strict mode: a value that does not fit is an error, never a silently changed value. UTC so no date function depends on the server zone.
		$pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION,ONLY_FULL_GROUP_BY', time_zone = '+00:00'");
		return $pdo;
	}

	/** The command line options that point a tool at another server without touching the configuration (the password never is one). */
	const CLI_OPTIONS = ['mysql-host:', 'mysql-port:', 'mysql-database:', 'mysql-user:', 'mysql-ssl:'];

	/** @param array<string, mixed> $options the result of getopt() with CLI_OPTIONS */
	public static function applyCliOptions(array $options): void {
		$override = [];
		foreach(['host', 'port', 'database', 'user', 'ssl'] as $key)
			if(isset($options["mysql-$key"]) && is_string($options["mysql-$key"]) && $options["mysql-$key"] !== '')
				$override["mysql_$key"] = $key === 'port' ? (int) $options["mysql-$key"] : $options["mysql-$key"];
		if($override)
			Configs::resetConfig(array_merge(Configs::getAll(), $override));
	}

	/** Where the password comes from, for a diagnostic. Never the password itself. */
	public static function passwordSource(): string {
		if(is_string(getenv('ESMIRA_MYSQL_PASSWORD')) && getenv('ESMIRA_MYSQL_PASSWORD') !== '')
			return 'the ESMIRA_MYSQL_PASSWORD environment variable';
		if(is_string(getenv('ESMIRA_MYSQL_PASSWORD_FILE')) && getenv('ESMIRA_MYSQL_PASSWORD_FILE') !== '')
			return 'the file named by ESMIRA_MYSQL_PASSWORD_FILE';
		return (string) Configs::get('mysql_password') !== '' ? 'mysql_password in the configuration' : 'none (no password is set)';
	}

	/** @return array<int, mixed> */
	private static function options(): array {
		$options = [
			PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
			PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
			PDO::ATTR_EMULATE_PREPARES => false, // real prepared statements: values keep their type and never pass through string escaping
			PDO::ATTR_TIMEOUT => 5,              // an unreachable database must not hold every participant request
		];
		$mode = (string) (Configs::get('mysql_ssl') ?: self::SSL_REQUIRED);
		if($mode === self::SSL_OFF)
			return $options;

		$ca = (string) Configs::get('mysql_ssl_ca');
		if($mode === self::SSL_VERIFY && $ca === '')
			throw new RuntimeException('mysql_ssl is verify but mysql_ssl_ca is not set');
		if($ca !== '')
			$options[self::constant('ATTR_SSL_CA')] = $ca;
		else
			$options[self::constant('ATTR_SSL_CIPHER')] = 'DEFAULT'; // any ssl option makes the driver use TLS; without a CA that is the only one we need
		$options[self::constant('ATTR_SSL_VERIFY_SERVER_CERT')] = $mode === self::SSL_VERIFY;
		return $options;
	}

	/** PHP 8.4 moved the driver constants to Pdo\Mysql and 8.5 deprecates the PDO::MYSQL_ATTR_* names. */
	private static function constant(string $name): int {
		$new = 'Pdo\\Mysql::' . $name;
		if(defined($new))
			return constant($new);
		$old = 'PDO::MYSQL_' . $name;
		if(defined($old))
			return constant($old);
		throw new RuntimeException('The pdo_mysql extension is not installed');
	}

	private static function password(): string {
		$env = getenv('ESMIRA_MYSQL_PASSWORD');
		if(is_string($env) && $env !== '')
			return $env;
		$file = getenv('ESMIRA_MYSQL_PASSWORD_FILE');
		if(is_string($file) && $file !== '') {
			$content = @file_get_contents($file);
			if($content === false)
				throw new RuntimeException('ESMIRA_MYSQL_PASSWORD_FILE cannot be read');
			return rtrim($content, "\r\n");
		}
		return (string) Configs::get('mysql_password');
	}

	public function insertIgnore(string $sql): string {
		if(!preg_match('/^\s*INSERT OR IGNORE INTO/i', $sql))
			return $sql;
		// Table and first column, bare or quoted (`name`, "name"); the quotes are kept so the no-op update below names the same columns.
		if(!preg_match('/^\s*INSERT OR IGNORE INTO\s+([`"]?\w+[`"]?)\s*\(\s*([`"]?\w+[`"]?)/i', $sql, $m))
			throw new \InvalidArgumentException('Cannot rewrite INSERT OR IGNORE for MySQL: ' . substr($sql, 0, 80));
		$sql = preg_replace('/^(\s*)INSERT OR IGNORE INTO/i', '$1INSERT INTO', $sql);
		// A no-op update: the duplicate is skipped, any other error (value too long, NULL in a NOT NULL column) still fails.
		return $sql . " ON DUPLICATE KEY UPDATE {$m[1]}.{$m[2]} = {$m[1]}.{$m[2]}";
	}

	public function intType(): string {
		return 'SIGNED';
	}

	public function clientInfoUpsert(): string {
		// Assignments run left to right and see the values already assigned, so updated_at (which the condition reads) goes last.
		return 'INSERT INTO client_info (study_id, user_id, installed, device, updated_at)
			 VALUES (?, ?, ?, ?, ?) AS new
			 ON DUPLICATE KEY UPDATE
			   installed = IF(new.updated_at >= client_info.updated_at, new.installed, client_info.installed),
			   device = IF(new.updated_at >= client_info.updated_at, new.device, client_info.device),
			   updated_at = IF(new.updated_at >= client_info.updated_at, new.updated_at, client_info.updated_at)';
	}

	public function researcherMessageUpsert(): string {
		return 'INSERT INTO researcher_messages (study_id, user_id, sender, content, sent_at, state, delivered, read_at)
			 VALUES (?, ?, ?, ?, ?, ?, ?, ?) AS new
			 ON DUPLICATE KEY UPDATE state = new.state, delivered = new.delivered, read_at = new.read_at';
	}

	public function pushEventInsert(): string {
		return 'INSERT INTO push_events (study_id, user_id, event, event_time, seq)
			 SELECT ?, ?, ?, ?, COALESCE(MAX(seq) + 1, 0) FROM push_events
			 WHERE study_id = ? AND user_id = ? AND event = ? AND event_time = ?
			 ON DUPLICATE KEY UPDATE push_events.study_id = push_events.study_id';
	}

	public function participantTables(PDO $pdo): array {
		$stmt = $pdo->query(
			"SELECT table_name FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name IN ('study_id', 'user_id')
			 GROUP BY table_name HAVING COUNT(DISTINCT column_name) = 2 ORDER BY table_name"
		);
		return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
	}

	public function jsonField(string $column, string $path): string {
		return "NULLIF(JSON_UNQUOTE(JSON_EXTRACT($column, '$path')), 'null')";
	}

	public function distinctResponseKeys(string $where): string {
		return "SELECT DISTINCT j.k AS k FROM responses r, JSON_TABLE(JSON_KEYS(r.data), '$[*]' COLUMNS (k VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin PATH '$')) j
			WHERE r.study_id = :study AND $where ORDER BY j.k";
	}

	public function insertableColumns(PDO $pdo, string $table): array {
		$stmt = $pdo->prepare(
			"SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND extra NOT LIKE '%GENERATED%' ORDER BY ordinal_position"
		);
		$stmt->execute([$table]);
		return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
	}

	public function nullSafeEquals(): string {
		return '<=>';
	}

	public function quoteIdentifier(string $name): string {
		return '`' . str_replace('`', '``', $name) . '`';
	}

	public function maxStatementBytes(PDO $pdo): ?int {
		return (int) $pdo->query('SELECT @@max_allowed_packet')->fetchColumn();
	}

	public function isRetryable(\Throwable $e): bool {
		// 1213 deadlock, 1205 lock wait timeout (SQLSTATE 40001 / HY000)
		$code = $e instanceof \PDOException ? ($e->errorInfo[1] ?? 0) : 0;
		return in_array((int) $code, [1213, 1205], true);
	}
}
