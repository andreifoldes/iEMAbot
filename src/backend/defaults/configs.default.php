<?php

return [
	'dataStore' => 'backend\fileSystem\DataStoreFS',
	'max_blocked_seconds_for_login' => 1800, //the maximum seconds a user can be blocked for login when a wrong password was provided
	'user_input_max_length' => 4000,
	'number_of_saved_days_in_server_statistics' => 14,
	'max_msgs_per_user' => 100,
	'max_possible_backups_per_day' => 1000, //should never be reached. Mainly there to prevent too many backups in case of a bug
	'max_filesize_for_uploads' => 100000000, //100mb
	'dataset_server_timeout' => 1000, //milliseconds between received datasets (per user) or the server will decline them (excludes quit event)
	'statistics_timed_storage_max_entries' => 2000, //number of separate entries in timed statistics; higher numbers leads to bigger files for statistics and higher performance impact when adding new values too statistics (and can also lag the statistic charts)
	'statistics_per_data_storage_max_entries' => 2000, //number of kept entries in data statistics; If there are more entries, the oldest ones will be deleted; higher numbers leads to bigger files for statistics and higher performance impact when adding new values too statistics (and can also lag the statistic charts)
	'statistics_cache_max_processed_entries' => 1500, //number of entries loaded from cache into statistics. If cache is higher, additional entries will be ignored and processed next time
	'smallest_timed_distance' => 675, //11min in seconds, needs to multiply into ONE_DAY (86400). Will be doubled when there are more entries than statistics_timed_storage_max_entries. All values inside this timeframe will be merged. A higher timeframe decreases the number of data that has to be saved into statistics
	
	// content in the about page is loaded from our server to make sure it is always up to date:
	'url_about_esmira_host' => 'esmira.kl.ac.at',
	'url_about_esmira_json_location' => '/documents/about/langs/%s.json',
	
	'csv_delimiter' => ';',
	
	// Everything collected from participants is stored in a SQLite database in the data folder (esmira_data/iemabot.sqlite), which is the only copy of the
	// answers (CSV exists only as the export of it). Answers and wearable data are stored whatever this says; it switches the best-effort extras
	// (push events, client info, messages, media metadata, the nightly snapshot copy) off.
	'sqlite_enabled' => true,
	'sqlite_media_content_max_bytes' => 16000000, //files larger than this keep only metadata + checksum in the database (the file stays on disk)
	'sqlite_store_media_content' => true, //also keep a copy of uploaded images/audio/keystroke logs as BLOBs. The files stay on disk either way; set to false to keep only metadata and a checksum in the database
	
	// Which database holds the collected data: 'sqlite' (default, the file above) or 'mysql' (Azure Database for MySQL 8.4, see docs "MySQL backend").
	// The MySQL password is never a config value in git: set the ESMIRA_MYSQL_PASSWORD environment variable (or ESMIRA_MYSQL_PASSWORD_FILE).
	'db_driver' => 'sqlite',
	'mysql_host' => '',
	'mysql_port' => 3306,
	'mysql_database' => '',
	'mysql_user' => '',
	'mysql_ssl' => 'required', //required: encrypted, certificate and host name not checked (private endpoint reached by IP) | verify: also checks the certificate against mysql_ssl_ca | off
	'mysql_ssl_ca' => '', //path to the CA certificate file, for mysql_ssl = verify

	'serverName' => ['en' => ''], //_ is the default language. All alternative languages need to be added via language-code (langCodes needs to be updates as well)
	'defaultLang' => 'en',
	'langCodes' => ['en'], //will be used for privacyPolicy, legal and servername. The optional languages of the UI are hardcoded and will not be influenced by this value
	// Lets the ESMira Android app (Capacitor WebView, origin https://localhost) call the participant API. Off by default; see backend/Cors.php
	'native_app_cors' => false,
	// Participants' "Send error report" messages can also be filed as GitHub issues; set the repository and token with cli/github_issues_setup.php
	'github_issues_repo' => '', //owner/name
	'github_issues_labels' => ['participant-report'],
	'webOnlyMode' => false //when true, iOS/Android-only features are greyed out in the admin (web PWA only deployment)
];