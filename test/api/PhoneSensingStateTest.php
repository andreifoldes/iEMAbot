<?php

namespace api;

use backend\fileSystem\PathsFS;
use backend\JsonOutput;
use backend\Main;
use backend\PhoneSensingPolicy;
use backend\sqlite\CollectedDataDb;
use testConfigs\BaseDataFolderTestSetup;

require_once __DIR__ . '/../autoload.php';

/**
 * Consent, sensor state and recording windows of phone sensing (api/phone_sensing_state.php), and how the data endpoint
 * follows the participant's choices. Talks to the database only through CollectedDataDb::connection(), so it runs on SQLite
 * and, with ESMIRA_TEST_DB=mysql, on MySQL.
 */
class PhoneSensingStateTest extends BaseDataFolderTestSetup {
	const STUDY = 6363;

	protected function setUp(): void {
		self::setUpBeforeClass();
		CollectedDataDb::reset();
		$this->createStudy((object) [
			'id' => self::STUDY,
			'phoneSensingLight' => true,        // required (the default)
			'phoneSensingActivity' => true,     // optional: the participant decides
			'phoneSensingUsage' => 'daily',     // required
			'phoneSensingOptional' => ['activity', 'nonsense'],
			'phoneSensingWindowLight' => 'continuous',
			'phoneSensingWindowActivity' => 'response',
		]);
		$this->enrol('alice');
	}

	private function enrol(string $userId) {
		$folder = PathsFS::folderUserData(self::STUDY);
		if(!is_dir($folder))
			mkdir($folder, 0777, true);
		file_put_contents(PathsFS::fileUserData(self::STUDY, $userId), '{}');
	}

	private function state(array $overrides = []): array {
		Main::$defaultPostInput = json_encode(array_merge([
			'studyId' => self::STUDY, 'userId' => 'alice', 'serverVersion' => Main::SERVER_VERSION, 'appVersion' => '1.4.0',
		], $overrides));
		ob_start();
		require DIR_BASE . '/api/phone_sensing_state.php';
		$out = json_decode(ob_get_clean(), true);
		return $out['dataset'] ?? $out;
	}

	private function data(array $overrides = []): string {
		Main::$defaultPostInput = json_encode(array_merge([
			'studyId' => self::STUDY, 'userId' => 'alice', 'serverVersion' => Main::SERVER_VERSION,
			'stream' => 'activity', 'batchId' => 'b1', 'rows' => [[1000, 'walking', 'enter']],
		], $overrides));
		ob_start();
		require DIR_BASE . '/api/phone_sensing.php';
		return ob_get_clean();
	}

	private function rows(string $table, string $where = '1 = 1'): int {
		return (int) CollectedDataDb::connection()->query("SELECT COUNT(*) FROM $table WHERE study_id = " . self::STUDY . " AND $where")->fetchColumn();
	}

	function test_the_app_sends_its_state_gzip_compressed_like_its_data() {
		$_SERVER['HTTP_CONTENT_ENCODING'] = 'gzip';
		try {
			Main::$defaultPostInput = gzencode(json_encode([
				'studyId' => self::STUDY, 'userId' => 'alice', 'serverVersion' => Main::SERVER_VERSION, 'appVersion' => '1.4.0',
				'consent' => [['unit' => 'activity', 'state' => 'on', 'changedAt' => 1000]],
			]));
			ob_start();
			require DIR_BASE . '/api/phone_sensing_state.php';
			$out = json_decode(ob_get_clean(), true);
		}
		finally {
			unset($_SERVER['HTTP_CONTENT_ENCODING']);
		}
		$this->assertTrue($out['success'], json_encode($out));
		$this->assertSame(1, $out['dataset']['recorded']['consent']);
		// a damaged body is refused, not read as empty
		$_SERVER['HTTP_CONTENT_ENCODING'] = 'gzip';
		try {
			Main::$defaultPostInput = 'not gzip';
			ob_start();
			require DIR_BASE . '/api/phone_sensing_state.php';
			$bad = json_decode(ob_get_clean(), true);
		}
		finally {
			unset($_SERVER['HTTP_CONTENT_ENCODING']);
		}
		$this->assertFalse($bad['success']);
	}

	function test_the_server_view_lists_what_is_collected_with_consent_and_window() {
		$out = $this->state();
		$this->assertSame(['light', 'activity', 'usage'], array_keys($out['units']));
		$this->assertSame(['consent' => 'required', 'window' => 'continuous', 'on' => true], $out['units']['light']);
		// optional until the participant says yes; the window is the study's
		$this->assertSame(['consent' => 'optional', 'window' => 'response', 'on' => false], $out['units']['activity']);
		// no setting: the window the app used before windows were configurable
		$this->assertSame(['consent' => 'required', 'window' => 'continuous', 'on' => true], $out['units']['usage']);
	}

