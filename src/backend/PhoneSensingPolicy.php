<?php
declare(strict_types=1);

namespace backend;

use backend\sqlite\CollectedDataDb;

/**
 * What a study asks of a phone's sensors and what a participant has agreed to. The unit of consent is a *sensor*
 * ("unit"), not an upload stream: several streams can come from one unit (see UNITS). Every unit has
 *
 *   enabled   the study collects it at all (the existing phoneSensing* fields, so older studies keep working)
 *   consent   `required` (collected from everyone, shown locked in the app's settings) or `optional` (collected only while the
 *             participant has it switched on). Study field `phoneSensingOptional` is the list of units that are optional; a unit
 *             not in it is required.
 *   window    when it records: `continuous` (all day), `availability` (from the signal until the questionnaire can no longer be
 *             answered) or `response` (from opening the questionnaire until it is submitted or closed). Study fields
 *             `phoneSensingWindowLight`, `...Activity`, `...Accelerometer`, `...Usage`, `...Battery` (a unit's name after
 *             `phoneSensingWindow`); empty means the unit's default (UNITS), which is what the app did before windows existed.
 *
 * A participant's choice is the newest row of `sensor_consent` (PhoneSensingState). No row means "not agreed yet", so an
 * optional unit stays off until the participant switches it on.
 */
class PhoneSensingPolicy {
	const CONSENT_REQUIRED = 'required';
	const CONSENT_OPTIONAL = 'optional';
	const WINDOW_MODES = ['continuous', 'availability', 'response'];

	/**
	 * unit => the study setting that switches it on, the window it used before windows were configurable, and the upload
	 * streams it produces. A stream with several units (prompts) is accepted when at least one of them may record.
	 */
	const UNITS = [
		'light'         => ['default_window' => 'response',   'streams' => ['prompts', 'light']],
		'activity'      => ['default_window' => 'continuous', 'streams' => ['prompts', 'activity']],
		'accelerometer' => ['default_window' => 'availability', 'streams' => ['prompts', 'accelerometer']],
		'usage'         => ['default_window' => 'continuous', 'streams' => ['usage_daily', 'screen_daily', 'usage_events']],
		'battery'       => ['default_window' => 'continuous', 'streams' => ['battery']],
		'screen'        => ['default_window' => 'continuous', 'streams' => ['screen']],
		'steps'         => ['default_window' => 'continuous', 'streams' => ['steps']],
		'location'      => ['default_window' => 'continuous', 'streams' => ['location']],
		'wifi'          => ['default_window' => 'continuous', 'streams' => ['wifi']],
		'calls'         => ['default_window' => 'continuous', 'streams' => ['calls']],
	];

	public static function isUnit(string $unit): bool {
		return isset(self::UNITS[$unit]);
	}

	/** Does the study collect this unit at all? */
	public static function enabled(array $study, string $unit): bool {
		switch($unit) {
			case 'light':
				return !empty($study['phoneSensingLight']);
			case 'activity':
				return !empty($study['phoneSensingActivity']);
			case 'accelerometer':
				return !empty($study['phoneSensingAccelerometer']);
			case 'battery':
				return !empty($study['phoneSensingBattery']);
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
			case 'usage':
				return in_array($study['phoneSensingUsage'] ?? '', PhoneSensingStore::USAGE_MODES, true);
			default:
				return false;
		}
	}

	/** 'required', 'optional', or 'off' when the study does not collect the unit. */
	public static function consentMode(array $study, string $unit): string {
		if(!self::enabled($study, $unit))
			return 'off';
		$optional = $study['phoneSensingOptional'] ?? null;
		return is_array($optional) && in_array($unit, $optional, true) ? self::CONSENT_OPTIONAL : self::CONSENT_REQUIRED;
	}

	/** The recording window the study asks for: its setting, else the unit's default. */
	public static function windowMode(array $study, string $unit): string {
		$mode = $study['phoneSensingWindow' . ucfirst($unit)] ?? null;
		if(is_string($mode) && in_array($mode, self::WINDOW_MODES, true))
			return $mode;
		return self::UNITS[$unit]['default_window'] ?? 'continuous';
	}

	/** @return string[] the units whose data arrives in this stream */
	public static function unitsOfStream(string $stream): array {
		$units = [];
		foreach(self::UNITS as $unit => $def) {
			if(in_array($stream, $def['streams'], true))
				$units[] = $unit;
		}
		return $units;
	}

	/** The participant's current choice for a unit: 'on', 'off', or null when they have not decided. */
	public static function participantChoice(int $studyId, string $userId, string $unit): ?string {
		$pdo = CollectedDataDb::connection();
		$stmt = $pdo->prepare('SELECT state FROM sensor_consent WHERE study_id = ? AND user_id = ? AND unit = ? ORDER BY changed_at DESC, id DESC LIMIT 1');
		$stmt->execute([$studyId, $userId, $unit]);
		$state = $stmt->fetchColumn();
		return $state === false ? null : (string) $state;
	}

