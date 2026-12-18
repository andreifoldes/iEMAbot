<?php
declare(strict_types=1);

namespace backend\sqlite;

use PDO;

/**
 * The same tables as SqliteSchema, for MySQL. Differences that matter:
 *  - utf8mb4_0900_bin everywhere (binary, NO PAD: utf8mb4_bin would equate "abc" and "abc "): SQLite compares text byte for byte (user ids are case sensitive, 'a' and 'A' are different participants,
 *    and a unique key must not merge them); MySQL's default collation would.
 *  - A unique key cannot cover long text (3072 bytes per index), so keys over free text use a generated SHA-256 column. Inserts do not
 *    mention it; the database fills it in.
 *  - Ids are BIGINT AUTO_INCREMENT, every integer that holds a time in milliseconds is BIGINT.
 * Bump CollectedDataDb::SCHEMA_VERSION with SqliteSchema when a table changes.
 */
class MysqlSchema {
	const OPTIONS = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin ROW_FORMAT=DYNAMIC';
	const SEP = 'CHAR(31)'; // unit separator between the parts of a hashed key, so ('ab','c') and ('a','bc') differ

	/** @return string[] */
	public static function tables(): array {
		$o = self::OPTIONS;
		$s = self::SEP;
		return [
			"CREATE TABLE IF NOT EXISTS responses (
				id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
				row_hash CHAR(40) NOT NULL,
				kind VARCHAR(32) NOT NULL,
				study_id BIGINT NOT NULL,
				questionnaire_id BIGINT NULL,
				user_id VARCHAR(255) NULL,
				entry_id VARCHAR(255) NULL,
				response_time BIGINT NULL,
				received_at BIGINT NOT NULL,
				data LONGTEXT NOT NULL,
				UNIQUE KEY responses_row_hash (row_hash),
				KEY responses_study (study_id, kind, questionnaire_id),
				KEY responses_user (study_id, user_id)
			) $o",

			"CREATE TABLE IF NOT EXISTS web_access (
				id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
				study_id BIGINT NOT NULL,
				accessed_at BIGINT NOT NULL,
				page TEXT NOT NULL,
				referer TEXT NOT NULL,
				user_agent TEXT NOT NULL,
				row_key CHAR(64) AS (SHA2(CONCAT_WS($s, accessed_at, page, referer, user_agent), 256)) STORED,
				UNIQUE KEY web_access_row (study_id, row_key)
			) $o",

