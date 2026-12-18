import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

// The Google Play build is the app without the call-log and background-location permissions. These tests keep its manifests, its build
// types and the sensors that depend on it in step, so that a change to one cannot quietly put a restricted permission back.

const APP = fileURLToPath(new URL('../../../android-app/android/app/', import.meta.url));
const read = (rel: string): string => readFileSync(APP + rel, 'utf8');
const RESTRICTED = ['android.permission.READ_CALL_LOG', 'android.permission.ACCESS_BACKGROUND_LOCATION'];

test('the main manifest declares the restricted permissions (every other build keeps them)', () => {
  const main = read('src/main/AndroidManifest.xml');
  for (const p of RESTRICTED) assert.match(main, new RegExp(`<uses-permission android:name="${p}"`), p);
});

test('both Play manifests remove exactly those permissions, and only the debug one allows cleartext', () => {
  for (const file of ['src/play/AndroidManifest.xml', 'src/debugPlay/AndroidManifest.xml']) {
    const xml = read(file);
    const removed = [...xml.matchAll(/<uses-permission android:name="([^"]+)" tools:node="remove"/g)].map((m) => m[1]).sort();
    assert.deepEqual(removed, [...RESTRICTED].sort(), file);
  }
  assert.match(read('src/debugPlay/AndroidManifest.xml'), /usesCleartextTraffic="true"/);
  assert.doesNotMatch(read('src/play/AndroidManifest.xml'), /usesCleartext/, 'a release build must never allow plain http');
});

test('only the Play build types are Play builds, and the existing build types and CI task are untouched', () => {
  const gradle = read('build.gradle');
  assert.match(gradle, /buildConfigField "boolean", "PLAY_BUILD", "false"/, 'the default is not a Play build');
  for (const type of ['debugPlay', 'releasePlay']) {
    const block = new RegExp(`${type} \\{[^}]*buildConfigField "boolean", "PLAY_BUILD", "true"`, 's');
    assert.match(gradle, block, type);
  }
  assert.doesNotMatch(read('../../scripts/build.sh'), /Play/, 'scripts/build.sh builds the normal variants only');
});

test('the sensors that need the restricted permissions consult Distribution', () => {
  const sensing = 'src/main/java/org/iemabot/app/sensing/';
  assert.match(read(sensing + 'CallsProvider.java'), /Distribution\.callLog\(\)/);
  assert.match(read(sensing + 'LocationProvider.java'), /Distribution\.backgroundLocation\(\)/);
  assert.match(read(sensing + 'WifiProvider.java'), /Distribution\.backgroundLocation\(\)/);
  assert.match(read(sensing + 'PhoneSensingPlugin.java'), /Distribution\.callLog\(\).*Distribution\.backgroundLocation\(\)/s);
});
