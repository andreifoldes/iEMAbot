<?php
declare(strict_types=1);

namespace backend;

use backend\fileSystem\PathsFS;
use backend\participants\ParticipantDeviceLock;
use Throwable;

/**
 * The checks every request of the native app's phone sensing has to pass, shared by api/phone_sensing.php (data) and
 * api/phone_sensing_state.php (consent, sensor state, windows), so they cannot drift apart: the study exists and is not
 * locked, the access key fits, a participant who left is told so, the device holds the participant id, and the participant has
 * enrolled (their `joined` event has arrived).
 */
class PhoneSensingRequest {
	/**
	 * The request body of the app's sensing endpoints as an array: the app compresses every body (Content-Encoding: gzip), and plain
	 * JSON is accepted as well. Null when the body cannot be read as a JSON object.
	 */
	public static function body(): ?array {
		$raw = Main::getRawPostInput();
		if(stripos($_SERVER['HTTP_CONTENT_ENCODING'] ?? '', 'gzip') !== false) {
			$raw = @gzdecode($raw);
			if($raw === false)
				return null;
		}
		$json = json_decode($raw, true);
		return is_array($json) ? $json : null;
	}

	/**
	 * @param array $json the decoded request body (studyId, userId, accessKey, deviceToken)
	 * @return array{0: ?array, 1: ?string} [the study as an array, null] when the request may go on, otherwise [null, the response to send]
	 * @throws Throwable on a server fault (the caller reports it and answers "Internal server error")
	 */
	public static function authorize($dataStore, int $studyId, string $userId, array $json): array {
		$studyStore = $dataStore->getStudyStore();
		if($studyStore->isLocked($studyId))
			return [null, JsonOutput::error('This study is locked')];
		try {
			$study = json_decode($studyStore->getStudyConfigAsJson($studyId), true);
		}
		catch(Throwable $e) {
			$study = null; // unknown study id: a client error, not a server fault
		}
		if(!is_array($study))
			return [null, JsonOutput::error('Study not found')];

		$accessKeys = $dataStore->getStudyMetadataStore($studyId)->getAccessKeys();
		if(sizeof($accessKeys) && !SecretCompare::inList($accessKeys, strtolower(trim((string) ($json['accessKey'] ?? '')))))
			return [null, JsonOutput::error('Wrong accessKey')];

		// A participant who left the study is told so whichever device asks (before the device lock, which a device left behind
		// would otherwise answer first: it would never learn that sensing has to stop).
		if(file_exists(PathsFS::fileWithdrawn($studyId, $userId)))
			return [null, JsonOutput::successObj(['stored' => 0, 'status' => 'withdrawn'])];
		if(ParticipantDeviceLock::refusal($studyId, $userId, ParticipantDeviceLock::cleanToken($json['deviceToken'] ?? null)) !== null)
			return [null, JsonOutput::successObj(['stored' => 0, 'status' => 'other_device'])];
		// Only enrolled participants: the `joined` dataset creates this record. Until it arrives the app retries.
		if(!file_exists(PathsFS::fileUserData($studyId, $userId)))
			return [null, JsonOutput::error('Unknown participant')];

		return [$study, null];
	}
}
