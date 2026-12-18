import { test } from 'node:test';
import assert from 'node:assert/strict';
import { unitRowModel, withConsent, showsWebSensingNote, UNIT_TEXT, WINDOW_TEXT, NEED_TEXT } from './sensingUnitsView.ts';
import { SENSING_UNITS, WINDOW_MODES } from './sensingCapabilities.ts';
import type { UnitStatus } from './phoneSensing.ts';
import type { EsmiraStudy } from '../types';
import './testI18n.mts';
import { t } from './i18n.ts';

const unit = (extra: Partial<UnitStatus> = {}): UnitStatus => ({
  unit: 'location', consent: 'optional', window: 'continuous', on: false, available: true, tier: 'gms', needs: [], lastSampleAt: 0, ...extra,
});
const study = (extra: Partial<EsmiraStudy> = {}): EsmiraStudy => ({ id: 1, questionnaires: [], ...extra } as EsmiraStudy);

test('every sensor, window and permission has English text', () => {
  for (const u of SENSING_UNITS) for (const key of [UNIT_TEXT[u].title, UNIT_TEXT[u].detail]) assert.notEqual(t(key), key, key);
  for (const w of WINDOW_MODES) assert.notEqual(t(WINDOW_TEXT[w]), WINDOW_TEXT[w]);
  for (const need of Object.values(NEED_TEXT)) for (const key of [need.hint, need.button]) assert.notEqual(t(key), key, key);
});

test('window sentences say all day / while answerable / while answering', () => {
  assert.match(t(WINDOW_TEXT.continuous), /all day/);
  assert.match(t(WINDOW_TEXT.availability), /can be answered/);
  assert.match(t(WINDOW_TEXT.response), /while you answer/);
});

test('a required sensor is locked, has no switch and records', () => {
  const m = unitRowModel(unit({ consent: 'required', on: true }));
  assert.equal(m.locked, true);
  assert.equal(m.hasSwitch, false);
  assert.equal(m.on, true);
});

test('an optional sensor has a switch that follows the participant', () => {
  assert.deepEqual([unitRowModel(unit()).hasSwitch, unitRowModel(unit()).on, unitRowModel(unit()).locked], [true, false, false]);
  assert.equal(unitRowModel(unit({ on: true })).on, true);
});

test('only the first missing permission is offered, and only for a sensor that is on', () => {
  const needs = ['location', 'background_location'] as const;
  assert.equal(unitRowModel(unit({ on: true, needs: [...needs] })).need, 'location');
  assert.equal(unitRowModel(unit({ on: true, needs: ['background_location'] })).need, 'background_location');
  assert.equal(unitRowModel(unit({ on: false, needs: [...needs] })).need, null);
  assert.equal(unitRowModel(unit({ consent: 'required', on: true, needs: ['usage_access'] })).need, 'usage_access');
  assert.equal(unitRowModel(unit({ on: true })).need, null);
});

test('the basic-mode line is shown for the platform and raw tiers only, while the sensor is on', () => {
  assert.equal(unitRowModel(unit({ on: true, tier: 'gms' })).tierKey, null);
  assert.equal(unitRowModel(unit({ on: true, tier: 'none' })).tierKey, null);
  assert.match(t(unitRowModel(unit({ on: true, tier: 'platform' })).tierKey!), /^Basic mode/);
  assert.match(t(unitRowModel(unit({ on: true, tier: 'raw' })).tierKey!), /^Basic mode/);
  assert.equal(unitRowModel(unit({ on: false, tier: 'raw' })).tierKey, null);
  // a sensor with no better provider is not in a lesser mode when it uses Android's own
  for (const u of ['light', 'battery', 'wifi', 'screen', 'calls', 'usage', 'steps', 'accelerometer'] as const)
    assert.equal(unitRowModel(unit({ unit: u, on: true, tier: 'platform' })).tierKey, null, u);
});

test('a sensor the phone cannot record has no switch, no permission button and no tier line', () => {
  const m = unitRowModel(unit({ available: false, on: true, needs: ['location'], tier: 'none', lastSampleAt: 5 }));
  assert.deepEqual([m.unavailable, m.hasSwitch, m.need, m.tierKey, m.lastSampleAt], [true, false, null, null, 0]);
});

test('withConsent changes one optional sensor and leaves required ones and the input alone', () => {
  const list = [unit({ unit: 'wifi' }), unit({ unit: 'calls', consent: 'required', on: true })];
  const next = withConsent(list, 'wifi', true);
  assert.equal(next[0].on, true);
  assert.equal(list[0].on, false);
  assert.equal(withConsent(list, 'calls', false)[1].on, true);
});

test('web note: only in the browser, only when the study collects sensors', () => {
  assert.equal(showsWebSensingNote(study({ phoneSensingBattery: true }), false), true);
  assert.equal(showsWebSensingNote(study({ phoneSensingBattery: true }), true), false);
  assert.equal(showsWebSensingNote(study(), false), false);
  assert.equal(showsWebSensingNote(null, false), false);
  assert.equal(showsWebSensingNote(study({ phoneSensingCalls: true, webLocalOnly: true }), false), false);
});
