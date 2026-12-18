import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import {
  SENSING_UNITS, WINDOW_MODES, DEFAULT_WINDOW, sensingPlan, unavailableUnits, sensingBlocksParticipation,
} from './sensingCapabilities.ts';
import type { EsmiraStudy } from '../types';

const study = (extra: Partial<EsmiraStudy> = {}): EsmiraStudy => ({ id: 7, questionnaires: [], ...extra } as EsmiraStudy);

test('a study that senses nothing has no plan on either platform', () => {
  for (const platform of ['web', 'native'] as const) {
    assert.deepEqual(sensingPlan(null, platform), { units: [] });
    assert.deepEqual(sensingPlan(study(), platform), { units: [] });
    assert.deepEqual(sensingPlan(study({ phoneSensingUsage: 'bogus' }), platform), { units: [] });
  }
  // nothing leaves the device in a local-only study, so nothing is asked of the phone either
  assert.deepEqual(sensingPlan(study({ phoneSensingLight: true, webLocalOnly: true }), 'native'), { units: [] });
});

test('the plan lists what the study collects with consent and window, defaults for what it leaves empty', () => {
  const s = study({
    phoneSensingLight: true, phoneSensingActivity: true, phoneSensingUsage: 'events', phoneSensingBattery: true,
    phoneSensingOptional: ['activity', 'battery', 'nonsense'],
    phoneSensingWindowLight: 'continuous', phoneSensingWindowActivity: 'weekly', phoneSensingWindowBattery: 'response',
  });
  assert.deepEqual(sensingPlan(s, 'native').units, [
    { unit: 'light', consent: 'required', window: 'continuous', available: true },
    { unit: 'activity', consent: 'optional', window: 'continuous', available: true }, // 'weekly' is not a window: the default
    { unit: 'usage', consent: 'required', window: 'continuous', available: true },
    { unit: 'battery', consent: 'optional', window: 'response', available: true },
  ]);
  // an unused unit stays out even when listed as optional
  assert.equal(sensingPlan(study({ phoneSensingOptional: ['light'] }), 'native').units.length, 0);
});

test('a study from before consent and windows plans exactly what the app used to do', () => {
  const s = study({ phoneSensingLight: true, phoneSensingAccelerometer: true });
  assert.deepEqual(sensingPlan(s, 'native').units.map((u) => [u.unit, u.consent, u.window]), [
    ['light', 'required', 'response'], ['accelerometer', 'required', 'availability'],
  ]);
});

test('the web app can sense none of it, and that never keeps anyone from taking part', () => {
  const s = study({ phoneSensingLight: true, phoneSensingActivity: true, phoneSensingBattery: true });
  const web = sensingPlan(s, 'web');
  assert.deepEqual(unavailableUnits(web), ['light', 'activity', 'battery']);
  assert.ok(web.units.every((u) => !u.available));
  assert.equal(sensingBlocksParticipation(web), false);
  assert.deepEqual(unavailableUnits(sensingPlan(s, 'native')), []);
  assert.equal(sensingBlocksParticipation(sensingPlan(s, 'native')), false);
});

// ---- the rules are the server's: read backend/PhoneSensingPolicy.php and compare ----

const policy = readFileSync(fileURLToPath(new URL('../../../src/backend/PhoneSensingPolicy.php', import.meta.url)), 'utf8');

test('same units, defaults and window modes as backend/PhoneSensingPolicy.php', () => {
  const units = [...policy.matchAll(/^\s*'(\w+)'\s*=>\s*\['default_window'\s*=>\s*'(\w+)'/gm)].map((m) => [m[1], m[2]]);
  assert.deepEqual(units.map(([u]) => u), [...SENSING_UNITS]);
  for (const [unit, window] of units) assert.equal(DEFAULT_WINDOW[unit as keyof typeof DEFAULT_WINDOW], window, unit);
  const modes = /const WINDOW_MODES = \[([^\]]*)\]/.exec(policy)?.[1].match(/'(\w+)'/g)?.map((m) => m.replaceAll("'", ''));
  assert.deepEqual(modes, [...WINDOW_MODES]);
});

test('same study field names as the server reads', () => {
  for (const field of ['phoneSensingLight', 'phoneSensingActivity', 'phoneSensingAccelerometer', 'phoneSensingBattery', 'phoneSensingOptional',
    'phoneSensingScreen', 'phoneSensingSteps', 'phoneSensingLocation', 'phoneSensingWifi', 'phoneSensingCalls'])
    assert.ok(policy.includes(`'${field}'`), field);
  assert.ok(policy.includes("'phoneSensingWindow' . ucfirst($unit)"), 'window fields are phoneSensingWindow + the unit name');
});