	function test_an_optional_sensor_records_only_while_the_participant_has_it_on() {
		$this->assertSame(JsonOutput::successObj(['stored' => 0, 'status' => 'not_consented']), $this->data());

		$on = $this->state(['consent' => [['unit' => 'activity', 'state' => 'on', 'changedAt' => 1000]]]);
		$this->assertSame(1, $on['recorded']['consent']);
		$this->assertTrue($on['units']['activity']['on']);
		$this->assertSame(JsonOutput::successObj(['stored' => 1, 'status' => 'ok']), $this->data());

		$this->state(['consent' => [['unit' => 'activity', 'state' => 'off', 'changedAt' => 2000]]]);
		// recorded after switching off: dropped
		$this->assertSame(JsonOutput::successObj(['stored' => 0, 'status' => 'not_consented']), $this->data(['batchId' => 'b2', 'rows' => [[3000, 'still', 'enter']]]));
		$this->assertSame(1, $this->rows('sensor_data'), 'nothing stored after switching off');
		$this->assertSame(2, $this->rows('sensor_consent'), 'the history of choices is kept');
	}

	function test_consent_is_judged_by_when_a_row_was_recorded_not_when_it_is_uploaded() {
		$this->state(['consent' => [['unit' => 'activity', 'state' => 'on', 'changedAt' => 1000], ['unit' => 'activity', 'state' => 'off', 'changedAt' => 2000]]]);
		// taken while it was on, uploaded after it was switched off: kept; the rows around it are not
		$this->assertSame(JsonOutput::successObj(['stored' => 1, 'status' => 'ok']), $this->data(['rows' => [[500, 'walking', 'enter'], [1500, 'walking', 'exit'], [2500, 'still', 'enter']]]));
		$this->assertSame([1500], array_map('intval', CollectedDataDb::connection()->query('SELECT sample_time FROM sensor_data WHERE study_id = ' . self::STUDY)->fetchAll(\PDO::FETCH_COLUMN)));

		// switched on again later: a new period
		$this->state(['consent' => [['unit' => 'activity', 'state' => 'on', 'changedAt' => 4000]]]);
		$this->assertSame(JsonOutput::successObj(['stored' => 1, 'status' => 'ok']), $this->data(['batchId' => 'b2', 'rows' => [[3000, 'a', 'enter'], [5000, 'b', 'enter']]]));
	}

	function test_prompt_rows_keep_only_the_columns_of_sensors_that_were_on() {
		// light is required; activity is optional and was never switched on
		$row = [10000, 'opened', 3, 'Morning', 120.5, 'still', 9000];
		$this->assertSame(JsonOutput::successObj(['stored' => 1, 'status' => 'ok']), $this->data(['stream' => 'prompts', 'batchId' => 'p1', 'rows' => [$row]]));
		$data = json_decode((string) CollectedDataDb::connection()->query("SELECT data FROM sensor_data WHERE study_id = " . self::STUDY . " AND stream = 'prompts'")->fetchColumn(), true);
		$this->assertSame(['120.5', '', ''], [$data['light_lux'], $data['activity'], $data['activity_since']]);
	}

	function test_the_newest_choice_wins_whatever_order_they_arrive_in() {
		$this->state(['consent' => [['unit' => 'activity', 'state' => 'off', 'changedAt' => 2000]]]);
		$late = $this->state(['consent' => [['unit' => 'activity', 'state' => 'on', 'changedAt' => 1000]]]);
		$this->assertFalse($late['units']['activity']['on']);
		$this->assertSame('off', PhoneSensingPolicy::participantChoice(self::STUDY, 'alice', 'activity'));
	}

	function test_a_choice_sent_again_is_recorded_once() {
		$change = ['consent' => [['unit' => 'activity', 'state' => 'on', 'changedAt' => 1000]]];
		$this->assertSame(1, $this->state($change)['recorded']['consent']);
		$this->assertSame(0, $this->state($change)['recorded']['consent']);
		$this->assertSame(1, $this->rows('sensor_consent'));
	}

	function test_a_phone_clock_that_runs_ahead_is_kept_as_sent_so_a_resend_changes_nothing() {
		$ahead = Main::getMilliseconds() + 3600 * 1000; // an hour fast
		$change = ['consent' => [['unit' => 'activity', 'state' => 'on', 'changedAt' => $ahead]]];
		$this->assertSame(1, $this->state($change)['recorded']['consent']);
		$this->assertSame(0, $this->state($change)['recorded']['consent']);
		$this->assertSame($ahead, (int) CollectedDataDb::connection()->query('SELECT changed_at FROM sensor_consent WHERE study_id = ' . self::STUDY)->fetchColumn());
	}

