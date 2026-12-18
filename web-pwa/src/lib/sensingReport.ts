/**
 * Tells the server which sensors a participant's platform cannot sense, so that a web participant in a study that collects
 * phone sensing shows up as `unavailable` (sensor state, api/phone_sensing_state.php) instead of as a silent gap in the data.
 * Only the web app reports this; the Android app reports its real sensor state from the phone.
 *
 * The device token (which device holds the participant id) is added by the network call, like in every participant request.
 *
 * Best-effort and never in the participant's way: no questionnaire waits for it, a failure is ignored, and it is sent at
 * most once a day per study and participant.
 */

import { sensingPlan, unavailableUnits, type SensingUnit } from './sensingCapabilities.ts';
import type { EsmiraStudy } from '../types';

const SENT_PREFIX = 'esmira_sensing_unavailable_';
const DAY_MS = 24 * 3600 * 1000;

export interface UnavailableReport {
  studyId: number;
  userId: string;
  accessKey: string;
  serverVersion: number;
  deviceState: Array<{ unit: SensingUnit; tier: 'unavailable'; permission: 'none'; batteryOpt: ''; lastSampleAt: 0 }>;
}

/** The request body for a web participant, or null when the study collects nothing from phones. */
export function unavailableReport(args: {
  study: EsmiraStudy; userId: string; accessKey: string; serverVersion: number;
}): UnavailableReport | null {
  const units = unavailableUnits(sensingPlan(args.study, 'web'));
  if (!units.length) return null;
  return {
    studyId: args.study.id,
    userId: args.userId,
    accessKey: args.accessKey,
    serverVersion: args.serverVersion,
    deviceState: units.map((unit) => ({ unit, tier: 'unavailable', permission: 'none', batteryOpt: '', lastSampleAt: 0 })),
  };
}

interface Storage { getItem(k: string): string | null; setItem(k: string, v: string): void }

/** The browser's localStorage, or null where it is blocked (private windows, cleared site data). */
export function browserStorage(): Storage | null {
  try { return globalThis.localStorage ?? null; } catch { return null; }
}

/**
 * Send the report unless it went out in the last day. `post` is the network call (injected so it can be tested and so a
 * deployment without the endpoint just fails quietly). Returns whether a report was sent and accepted.
 */
export async function reportUnavailableSensing(args: {
  study: EsmiraStudy; userId: string; accessKey: string; serverVersion: number;
  post: (body: UnavailableReport) => Promise<boolean>;
  storage?: Storage | null;
  now?: number;
}): Promise<boolean> {
  try {
    const body = unavailableReport(args);
    if (!body) return false;
    const now = args.now ?? Date.now();
    const key = `${SENT_PREFIX}${args.study.id}_${args.userId}`;
    let last = 0;
    try { last = Number(args.storage?.getItem(key)) || 0; } catch { /* storage unavailable: just send */ }
    if (now - last < DAY_MS) return false;
    const ok = await args.post(body);
    if (ok) {
      try { args.storage?.setItem(key, String(now)); } catch { /* storage unavailable */ }
    }
    return ok;
  } catch {
    return false; // sensing telemetry must never affect the participant
  }
}
