<?php
declare(strict_types=1);

namespace backend;

use backend\sqlite\CollectedDataDb;

/**
 * What the phone tells the server besides sensor data (api/phone_sensing_state.php): the participant's consent choices
 * (`sensor_consent`, append-only), how each sensor is doing (`sensor_device_state`, one replaced row per participant and unit)
 * and the recording windows that are over (`sensor_windows`). Everything is validated here, and each request is written in one
 * transaction. The writers are idempotent: a request the app sends again after a lost response changes nothing, which is why a
 * time from the phone is stored as sent (never replaced by the server's clock, which would differ on every resend).
 */
class PhoneSensingState {
	const MAX_ITEMS = 200;
	const MAX_WINDOW_MS = 48 * 3600 * 1000;
	/** A phone clock may run ahead; a time further ahead than this is a broken value, not a choice made "now". */
	const MAX_CLOCK_AHEAD_MS = 24 * 3600 * 1000;
	const WINDOW_STATUSES = ['complete', 'truncated', 'abandoned'];
	const MAX_ENTRY_ID_LENGTH = 100;

	/** A short token such as a tier (`gms`, `platform`), a permission state or a version; '' when it does not look like one. */
	public static function token($value, int $max = 32): string {
		$value = is_scalar($value) ? (string) $value : '';
		return preg_match('/^[A-Za-z0-9_.+\-]{1,' . $max . '}$/', $value) === 1 ? $value : '';
	}

	/**
	 * A phone model or Android version as text ("Google Pixel 7 Pro", "Android 14 (API 34)"): letters and digits of any alphabet,
	 * spaces and `_ . + - ( )`, whitespace collapsed, cut to $max characters. Anything else is dropped rather than the whole value
	 * refused, so one odd character does not lose the model. '' when nothing usable is left. (token() does not allow spaces,
	 * which real model names have.)
	 */
	public static function label($value, int $max = 64): string {
		if(!is_scalar($value))
			return '';
		$text = preg_replace('/\s+/u', ' ', (string) $value);   // null for text that is not valid UTF-8
		$text = $text === null ? '' : preg_replace('/[^\p{L}\p{N} _.+\-()]/u', '', $text);
		$text = trim((string) $text);
		if(preg_match('/^.{0,' . max(0, $max) . '}/us', $text, $match) !== 1)
			return '';
		return trim($match[0]);
	}

	/** A positive millisecond time from the phone, at most a day ahead of the server; 0 when it is missing, not a number or out of range. */
	private static function time($value, int $now): int {
		if(!is_int($value) && !(is_string($value) && ctype_digit($value)))
			return 0;
		$time = (int) $value;
		return $time > 0 && $time <= $now + self::MAX_CLOCK_AHEAD_MS ? $time : 0;
	}

	/**
	 * Consent choices: [{unit, state: on|off, changedAt}]. Only units the study makes optional can be changed by the participant;
	 * the others are returned in `ignored` (the app shows them locked or not at all). A choice is identified by its unit, time and
	 * state: sent again it is stored once, and two choices with the same time stay apart. The newest time is the current choice.
	 * @return array{recorded: int, ignored: string[]}
	 */
	public static function recordConsent(array $study, int $studyId, string $userId, $changes, string $appVersion): array {
		$result = ['recorded' => 0, 'ignored' => []];
		if(!is_array($changes))
			return $result;
		$pdo = CollectedDataDb::connection();
		$now = Main::getMilliseconds();
		$insert = $pdo->prepare(CollectedDataDb::sql($pdo,
			'INSERT OR IGNORE INTO sensor_consent (study_id, user_id, unit, state, reason, changed_at, app_version, received_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'));
		CollectedDataDb::transact($pdo, function() use ($study, $studyId, $userId, $changes, $appVersion, $now, $insert, &$result) {
			$result = ['recorded' => 0, 'ignored' => []];
			foreach(array_slice($changes, 0, self::MAX_ITEMS) as $change) {
				$unit = is_array($change) ? (string) ($change['unit'] ?? '') : '';
				$state = is_array($change) ? ($change['state'] ?? null) : null;
				$changedAt = is_array($change) ? self::time($change['changedAt'] ?? null, $now) : 0;
				if(!PhoneSensingPolicy::isUnit($unit) || ($state !== 'on' && $state !== 'off') || $changedAt === 0)
					continue;
				if(PhoneSensingPolicy::consentMode($study, $unit) !== PhoneSensingPolicy::CONSENT_OPTIONAL) {
					$result['ignored'][] = $unit;
					continue;
				}
				$insert->execute([$studyId, $userId, $unit, $state, 'participant', $changedAt, $appVersion, $now]);
				$result['recorded'] += min(1, $insert->rowCount());
			}
		});
		$result['ignored'] = array_values(array_unique($result['ignored']));
		return $result;
	}

