import { test } from 'node:test';
import assert from 'node:assert/strict';
import * as sensing from './phoneSensing.ts';
import type { EsmiraStudy } from '../types';

// In the browser there is no Capacitor and no PhoneSensing plugin. The study may still ask for every sensor; nothing may throw,
// wait or change what the participant sees.
const study = { id: 7, questionnaires: [], phoneSensingLight: true, phoneSensingActivity: true, phoneSensingAccelerometer: true, phoneSensingUsage: 'both', phoneSensingBattery: true } as unknown as EsmiraStudy;

test('every call of the sensing layer is a harmless no-op without the Android app', async () => {
  assert.equal((globalThis as { Capacitor?: unknown }).Capacitor, undefined);
  assert.equal(await sensing.configurePhoneSensing({ server: '/', study, userId: 'alice', accessKey: '', promptTimes: [1, 2] }), null);
  assert.equal(await sensing.phoneSensingStatus(), null);
  assert.equal(await sensing.requestActivityPermission(), null);
  assert.equal(await sensing.openUsageAccessSettings(), false);
  assert.equal(await sensing.recordPromptEvent(study, 'opened', 1, 'Morning'), undefined);
  assert.equal(await sensing.cancelPhoneSensing(), undefined);
  assert.equal(await sensing.sensingUnits(), null);
  assert.equal(await sensing.setSensingConsent('battery', true), null);
  assert.equal(await sensing.requestSensingPermission('location'), null);
  assert.equal(await sensing.chooseUploadNetwork(sensing.sensingSettings(study)!, 7, 'alice', true), null);
});

test('the study can ask for sensors without the web app having any of the state the phone reports', () => {
  assert.deepEqual(sensing.missingPermissions(sensing.sensingSettings(study), null), { activity: false, usage: false });
});
