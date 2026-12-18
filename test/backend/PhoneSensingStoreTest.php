<?php

namespace backend;

use backend\exceptions\CriticalException;
use backend\sqlite\CollectedDataDb;
use testConfigs\BaseDataFolderTestSetup;

require_once __DIR__ . '/../autoload.php';

class PhoneSensingStoreTest extends BaseDataFolderTestSetup {
	const STUDY = 6161;

	protected function setUp(): void {
		self::setUpBeforeClass();
		CollectedDataDb::reset();
		$this->createEmptyStudy(self::STUDY);
	}

	private function sensorRows(): array {
		return CollectedDataDb::connection()
			->query('SELECT user_id, stream, sample_time, local_date, label, data FROM sensor_data ORDER BY stream, sample_time, label')
			->fetchAll();
	}

	function test_streams_follow_the_study_settings() {
		$this->assertFalse(PhoneSensingStore::anyEnabled([]));
		$this->assertFalse(PhoneSensingStore::anyEnabled(['phoneSensingUsage' => 'bogus']));

		$light = ['phoneSensingLight' => true];
		$this->assertTrue(PhoneSensingStore::streamEnabled($light, 'prompts'));
		$this->assertFalse(PhoneSensingStore::streamEnabled($light, 'activity'));

		$this->assertTrue(PhoneSensingStore::streamEnabled(['phoneSensingAccelerometer' => true], 'prompts'));
		$this->assertTrue(PhoneSensingStore::streamEnabled(['phoneSensingAccelerometer' => true], 'accelerometer'));

		$daily = ['phoneSensingUsage' => 'daily'];
		$this->assertTrue(PhoneSensingStore::streamEnabled($daily, 'usage_daily'));
		$this->assertTrue(PhoneSensingStore::streamEnabled($daily, 'screen_daily'));
		$this->assertFalse(PhoneSensingStore::streamEnabled($daily, 'usage_events'));
		$this->assertFalse(PhoneSensingStore::streamEnabled($daily, 'prompts'));
		$this->assertTrue(PhoneSensingStore::streamEnabled(['phoneSensingUsage' => 'both'], 'usage_events'));
		$this->assertFalse(PhoneSensingStore::streamEnabled($daily, 'unknown'));

		$this->assertFalse(PhoneSensingStore::streamEnabled($daily, 'battery'));
		$this->assertTrue(PhoneSensingStore::streamEnabled(['phoneSensingBattery' => true], 'battery'));
		$this->assertFalse(PhoneSensingStore::streamEnabled(['phoneSensingBattery' => true], 'prompts'));
	}

	function test_every_stream_has_a_unit_and_a_setting_that_switches_it_on() {
		$settings = ['prompts' => 'phoneSensingLight', 'light' => 'phoneSensingLight', 'activity' => 'phoneSensingActivity', 'accelerometer' => 'phoneSensingAccelerometer',
			'battery' => 'phoneSensingBattery', 'screen' => 'phoneSensingScreen', 'steps' => 'phoneSensingSteps', 'location' => 'phoneSensingLocation',
			'wifi' => 'phoneSensingWifi', 'calls' => 'phoneSensingCalls'];
		foreach($settings as $stream => $setting) {
			$this->assertTrue(PhoneSensingStore::streamEnabled([$setting => true], $stream), $stream);
			$this->assertFalse(PhoneSensingStore::streamEnabled([], $stream), $stream);
			$this->assertNotSame([], PhoneSensingPolicy::unitsOfStream($stream), $stream);
		}
		$this->assertSame([], array_diff(array_keys(PhoneSensingStore::STREAMS), array_keys($settings), ['usage_daily', 'screen_daily', 'usage_events']));
	}

	/** @dataProvider readings */
	function test_new_streams_accept_good_rows_and_refuse_broken_ones(string $stream, array $good, array $bad) {
		$this->assertCount(1, PhoneSensingStore::validateRows($stream, [$good]));
		foreach($bad as $row) {
			try {
				PhoneSensingStore::validateRows($stream, [$row]);
				$this->fail("$stream accepted " . json_encode($row));
			}
			catch(CriticalException $e) {
				$this->assertSame('Malformed row', $e->getMessage());
			}
		}
	}

