---
title: "Phone sensing"
sidebar_label: "Phone sensing"
description: "Ambient light, activity recognition, accelerometer windows and app usage collected by the Android app, how they reach the server and what the researcher downloads."
---

# Phone sensing

<span className="status status--partial">Partial</span> implemented in the Android app, server and admin · not yet verified on real devices · fork-only

Studies can collect context from the participant's phone around their questionnaires. Only the iEMAbot
**Android app** does this. The web app and iOS have no access to these sensors, so participants using them
are not affected. Researchers turn each sensor on in the study's **Phone sensing** panel.

| Setting (study JSON) | What the phone collects | Android permission | File |
| --- | --- | --- | --- |
| `phoneSensingLight` | Ambient light (lux, median over about a second) when a questionnaire is opened and when it is submitted | none | `prompts.csv` |
| `phoneSensingActivity` | Google Activity Recognition transitions: entering or leaving *still*, *walking*, *running*, *on bicycle*, *in vehicle*, recorded all the time. The activity at each prompt also goes into `prompts.csv` | *Physical activity* (runtime dialog, Android 10+), Google Play services | `activity.csv` |
| `phoneSensingAccelerometer` | Raw accelerometer (x, y, z in m/s², including gravity) from `phoneSensingAccelBeforeMin` before each scheduled prompt until `phoneSensingAccelAfterMin` after it, and while a questionnaire is open. `phoneSensingAccelHz` samples per second (default 20) | none (foreground service with a notification) | `accelerometer.csv` |
| `phoneSensingUsage` = `daily` | Foreground time and launches per app (package name) and local day; screen-on time, screen-ons and unlocks per day | *Usage access* (the participant switches it on in Android's settings) | `usage_daily.csv`, `screen_daily.csv` |
| `phoneSensingUsage` = `events` | Every app coming to the foreground or leaving it, screen on/off, lock/unlock, shutdown/startup | *Usage access* | `usage_events.csv` |
| `phoneSensingUsage` = `both` | Both of the above | *Usage access* | all three |
| `phoneSensingBattery` | Charge level in percent with the charging state, power source (ac, usb, wireless, dock) and Android's battery saver, as a proxy for phone use. One row about every 15 minutes while the window is open | none | `battery.csv` |
| `phoneSensingLight` with a `continuous` or `availability` window | Ambient light (lux, median over about 1.5 s) every `phoneSensingLightMinutes` minutes (default 5), besides the readings at questionnaire open and submit | none | `light.csv` |
| `phoneSensingScreen` | Screen on, screen off, locked and unlocked events, only from inside a recording window | *Usage access* | `screen.csv` |
| `phoneSensingSteps` | The phone's step counter and the steps since the previous reading, every 15 minutes | *Physical activity* (Android 10+) | `steps.csv` |
| `phoneSensingLocation` | A position fix (latitude, longitude, accuracy, altitude, speed, bearing, provider) every `phoneSensingLocationMinutes` minutes (default 5); rounded to about 100 m with `phoneSensingLocationCoarse` | *Location*; *Allow all the time* for background recording | `location.csv` |
| `phoneSensingWifi` | One row per Wi-Fi access point seen in a scan (a per-participant hash of its address, never its name; signal; frequency; connected or not), every `phoneSensingWifiMinutes` minutes (default 15) | *Location*; *Allow all the time* for background recording | `wifi.csv` |
| `phoneSensingCalls` | One row per call that overlapped a recording window: start, duration, direction and a per-participant hash of the number; no names, no content | *Call log* | `calls.csv` |

Activity recognition is the battery-friendly way to know what happened **before, during and after** each prompt:
it runs continuously, so the timeline around every prompt is in `activity.csv`. The raw accelerometer only records
in windows around prompts, uses more battery and data, and needs Android to show a notification while it records.
A prompt the phone cannot know in advance (a sensor-triggered or server-sent nudge) has no "before" window: the
recording starts when the questionnaire is opened.

## Consent and recording windows

<span className="status status--partial">Partial</span> server side, database, downloads and the web app's behaviour are in place; the Android app's settings menu and collection, and the study editor controls, follow.

Each sensor is a **unit** (`light`, `activity`, `accelerometer`, `usage`, `battery`, `screen`, `steps`, `location`, `wifi`, `calls`). A unit is collected when its setting is on (`phoneSensingLight`, `phoneSensingActivity`, `phoneSensingAccelerometer`, `phoneSensingUsage`, `phoneSensingBattery`, `phoneSensingScreen`, `phoneSensingSteps`, `phoneSensingLocation`, `phoneSensingWifi`, `phoneSensingCalls`). Two more study settings say how:

| Study field | Values | Meaning |
| --- | --- | --- |
| `phoneSensingOptional` | a list of units, e.g. `["activity", "battery"]` | **Optional**: collected only while the participant has the sensor switched on in the app's settings; until they decide it stays off. A unit not in the list is **required**: collected from everyone and shown locked in the app's settings. |
| `phoneSensingWindowLight`, `phoneSensingWindowActivity`, ... `phoneSensingWindowCalls` (one per unit) | `continuous`, `availability`, `response`, or empty | When the sensor records. `continuous`: all day. `availability`: from the signal until the questionnaire can no longer be answered. `response`: from opening the questionnaire until it is submitted or closed. Empty keeps what the app did before windows existed (light `response`, accelerometer `availability`, the others `continuous`). |

Studies that set none of this behave exactly as before. A continuous raw accelerometer is very large (at 20 samples per second about 1.7 million samples a day); the editor's estimate will warn about it.

The app tells the server about the participant's choices and its sensors through `api/phone_sensing_state.php`
(`{studyId, userId, accessKey, deviceToken, serverVersion, appVersion, deviceModel, osVersion, consent, deviceState, windows}`, every list optional; `deviceModel` and `osVersion` are optional text, see [Which phone](#which-phone)):

- `consent`: `[{unit, state: "on" | "off", changedAt}]`. Appended to `sensor_consent`. A choice is identified by its unit, time and state, so one sent again is stored once and two with the same time both stay; the newest `changedAt` is the current choice. The time is stored as the phone sent it (a phone clock up to a day ahead is accepted, anything further, zero or missing is not recorded). Units the study requires or does not collect are returned in `ignored`.
- `deviceState`: `[{unit, tier, permission, batteryOpt, lastSampleAt}]`, replacing the previous report of that unit.
- `windows`: `[{unit, mode, startTime, endTime, questionnaireId, promptTime, entryId, status}]` for windows that are over, kept only if the sensor was allowed to record when the window began. `status` is `complete`, `truncated` (the phone stopped early: battery saver, revoked permission, reboot) or `abandoned` (questionnaire closed unanswered). A window with no rows in the data is a quiet window; a window that was never reported is a gap.

Each request is written in one transaction. The answer lists, per collected unit, the study's consent mode and window and whether it may record now. The app uses it to show the settings, never to switch a sensor on: only the participant does that.

**Consent is judged by when a row was recorded, not when it is uploaded.** `phone_sensing.php` keeps the rows of a batch that were taken while their sensor was allowed to record (a required sensor always; an optional one from each "on" to the next "off"). Data taken while the participant had a sensor on is kept if they switch it off before the upload; data taken before they switched it on or after they switched it off is dropped. Daily summaries have no time and count when the sensor has ever been on. In `prompts` rows each column is kept only if its own sensor was on (`light_lux`: light; `activity`, `activity_since`: activity). When nothing in a batch qualifies the answer is `not_consented` and the app deletes the batch. The app sends its consent changes before it uploads data, so the server knows the choice by then. Each batch may carry `source` (the provider tier), `appVersion`, `specVersion` and `windowMode`, kept in `sensor_batches`.

A participant id acts like a password in ESMira, so whoever holds it can change that participant's consent, as they can already send their answers. Collection on the phone never depends on the server's say-so.

**Web app.** The web app cannot sense any of this in the background and does not try: the sensing layer is a no-op there, nothing in a questionnaire waits for it, and a study that collects sensors never stops a web participant from taking part. So that these participants do not look like missing data, the web app tells the server once a day that each collected sensor is `unavailable` (sensor state tier `unavailable`, permission `none`), which shows in `device_state.csv`.

The researcher's download also contains `consent.csv`, `windows.csv` and `device_state.csv` (all participants, columns below), next to the per-stream folders. All of this is stored in both database engines (SQLite and MySQL) and removed with the participant or the study.

## The sensors and how they are read

The app picks, per phone, the best way each sensor can be read (its **tier**) and sends it with every batch as `source` (`gms` = Google Play services, `platform` = Android's own interfaces, `raw` = the most basic way, `none` = the phone cannot do it). The sensor state (`device_state.csv`) shows the tier and any missing permission, so a researcher can tell why a participant has little data.

### Which phone

Every batch and every sensor-state report also says which phone sent it, as two short texts: `deviceModel` (manufacturer and model, for example `samsung SM-A528B` or `Google Pixel 7 Pro`) and `osVersion` (`Android 14 (API 34)`). They come from `android.os.Build`, the same for every phone of that kind: **no serial number, IMEI or Android ID is read**. They are stored as `device_model` and `os_version` on each `sensor_batches` row (so data from a participant who changes phone mid-study stays traceable to the phone that took it) and on `sensor_device_state` (the phone behind the latest report; a report that leaves them out, from an older app, keeps the values on record). The server keeps letters and digits, spaces and `_ . + - ( )`, cuts the model to 64 and the version to 32 characters, and stores nothing for anything else. They appear in `device_state.csv` and let a researcher compare, for example, how often sensors stop on one manufacturer's phones.

- **Motion** (`activity`). Tier `gms`: Google activity recognition reports *still*, *walking*, *running*, *on bicycle*, *in vehicle*. Without Play services (or when its registration is refused) it falls back to `platform`: the phone's step counter is read about once a minute and the steps per minute give *still* (under 30), *walking* (30 to 150) or *running* (150 and above), with the stationary and motion trigger sensors as a hint. A phone with no step counter uses `raw`: a 5-second accelerometer sample each minute, classified by its variance. The last two cannot tell cycling or vehicle travel and are less accurate, and the `raw` tier shows Android's short "sensing" notification every minute. The thresholds are estimates, not validated against labelled data.
- **Location**. Tier `gms`: Google's fused location at balanced power; `platform`: Android's own fused provider (Android 12+) or the network provider; `raw`: GPS plus the passive provider (the `provider` column says `gps` or `passive`). Positions are delivered to the app even when it is closed, every `phoneSensingLocationMinutes` minutes. With `phoneSensingLocationCoarse` they are rounded to about 100 m, accuracy is never reported better than 100 m and altitude, speed and bearing are left empty. A fix taken before the recording window began is dropped. Outside a `response` window the participant must choose *Allow all the time* on Android's settings page, which Google Play treats as a restricted permission.
- **Wi-Fi access points**. Every `phoneSensingWifiMinutes` minutes the newest Wi-Fi scan is read and up to the 60 strongest access points are recorded: a keyed hash of each address, signal in dBm, frequency in MHz and whether the phone is connected to it. Names and real addresses never leave the phone; the key is random per device, so participants cannot be matched. Android allows only a few scans per two minutes in the foreground and about one per half hour in the background, so a cached scan is often reused and never recorded twice. Nothing is recorded while the phone's location switch is off; precise location (and background location outside a `response` window) must be granted.
- **Calls**. One row per call that overlapped a recording window: start, duration in seconds, direction and a keyed hash of the number (`unknown` for a withheld number). No names, saved contacts or content are read. It is read after the fact, so only calls from after the participant agreed are included. The call-log permission is restricted on Google Play, so this sensor suits sideloaded and F-Droid builds.
- **Screen and app usage**. Screen on/off and lock/unlock events (stream `screen`) and app foreground/background events (package names only, `usage_events`) are read from Android's usage statistics after the fact, only for what happened inside a recording window and, for optional sensors, after the participant agreed. Android keeps these events about a week, so a phone offline for longer loses the oldest ones. Daily totals (`usage_daily`, `screen_daily`) are produced only with a `continuous` window, because a total for a part-recorded day would mislead.
- **Steps**. The phone's cumulative step counter and the steps since the previous reading, every 15 minutes (empty for the first reading and after a reboot). Phones without a step counter record nothing (tier `none`).
- **Battery**. Charge level, charging state, power source and battery saver every 15 minutes, with no permission.
- **Light**. In the default `response` window the readings are the `light_lux` of the prompts; in `continuous` and `availability` windows the lux (median over about 1.5 s) is also recorded every `phoneSensingLightMinutes` minutes.

Readings are taken from alarms and background rounds, so they can be late or missing when the manufacturer's battery saver or Android's Doze delays them. On Android 12 and 12L the participant may have to allow exact alarms in Android's settings.

**Tested** on an Android 15 emulator against a real server (Google Play services present): the join and consent flow, sensor state and tiers, battery, light, Wi-Fi, screen events, calls (a call from before consent was left out, one made while the sensor was off was never recorded, one after switching it back on was), motion response windows, the Settings menu, and these fallbacks (debug builds can force a tier): **location on the `platform` tier** (Android's own fused provider, rows with `provider` `fused`, one a minute) and **motion on the `raw` tier** (accelerometer bursts: `still`, then `running` when the emulated sensor was shaken, then `still` again, as exit and enter rows). Google's location (`gms`) delivered a fix, but only once on the emulator. **Steps and motion tier 2** were run end to end on the emulator with a *simulated* step counter (a debug build can read the counter from a file, because the emulator has no step-counter sensor): the step readings (first reading and after a simulated restart with an empty `steps`, then the difference between two readings) and the motion classifications from the step cadence (`still`, `walking`, `running`, `walking`, `still` as the simulated rate went up and down, all `source: platform`) reached the server correctly. What that does not test is the real step-counter sensor itself, and the thresholds against real walking. **Not tested on any device:** reading the real step counter, Google's activity recognition producing transitions, location while moving, and manufacturer battery savers. The step-cadence thresholds are estimates.

A study that collects sensors needs an informed-consent text: the participant is registered with the server when they consent, and the app sends nothing before that.

## The Google Play build

Google Play restricts two permissions this app can use: reading the call log (`READ_CALL_LOG`) and location while the app is closed (`ACCESS_BACKGROUND_LOCATION`). So the app has a second kind of build for Google Play (Gradle build types `debugPlay` and `releasePlay`, for example `./gradlew bundleReleasePlay`), made from the same code without those two permissions. The normal build, which the server publishes and the F-Droid repository serves, keeps them, and so does everything that builds it (CI, `scripts/build.sh`).

In the Google Play build:

- **Calls** are unavailable. Nothing is asked for and nothing is recorded.
- **Location and Wi-Fi** record only in a `response` window (while the participant has the questionnaire open), which needs no background permission. In a `continuous` or `availability` window they are unavailable.
- Everything else is the same.

**Tested** on an Android 15 emulator: the Play APKs contain neither permission (the normal build still has both), a normal build's manifest and CI task are unchanged, calls and all-day location and Wi-Fi report as unavailable with nothing to grant, a `response` window records Wi-Fi, and location records in a `response` window on the GPS tier without any background permission. On that emulator Android's own fused provider and Google's location delivered no fix in a `response` window, in the normal build as well as in the Play build (it delivered fixes in one earlier all-day run), so those two tiers have no response-window result yet; this needs a real phone.

A sensor that cannot work in a build shows as unavailable in the participant's Settings and as tier `none` in `device_state.csv`, with nothing to grant. A study meant for Google Play should use a `response` window for location and Wi-Fi and leave calls out. Before submitting, Google also asks for declarations for other things this app uses (usage access, exact alarms, the `health` foreground service); check Google's current policy, since exact alarms in particular are restricted to some kinds of apps.

## On the phone

The web layer (`web-pwa/src/lib/phoneSensing.ts`) passes the study's settings and the upcoming prompt times
(the same 7-day plan the reminders use) to the `PhoneSensing` Capacitor plugin on every app start, after each
questionnaire and when the app returns to the foreground. It reports each opened, submitted or abandoned
questionnaire. When participants enter the study, the app shows Android's *Physical activity* dialog if the
study needs it and explains Usage access. The **Phone sensing** tile in the menu shows what is collected,
whether each sensor works, and buttons for any missing permission.

The native side (`android-app/.../sensing/`):

- **Light**: the light sensor is read in the foreground when a questionnaire is opened or submitted.
- **Activity**: `ActivityRecognition.requestActivityTransitionUpdates`, delivered to a broadcast receiver even when
  the app is closed. The registration is renewed on app start, after a reboot or app update, and in every upload round.
- **Accelerometer**: an exact alarm at the start of each window starts a short foreground service
  (type `health`, partial wake lock), which stops by itself at the end of the window.
- **Usage**: `UsageStatsManager.queryEvents`, read afterwards by the upload worker. Daily rows are computed from the
  events (an in-app switch between activities of the same app is not a new launch) and written once the day is over.
  Collection starts when usage was first enabled on the device, never earlier. Android keeps the raw events for
  about a week.
- **Upload**: rows are queued as JSON lines in the app's private storage and uploaded about every hour while online
  (WorkManager), one gzip-compressed request per batch of at most about 400 kB.
- **Upload network** (`phoneSensingUploadNetwork`, set under **Upload over** in the study's Phone sensing panel):
  `any` sends over any connection; `wifi_preferred` (the default) holds batches back on a metered network (mobile
  data, or a Wi-Fi Android treats as metered such as a phone hotspot) until the oldest one has waited
  `phoneSensingWifiFallbackHours` (default 24, 1–168), then sends everything; `wifi_only` never uses a metered
  network. Held back, the app also queues a round that runs as soon as an unmetered network is there. With
  `phoneSensingParticipantNetwork` (default on) the participant can switch **Wait for Wi-Fi** in the app's Phone
  sensing panel, choosing between `any` and `wifi_preferred` (not offered with `wifi_only`); the choice is kept on
  the phone. Collection itself never waits for the network. Questionnaire answers are not affected: they are
  always sent over any connection.

Activity recognition uses Google Play services (`play-services-location`), the app's only Google dependency.
Without Play services that sensor is reported as unavailable and everything else still works.

## Server

`api/phone_sensing.php` accepts `{studyId, userId, accessKey, serverVersion, stream, batchId, rows}`, optionally
gzip-compressed. It checks the access key, that the participant has enrolled (their `joined` event arrived) and has
not left the study, and that the study collects that stream. `backend/PhoneSensingStore.php` then writes the rows
to the main SQLite store (see [SQLite store](../sqlite-store.md)): prompt records, activity transitions and app usage as
one `sensor_data` row each, raw accelerometer samples as compressed chunks in `sensor_chunks` (below). There are **no CSV files**
for phone sensing: the database is the only place the data is kept, so it is written whether or not the
`sqlite_enabled` setting is on, and a database error fails the request so the app sends the batch again. Each batch
is recorded in `sensor_batches` in the same transaction, so a batch the app sends again after a lost response is
recognised and not stored twice; the admin panel's per-stream overview also comes from there.

Answers to the app:

| Status | Meaning | The app |
| --- | --- | --- |
| `ok` / `duplicate` | stored (now or earlier) | deletes the batch |
| `disabled` | the study does not collect this stream (any more) | deletes the batch |
| `not_consented` | the study collects it but the participant has switched that sensor off | deletes the batch |
| `rejected` | malformed rows | deletes the batch |
| `withdrawn` | the participant left the study | stops all sensing and deletes everything queued |
| error | e.g. enrolment not on the server yet | keeps the batch and tries again |

Researchers download everything as `phone_sensing.zip` from the Phone sensing panel or the data page. The zip is
generated from the database on each download: one folder per stream, one CSV per participant (server's CSV
delimiter, columns below). The panel also shows how many participants have sent each stream.

When the raw accelerometer is switched on, the panel shows a warning with an estimate of the data it will produce:
samples and server storage per prompt, per participant and day (plus the participant's mobile data for the upload),
and for the whole study. Prompts per day start from the study's scheduled signal times, days from the longest
questionnaire period (30 if none); both and the number of participants can be adjusted for the estimate and are not
saved. It uses measured sizes: about 4 bytes per sample in the database (5 in the estimate, for noisier real data),
about 10 bytes per sample uploaded.

## Accelerometer chunks

A row per accelerometer sample would cost about 155 bytes. Instead, each upload batch (up to about 10,000 samples)
becomes one row of `sensor_chunks` with `start_time`, `end_time`, `sample_count`, `encoding` and the samples in `data`,
about 4 bytes per sample. Encoding `d1` (`backend/AccelerometerCodec.php`): raw deflate of unsigned LEB128 varints:
the sample count, then all time deltas in ms (the first absolute), then all x, all y and all z deltas in units of
0.001 m/s², every delta zigzag-encoded and relative to the previous sample. 0.001 m/s² is finer than phone
accelerometers resolve (about 0.002 m/s²), so nothing measurable is lost. To read the samples outside the server,
use the download or decode the blob as described (a few lines of Python or R).

## Columns of the download

All times are epoch milliseconds; dates are the phone's local `YYYY-MM-DD`.

| File | Columns |
| --- | --- |
| `prompts.csv` | `userId`, `time`, `event` (`opened` / `submitted` / `closed`), `questionnaire_id`, `questionnaire`, `light_lux`, `activity`, `activity_since` |
| `activity.csv` | `userId`, `time`, `activity`, `transition` (`enter` / `exit`) |
| `accelerometer.csv` | `userId`, `time`, `x`, `y`, `z` |
| `usage_daily.csv` | `userId`, `date`, `package`, `foreground_ms`, `launches` |
| `screen_daily.csv` | `userId`, `date`, `screen_on_ms`, `screen_on_count`, `unlocks`, `observed_ms` (less than a day on the first day) |
| `usage_events.csv` | `userId`, `time`, `package`, `event` (`app_foreground`, `app_background`, `screen_on`, `screen_off`, `locked`, `unlocked`, `shutdown`, `startup`) |
| `battery.csv` | `userId`, `time`, `level` (0-100), `charging` (0/1), `plugged` (`ac`, `usb`, `wireless`, `dock` or empty), `power_save` (0/1) |
| `light.csv` | `userId`, `time`, `lux` |
| `screen.csv` | `userId`, `time`, `event` (`screen_on`, `screen_off`, `locked`, `unlocked`) |
| `steps.csv` | `userId`, `time`, `steps` (since the previous row; empty for the first row and after a reboot), `counter` (the phone's step counter since its last restart) |
| `location.csv` | `userId`, `time`, `lat`, `lon`, `accuracy_m`, `altitude_m`, `speed_ms`, `bearing`, `provider` (`fused`, `gps`, `network`, `passive`); altitude, speed and bearing are empty for coarse locations |
| `wifi.csv` | `userId`, `time`, `ap` (hash of the access point's address), `rssi` (dBm), `frequency` (MHz), `connected` (0/1) |
| `calls.csv` | `userId`, `time` (start of the call), `duration_s`, `direction` (`incoming`, `outgoing`, `missed`, `rejected`, `blocked`, `voicemail`), `contact` (hash of the number, `unknown` for a withheld number) |
| `consent.csv` | `userId`, `unit`, `state` (`on` / `off`), `reason`, `changed_at`, `app_version`: every switch, oldest first per unit |
| `windows.csv` | `userId`, `unit`, `mode`, `start_time`, `end_time`, `questionnaire_id`, `prompt_time` (0 when not scheduled), `entry_id`, `status` |
| `device_state.csv` | `userId`, `unit`, `tier`, `permission`, `battery_opt`, `last_sample_at`, `updated_at`, `device_model`, `os_version`: the latest report per sensor, with the phone that sent it (empty for apps that do not send it) |

## Limits

- Not yet verified on real devices. Manufacturers' battery savers (Xiaomi, Huawei, Samsung and others) can delay or
  block the alarms and the hourly upload.
- Light readings depend on where the phone's sensor is pointing (a phone in a pocket reads close to 0) and are not
  calibrated across models. Compare them within a participant.
- If the participant does not open the app for a week, the prompt plan runs out and no new accelerometer windows are
  scheduled, just like the on-device reminders.
- The data is not used for triggers or charts.
- The raw accelerometer is by far the largest stream: at 20 samples per second, a 20-minute window is 24,000
  samples, about 100 kB in the database. 100 participants with 5 prompts a day for 30 days come to about 1.5 GB.
  Lower the rate or the window if storage matters (see the estimate in the panel).
- Mention what is collected in the informed consent. Google Play requires a prominent disclosure for usage access
  and declarations for the `health` foreground service and activity recognition.
