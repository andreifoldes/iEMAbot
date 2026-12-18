import { test } from 'node:test';
import assert from 'node:assert/strict';
import { unavailableReport, reportUnavailableSensing, type UnavailableReport } from './sensingReport.ts';
import type { EsmiraStudy } from '../types';

const study = (extra: Partial<EsmiraStudy> = {}): EsmiraStudy => ({ id: 7, questionnaires: [], ...extra } as EsmiraStudy);
const base = { userId: 'alice', accessKey: 'k', serverVersion: 12 };

class MemoryStorage {
  data = new Map<string, string>();
  getItem(k: string) { return this.data.get(k) ?? null; }
  setItem(k: string, v: string) { this.data.set(k, v); }
}

test('a web participant reports every collected sensor as unavailable', () => {
  const body = unavailableReport({ ...base, study: study({ phoneSensingLight: true, phoneSensingBattery: true }) });
  assert.deepEqual(body, {
    studyId: 7, userId: 'alice', accessKey: 'k', serverVersion: 12,
    deviceState: [
      { unit: 'light', tier: 'unavailable', permission: 'none', batteryOpt: '', lastSampleAt: 0 },
      { unit: 'battery', tier: 'unavailable', permission: 'none', batteryOpt: '', lastSampleAt: 0 },
    ],
  });
});

test('nothing is sent for a study that collects nothing from phones or stays on the device', async () => {
  let calls = 0;
  const post = async () => { calls++; return true; };
  assert.equal(unavailableReport({ ...base, study: study() }), null);
  assert.equal(await reportUnavailableSensing({ ...base, study: study(), post }), false);
  assert.equal(await reportUnavailableSensing({ ...base, study: study({ phoneSensingLight: true, webLocalOnly: true }), post }), false);
  assert.equal(calls, 0);
});

test('sent once a day, and again when the day is over or the first try failed', async () => {
  const storage = new MemoryStorage();
  const s = study({ phoneSensingActivity: true });
  const sent: UnavailableReport[] = [];
  let accept = false;
  const post = async (b: UnavailableReport) => { sent.push(b); return accept; };
  const t0 = 1_700_000_000_000;

  assert.equal(await reportUnavailableSensing({ ...base, study: s, post, storage, now: t0 }), false, 'the server refused');
  accept = true;
  assert.equal(await reportUnavailableSensing({ ...base, study: s, post, storage, now: t0 + 1000 }), true, 'a refused report is tried again');
  assert.equal(await reportUnavailableSensing({ ...base, study: s, post, storage, now: t0 + 2000 }), false, 'once is enough for a day');
  assert.equal(sent.length, 2);
  assert.equal(await reportUnavailableSensing({ ...base, study: s, post, storage, now: t0 + 25 * 3600 * 1000 }), true);
  assert.equal(sent.length, 3);
});

test('a broken network call or blocked storage never reaches the participant', async () => {
  const s = study({ phoneSensingLight: true });
  const throwing = async () => { throw new Error('offline'); };
  assert.equal(await reportUnavailableSensing({ ...base, study: s, post: throwing, storage: new MemoryStorage() }), false);
  const blocked = { getItem() { throw new Error('blocked'); }, setItem() { throw new Error('blocked'); } };
  assert.equal(await reportUnavailableSensing({ ...base, study: s, post: async () => true, storage: blocked }), true);
  assert.equal(await reportUnavailableSensing({ ...base, study: s, post: async () => true, storage: null }), true);
});
