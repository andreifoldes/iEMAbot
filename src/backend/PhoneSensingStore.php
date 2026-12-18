<?php
declare(strict_types=1);

namespace backend;

use backend\exceptions\CriticalException;
use backend\sqlite\CollectedDataDb;

/**
 * Phone sensing data sent by the native Android app (see api/phone_sensing.php and
 * android-app/.../sensing/). Kept only in the server's SQLite store (tables sensor_data and
 * sensor_batches, see sqlite/SqliteSchema.php); the researcher's download is CSV generated from there,
 * one file per (participant, stream), each row starting with `userId`.
 *
 * Streams and the study setting each one needs:
 *   prompts        one row when a questionnaire is opened / submitted: ambient light (phoneSensingLight)
 *                  and the activity at that moment (phoneSensingActivity). Written when either is on, or
 *                  when the accelerometer is (so its windows can be matched to the questionnaire).
 *   activity       Activity Recognition transitions (enter / exit still, walking, running, bicycle, vehicle)
 *   accelerometer  raw samples (m/s², including gravity) around each prompt
 *   usage_daily    foreground time and launches per app and local day (phoneSensingUsage daily|both)
 *   screen_daily   screen-on time, screen-on count and unlocks per local day (phoneSensingUsage daily|both)
 *   usage_events   raw app / screen events (phoneSensingUsage events|both)
 *   light          ambient light (lux, median over about a second) at the sensor's own interval while its window is open
 *                  (phoneSensingLight with a continuous or availability window; in a response window the readings are the
 *                  light_lux of `prompts`)
 *   screen         screen on / off and lock / unlock events (phoneSensingScreen), from Android's usage events
 *   steps          steps taken since the previous row (blank for the first one after a reboot) and the phone's raw step
 *                  counter (phoneSensingSteps)
 *   location       a position fix: latitude, longitude, accuracy (m), altitude (m), speed (m/s), bearing (degrees) and the
 *                  provider (fused, gps, network, passive); rounded to about 100 m on the phone when the study says so
 *                  (phoneSensingLocation, phoneSensingLocationCoarse)
 *   wifi           one row per access point seen in a scan: a per-participant hash of its BSSID (never the name), signal in
 *                  dBm, frequency in MHz, 1 when the phone is connected to it (phoneSensingWifi)
 *   calls          one row per call: start, duration in seconds, direction (incoming, outgoing, missed, rejected, blocked,
 *                  voicemail) and a per-participant hash of the number; no names, no content (phoneSensingCalls)
 *   battery        charge level in percent (0-100) with the charging state, the power source (ac, usb, wireless, dock or
 *                  empty) and Android's battery saver (0/1), as a proxy for phone use (phoneSensingBattery)
 * All times are epoch milliseconds, dates are the phone's local YYYY-MM-DD.
 */
class PhoneSensingStore {
	const STREAMS = [
		'prompts'       => ['time', 'event', 'questionnaire_id', 'questionnaire', 'light_lux', 'activity', 'activity_since'],
		'activity'      => ['time', 'activity', 'transition'],
		'accelerometer' => ['time', 'x', 'y', 'z'],
		'usage_daily'   => ['date', 'package', 'foreground_ms', 'launches'],
		'screen_daily'  => ['date', 'screen_on_ms', 'screen_on_count', 'unlocks', 'observed_ms'],
		'usage_events'  => ['time', 'package', 'event'],
		'battery'       => ['time', 'level', 'charging', 'plugged', 'power_save'],
		'light'         => ['time', 'lux'],
		'screen'        => ['time', 'event'],
		'steps'         => ['time', 'steps', 'counter'],
		'location'      => ['time', 'lat', 'lon', 'accuracy_m', 'altitude_m', 'speed_ms', 'bearing', 'provider'],
		'wifi'          => ['time', 'ap', 'rssi', 'frequency', 'connected'],
		'calls'         => ['time', 'duration_s', 'direction', 'contact'],
	];
	const USAGE_MODES = ['daily', 'events', 'both'];
	const MAX_ROWS = 20000;
	/** Streams kept as compressed chunks (sensor_chunks, see AccelerometerCodec) instead of a row per sample. */
	const CHUNKED = ['accelerometer' => true];
	const MAX_VALUE_LENGTH = 200;