	static function readings(): array {
		return [
			'light' => ['light', [1000, 120.5], [[1000, -1], [1000, 'bright']]],
			'steps' => ['steps', [1000, 42, 10234], [[1000, 42, -5], [1000, 42, 'many']]],
			'steps, first row after a reboot' => ['steps', [1000, '', 10234], []],
			'location' => ['location', [1000, 51.2433, -0.5897, 12.5, 60, 1.2, 270, 'fused'], [
				[1000, 91, 0, 5, '', '', '', 'gps'], [1000, 51, 181, 5, '', '', '', 'gps'], [1000, 'north', 0, 5, '', '', '', 'gps'], [1000, 51, 0, -1, '', '', '', 'gps'],
			]],
			'location, only the fix' => ['location', [1000, 51.2, -0.5, '', '', '', '', 'network'], []],
			'wifi' => ['wifi', [1000, 'a1b2c3d4e5f60718', -67, 2437, 1], [[1000, 'a1', 5, 2437, 0], [1000, 'a1', 'strong', 2437, 0], [1000, 'a1', -67, -1, 0]]],
			'calls' => ['calls', [1000, 125, 'incoming', '9f8e7d6c5b4a3921'], [[1000, -3, 'incoming', 'x'], [1000, 'long', 'incoming', 'x']]],
		];
	}

	function test_new_streams_are_stored_once_per_distinguishing_label() {
		$wifi = PhoneSensingStore::validateRows('wifi', [[1000, 'aa', -60, 2412, 0], [1000, 'bb', -70, 5180, 1]]);
		$this->assertSame(2, PhoneSensingStore::storeBatch(self::STUDY, 'alice', 'wifi', 'w1', $wifi));
		$location = PhoneSensingStore::validateRows('location', [[1000, 51.2, -0.5, 10, '', '', '', 'gps'], [1000, 51.3, -0.4, 40, '', '', '', 'network']]);
		$this->assertSame(2, PhoneSensingStore::storeBatch(self::STUDY, 'alice', 'location', 'l1', $location));
		$calls = PhoneSensingStore::validateRows('calls', [[2000, 60, 'incoming', 'cc'], [2000, 90, 'outgoing', 'cc']]);
		$this->assertSame(2, PhoneSensingStore::storeBatch(self::STUDY, 'alice', 'calls', 'c1', $calls));
		$this->assertSame(['calls' => 2, 'location' => 2, 'wifi' => 2], $this->streamCounts());
	}

	private function streamCounts(): array {
		$out = [];
		foreach(CollectedDataDb::connection()->query('SELECT stream, COUNT(*) AS n FROM sensor_data WHERE study_id = ' . self::STUDY . ' GROUP BY stream ORDER BY stream')->fetchAll() as $row)
			$out[$row['stream']] = (int) $row['n'];
		return $out;
	}

	function test_battery_rows_need_a_percentage() {
		$this->assertSame([['1000', '87', '1', 'usb', '0']], PhoneSensingStore::validateRows('battery', [[1000, 87, true, 'usb', false]]));
		foreach([[1000, 101, 0, '', 0], [1000, -1, 0, '', 0], [1000, 'full', 0, '', 0], [1000, null, 0, '', 0]] as $bad) {
			try {
				PhoneSensingStore::validateRows('battery', [$bad]);
				$this->fail('accepted ' . json_encode($bad));
			}
			catch(CriticalException $e) {
				$this->assertSame('Malformed row', $e->getMessage());
			}
		}
	}

	function test_battery_rows_are_stored_and_exported_like_the_other_streams() {
		$rows = PhoneSensingStore::validateRows('battery', [[1000, 87, 0, '', 0], [2000, 86, 1, 'ac', 1]]);
		$this->assertSame(2, PhoneSensingStore::storeBatch(self::STUDY, 'alice', 'battery', 'bat1', $rows));
		$this->assertNull(PhoneSensingStore::storeBatch(self::STUDY, 'alice', 'battery', 'bat1', $rows));
		$h = fopen('php://memory', 'w+');
		PhoneSensingStore::exportCsv(self::STUDY, 'alice', 'battery', $h);
		rewind($h);
		$delimiter = \backend\Configs::get('csv_delimiter') ?: ';';
		$line = fn(array $values) => implode($delimiter, array_map(fn($v) => '"' . $v . '"', $values)) . "\n";
		$this->assertSame(
			$line(['userId', 'time', 'level', 'charging', 'plugged', 'power_save'])
			. $line(['alice', '1000', '87', '0', '', '0'])
			. $line(['alice', '2000', '86', '1', 'ac', '1']),
			stream_get_contents($h));
	}