	/**
	 * Sensor health: [{unit, tier, permission, batteryOpt, lastSampleAt}]. A report replaces the previous one of that unit.
	 * $deviceModel and $osVersion name the phone that sent it (already cleaned with label()). A report that has neither, such as one
	 * from an older app, keeps the values on record; a value that is there replaces the old one (the participant changed phone).
	 * @return int units updated
	 */
	public static function saveDeviceState(array $study, int $studyId, string $userId, $reports, string $deviceModel = '', string $osVersion = ''): int {
		if(!is_array($reports))
			return 0;
		$pdo = CollectedDataDb::connection();
		$now = Main::getMilliseconds();
		$phone = array_filter(['device_model' => $deviceModel, 'os_version' => $osVersion], fn($value) => $value !== '');
		$phoneSet = implode('', array_map(fn($column) => ", $column = ?", array_keys($phone)));
		$update = $pdo->prepare("UPDATE sensor_device_state SET tier = ?, permission = ?, battery_opt = ?, last_sample_at = ?, updated_at = ?$phoneSet WHERE study_id = ? AND user_id = ? AND unit = ?");
		$insert = $pdo->prepare(CollectedDataDb::sql($pdo,
			'INSERT OR IGNORE INTO sensor_device_state (study_id, user_id, unit, tier, permission, battery_opt, last_sample_at, updated_at, device_model, os_version) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'));
		return CollectedDataDb::transact($pdo, function() use ($study, $studyId, $userId, $reports, $now, $update, $insert, $phone, $deviceModel, $osVersion) {
			$saved = 0;
			foreach(array_slice($reports, 0, self::MAX_ITEMS) as $r) {
				$unit = is_array($r) ? (string) ($r['unit'] ?? '') : '';
				if(!PhoneSensingPolicy::isUnit($unit) || !PhoneSensingPolicy::enabled($study, $unit))
					continue;
				$tier = self::token($r['tier'] ?? '');
				$permission = self::token($r['permission'] ?? '');
				$battery = self::token($r['batteryOpt'] ?? '');
				$last = min($now, self::time($r['lastSampleAt'] ?? null, $now));
				// MySQL reports 0 affected rows for an update that changes nothing, so a missing row is claimed with an insert that
				// does nothing when the row is already there.
				$update->execute(array_merge([$tier, $permission, $battery, $last, $now], array_values($phone), [$studyId, $userId, $unit]));
				if($update->rowCount() === 0)
					$insert->execute([$studyId, $userId, $unit, $tier, $permission, $battery, $last, $now, $deviceModel, $osVersion]);
				$saved++;
			}
			return $saved;
		});
	}

	/**
	 * Recording windows that ended: [{unit, mode, startTime, endTime, questionnaireId, promptTime, entryId, status}]. A window is
	 * kept only if its sensor was allowed to record when the window began (the questionnaire and entry ids in it are the
	 * participant's data like any other).
	 * @return int windows stored (a window reported before is not stored again)
	 */
	public static function recordWindows(array $study, int $studyId, string $userId, $windows): int {
		if(!is_array($windows))
			return 0;
		$pdo = CollectedDataDb::connection();
		$now = Main::getMilliseconds();
		$insert = $pdo->prepare(CollectedDataDb::sql($pdo,
			'INSERT OR IGNORE INTO sensor_windows (study_id, user_id, unit, mode, start_time, end_time, questionnaire_id, prompt_time, entry_id, status, received_at)
			 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'));
		return CollectedDataDb::transact($pdo, function() use ($study, $studyId, $userId, $windows, $now, $insert) {
			$periods = [];
			$stored = 0;
			foreach(array_slice($windows, 0, self::MAX_ITEMS) as $w) {
				if(!is_array($w))
					continue;
				$unit = (string) ($w['unit'] ?? '');
				$mode = (string) ($w['mode'] ?? '');
				$status = (string) ($w['status'] ?? '');
				$start = self::time($w['startTime'] ?? null, $now);
				$end = self::time($w['endTime'] ?? null, $now);
				if(!PhoneSensingPolicy::isUnit($unit) || !PhoneSensingPolicy::enabled($study, $unit)
					|| !in_array($mode, PhoneSensingPolicy::WINDOW_MODES, true) || !in_array($status, self::WINDOW_STATUSES, true)
					|| $start === 0 || $end < $start || $end - $start > self::MAX_WINDOW_MS)
					continue;
				$periods[$unit] ??= PhoneSensingPolicy::onPeriods($study, $studyId, $userId, $unit);
				if(!PhoneSensingPolicy::inPeriods($periods[$unit], $start))
					continue;
				$insert->execute([
					$studyId, $userId, $unit, $mode, $start, $end,
					max(0, (int) ($w['questionnaireId'] ?? 0)), self::time($w['promptTime'] ?? null, $now), self::token($w['entryId'] ?? '', self::MAX_ENTRY_ID_LENGTH), $status, $now,
				]);
				$stored += min(1, $insert->rowCount());
			}
			return $stored;
		});
	}
}