	/** May this unit record for this participant now? Required: yes. Optional: only after they switched it on. */
	public static function unitOn(array $study, int $studyId, string $userId, string $unit): bool {
		switch(self::consentMode($study, $unit)) {
			case self::CONSENT_REQUIRED:
				return true;
			case self::CONSENT_OPTIONAL:
				return self::participantChoice($studyId, $userId, $unit) === 'on';
			default:
				return false;
		}
	}

	/**
	 * The periods in which a unit may record for this participant: [[from, until), ...] in epoch ms, `until` PHP_INT_MAX while it is
	 * still on. A required unit is on for ever, an unused one never, an optional one from each "on" choice to the next "off". A
	 * participant who has not decided has no period.
	 * @return array<int, array{0: int, 1: int}>
	 */
	public static function onPeriods(array $study, int $studyId, string $userId, string $unit): array {
		switch(self::consentMode($study, $unit)) {
			case self::CONSENT_REQUIRED:
				return [[0, PHP_INT_MAX]];
			case self::CONSENT_OPTIONAL:
				break;
			default:
				return [];
		}
		$pdo = CollectedDataDb::connection();
		$stmt = $pdo->prepare('SELECT state, changed_at FROM sensor_consent WHERE study_id = ? AND user_id = ? AND unit = ? ORDER BY changed_at, id');
		$stmt->execute([$studyId, $userId, $unit]);
		$periods = [];
		$from = null;
		foreach($stmt->fetchAll() as $row) {
			if($row['state'] === 'on' && $from === null)
				$from = (int) $row['changed_at'];
			else if($row['state'] === 'off' && $from !== null) {
				$periods[] = [$from, (int) $row['changed_at']];
				$from = null;
			}
		}
		if($from !== null)
			$periods[] = [$from, PHP_INT_MAX];
		return $periods;
	}

	/** @param array<int, array{0: int, 1: int}> $periods from onPeriods() */
	public static function inPeriods(array $periods, int $time): bool {
		foreach($periods as [$from, $until]) {
			if($time >= $from && $time < $until)
				return true;
		}
		return false;
	}

	/**
	 * The rows of a batch that were recorded while their sensor was allowed to record. Consent is judged by when a row was taken, not
	 * when it is uploaded: data taken while the participant had the sensor on is kept if they switch it off before the upload, and
	 * data taken before they switched it on, or after they switched it off, is dropped. Rows without a time (daily summaries) count when
	 * the sensor has ever been on. In `prompts` rows each column is kept only if its own sensor was on (light_lux: light;
	 * activity, activity_since: activity); a row survives when any sensor of the stream was on.
	 * @param string[][] $rows validated rows (PhoneSensingStore::validateRows)
	 * @return string[][]
	 */
	public static function allowedRows(array $study, int $studyId, string $userId, string $stream, array $rows): array {
		$columns = PhoneSensingStore::STREAMS[$stream] ?? [];
		$timeAt = array_search('time', $columns, true);
		$periods = [];
		foreach(self::unitsOfStream($stream) as $unit)
			$periods[$unit] = self::onPeriods($study, $studyId, $userId, $unit);
		$onAt = function(string $unit, ?int $time) use ($periods): bool {
			return $time === null ? $periods[$unit] !== [] : self::inPeriods($periods[$unit], $time);
		};
		$out = [];
		foreach($rows as $row) {
			$time = $timeAt === false ? null : (int) $row[$timeAt];
			$any = false;
			foreach(array_keys($periods) as $unit)
				$any = $any || $onAt($unit, $time);
			if(!$any)
				continue;
			if($stream === 'prompts') {
				if(!$onAt('light', $time))
					$row[array_search('light_lux', $columns, true)] = '';
				if(!$onAt('activity', $time)) {
					$row[array_search('activity', $columns, true)] = '';
					$row[array_search('activity_since', $columns, true)] = '';
				}
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * The server's view for one participant, for the app to settle on: per collected unit the study's consent mode and window,
	 * and whether it may record now.
	 * @return array<string, array{consent: string, window: string, on: bool}>
	 */
	public static function summary(array $study, int $studyId, string $userId): array {
		$out = [];
		foreach(array_keys(self::UNITS) as $unit) {
			$mode = self::consentMode($study, $unit);
			if($mode === 'off')
				continue;
			$out[$unit] = ['consent' => $mode, 'window' => self::windowMode($study, $unit), 'on' => self::unitOn($study, $studyId, $userId, $unit)];
		}
		return $out;
	}
}
