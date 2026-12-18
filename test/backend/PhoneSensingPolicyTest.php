<?php

namespace backend;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../autoload.php';

/** The parts of PhoneSensingPolicy that depend on the study settings only (the participant's choices are in api/PhoneSensingStateTest). */
class PhoneSensingPolicyTest extends TestCase {
	function test_a_study_from_before_consent_and_windows_behaves_as_it_did() {
		$study = ['phoneSensingLight' => true, 'phoneSensingAccelerometer' => true, 'phoneSensingUsage' => 'both'];
		foreach(['light', 'accelerometer', 'usage'] as $unit)
			$this->assertSame('required', PhoneSensingPolicy::consentMode($study, $unit), $unit);
		$this->assertSame('off', PhoneSensingPolicy::consentMode($study, 'activity'));
		$this->assertSame('response', PhoneSensingPolicy::windowMode($study, 'light'));
		$this->assertSame('availability', PhoneSensingPolicy::windowMode($study, 'accelerometer'));
		$this->assertSame('continuous', PhoneSensingPolicy::windowMode($study, 'usage'));
	}

	function test_battery_is_a_unit_with_its_own_setting_and_records_all_day_by_default() {
		$this->assertSame('off', PhoneSensingPolicy::consentMode([], 'battery'));
		$this->assertSame('required', PhoneSensingPolicy::consentMode(['phoneSensingBattery' => true], 'battery'));
		$this->assertSame('optional', PhoneSensingPolicy::consentMode(['phoneSensingBattery' => true, 'phoneSensingOptional' => ['battery']], 'battery'));
		$this->assertSame('continuous', PhoneSensingPolicy::windowMode(['phoneSensingBattery' => true], 'battery'));
		$this->assertSame('response', PhoneSensingPolicy::windowMode(['phoneSensingWindowBattery' => 'response'], 'battery'));
		$this->assertSame(['battery'], PhoneSensingPolicy::unitsOfStream('battery'));
	}

	function test_consent_is_optional_only_when_the_study_says_so_and_collects_the_unit() {
		$study = ['phoneSensingActivity' => true, 'phoneSensingOptional' => ['activity', 'light', 'nonsense']];
		$this->assertSame('optional', PhoneSensingPolicy::consentMode($study, 'activity'));
		$this->assertSame('off', PhoneSensingPolicy::consentMode($study, 'light'), 'an unused unit stays off');
		$this->assertSame('required', PhoneSensingPolicy::consentMode(['phoneSensingActivity' => true, 'phoneSensingOptional' => 'activity'], 'activity'));
		$this->assertSame('required', PhoneSensingPolicy::consentMode(['phoneSensingActivity' => true, 'phoneSensingOptional' => ['usage']], 'activity'));
	}

	function test_the_window_comes_from_the_study_and_a_bad_value_falls_back_to_the_default() {
		$study = ['phoneSensingWindowLight' => 'continuous', 'phoneSensingWindowActivity' => 'availability', 'phoneSensingWindowUsage' => 'weekly', 'phoneSensingWindowAccelerometer' => 5, 'phoneSensingWindowBattery' => ''];
		$this->assertSame('continuous', PhoneSensingPolicy::windowMode($study, 'light'));
		$this->assertSame('availability', PhoneSensingPolicy::windowMode($study, 'activity'));
		$this->assertSame('continuous', PhoneSensingPolicy::windowMode($study, 'usage'));
		$this->assertSame('availability', PhoneSensingPolicy::windowMode($study, 'accelerometer'));
		$this->assertSame('continuous', PhoneSensingPolicy::windowMode($study, 'battery'), 'empty means the default');
		$this->assertSame(['continuous', 'availability', 'response'], PhoneSensingPolicy::WINDOW_MODES);
	}

	function test_every_stream_belongs_to_a_unit_and_every_unit_to_known_streams() {
		foreach(array_keys(PhoneSensingStore::STREAMS) as $stream)
			$this->assertNotSame([], PhoneSensingPolicy::unitsOfStream($stream), $stream);
		foreach(PhoneSensingPolicy::UNITS as $unit => $def) {
			$this->assertContains($def['default_window'], PhoneSensingPolicy::WINDOW_MODES, $unit);
			foreach($def['streams'] as $stream)
				$this->assertArrayHasKey($stream, PhoneSensingStore::STREAMS, "$unit: $stream");
		}
		$this->assertSame(['light', 'activity', 'accelerometer'], PhoneSensingPolicy::unitsOfStream('prompts'));
	}
}