	/** True when the study collects this stream. */
	public static function streamEnabled(array $study, string $stream): bool {
		$usage = in_array($study['phoneSensingUsage'] ?? '', self::USAGE_MODES, true) ? $study['phoneSensingUsage'] : '';
		switch($stream) {
			case 'prompts':
				return !empty($study['phoneSensingLight']) || !empty($study['phoneSensingActivity']) || !empty($study['phoneSensingAccelerometer']);
			case 'activity':
				return !empty($study['phoneSensingActivity']);
			case 'accelerometer':
				return !empty($study['phoneSensingAccelerometer']);
			case 'usage_daily':
			case 'screen_daily':
				return $usage === 'daily' || $usage === 'both';
			case 'usage_events':
				return $usage === 'events' || $usage === 'both';
			case 'battery':
				return !empty($study['phoneSensingBattery']);
			case 'light':
				return !empty($study['phoneSensingLight']);
			case 'screen':
				return !empty($study['phoneSensingScreen']);
			case 'steps':
				return !empty($study['phoneSensingSteps']);
			case 'location':
				return !empty($study['phoneSensingLocation']);
			case 'wifi':
				return !empty($study['phoneSensingWifi']);
			case 'calls':
				return !empty($study['phoneSensingCalls']);
			default:
				return false;
		}
	}

	public static function anyEnabled(array $study): bool {
		foreach(array_keys(self::STREAMS) as $stream) {
			if(self::streamEnabled($study, $stream))
				return true;
		}
		return false;
	}

	/**
	 * Checks rows against the stream's columns: each row is a list of exactly that many scalar values.
	 * @return array[] the rows as strings, ready for the CSV
	 * @throws CriticalException with a message meant for the client
	 */
	public static function validateRows(string $stream, $rows): array {
		if(!isset(self::STREAMS[$stream]))
			throw new CriticalException('Unknown stream');
		if(!is_array($rows))
			throw new CriticalException('Missing rows');
		if(count($rows) > self::MAX_ROWS)
			throw new CriticalException('Too many rows');
		$count = count(self::STREAMS[$stream]);
		$out = [];
		foreach($rows as $row) {
			if(!is_array($row) || count($row) !== $count)
				throw new CriticalException('Malformed row');
			if(!self::plausible($stream, $row))
				throw new CriticalException('Malformed row');
			// Chunked streams are encoded as numbers (AccelerometerCodec).
			if(isset(self::CHUNKED[$stream]) && count(array_filter($row, 'is_numeric')) !== $count)
				throw new CriticalException('Malformed row');
			$line = [];
			foreach($row as $value) {
				if($value === null)
					$value = '';
				else if(is_bool($value))
					$value = $value ? '1' : '0';
				else if(!is_scalar($value))
					throw new CriticalException('Malformed row');
				// Control characters would break the line structure of the CSV.
				$line[] = mb_substr(preg_replace('/[\x00-\x1F\x7F]/', ' ', (string) $value), 0, self::MAX_VALUE_LENGTH);
			}
			$out[] = $line;
		}
		return $out;
	}

	/** Ranges of the numeric columns: stream => [column => [min, max]]. A reading outside them is broken, not unusual. */
	const RANGES = [
		'battery'  => ['level' => [0, 100]],
		'light'    => ['lux' => [0, 1000000]],
		'steps'    => ['counter' => [0, 1.0E9]],
		'location' => ['lat' => [-90, 90], 'lon' => [-180, 180], 'accuracy_m' => [0, 1.0E7]],
		'wifi'     => ['rssi' => [-150, 0], 'frequency' => [0, 100000]],
		'calls'    => ['duration_s' => [0, 1.0E7]],
	];
	/** Columns that may stay empty although the stream has a range for them. */
	const OPTIONAL_NUMBERS = ['steps' => ['steps'], 'location' => ['accuracy_m', 'altitude_m', 'speed_ms', 'bearing']];

