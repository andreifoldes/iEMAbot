<?php
declare(strict_types=1);

namespace backend\sqlite;

use PDO;

/**
 * The one place where the collected-data database differs between SQLite (default) and MySQL (Azure Database for MySQL).
 * Everything else talks to the PDO that CollectedDataDb::connection() returns, in SQL that both engines understand; the few
 * statements that cannot be written once come from here. Chosen by the `db_driver` config key (see CollectedDataDb::dialect()).
 */
abstract class SqlDialect {
	/** 'sqlite' or 'mysql'. */
	abstract public function name(): string;

	/** Is there a database to read? SQLite: its file exists. MySQL: always (the server is the database; a failure to reach it throws). */
	abstract public function exists(): bool;

	/**
	 * Open the database and bring the schema up to $schemaVersion.
	 * @throws \PDOException
	 */
	abstract public function connect(int $schemaVersion): PDO;

	/**
	 * Turn a statement written as `INSERT OR IGNORE INTO ...` (SQLite) into this engine's way of skipping a row that violates a
	 * unique key. MySQL does it with ON DUPLICATE KEY UPDATE and not INSERT IGNORE, because INSERT IGNORE would also turn a value
	 * that is too long or NULL into a warning and store something else: the database is the only copy of the answers.
	 */
	abstract public function insertIgnore(string $sql): string;

	/** SQL type name for a cast to a 64-bit integer. */
	abstract public function intType(): string;

	/**
	 * Insert or update a participant's client info, keeping the newest information (positional: study, user, installed, device, updated_at).
	 * An existing row is only touched by an update that is not older. rowCount() > 0 when a row was added or changed.
	 */
	abstract public function clientInfoUpsert(): string;

	/**
	 * Insert a researcher message or bring its state in line (positional: study, user, sender, content, sent_at, state, delivered, read_at).
	 * rowCount() > 0 when a row was added or changed.
	 */
	abstract public function researcherMessageUpsert(): string;

	/**
	 * Insert one push event with the next free sequence number among identical events (positional: study, user, event, time for the new
	 * row, then the same four again for the lookup of the sequence number).
	 */
	abstract public function pushEventInsert(): string;

	/** @return string[] tables that have `study_id` and `user_id` columns, i.e. tables that hold one participant's rows */
	abstract public function participantTables(PDO $pdo): array;

	/**
	 * An expression that reads one field of a JSON object stored in a text column as plain text (NULL when the field is missing or
	 * null). $path is a JSON path such as '$.timezone'.
	 */
	abstract public function jsonField(string $column, string $path): string;

	/**
	 * A SELECT (with a :study placeholder and the questionnaire $where) that returns each key that occurs in the JSON `data` of the
	 * matching `responses` rows once, as the single column `k`, in binary order.
	 */
	abstract public function distinctResponseKeys(string $where): string;

	/** @return string[] the columns of $table that an INSERT may set, in table order (a generated column is left out) */
	abstract public function insertableColumns(PDO $pdo, string $table): array;

	/** The null-safe equality operator: `a IS ?` (SQLite) or `a <=> ?` (MySQL), true when both are NULL. */
	abstract public function nullSafeEquals(): string;

	/** Quote a table or column name. */
	abstract public function quoteIdentifier(string $name): string;

	/** Before deleting a participant's rows: make sure deleted content does not linger in the storage. */
	public function beforeErase(PDO $pdo): void {
	}

	/** After deleting a participant's rows. */
	public function afterErase(PDO $pdo): void {
	}

	/**
	 * The largest value one statement may carry, as far as the server limits it (null: no limit but memory). Media copied into the
	 * database must stay below it, or the insert fails.
	 */
	public function maxStatementBytes(PDO $pdo): ?int {
		return null;
	}

	/** Is this an error where running the whole transaction again is the right answer (deadlock, lock wait timeout)? */
	public function isRetryable(\Throwable $e): bool {
		return false;
	}
}