	function test_validateRows_checks_shape_and_cleans_values() {
		$rows = PhoneSensingStore::validateRows('activity', [[1000, "walk\ning", true], [2000, 'still', null]]);
		$this->assertSame([['1000', 'walk ing', '1'], ['2000', 'still', '']], $rows);

		foreach([
			['accelerometer', [[1000, 'x', 9.8, 0]]], // chunked streams are numbers only
			['activity', [[1000, 'still']]],          // too few columns
			['activity', [[1000, 'still', ['x']]]],   // nested value
			['activity', 'nope'],
			['nope', [[1]]],
		] as [$stream, $bad]) {
			try {
				PhoneSensingStore::validateRows($stream, $bad);
				$this->fail("accepted $stream " . json_encode($bad));
			}
			catch(CriticalException $e) {
				$this->assertNotEmpty($e->getMessage());
			}
		}
	}

	function test_storeBatch_skips_a_resent_batch_and_exports_csv() {
		$rows = PhoneSensingStore::validateRows('accelerometer', [[1050, 0.2, 9.7, 0.1], [1000, 0.1, 9.8, 0.2]]);
		$this->assertSame(2, PhoneSensingStore::storeBatch(self::STUDY, 'alice', 'accelerometer', 'b1', $rows));
		$this->assertNull(PhoneSensingStore::storeBatch(self::STUDY, 'alice', 'accelerometer', 'b1', $rows));
		// The same id in another stream is another batch.
		$this->assertSame(1, PhoneSensingStore::storeBatch(self::STUDY, 'alice', 'activity', 'b1', PhoneSensingStore::validateRows('activity', [[1000, 'still', 'enter']])));
		// Accelerometer samples are one compressed chunk, not a row each.
		$this->assertCount(1, $this->sensorRows());
		$chunks = CollectedDataDb::connection()->query('SELECT start_time, end_time, sample_count, encoding FROM sensor_chunks')->fetchAll();
		$this->assertSame([['start_time' => 1000, 'end_time' => 1050, 'sample_count' => 2, 'encoding' => 'd1']], $chunks);

		$handle = fopen('php://memory', 'w+');
		PhoneSensingStore::exportCsv(self::STUDY, 'alice', 'accelerometer', $handle);
		rewind($handle);
		$this->assertSame(
			"\"userId\";\"time\";\"x\";\"y\";\"z\"\n\"alice\";\"1000\";\"0.1\";\"9.8\";\"0.2\"\n\"alice\";\"1050\";\"0.2\";\"9.7\";\"0.1\"\n",
			stream_get_contents($handle)
		);

		$overview = PhoneSensingStore::overview(self::STUDY);
		$this->assertSame(1, $overview['accelerometer']['participants']);
		$this->assertSame(1, $overview['activity']['participants']);
		$this->assertSame(0, $overview['usage_daily']['participants']);
		$this->assertNull($overview['usage_daily']['lastUpload']);
		$this->assertSame([['user_id' => 'alice', 'stream' => 'accelerometer'], ['user_id' => 'alice', 'stream' => 'activity']],
			PhoneSensingStore::participantStreams(self::STUDY));
		$this->assertSame([], glob(\backend\fileSystem\PathsFS::folderStudies() . self::STUDY . '/.phone_sensing*') ?: []); // no files besides the database
	}

	function test_daily_rows_round_trip_through_the_export() {
		PhoneSensingStore::storeBatch(self::STUDY, 'bob', 'screen_daily', 'b1',
			PhoneSensingStore::validateRows('screen_daily', [['2026-10-24', 3600000, 12, 30, 86400000]]));
		$handle = fopen('php://memory', 'w+');
		PhoneSensingStore::exportCsv(self::STUDY, 'bob', 'screen_daily', $handle);
		rewind($handle);
		$lines = explode("\n", trim(stream_get_contents($handle)));
		$this->assertSame('"bob";"2026-10-24";"3600000";"12";"30";"86400000"', $lines[1]);
	}

	function test_sqliteRow_maps_each_stream() {
		$this->assertSame([1000, '', 'walking enter', '{"activity":"walking","transition":"enter"}'],
			PhoneSensingStore::sqliteRow('activity', ['1000', 'walking', 'enter']));
		$this->assertSame([0, '2026-10-24', 'com.example', '{"package":"com.example","foreground_ms":"61000","launches":"3"}'],
			PhoneSensingStore::sqliteRow('usage_daily', ['2026-10-24', 'com.example', '61000', '3']));
		$this->assertSame([5, '', 'com.example app_foreground', '{"package":"com.example","event":"app_foreground"}'],
			PhoneSensingStore::sqliteRow('usage_events', ['5', 'com.example', 'app_foreground']));
		$this->assertSame([7, '', '', '{"x":"0.1","y":"9.8","z":"0"}'],
			PhoneSensingStore::sqliteRow('accelerometer', ['7', '0.1', '9.8', '0']));
		$this->assertNull(PhoneSensingStore::sqliteRow('accelerometer', ['7']));
		$this->assertNull(PhoneSensingStore::sqliteRow('nope', ['7']));
	}