	/** Whether the numeric columns of a row hold numbers inside their range (a stream without ranges always passes). */
	private static function plausible(string $stream, array $row): bool {
		$columns = self::STREAMS[$stream];
		foreach(self::RANGES[$stream] ?? [] as $column => [$min, $max]) {
			$value = $row[array_search($column, $columns, true)];
			if(($value === null || $value === '') && in_array($column, self::OPTIONAL_NUMBERS[$stream] ?? [], true))
				continue;
			if(!is_numeric($value) || $value < $min || $value > $max)
				return false;
		}
		return true;
	}

	/**
	 * Stores a batch in the SQLite store unless it was stored before (then returns null). The app names a
	 * batch after its local file, so a batch it sends again after a lost response is recognised. The batch
	 * id and its rows are written in one transaction. Unlike the copies of other data in that database this
	 * is the only place the rows are kept, so a failure throws and the app sends the batch again later.
	 * @param array[] $rows validated rows (see validateRows())
	 * @param array $meta optional source, appVersion, specVersion, windowMode, deviceModel, osVersion of the batch (sensor_batches)
	 * @throws \PDOException
	 */
	public static function storeBatch(int $studyId, string $userId, string $stream, string $batchId, array $rows, array $meta = []): ?int {
		$pdo = CollectedDataDb::connection();
		$now = Main::getMilliseconds();
		$pdo->beginTransaction(); // the first statement writes, so it waits for the write lock (busy_timeout)
		try {
			$claim = $pdo->prepare(
				CollectedDataDb::sql($pdo, 'INSERT OR IGNORE INTO sensor_batches (study_id, user_id, stream, batch_id, row_count, received_at, source, app_version, spec_version, window_mode, device_model, os_version)
				 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
			);
			$claim->execute([
				$studyId, $userId, $stream, $batchId, count($rows), $now,
				(string) ($meta['source'] ?? ''), (string) ($meta['appVersion'] ?? ''), (int) ($meta['specVersion'] ?? 0), (string) ($meta['windowMode'] ?? ''),
				(string) ($meta['deviceModel'] ?? ''), (string) ($meta['osVersion'] ?? ''),
			]);
			if($claim->rowCount() === 0) {
				$pdo->rollBack();
				return null;
			}
			if(isset(self::CHUNKED[$stream])) {
				$times = array_map(fn($row) => (int) $row[0], $rows);
				$chunk = $pdo->prepare(
					'INSERT INTO sensor_chunks (study_id, user_id, stream, start_time, end_time, sample_count, encoding, data, received_at)
					 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
				);
				$values = [$studyId, $userId, $stream, $times ? min($times) : 0, $times ? max($times) : 0, count($rows), AccelerometerCodec::ENCODING];
				foreach($values as $i => $value)
					$chunk->bindValue($i + 1, $value, is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
				$chunk->bindValue(8, AccelerometerCodec::encode($rows), \PDO::PARAM_LOB);
				$chunk->bindValue(9, $now, \PDO::PARAM_INT);
				$chunk->execute();
				$pdo->commit();
				return count($rows);
			}
			$insert = $pdo->prepare(
				CollectedDataDb::sql($pdo, 'INSERT OR IGNORE INTO sensor_data (study_id, user_id, stream, sample_time, local_date, label, data, received_at)
				 VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
			);
			foreach($rows as $row) {
				$r = self::sqliteRow($stream, $row);
				if($r === null)
					continue;
				[$time, $date, $label, $data] = $r;
				$insert->execute([$studyId, $userId, $stream, $time, $date, $label, $data, $now]);
			}
			$pdo->commit();
			return count($rows);
		}
		catch(\Throwable $e) {
			if($pdo->inTransaction())
				$pdo->rollBack();
			throw $e;
		}
	}

	/**
	 * A validated row as a sensor_data row: [sample_time, local_date, label, data JSON], or null for a row
	 * that does not fit the stream. The label is what keeps rows with the same time apart.
	 * @param string[] $row values in the order of STREAMS[$stream]
	 */
	public static function sqliteRow(string $stream, array $row): ?array {
		$columns = self::STREAMS[$stream] ?? null;
		if($columns === null || count($row) !== count($columns))
			return null;
		$values = array_combine($columns, array_map('strval', $row));
		$time = isset($values['time']) ? (int) $values['time'] : 0;
		$date = $values['date'] ?? '';
		switch($stream) {
			case 'prompts':
				$label = $values['event'];
				break;
			case 'activity':
				$label = $values['activity'] . ' ' . $values['transition'];
				break;
			case 'usage_daily':
				$label = $values['package'];
				break;
			case 'usage_events':
				$label = $values['package'] . ' ' . $values['event'];
				break;
			case 'screen':
				$label = $values['event'];
				break;
			case 'location':
				$label = $values['provider'];
				break;
			case 'wifi':
				$label = $values['ap'];
				break;
			case 'calls':
				$label = $values['direction'] . ' ' . $values['contact'];
				break;
			default:
				$label = '';
		}
		unset($values['time'], $values['date']);
		return [$time, $date, $label, json_encode($values)];
	}

	/** The other way round, for exports: the stream's columns from a sensor_data row. */
	public static function columnsOf(string $stream, int $sampleTime, string $localDate, string $data): array {
		$values = json_decode($data, true) ?: [];
		return array_map(function(string $column) use ($values, $sampleTime, $localDate) {
			if($column === 'time')
				return (string) $sampleTime;
			if($column === 'date')
				return $localDate;
			return (string) ($values[$column] ?? '');
		}, self::STREAMS[$stream]);
	}

	/**
	 * Per stream: how many participants have data and when the newest upload arrived (from the batch
	 * index, which is far smaller than the rows).
	 * @return array<string, array{participants: int, lastUpload: int|null}>
	 */
	public static function overview(int $studyId): array {
		$result = [];
		foreach(array_keys(self::STREAMS) as $stream) {
			$result[$stream] = ['participants' => 0, 'lastUpload' => null];
		}
		if(!CollectedDataDb::exists())
			return $result;
		$stmt = CollectedDataDb::connection()->prepare(
			'SELECT stream, COUNT(DISTINCT user_id) AS participants, MAX(received_at) AS last_upload
			 FROM sensor_batches WHERE study_id = ? AND row_count > 0 GROUP BY stream'
		);
		$stmt->execute([$studyId]);
		foreach($stmt->fetchAll() as $row) {
			if(isset($result[$row['stream']]))
				$result[$row['stream']] = ['participants' => (int) $row['participants'], 'lastUpload' => (int) $row['last_upload']];
		}
		return $result;
	}

	/** @return array<int, array{user_id: string, stream: string}> participant/stream pairs with data */
	public static function participantStreams(int $studyId): array {
		if(!CollectedDataDb::exists())
			return [];
		$stmt = CollectedDataDb::connection()->prepare(
			'SELECT DISTINCT user_id, stream FROM sensor_batches WHERE study_id = ? AND row_count > 0 ORDER BY stream, user_id'
		);
		$stmt->execute([$studyId]);
		return $stmt->fetchAll();
	}

	/**
	 * Writes one participant's rows of one stream as CSV (server's csv_delimiter, header first) to $handle.
	 * @param resource $handle
	 */
	public static function exportCsv(int $studyId, string $userId, string $stream, $handle): void {
		$delimiter = Configs::get('csv_delimiter') ?: ';';
		fwrite($handle, self::csvLine(array_merge(['userId'], self::STREAMS[$stream]), $delimiter) . "\n");
		if(isset(self::CHUNKED[$stream])) {
			// In order of the chunks' first sample; AccelerometerCodec sorts the samples within a chunk.
			$stmt = CollectedDataDb::connection()->prepare(
				'SELECT data FROM sensor_chunks WHERE study_id = ? AND user_id = ? AND stream = ? ORDER BY start_time, id'
			);
			$stmt->execute([$studyId, $userId, $stream]);
			while($row = $stmt->fetch()) {
				foreach(AccelerometerCodec::decode((string) $row['data']) as [$time, $x, $y, $z])
					fwrite($handle, self::csvLine([$userId, $time, $x, $y, $z], $delimiter) . "\n");
			}
			return;
		}
		$stmt = CollectedDataDb::connection()->prepare(
			'SELECT sample_time, local_date, data FROM sensor_data
			 WHERE study_id = ? AND user_id = ? AND stream = ? ORDER BY sample_time, local_date, label'
		);
		$stmt->execute([$studyId, $userId, $stream]);
		while($row = $stmt->fetch()) {
			fwrite($handle, self::csvLine(array_merge([$userId], self::columnsOf($stream, (int) $row['sample_time'], (string) $row['local_date'], (string) $row['data'])), $delimiter) . "\n");
		}
	}

	/**
	 * The consent, window and sensor-state records, as files of the download: file name => [table, columns, order]. Every row starts
	 * with `userId`; times are epoch milliseconds. Small tables, one CSV each for all participants.
	 */
	const LEDGERS = [
		'consent'      => ['sensor_consent', ['unit', 'state', 'reason', 'changed_at', 'app_version'], 'user_id, unit, changed_at, id'],
		'windows'      => ['sensor_windows', ['unit', 'mode', 'start_time', 'end_time', 'questionnaire_id', 'prompt_time', 'entry_id', 'status'], 'user_id, unit, start_time, id'],
		'device_state' => ['sensor_device_state', ['unit', 'tier', 'permission', 'battery_opt', 'last_sample_at', 'updated_at', 'device_model', 'os_version'], 'user_id, unit'],
	];

	/** @return string[] the names of the ledgers (LEDGERS) that hold rows of this study */
	public static function ledgersWithRows(int $studyId): array {
		if(!CollectedDataDb::exists())
			return [];
		$pdo = CollectedDataDb::connection();
		$names = [];
		foreach(self::LEDGERS as $name => [$table]) {
			$stmt = $pdo->prepare("SELECT 1 FROM $table WHERE study_id = ? LIMIT 1");
			$stmt->execute([$studyId]);
			if($stmt->fetchColumn() !== false)
				$names[] = $name;
		}
		return $names;
	}

	/**
	 * Writes one ledger (see LEDGERS) of the study as CSV (server's csv_delimiter, header first) to $handle.
	 * @param resource $handle
	 */
	public static function exportLedger(int $studyId, string $name, $handle): void {
		[$table, $columns, $order] = self::LEDGERS[$name];
		$delimiter = Configs::get('csv_delimiter') ?: ';';
		fwrite($handle, self::csvLine(array_merge(['userId'], $columns), $delimiter) . "\n");
		$stmt = CollectedDataDb::connection()->prepare('SELECT user_id, ' . implode(', ', $columns) . " FROM $table WHERE study_id = ? ORDER BY $order");
		$stmt->execute([$studyId]);
		while($row = $stmt->fetch(\PDO::FETCH_NUM))
			fwrite($handle, self::csvLine($row, $delimiter) . "\n");
	}

	/** Proper CSV: wrap each field in quotes and double any embedded quotes. */
	private static function csvLine(array $fields, string $delimiter): string {
		return implode($delimiter, array_map(fn($f) => '"' . str_replace('"', '""', (string) $f) . '"', $fields));
	}
}
