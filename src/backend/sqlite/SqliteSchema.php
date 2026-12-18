<?php
declare(strict_types=1);

namespace backend\sqlite;

use PDO;

/**
 * Schema of the collected-data database. Idempotent: safe to run on every connection.
 * Bump CollectedDataDb::SCHEMA_VERSION and add a migration step when changing a table.
 */
class SqliteSchema {
	const TABLES = [
		// One row per questionnaire submission or event. `data` is a JSON object keyed by the
		// column names of the study's CSV, so study changes never require a schema change.
		'CREATE TABLE IF NOT EXISTS responses (
			id INTEGER PRIMARY KEY,
			row_hash TEXT NOT NULL UNIQUE,
			kind TEXT NOT NULL,
			study_id INTEGER NOT NULL,
			questionnaire_id INTEGER,
			user_id TEXT,
			entry_id TEXT,
			response_time INTEGER,
			received_at INTEGER NOT NULL,
			data TEXT NOT NULL
		)',
		'CREATE INDEX IF NOT EXISTS responses_study ON responses (study_id, kind, questionnaire_id)',
		'CREATE INDEX IF NOT EXISTS responses_user ON responses (study_id, user_id)',

		'CREATE TABLE IF NOT EXISTS web_access (
			id INTEGER PRIMARY KEY,
			study_id INTEGER NOT NULL,
			accessed_at INTEGER NOT NULL,
			page TEXT NOT NULL,
			referer TEXT NOT NULL,
			user_agent TEXT NOT NULL,
			UNIQUE (study_id, accessed_at, page, referer, user_agent)
		)',

		// Uploaded files. `content` is NULL when sqlite_store_media_content is off. `identifier` is the
		// upload identifier for live writes and the entry id parsed from the filename for backfilled files.
		'CREATE TABLE IF NOT EXISTS media (
			id INTEGER PRIMARY KEY,
			study_id INTEGER NOT NULL,
			user_id TEXT NOT NULL,
			identifier INTEGER NOT NULL,
			media_type TEXT NOT NULL,
			filename TEXT NOT NULL,
			size_bytes INTEGER NOT NULL,
			sha256 TEXT NOT NULL,
			uploaded_at INTEGER NOT NULL,
			content BLOB,
			UNIQUE (study_id, media_type, filename)
		)',

		// A participant with several push subscriptions legitimately gets several identical events in
		// the same millisecond, so `seq` numbers the occurrences instead of collapsing them.
		'CREATE TABLE IF NOT EXISTS push_events (
			id INTEGER PRIMARY KEY,
			study_id INTEGER NOT NULL,
			user_id TEXT NOT NULL,
			event TEXT NOT NULL,
			event_time INTEGER NOT NULL,
			seq INTEGER NOT NULL DEFAULT 0,
			UNIQUE (study_id, user_id, event, event_time, seq)
		)',

		'CREATE TABLE IF NOT EXISTS client_info (
			study_id INTEGER NOT NULL,
			user_id TEXT NOT NULL,
			installed INTEGER NOT NULL,
			device TEXT NOT NULL,
			updated_at INTEGER NOT NULL,
			PRIMARY KEY (study_id, user_id)
		)',

		'CREATE TABLE IF NOT EXISTS wearable_measurements (
			id INTEGER PRIMARY KEY,
			study_id INTEGER NOT NULL,
			user_id TEXT NOT NULL,
			provider TEXT NOT NULL,
			measurement_time TEXT NOT NULL,
			data_type TEXT NOT NULL,
			value TEXT NOT NULL,
			fetched_at INTEGER NOT NULL,
			UNIQUE (study_id, user_id, provider, measurement_time, data_type, value)
		)',

		// Provider notifications of a linked wearable (see WearablesEventArchive): one row per notification, with the
		// period it covers. Interval and local-time columns hold exactly what the CSV holds ('' when the provider omits it),
		// so a row is identical in both stores and the UNIQUE key can recognise a re-import.
		'CREATE TABLE IF NOT EXISTS wearable_events (
			id INTEGER PRIMARY KEY,
			study_id INTEGER NOT NULL,
			user_id TEXT NOT NULL,
			provider TEXT NOT NULL,
			event TEXT NOT NULL,
			detail TEXT NOT NULL,
			received_at INTEGER NOT NULL,
			interval_start TEXT NOT NULL,
			interval_end TEXT NOT NULL,
			local_start TEXT NOT NULL,
			local_end TEXT NOT NULL,
			UNIQUE (study_id, user_id, provider, event, detail, received_at, interval_start, interval_end, local_start, local_end)
		)',

		// Messages from the researchers to a participant, with where they are in their life: `pending` (waiting for the app to
		// fetch them; `delivered` counts the fetches) or `archived` (the app has them; `read_at` is when). The files are the
		// truth for the state, so a write replaces it. Participant messages are in participant_messages.
		'CREATE TABLE IF NOT EXISTS researcher_messages (
			id INTEGER PRIMARY KEY,
			study_id INTEGER NOT NULL,
			user_id TEXT NOT NULL,
			sender TEXT NOT NULL,
			content TEXT NOT NULL,
			sent_at INTEGER NOT NULL,
			state TEXT NOT NULL,
			delivered INTEGER NOT NULL,
			read_at INTEGER NOT NULL,
			UNIQUE (study_id, user_id, sent_at)
		)',

		// Messages sent by participants to the researchers (replies from researchers are in researcher_messages).
		'CREATE TABLE IF NOT EXISTS participant_messages (
			id INTEGER PRIMARY KEY,
			study_id INTEGER NOT NULL,
			user_id TEXT NOT NULL,
			sender TEXT NOT NULL,
			content TEXT NOT NULL,
			sent_at INTEGER NOT NULL,
			UNIQUE (study_id, user_id, sent_at)
		)',

		// Phone sensing from the Android app (see PhoneSensingStore), kept only here: one row per prompt record, transition, event
		// or daily summary. `sample_time` is epoch ms (0 for daily rows), `local_date` the phone's local day
		// (daily rows only) and `label` what tells rows with the same time apart (activity, package, event).
		// `data` is a JSON object keyed by the stream's CSV columns.
		'CREATE TABLE IF NOT EXISTS sensor_data (
			id INTEGER PRIMARY KEY,
			study_id INTEGER NOT NULL,
			user_id TEXT NOT NULL,
			stream TEXT NOT NULL,
			sample_time INTEGER NOT NULL,
			local_date TEXT NOT NULL,
			label TEXT NOT NULL,
			data TEXT NOT NULL,
			received_at INTEGER NOT NULL,
			UNIQUE (study_id, user_id, stream, sample_time, local_date, label)
		)',

		// Raw accelerometer from phone sensing: one compressed chunk of samples per upload batch (see
		// AccelerometerCodec, encoding `d1`), about 4 bytes per sample instead of a row each.
		'CREATE TABLE IF NOT EXISTS sensor_chunks (
			id INTEGER PRIMARY KEY,
			study_id INTEGER NOT NULL,
			user_id TEXT NOT NULL,
			stream TEXT NOT NULL,
			start_time INTEGER NOT NULL,
			end_time INTEGER NOT NULL,
			sample_count INTEGER NOT NULL,
			encoding TEXT NOT NULL,
			data BLOB NOT NULL,
			received_at INTEGER NOT NULL
		)',
		'CREATE INDEX IF NOT EXISTS sensor_chunks_user ON sensor_chunks (study_id, user_id, stream, start_time)',

		// One row per upload batch of phone sensing data: recognises a batch the app sends again, and gives the
		// admin panel its per-stream overview without scanning sensor_data.
		// `source` is the provider tier that produced the batch (e.g. `gms`, `platform`, `raw`), `app_version` the app that
		// sent it, `spec_version` the version of the stream's row format and `window_mode` the recording window the study asked for
		// when the data was taken (continuous | availability | response; v6, empty / 0 for batches of older apps). `device_model`
		// (manufacturer and model, e.g. "samsung SM-A528B") and `os_version` (e.g. "Android 14 (API 34)") name the phone that
		// sent the batch (v7; empty for older apps), so a participant who changes phone mid-study stays traceable.
		'CREATE TABLE IF NOT EXISTS sensor_batches (
			study_id INTEGER NOT NULL,
			user_id TEXT NOT NULL,
			stream TEXT NOT NULL,
			batch_id TEXT NOT NULL,
			row_count INTEGER NOT NULL,
			received_at INTEGER NOT NULL,
			source TEXT NOT NULL DEFAULT \'\',
			app_version TEXT NOT NULL DEFAULT \'\',
			spec_version INTEGER NOT NULL DEFAULT 0,
			window_mode TEXT NOT NULL DEFAULT \'\',
			device_model TEXT NOT NULL DEFAULT \'\',
			os_version TEXT NOT NULL DEFAULT \'\',
			PRIMARY KEY (study_id, user_id, stream, batch_id)
		)',
		'CREATE INDEX IF NOT EXISTS sensor_batches_stream ON sensor_batches (study_id, stream)',

		// Append-only record of what a participant agreed to (v6): one row per switch of a consent unit (see
		// PhoneSensingConsent). The latest row (by changed_at, then id) is the current choice; rows are never updated, so the
		// history of consent is kept. `reason`: participant | study | withdraw.
		'CREATE TABLE IF NOT EXISTS sensor_consent (
			id INTEGER PRIMARY KEY,
			study_id INTEGER NOT NULL,
			user_id TEXT NOT NULL,
			unit TEXT NOT NULL,
			state TEXT NOT NULL,
			reason TEXT NOT NULL,
			changed_at INTEGER NOT NULL,
			app_version TEXT NOT NULL,
			received_at INTEGER NOT NULL,
			UNIQUE (study_id, user_id, unit, changed_at, state)
		)',
		'CREATE INDEX IF NOT EXISTS sensor_consent_user ON sensor_consent (study_id, user_id, unit, changed_at)',

		// One row per window in which a sensor was asked to record (v6), reported by the phone once the window is over:
		// `mode` continuous (a calendar day) | availability (signal until its completion window ends) | response (questionnaire
		// open until submitted or closed). Tells "nothing happened" from "was not recording": a window without rows in
		// sensor_data is a quiet window, a missing window is a gap. `questionnaire_id` and `prompt_time` (the scheduled time,
		// 0 for a prompt that was not scheduled) tie a window to its prompt, `entry_id` to the response. `status`: complete |
		// truncated (the phone stopped early: battery, permission, reboot) | abandoned (questionnaire closed unanswered).
		'CREATE TABLE IF NOT EXISTS sensor_windows (
			id INTEGER PRIMARY KEY,
			study_id INTEGER NOT NULL,
			user_id TEXT NOT NULL,
			unit TEXT NOT NULL,
			mode TEXT NOT NULL,
			start_time INTEGER NOT NULL,
			end_time INTEGER NOT NULL,
			questionnaire_id INTEGER NOT NULL DEFAULT 0,
			prompt_time INTEGER NOT NULL DEFAULT 0,
			entry_id TEXT NOT NULL DEFAULT \'\',
			status TEXT NOT NULL,
			received_at INTEGER NOT NULL,
			UNIQUE (study_id, user_id, unit, mode, start_time)
		)',
		'CREATE INDEX IF NOT EXISTS sensor_windows_user ON sensor_windows (study_id, user_id, unit, start_time)',

		// What the phone reports about each sensor (v6): the provider tier in use, the permission state,
		// battery-optimisation state and the last sample. One row per participant and unit, replaced by newer reports; it
		// explains gaps in the data (permission revoked, battery saver) without scanning sensor_data. `device_model` and
		// `os_version` (v7) are the phone that sent the latest report; a report that leaves them out keeps the known values.
		'CREATE TABLE IF NOT EXISTS sensor_device_state (
			study_id INTEGER NOT NULL,
			user_id TEXT NOT NULL,
			unit TEXT NOT NULL,
			tier TEXT NOT NULL,
			permission TEXT NOT NULL,
			battery_opt TEXT NOT NULL,
			last_sample_at INTEGER NOT NULL,
			updated_at INTEGER NOT NULL,
			device_model TEXT NOT NULL DEFAULT \'\',
			os_version TEXT NOT NULL DEFAULT \'\',
			PRIMARY KEY (study_id, user_id, unit)
		)',

		'CREATE TABLE IF NOT EXISTS schema_meta (key TEXT PRIMARY KEY, value TEXT NOT NULL)',
	];

	/** Cheap on the hot path: a read-only version check; the write lock is taken only when migrating. */
	public static function apply(PDO $pdo, int $version): void {
		$current = 0;
		try {
			$stored = $pdo->query("SELECT value FROM schema_meta WHERE key = 'schema_version'")->fetchColumn();
			if($stored !== false)
				$current = (int) $stored;
		}
		catch(\Throwable $e) { /* no schema yet */ }
		if($current >= $version)
			return;

		// v2: push_events gained `seq`. The table is a pure copy of each study's .push_events file, so
		// it is rebuilt from there by cli/sqlite_backfill.php rather than migrated in place.
		if($current === 1)
			$pdo->exec('DROP TABLE IF EXISTS push_events');
		// v3: sensor_data, sensor_chunks and sensor_batches added (created below).
		// v4: wearable_events added (created below).
		// v5: researcher_messages added (created below).
		// v6: see after the CREATE statements (sensor_batches columns, sensor_consent, sensor_device_state, sensor_windows).
		// v7: see after the CREATE statements (device_model and os_version on sensor_batches and sensor_device_state).

		foreach(self::TABLES as $sql)
			$pdo->exec($sql);

		// v6: sensor_batches gained source, app_version, spec_version and window_mode; sensor_consent, sensor_device_state and sensor_windows were added
		// (created above). A database from before v6 has the old sensor_batches, so the columns are added when missing.
		$have = array_column($pdo->query('PRAGMA table_info(sensor_batches)')->fetchAll(PDO::FETCH_ASSOC), 'name');
		foreach(['source' => "TEXT NOT NULL DEFAULT ''", 'app_version' => "TEXT NOT NULL DEFAULT ''", 'spec_version' => 'INTEGER NOT NULL DEFAULT 0', 'window_mode' => "TEXT NOT NULL DEFAULT ''"] as $column => $ddl) {
			if(in_array($column, $have, true))
				continue;
			try {
				$pdo->exec("ALTER TABLE sensor_batches ADD COLUMN $column $ddl");
			}
			catch(\PDOException $e) {
				// A request that got here at the same moment added it first.
				if(stripos($e->getMessage(), 'duplicate column') === false)
					throw $e;
			}
		}

		// v7: sensor_batches and sensor_device_state gained device_model and os_version (the phone that sent the data).
		foreach(['sensor_batches', 'sensor_device_state'] as $table)
			self::addMissingColumns($pdo, $table, ['device_model' => "TEXT NOT NULL DEFAULT ''", 'os_version' => "TEXT NOT NULL DEFAULT ''"]);

		$pdo->prepare('INSERT OR REPLACE INTO schema_meta (key, value) VALUES (?, ?)')
			->execute(['schema_version', (string) $version]);
	}

	/** Adds the columns a table does not have yet; a request that adds one at the same moment is fine. */
	private static function addMissingColumns(PDO $pdo, string $table, array $columns): void {
		$have = array_column($pdo->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC), 'name');
		foreach($columns as $column => $ddl) {
			if(in_array($column, $have, true))
				continue;
			try {
				$pdo->exec("ALTER TABLE $table ADD COLUMN $column $ddl");
			}
			catch(\PDOException $e) {
				if(stripos($e->getMessage(), 'duplicate column') === false)
					throw $e;
			}
		}
	}
}