	function test_stored_batches_go_into_the_sensor_table_and_study_deletion_removes_them() {
		PhoneSensingStore::storeBatch(self::STUDY, 'alice', 'usage_daily', 'b1',
			PhoneSensingStore::validateRows('usage_daily', [['2026-10-24', 'com.a', 1000, 1], ['2026-10-24', 'com.b', 2000, 2]]));
		PhoneSensingStore::storeBatch(self::STUDY, 'alice', 'prompts', 'b2',
			PhoneSensingStore::validateRows('prompts', [[5000, 'opened', 3, 'Morning', '120.5', 'still', 4000]]));

		$rows = $this->sensorRows();
		$this->assertCount(3, $rows);
		$this->assertSame(['user_id' => 'alice', 'stream' => 'prompts', 'sample_time' => 5000, 'local_date' => '', 'label' => 'opened',
			'data' => '{"event":"opened","questionnaire_id":"3","questionnaire":"Morning","light_lux":"120.5","activity":"still","activity_since":"4000"}'], $rows[0]);
		$this->assertSame(['com.a', 'com.b'], array_column(array_slice($rows, 1), 'label'));

		CollectedDataDb::deleteStudyData(self::STUDY, true);
		$this->assertCount(0, $this->sensorRows());
		$this->assertSame(0, PhoneSensingStore::overview(self::STUDY)['prompts']['participants']);
	}

	function test_download_zip_is_generated_from_the_database() {
		PhoneSensingStore::storeBatch(self::STUDY, 'alice', 'activity', 'b1', PhoneSensingStore::validateRows('activity', [[1000, 'still', 'enter']]));
		PhoneSensingStore::storeBatch(self::STUDY, 'bob', 'usage_daily', 'b1', PhoneSensingStore::validateRows('usage_daily', [['2026-10-24', 'com.a', 5, 1]]));
		$study = ['phoneSensingActivity' => true, 'phoneSensingOptional' => ['activity']];
		PhoneSensingState::recordConsent($study, self::STUDY, 'alice', [['unit' => 'activity', 'state' => 'on', 'changedAt' => 900]], '1.4.0');
		PhoneSensingState::saveDeviceState($study, self::STUDY, 'alice', [['unit' => 'activity', 'tier' => 'gms', 'permission' => 'granted']], 'Google Pixel 7 Pro', 'Android 15 (API 35)');
		PhoneSensingState::recordWindows($study, self::STUDY, 'alice', [['unit' => 'activity', 'mode' => 'response', 'startTime' => 1000, 'endTime' => 2000, 'status' => 'complete']]);
		$_GET['study_id'] = self::STUDY;
		$this->login();
		$this->addPermission('read', self::STUDY);

		ob_start();
		(new \backend\admin\features\readPermission\GetPhoneSensingDataZip())->execAndOutput();
		$zipFile = tempnam(sys_get_temp_dir(), 'test_zip');
		file_put_contents($zipFile, ob_get_clean());
		$zip = new \ZipArchive();
		$this->assertTrue($zip->open($zipFile));
		$names = [];
		for($i = 0; $i < $zip->numFiles; ++$i)
			$names[] = $zip->getNameIndex($i);
		sort($names);
		$this->assertSame(['activity/' . Paths::makeUrlFriendly('alice') . '.csv', 'consent.csv', 'device_state.csv', 'usage_daily/' . Paths::makeUrlFriendly('bob') . '.csv', 'windows.csv'], $names);
		$this->assertStringContainsString('"alice";"1000";"still";"enter"', $zip->getFromName($names[0]));
		$this->assertStringContainsString("\"userId\";\"unit\";\"state\";\"reason\";\"changed_at\";\"app_version\"\n\"alice\";\"activity\";\"on\";\"participant\";\"900\";\"1.4.0\"\n", $zip->getFromName('consent.csv'));
		$this->assertStringContainsString('"alice";"activity";"gms";"granted";"";"0"', $zip->getFromName('device_state.csv'));
		$this->assertStringContainsString('"last_sample_at";"updated_at";"device_model";"os_version"', $zip->getFromName('device_state.csv'), 'the download names the phone columns');
		$this->assertStringContainsString('"Google Pixel 7 Pro";"Android 15 (API 35)"', $zip->getFromName('device_state.csv'));
		$this->assertStringContainsString('"alice";"activity";"response";"1000";"2000";"0";"0";"";"complete"', $zip->getFromName('windows.csv'));
		$zip->close();
		unlink($zipFile);
	}
}
