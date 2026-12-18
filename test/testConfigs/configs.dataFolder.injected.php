<?php
require_once 'variables.php';
require_once __DIR__ . '/TestDb.php';
return array_merge([
	'dataFolder_path' => TEST_DATA_FOLDER .'esmira_data/',
], \testConfigs\TestDb::configs());