			"CREATE TABLE IF NOT EXISTS media (
				id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
				study_id BIGINT NOT NULL,
				user_id VARCHAR(255) NOT NULL,
				identifier BIGINT NOT NULL,
				media_type VARCHAR(64) NOT NULL,
				filename VARCHAR(255) NOT NULL,
				size_bytes BIGINT NOT NULL,
				sha256 CHAR(64) NOT NULL,
				uploaded_at BIGINT NOT NULL,
				content LONGBLOB NULL,
				UNIQUE KEY media_file (study_id, media_type, filename)
			) $o",

			"CREATE TABLE IF NOT EXISTS push_events (
				id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
				study_id BIGINT NOT NULL,
				user_id VARCHAR(255) NOT NULL,
				event VARCHAR(64) NOT NULL,
				event_time BIGINT NOT NULL,
				seq BIGINT NOT NULL DEFAULT 0,
				UNIQUE KEY push_events_row (study_id, user_id, event, event_time, seq)
			) $o",

			"CREATE TABLE IF NOT EXISTS client_info (
				study_id BIGINT NOT NULL,
				user_id VARCHAR(255) NOT NULL,
				installed BIGINT NOT NULL,
				device TEXT NOT NULL,
				updated_at BIGINT NOT NULL,
				PRIMARY KEY (study_id, user_id)
			) $o",

			"CREATE TABLE IF NOT EXISTS wearable_measurements (
				id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
				study_id BIGINT NOT NULL,
				user_id VARCHAR(255) NOT NULL,
				provider VARCHAR(64) NOT NULL,
				measurement_time VARCHAR(64) NOT NULL,
				data_type VARCHAR(128) NOT NULL,
				value LONGTEXT NOT NULL,
				fetched_at BIGINT NOT NULL,
				row_key CHAR(64) AS (SHA2(CONCAT_WS($s, user_id, provider, measurement_time, data_type, value), 256)) STORED,
				UNIQUE KEY wearable_measurements_row (study_id, row_key),
				KEY wearable_measurements_user (study_id, user_id, provider)
			) $o",

			"CREATE TABLE IF NOT EXISTS wearable_events (
				id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
				study_id BIGINT NOT NULL,
				user_id VARCHAR(255) NOT NULL,
				provider VARCHAR(64) NOT NULL,
				event VARCHAR(128) NOT NULL,
				detail TEXT NOT NULL,
				received_at BIGINT NOT NULL,
				interval_start VARCHAR(64) NOT NULL,
				interval_end VARCHAR(64) NOT NULL,
				local_start VARCHAR(64) NOT NULL,
				local_end VARCHAR(64) NOT NULL,
				row_key CHAR(64) AS (SHA2(CONCAT_WS($s, user_id, provider, event, detail, received_at, interval_start, interval_end, local_start, local_end), 256)) STORED,
				UNIQUE KEY wearable_events_row (study_id, row_key),
				KEY wearable_events_user (study_id, user_id, provider)
			) $o",

			"CREATE TABLE IF NOT EXISTS researcher_messages (
				id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
				study_id BIGINT NOT NULL,
				user_id VARCHAR(255) NOT NULL,
				sender VARCHAR(255) NOT NULL,
				content LONGTEXT NOT NULL,
				sent_at BIGINT NOT NULL,
				state VARCHAR(16) NOT NULL,
				delivered BIGINT NOT NULL,
				read_at BIGINT NOT NULL,
				UNIQUE KEY researcher_messages_row (study_id, user_id, sent_at)
			) $o",

			"CREATE TABLE IF NOT EXISTS participant_messages (
				id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
				study_id BIGINT NOT NULL,
				user_id VARCHAR(255) NOT NULL,
				sender VARCHAR(255) NOT NULL,
				content LONGTEXT NOT NULL,
				sent_at BIGINT NOT NULL,
				UNIQUE KEY participant_messages_row (study_id, user_id, sent_at)
			) $o",

			"CREATE TABLE IF NOT EXISTS sensor_data (
				id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
				study_id BIGINT NOT NULL,
				user_id VARCHAR(255) NOT NULL,
				stream VARCHAR(64) NOT NULL,
				sample_time BIGINT NOT NULL,
				local_date VARCHAR(16) NOT NULL,
				label TEXT NOT NULL,
				data LONGTEXT NOT NULL,
				received_at BIGINT NOT NULL,
				row_key CHAR(64) AS (SHA2(CONCAT_WS($s, user_id, stream, sample_time, local_date, label), 256)) STORED,
				UNIQUE KEY sensor_data_row (study_id, row_key),
				KEY sensor_data_user (study_id, user_id, stream, sample_time)
			) $o",

			"CREATE TABLE IF NOT EXISTS sensor_chunks (
				id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
				study_id BIGINT NOT NULL,
				user_id VARCHAR(255) NOT NULL,
				stream VARCHAR(64) NOT NULL,
				start_time BIGINT NOT NULL,
				end_time BIGINT NOT NULL,
				sample_count BIGINT NOT NULL,
				encoding VARCHAR(32) NOT NULL,
				data LONGBLOB NOT NULL,
				received_at BIGINT NOT NULL,
				KEY sensor_chunks_user (study_id, user_id, stream, start_time)
			) $o",

			"CREATE TABLE IF NOT EXISTS sensor_batches (
				study_id BIGINT NOT NULL,
				user_id VARCHAR(255) NOT NULL,
				stream VARCHAR(64) NOT NULL,
				batch_id VARCHAR(255) NOT NULL,
				row_count BIGINT NOT NULL,
				received_at BIGINT NOT NULL,
				source VARCHAR(32) NOT NULL DEFAULT '',
				app_version VARCHAR(32) NOT NULL DEFAULT '',
				spec_version BIGINT NOT NULL DEFAULT 0,
				window_mode VARCHAR(16) NOT NULL DEFAULT '',
				device_model VARCHAR(64) NOT NULL DEFAULT '',
				os_version VARCHAR(32) NOT NULL DEFAULT '',
				PRIMARY KEY (study_id, user_id, stream, batch_id),
				KEY sensor_batches_stream (study_id, stream)
			) $o",

			"CREATE TABLE IF NOT EXISTS sensor_consent (
				id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
				study_id BIGINT NOT NULL,
				user_id VARCHAR(255) NOT NULL,
				unit VARCHAR(32) NOT NULL,
				state VARCHAR(8) NOT NULL,
				reason VARCHAR(16) NOT NULL,
				changed_at BIGINT NOT NULL,
				app_version VARCHAR(32) NOT NULL,
				received_at BIGINT NOT NULL,
				UNIQUE KEY sensor_consent_event (study_id, user_id, unit, changed_at, state)
			) $o",

			"CREATE TABLE IF NOT EXISTS sensor_device_state (
				study_id BIGINT NOT NULL,
				user_id VARCHAR(255) NOT NULL,
				unit VARCHAR(32) NOT NULL,
				tier VARCHAR(32) NOT NULL,
				permission VARCHAR(32) NOT NULL,
				battery_opt VARCHAR(32) NOT NULL,
				last_sample_at BIGINT NOT NULL,
				updated_at BIGINT NOT NULL,
				device_model VARCHAR(64) NOT NULL DEFAULT '',
				os_version VARCHAR(32) NOT NULL DEFAULT '',
				PRIMARY KEY (study_id, user_id, unit)
			) $o",

			"CREATE TABLE IF NOT EXISTS sensor_windows (
				id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
				study_id BIGINT NOT NULL,
				user_id VARCHAR(255) NOT NULL,
				unit VARCHAR(32) NOT NULL,
				mode VARCHAR(16) NOT NULL,
				start_time BIGINT NOT NULL,
				end_time BIGINT NOT NULL,
				questionnaire_id BIGINT NOT NULL DEFAULT 0,
				prompt_time BIGINT NOT NULL DEFAULT 0,
				entry_id VARCHAR(255) NOT NULL DEFAULT '',
				status VARCHAR(16) NOT NULL,
				received_at BIGINT NOT NULL,
				UNIQUE KEY sensor_windows_start (study_id, user_id, unit, mode, start_time)
			) $o",

			"CREATE TABLE IF NOT EXISTS schema_meta (meta_key VARCHAR(64) NOT NULL PRIMARY KEY, value VARCHAR(255) NOT NULL) $o",
		];
	}

	/** Cheap on the hot path: a read-only version check; DDL only when the version is behind. */
	public static function apply(PDO $pdo, int $version): void {
		$current = 0;
		try {
			$stored = $pdo->query("SELECT value FROM schema_meta WHERE meta_key = 'schema_version'")->fetchColumn();
			if($stored !== false)
				$current = (int) $stored;
		}
		catch(\Throwable $e) { /* no schema yet */ }
		if($current >= $version)
			return;

		// Two requests can get here at once on a new database; CREATE TABLE IF NOT EXISTS is safe to repeat.
		foreach(self::tables() as $sql)
			$pdo->exec($sql);

		// v6: sensor_batches gained source, app_version, spec_version and window_mode (the new tables above have them).
		// MySQL has no ADD COLUMN IF NOT EXISTS, so look first; a second request adding one at the same moment gets
		// error 1060, which is fine.
		$added = ['source' => "VARCHAR(32) NOT NULL DEFAULT ''", 'app_version' => "VARCHAR(32) NOT NULL DEFAULT ''",
			'spec_version' => 'BIGINT NOT NULL DEFAULT 0', 'window_mode' => "VARCHAR(16) NOT NULL DEFAULT ''"];
		foreach($added as $column => $ddl) {
			if($pdo->query("SHOW COLUMNS FROM sensor_batches LIKE '$column'")->fetch() !== false)
				continue;
			try {
				$pdo->exec("ALTER TABLE sensor_batches ADD COLUMN $column $ddl");
			}
			catch(\PDOException $e) {
				if(($e->errorInfo[1] ?? 0) !== 1060)
					throw $e;
			}
		}

		// v7: sensor_batches and sensor_device_state gained device_model and os_version (the phone that sent the data).
		foreach(['sensor_batches', 'sensor_device_state'] as $table)
			self::addMissingColumns($pdo, $table, ['device_model' => "VARCHAR(64) NOT NULL DEFAULT ''", 'os_version' => "VARCHAR(32) NOT NULL DEFAULT ''"]);

		$pdo->prepare('INSERT INTO schema_meta (meta_key, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)')
			->execute(['schema_version', (string) $version]);
	}

	/** Adds the columns a table does not have yet; a request that adds one at the same moment gets error 1060, which is fine. */
	private static function addMissingColumns(PDO $pdo, string $table, array $columns): void {
		foreach($columns as $column => $ddl) {
			if($pdo->query("SHOW COLUMNS FROM $table LIKE '$column'")->fetch() !== false)
				continue;
			try {
				$pdo->exec("ALTER TABLE $table ADD COLUMN $column $ddl");
			}
			catch(\PDOException $e) {
				if(($e->errorInfo[1] ?? 0) !== 1060)
					throw $e;
			}
		}
	}
}