	function test_broken_times_are_not_recorded_as_choices() {
		foreach([99999999999999, 0, -5, 'soon', null] as $bad) {
			$out = $this->state(['consent' => [['unit' => 'activity', 'state' => 'on', 'changedAt' => $bad]]]);
			$this->assertSame(0, $out['recorded']['consent'], json_encode($bad));
		}
		$this->assertSame(0, $this->rows('sensor_consent'));
	}

	function test_two_choices_with_the_same_time_are_both_kept() {
		$both = ['consent' => [['unit' => 'activity', 'state' => 'on', 'changedAt' => 1000], ['unit' => 'activity', 'state' => 'off', 'changedAt' => 1000]]];
		$this->assertSame(2, $this->state($both)['recorded']['consent']);
		$this->assertSame(0, $this->state($both)['recorded']['consent'], 'sent again: stored once');
		$this->assertSame(2, $this->rows('sensor_consent'));
	}

	function test_the_participant_cannot_switch_what_the_study_requires_or_does_not_collect() {
		$out = $this->state(['consent' => [
			['unit' => 'light', 'state' => 'off', 'changedAt' => 1000],         // required
			['unit' => 'accelerometer', 'state' => 'on', 'changedAt' => 1000],  // not collected
			['unit' => 'nonsense', 'state' => 'on', 'changedAt' => 1000],
			['unit' => 'activity', 'state' => 'maybe', 'changedAt' => 1000],
		]]);
		$this->assertSame(0, $out['recorded']['consent']);
		$this->assertSame(['light', 'accelerometer'], $out['ignored']);
		$this->assertTrue($out['units']['light']['on']);
		$this->assertSame(0, $this->rows('sensor_consent'));
	}

	function test_a_required_sensor_needs_no_consent_record() {
		$this->assertSame(JsonOutput::successObj(['stored' => 1, 'status' => 'ok']),
			$this->data(['stream' => 'usage_daily', 'batchId' => 'u1', 'rows' => [['2026-11-16', 'com.example', 61000, 3]]]));
	}

	function test_a_batch_records_where_it_came_from() {
		$this->state(['consent' => [['unit' => 'activity', 'state' => 'on', 'changedAt' => 1000]]]);
		$this->data(['source' => 'gms', 'appVersion' => '1.4.0', 'specVersion' => 2, 'windowMode' => 'response']);
		$this->data(['batchId' => 'b2', 'source' => 'bad source!', 'windowMode' => 'sometimes']);
		$rows = CollectedDataDb::connection()->query('SELECT batch_id, source, app_version, spec_version, window_mode FROM sensor_batches ORDER BY batch_id')->fetchAll();
		$this->assertSame(['b1', 'gms', '1.4.0', 2, 'response'], array_map(fn($v) => is_numeric($v) ? (int) $v : $v, [$rows[0]['batch_id'], $rows[0]['source'], $rows[0]['app_version'], $rows[0]['spec_version'], $rows[0]['window_mode']]));
		$this->assertSame(['', '', 0, ''], [$rows[1]['source'], $rows[1]['app_version'], (int) $rows[1]['spec_version'], $rows[1]['window_mode']]);
	}

	function test_sensor_state_is_replaced_by_the_next_report() {
		$this->assertSame(2, $this->state(['deviceState' => [
			['unit' => 'activity', 'tier' => 'gms', 'permission' => 'granted', 'batteryOpt' => 'restricted', 'lastSampleAt' => 5000],
			['unit' => 'accelerometer', 'tier' => 'raw'],                    // not collected: skipped
			['unit' => 'light', 'tier' => 'raw', 'permission' => 'bad value!', 'lastSampleAt' => 'x'],
		]])['recorded']['deviceState']);
		$this->state(['deviceState' => [['unit' => 'activity', 'tier' => 'platform', 'permission' => 'revoked', 'batteryOpt' => 'ok', 'lastSampleAt' => 6000]]]);
		$rows = CollectedDataDb::connection()->query('SELECT unit, tier, permission, battery_opt, last_sample_at FROM sensor_device_state WHERE study_id = ' . self::STUDY . ' ORDER BY unit')->fetchAll();
		$this->assertCount(2, $rows);
		$this->assertSame(['activity', 'platform', 'revoked', 'ok', 6000], [$rows[0]['unit'], $rows[0]['tier'], $rows[0]['permission'], $rows[0]['battery_opt'], (int) $rows[0]['last_sample_at']]);
		$this->assertSame(['light', 'raw', '', 0], [$rows[1]['unit'], $rows[1]['tier'], $rows[1]['permission'], (int) $rows[1]['last_sample_at']]);
	}

