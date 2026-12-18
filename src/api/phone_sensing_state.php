<?php

use backend\Configs;
use backend\JsonOutput;
use backend\Main;
use backend\PhoneSensingPolicy;
use backend\PhoneSensingRequest;
use backend\PhoneSensingState;

require_once dirname(__FILE__, 2) .'/backend/autoload.php';

/**
 * What the native Android app tells the server about phone sensing besides the data itself: the participant's consent
 * choices, how each sensor is doing, and the recording windows that are over (see PhoneSensingPolicy and PhoneSensingState).
 *
 * POST {studyId, userId, accessKey?, deviceToken?, serverVersion, appVersion?, deviceModel?, osVersion?,
 *       consent?: [{unit, state: "on"|"off", changedAt}],
 *       deviceState?: [{unit, tier, permission, batteryOpt, lastSampleAt}],
 *       windows?: [{unit, mode, startTime, endTime, questionnaireId, promptTime, entryId, status}]}
 *   All three lists are optional; sending none just asks for the server's view. Everything is idempotent: after a lost
 *   response the app sends the same lists again.
 *   deviceModel / osVersion name the phone ("samsung SM-A528B", "Android 14 (API 34)"); they are kept with the sensor state. A request
 *   without them (an older app) leaves what is on record alone.
 * Response dataset: {recorded: {consent, deviceState, windows}, ignored: [unit, ...], units: {unit: {consent, window, on}}}
 *   ignored: units in `consent` that the study does not let the participant switch (required or not collected).
 *   units: what the study collects and whether each may record now, for the app to settle on.
 *   Like phone_sensing.php it answers `{stored: 0, status: "withdrawn" | "other_device"}` when the participant left or another
 *   device holds the id; any error means keep it, try later.
 */

$dataStore = Configs::getDataStore();
if(!$dataStore->isReady()) {
	echo JsonOutput::error('Server is not ready.');
	return;
}

$json = PhoneSensingRequest::body(); // gzip-compressed by the app
if($json === null || !isset($json['userId'], $json['studyId'], $json['serverVersion'])) {
	echo JsonOutput::error('Missing data');
	return;
}
if($json['serverVersion'] < Main::ACCEPTED_SERVER_VERSION) {
	echo JsonOutput::error('This app is outdated. Aborting');
	return;
}

$userId = (string) $json['userId'];
$studyId = (int) $json['studyId'];
if($studyId <= 0 || $userId === '' || !Main::strictCheckInput($userId)) {
	echo JsonOutput::error('Missing data');
	return;
}

try {
	[$study, $refusal] = PhoneSensingRequest::authorize($dataStore, $studyId, $userId, $json);
	if($refusal !== null) {
		echo $refusal;
		return;
	}

	$appVersion = PhoneSensingState::token($json['appVersion'] ?? '');
	$consent = PhoneSensingState::recordConsent($study, $studyId, $userId, $json['consent'] ?? [], $appVersion);
	$deviceState = PhoneSensingState::saveDeviceState($study, $studyId, $userId, $json['deviceState'] ?? [],
		PhoneSensingState::label($json['deviceModel'] ?? '', 64), PhoneSensingState::label($json['osVersion'] ?? '', 32));
	$windows = PhoneSensingState::recordWindows($study, $studyId, $userId, $json['windows'] ?? []);

	echo JsonOutput::successObj([
		'recorded' => ['consent' => $consent['recorded'], 'deviceState' => $deviceState, 'windows' => $windows],
		'ignored' => $consent['ignored'],
		'units' => (object) PhoneSensingPolicy::summary($study, $studyId, $userId),
	]);
}
catch(Throwable $e) {
	Main::reportError($e);
	echo JsonOutput::error('Internal server error');
}
