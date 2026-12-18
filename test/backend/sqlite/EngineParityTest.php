<?php

namespace backend\sqlite;

use backend\Configs;
use backend\fileSystem\PathsFS;
use backend\Paths;
use testConfigs\TestDb;

require_once __DIR__ . '/../../autoload.php';
require_once __DIR__ . '/QuestionTypeIntegrityTest.php'; // FakeFileUploader

/**
 * The same participants, answers and files go through the real server code twice in one process, once into SQLite and once into
 * MySQL, and everything that was stored must be the same: every row, every file's bytes and checksum, and the researcher's
 * downloads character for character. Covers all 28 input types, audio and image uploads, and keystroke dynamics (the paradata).
 * Needs a MySQL server (ESMIRA_TEST_DB=mysql).
 */
class EngineParityTest extends SqliteIntegrityTestCase {
	protected function setUp(): void {
		if(!TestDb::isMysql())
			$this->markTestSkipped('MySQL only');
	}

	protected function tearDown(): void {
		self::tearDownAfterClass();
	}

	/** @return array<string, mixed> everything a leg stored, without the moments the server stamped */
	private function leg(string $engine): array {
		self::setUpBeforeClass();
		Configs::resetConfig(array_merge(Configs::getAll(), ['db_driver' => $engine, 'dataset_server_timeout' => 0]));
		CollectedDataDb::reset();
		$this->assertSame($engine, CollectedDataDb::dialect()->name());

		$fixtures = QuestionTypeFixtures::all();
		$inputs = [['name' => 'free_text', 'responseType' => 'text_input']];
		$sent = ['free_text' => "😀 Ünïcödé 日本語, \"quotes\"; semi\nline"];
		foreach($fixtures as $type => $fixture) {
			$inputs[] = QuestionTypeFixtures::inputFor($type, $fixture, "t_$type");
			$sent += QuestionTypeFixtures::named($fixture['sent'], "t_$type");
		}
		$this->createQuestionnaireStudy($inputs);
		$this->assertAccepted($this->sendQuestionnaire($sent, 1, 'participant-1', '1730000000000'));

		$id = (string) self::QUESTIONNAIRE;
		$entryId = (int) $this->csvRows($id)[0]['entryId'];
		foreach($fixtures as $type => $fixture)
			if(isset($fixture['media']))
				$this->uploadMedia($fixture['media'][0], "t_$type", $entryId, $fixture['sent']['{n}']);

		$this->assertAccepted($this->sendQuestionnaire(['free_text' => 'second participant', 't_slider' => 3], 2, 'Participant-2 ', '1730000001000'));
		$this->assertAccepted($this->sendQuestionnaire(['free_text' => 'same participant, other case'], 3, 'participant-2', '1730000002000'));

		$pdo = CollectedDataDb::connection();
		$responses = [];
		foreach($pdo->query('SELECT id, kind, study_id, questionnaire_id, user_id, entry_id, response_time, data FROM responses ORDER BY id')->fetchAll() as $row) {
			$data = array_diff_key(json_decode($row['data'], true), self::STAMPS);
			ksort($data);
			$responses[] = array_map('strval', array_diff_key($row, ['data' => 1])) + ['data' => $data];
		}
		$media = [];
		foreach($pdo->query('SELECT study_id, user_id, identifier, media_type, filename, size_bytes, sha256, content FROM media ORDER BY filename')->fetchAll() as $row) {
			$row['content'] = bin2hex((string) $row['content']);
			$media[] = array_map('strval', $row);
		}
		return [
			'responses' => $responses,
			'media' => $media,
			'questionnaire download' => $this->withoutStamps($this->exportFromDatabase($id)),
			'events download' => $this->withoutStamps($this->exportFromDatabase(PathsFS::FILENAME_EVENTS)),
		];
	}

	/** The server writes the moment of the upload into every row; two runs cannot share it. Everything else must match. */
	const STAMPS = ['uploaded' => 1, 'uploaded_formatted' => 1];

	/** A download as rows (column => value) without the stamps, so the comparison names the column that differs. */
	private function withoutStamps(string $csv): array {
		$delimiter = Configs::get('csv_delimiter');
		$lines = array_values(array_filter(explode("\n", $csv), fn($line) => trim($line) !== ''));
		$header = str_getcsv(array_shift($lines), $delimiter, '"', '');
		return array_map(
			fn($line) => array_diff_key(array_combine($header, array_pad(str_getcsv($line, $delimiter, '"', ''), count($header), '')), self::STAMPS),
			$lines
		);
	}

	private function uploadMedia(string $kind, string $name, int $entry, int $identifier): void {
		$bytes = "media:$kind:$name\0\1\2" . hash('sha256', "$kind$name", true);
		\backend\Configs::getDataStore()->getResponsesStore()->uploadFile(self::STUDY, self::USER, $identifier, new FakeFileUploader($bytes));
		$target = [
			'image' => Paths::fileImageFromData(self::STUDY, self::USER, $entry, $name),
			'audio' => Paths::fileAudioFromData(self::STUDY, self::USER, $entry, $name),
			'keystrokes' => Paths::fileKeystrokesFromData(self::STUDY, self::USER, $entry, $name),
		][$kind];
		$this->assertSame($bytes, file_get_contents($target), "$kind file of $name");
	}

	public function test_everything_stored_in_mysql_is_what_sqlite_stores() {
		$sqlite = $this->leg('sqlite');
		$mysql = $this->leg('mysql');

		$this->assertGreaterThanOrEqual(4, count($sqlite['responses']), 'questionnaire rows and events were stored');
		$kinds = array_column($sqlite['media'], 'media_type');
		foreach(['audio', 'images', 'keystrokes'] as $kind)
			$this->assertContains($kind, $kinds, "the scenario stores $kind");
		$this->assertCount(3, array_unique(array_column($sqlite['responses'], 'user_id')), 'Participant-2 with a trailing space and participant-2 are different participants');

		foreach(['responses', 'media', 'questionnaire download', 'events download'] as $part)
			$this->assertSame($sqlite[$part], $mysql[$part], "$part differ between SQLite and MySQL");
	}
}