	function test_a_phone_model_label_keeps_real_model_names_and_drops_the_rest() {
		$label = fn($v, int $max = 64) => \backend\PhoneSensingState::label($v, $max);
		$this->assertSame('samsung SM-A528B', $label('samsung SM-A528B'));
		$this->assertSame('Google Pixel 7 Pro', $label('Google Pixel 7 Pro'), 'spaces are part of real model names');
		$this->assertSame('Redmi Note 11', $label("  Redmi \t Note\n11 "), 'whitespace is collapsed and trimmed');
		$this->assertSame('Xiaomi 2201123G (global)', $label('Xiaomi 2201123G (global)'));
		$this->assertSame('scriptxscript', $label('<script>x</script>'), 'markup and quotes are dropped');
		$this->assertSame('abc', $label("a'b\"c"));
		$this->assertSame('Ünal Çelik', $label('Ünal Çelik'), 'letters of any alphabet are kept');
		$this->assertSame(str_repeat('x', 10), $label(str_repeat('x', 40), 10), 'cut to the maximum');
		$this->assertSame('', $label(null));
		$this->assertSame('', $label(['a']), 'not a scalar');
		$this->assertSame('', $label("\xFF\xFE"), 'not valid UTF-8');
		$this->assertSame('', $label('<>'), 'nothing left');
	}

	function test_a_batch_records_which_phone_sent_it() {
		$this->state(['consent' => [['unit' => 'activity', 'state' => 'on', 'changedAt' => 1000]]]);
		$this->data(['deviceModel' => 'samsung SM-A528B', 'osVersion' => 'Android 14 (API 34)']);
		$this->data(['batchId' => 'b2', 'deviceModel' => '<>' . str_repeat('m', 200), 'osVersion' => str_repeat('o', 200)]);
		$this->data(['batchId' => 'b3']); // an older app sends neither
		$rows = CollectedDataDb::connection()->query('SELECT batch_id, device_model, os_version FROM sensor_batches ORDER BY batch_id')->fetchAll();
		$this->assertSame(['samsung SM-A528B', 'Android 14 (API 34)'], [$rows[0]['device_model'], $rows[0]['os_version']]);
		$this->assertSame(str_repeat('m', 64), $rows[1]['device_model'], 'markup dropped, then cut to 64');
		$this->assertSame(str_repeat('o', 32), $rows[1]['os_version'], 'cut to 32');
		$this->assertSame(['', ''], [$rows[2]['device_model'], $rows[2]['os_version']]);
	}

	function test_sensor_state_records_the_phone_and_keeps_it_when_a_report_leaves_it_out() {
		$report = fn(string $tier) => ['deviceState' => [['unit' => 'activity', 'tier' => $tier, 'permission' => 'granted', 'batteryOpt' => 'ok', 'lastSampleAt' => 5000]]];
		$phone = fn() => CollectedDataDb::connection()->query('SELECT device_model, os_version FROM sensor_device_state WHERE study_id = ' . self::STUDY . " AND unit = 'activity'")->fetch();

		$this->state($report('gms') + ['deviceModel' => 'Google Pixel 7 Pro', 'osVersion' => 'Android 15 (API 35)']);
		$this->assertSame(['Google Pixel 7 Pro', 'Android 15 (API 35)'], [$phone()['device_model'], $phone()['os_version']]);

		$this->state($report('platform')); // an older app: no model in this report
		$this->assertSame(['Google Pixel 7 Pro', 'Android 15 (API 35)'], [$phone()['device_model'], $phone()['os_version']], 'a report without it does not blank it');
		$this->assertSame('platform', CollectedDataDb::connection()->query('SELECT tier FROM sensor_device_state WHERE study_id = ' . self::STUDY . " AND unit = 'activity'")->fetchColumn(), 'the rest of the report is still saved');

		$this->state($report('platform') + ['deviceModel' => 'OnePlus CPH2449', 'osVersion' => 'Android 14 (API 34)']); // the participant changed phone
		$this->assertSame(['OnePlus CPH2449', 'Android 14 (API 34)'], [$phone()['device_model'], $phone()['os_version']]);

		$this->state($report('platform') + ['deviceModel' => '<>']); // nothing usable: the known value stays
		$this->assertSame('OnePlus CPH2449', $phone()['device_model']);
	}

