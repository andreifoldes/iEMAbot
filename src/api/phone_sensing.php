<?php

use backend\Configs;
use backend\exceptions\CriticalException;
use backend\JsonOutput;
use backend\Main;
use backend\PhoneSensingPolicy;
use backend\PhoneSensingRequest;
use backend\PhoneSensingState;
use backend\PhoneSensingStore;

require_once dirname(__FILE__, 2) .'/backend/autoload.php';

/**
 * Upload of phone sensing data by the native Android app's background job (see PhoneSensingStore for
 * the streams and their columns). One request carries one batch of one stream.
 *
 * POST {studyId, userId, accessKey?, serverVersion, stream, batchId, rows: [[...], ...], source?, appVersion?, specVersion?, windowMode?,
 *       deviceModel?, osVersion?}
 *   deviceModel / osVersion name the phone that took the batch ("samsung SM-A528B", "Android 14 (API 34)"); stored with it.
 *   The body may be gzip-compressed (Content-Encoding: gzip); accelerometer batches are large.
 *   batchId  unique per batch on the device: a batch whose response was lost and that is sent again is
 *            acknowledged without being stored twice.
 * Response dataset: {stored, status}
 *   status `ok` | `duplicate`: the batch is on the server, the app deletes it.
 *   status `disabled`: the study does not collect this stream (any more), the app deletes the batch.
 *   status `not_consented`: none of the rows was recorded while the participant had the sensor on (an optional sensor), the app
 *                            deletes the batch. Rows taken while it was on are kept even if it was switched off before the upload.
 *                            The app sends its consent changes (phone_sensing_state.php) before it uploads data.
 *   status `rejected`: malformed rows (see `reason`), the app deletes the batch.
 *   status `withdrawn`: the participant has left the study, the app stops sensing and deletes everything.
 * Any error (e.g. the participant's enrolment has not reached the server yet) means: keep it, try later.
 */

$dataStore = Configs::getDataStore();
if(!$dataStore->isReady()) {
	echo JsonOutput::error('Server is not ready.');
	return;
}

$json = PhoneSensingRequest::body();
if($json === null || !isset($json['userId'], $json['studyId'], $json['serverVersion'], $json['stream'], $json['batchId'], $json['rows'])) {
	echo JsonOutput::error('Missing data');
	return;
}
if($json['serverVersion'] < Main::ACCEPTED_SERVER_VERSION) {
	echo JsonOutput::error('This app is outdated. Aborting');
	return;
}

$userId = (string) $json['userId'];
$studyId = (int) $json['studyId'];
$stream = (string) $json['stream'];
$batchId = (string) $json['batchId'];
if($studyId <= 0 || $userId === '' || !Main::strictCheckInput($userId) || !isset(PhoneSensingStore::STREAMS[$stream])
	|| !preg_match('/^[A-Za-z0-9_.\-]{1,100}$/', $batchId)) {
	echo JsonOutput::error('Missing data');
	return;
}

try {
	[$study, $refusal] = PhoneSensingRequest::authorize($dataStore, $studyId, $userId, $json);
	if($refusal !== null) {
		echo $refusal;
		return;
	}
	if(!PhoneSensingStore::streamEnabled($study, $stream)) {
		echo JsonOutput::successObj(['stored' => 0, 'status' => 'disabled']);
		return;
	}
	try {
		$rows = PhoneSensingStore::validateRows($stream, $json['rows']);
	}
	catch(CriticalException $e) {
		// Sending it again would not help: tell the app to drop it instead of retrying forever.
		echo JsonOutput::successObj(['stored' => 0, 'status' => 'rejected', 'reason' => $e->getMessage()]);
		return;
	}
	// The study collects it, but only what was recorded while the participant had the sensor on may be kept (consent is judged
	// by when a row was taken, not when it is uploaded). Nothing left: the app drops the batch.
	if($rows) {
		$rows = PhoneSensingPolicy::allowedRows($study, $studyId, $userId, $stream, $rows);
		if(!$rows) {
			echo JsonOutput::successObj(['stored' => 0, 'status' => 'not_consented']);
			return;
		}
	}
	// Where the data came from (provider tier, app and row-format version) and which recording window the study asked for;
	// optional, older apps send none of it.
	$meta = [
		'source' => PhoneSensingState::token($json['source'] ?? ''),
		'appVersion' => PhoneSensingState::token($json['appVersion'] ?? ''),
		'deviceModel' => PhoneSensingState::label($json['deviceModel'] ?? '', 64),
		'osVersion' => PhoneSensingState::label($json['osVersion'] ?? '', 32),
		'specVersion' => max(0, min(1000, (int) ($json['specVersion'] ?? 0))),
		'windowMode' => in_array($json['windowMode'] ?? null, PhoneSensingPolicy::WINDOW_MODES, true) ? $json['windowMode'] : '',
	];
	$stored = PhoneSensingStore::storeBatch($studyId, $userId, $stream, $batchId, $rows, $meta);
	echo JsonOutput::successObj($stored === null ? ['stored' => 0, 'status' => 'duplicate'] : ['stored' => $stored, 'status' => 'ok']);
}
catch(Throwable $e) {
	Main::reportError($e);
	echo JsonOutput::error('Internal server error');
}