	function test_a_window_is_kept_only_if_its_sensor_was_on_when_it_began() {
		$window = ['unit' => 'activity', 'mode' => 'response', 'startTime' => 10000, 'endTime' => 20000, 'status' => 'complete'];
		$this->assertSame(0, $this->state(['windows' => [$window]])['recorded']['windows'], 'activity is optional and was never switched on');
		$this->state(['consent' => [['unit' => 'activity', 'state' => 'on', 'changedAt' => 5000], ['unit' => 'activity', 'state' => 'off', 'changedAt' => 15000]]]);
		$this->assertSame(1, $this->state(['windows' => [$window]])['recorded']['windows'], 'began while it was on');
		$this->assertSame(0, $this->state(['windows' => [array_merge($window, ['startTime' => 16000, 'endTime' => 17000])]])['recorded']['windows'], 'began after it was switched off');
		// light is required: no consent record needed
		$this->assertSame(1, $this->state(['windows' => [array_merge($window, ['unit' => 'light', 'mode' => 'continuous'])]])['recorded']['windows']);
	}

	function test_recording_windows_are_stored_once_and_checked() {
		$this->state(['consent' => [['unit' => 'activity', 'state' => 'on', 'changedAt' => 1000]]]);
		$good = ['unit' => 'activity', 'mode' => 'response', 'startTime' => 10000, 'endTime' => 70000, 'questionnaireId' => 3, 'promptTime' => 9000, 'entryId' => '1731772800123', 'status' => 'complete'];
		$list = [
			$good,
			array_merge($good, ['startTime' => 20000, 'status' => 'truncated']),
			array_merge($good, ['startTime' => 30000, 'endTime' => 29000]),                    // ends before it starts
			array_merge($good, ['startTime' => 40000, 'mode' => 'sometimes']),
			array_merge($good, ['startTime' => 50000, 'status' => 'lost']),
			array_merge($good, ['startTime' => 1000, 'endTime' => 1000 + 49 * 3600 * 1000]),   // longer than two days
			array_merge($good, ['startTime' => 60000, 'unit' => 'accelerometer']),            // not collected
		];
		$this->assertSame(2, $this->state(['windows' => $list])['recorded']['windows']);
		$this->assertSame(0, $this->state(['windows' => [$good]])['recorded']['windows'], 'a window reported again is not stored again');
		$this->assertSame(2, $this->rows('sensor_windows'));
		$row = CollectedDataDb::connection()->query('SELECT mode, start_time, end_time, questionnaire_id, prompt_time, entry_id, status FROM sensor_windows WHERE start_time = 10000')->fetch();
		$this->assertSame(['response', 10000, 70000, 3, 9000, '1731772800123', 'complete'],
			[$row['mode'], (int) $row['start_time'], (int) $row['end_time'], (int) $row['questionnaire_id'], (int) $row['prompt_time'], $row['entry_id'], $row['status']]);
	}

	function test_a_participant_who_left_or_is_not_enrolled_is_refused_like_the_data_endpoint() {
		$this->assertSame('Unknown participant', json_decode((function() {
			Main::$defaultPostInput = json_encode(['studyId' => self::STUDY, 'userId' => 'stranger', 'serverVersion' => Main::SERVER_VERSION]);
			ob_start();
			require DIR_BASE . '/api/phone_sensing_state.php';
			return ob_get_clean();
		})(), true)['error']);

		mkdir(PathsFS::folderWithdrawn(self::STUDY), 0777, true);
		file_put_contents(PathsFS::fileWithdrawn(self::STUDY, 'alice'), '1');
		$this->assertSame('withdrawn', $this->state()['status']);
	}

	function test_erasing_a_participant_or_a_study_removes_the_consent_records_too() {
		$this->state([
			'consent' => [['unit' => 'activity', 'state' => 'on', 'changedAt' => 1000]],
			'deviceState' => [['unit' => 'activity', 'tier' => 'gms']],
			'windows' => [['unit' => 'activity', 'mode' => 'response', 'startTime' => 1000, 'endTime' => 2000, 'status' => 'complete']],
		]);
		$removed = CollectedDataDb::deleteParticipantData(self::STUDY, 'alice');
		foreach(['sensor_consent', 'sensor_device_state', 'sensor_windows'] as $table)
			$this->assertSame(1, $removed[$table] ?? 0, $table);

		$this->state(['consent' => [['unit' => 'activity', 'state' => 'on', 'changedAt' => 1000]]]);
		CollectedDataDb::deleteStudyData(self::STUDY, true);
		$this->assertSame(0, $this->rows('sensor_consent'));
	}
}
