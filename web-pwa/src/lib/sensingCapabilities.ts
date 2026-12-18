/**
 * Phone sensing as the web app (PWA) sees it: what a study asks for, and what this platform can actually sense.
 *
 * Only the Android app can read the phone's sensors in the background. The PWA cannot, and must keep working exactly as
 * before in a study that collects them: nothing here may block, delay or change a questionnaire. Everything that talks to
 * the phone lives behind the `PhoneSensing` plugin (lib/phoneSensing.ts), which is a no-op in the browser; this module is
 * the pure part, with no DOM, no plugin and no network, so both platforms and the tests use the same rules.
 *
 * The rules mirror backend/PhoneSensingPolicy.php (the units, which one a study makes optional, each one's recording
 * window and its default); a test reads the PHP file and fails if the two drift apart.
 */

import type { EsmiraStudy } from '../types';

/** The sensors a study can collect. One consent switch and one recording window each. */
export const SENSING_UNITS = [
  'light', 'activity', 'accelerometer', 'usage', 'battery', 'screen', 'steps', 'location', 'wifi', 'calls',
] as const;
export type SensingUnit = (typeof SENSING_UNITS)[number];

/** `required`: collected from everyone. `optional`: only while the participant has it switched on in the app's settings. */
export type ConsentMode = 'required' | 'optional';

/**
 * When a sensor records: `continuous` (all day), `availability` (from the signal until the questionnaire can no longer be
 * answered) or `response` (from opening the questionnaire until it is submitted or closed).
 */
export type WindowMode = 'continuous' | 'availability' | 'response';
export const WINDOW_MODES: readonly WindowMode[] = ['continuous', 'availability', 'response'];

/** What each sensor did before windows were configurable: the window a study gets when it sets none. */
export const DEFAULT_WINDOW: Readonly<Record<SensingUnit, WindowMode>> = {
  light: 'response',
  activity: 'continuous',
  accelerometer: 'availability',
  usage: 'continuous',
  battery: 'continuous',
  screen: 'continuous',
  steps: 'continuous',
  location: 'continuous',
  wifi: 'continuous',
  calls: 'continuous',
};

export type SensingPlatform = 'native' | 'web';

/**
 * Whether this platform can sense the unit at all. The Android app can in principle (which provider tier it gets, and
 * whether the participant has granted the permission, is only known on the phone); the browser cannot sense any of them
 * in the background.
 */
export function platformCanSense(platform: SensingPlatform, _unit: SensingUnit): boolean {
  return platform === 'native';
}

export interface UnitPlan {
  unit: SensingUnit;
  consent: ConsentMode;
  window: WindowMode;
  /** False when this platform cannot sense it: nothing is collected from this participant for this unit. */
  available: boolean;
}

export interface SensingPlan {
  /** The units the study collects, in SENSING_UNITS order. Empty for a study that senses nothing. */
  units: UnitPlan[];
}

function collects(study: EsmiraStudy, unit: SensingUnit): boolean {
  switch (unit) {
    case 'light': return study.phoneSensingLight === true;
    case 'activity': return study.phoneSensingActivity === true;
    case 'accelerometer': return study.phoneSensingAccelerometer === true;
    case 'usage': return (['daily', 'events', 'both'] as const).some((m) => m === study.phoneSensingUsage);
    case 'battery': return study.phoneSensingBattery === true;
    case 'screen': return study.phoneSensingScreen === true;
    case 'steps': return study.phoneSensingSteps === true;
    case 'location': return study.phoneSensingLocation === true;
    case 'wifi': return study.phoneSensingWifi === true;
    case 'calls': return study.phoneSensingCalls === true;
  }
}

function windowOf(study: EsmiraStudy, unit: SensingUnit): WindowMode {
  const set: Record<SensingUnit, unknown> = {
    light: study.phoneSensingWindowLight,
    activity: study.phoneSensingWindowActivity,
    accelerometer: study.phoneSensingWindowAccelerometer,
    usage: study.phoneSensingWindowUsage,
    battery: study.phoneSensingWindowBattery,
    screen: study.phoneSensingWindowScreen,
    steps: study.phoneSensingWindowSteps,
    location: study.phoneSensingWindowLocation,
    wifi: study.phoneSensingWindowWifi,
    calls: study.phoneSensingWindowCalls,
  };
  return WINDOW_MODES.find((m) => m === set[unit]) ?? DEFAULT_WINDOW[unit];
}

/**
 * What the study asks of a phone, and which of it this platform can do. A study that sends nothing to the server
 * (webLocalOnly) or collects nothing has no units.
 */
export function sensingPlan(study: EsmiraStudy | null | undefined, platform: SensingPlatform): SensingPlan {
  if (!study || study.webLocalOnly) return { units: [] };
  const optional = Array.isArray(study.phoneSensingOptional) ? study.phoneSensingOptional : [];
  return {
    units: SENSING_UNITS.filter((u) => collects(study, u)).map((unit) => ({
      unit,
      consent: optional.includes(unit) ? 'optional' : 'required',
      window: windowOf(study, unit),
      available: platformCanSense(platform, unit),
    })),
  };
}

/** The units the study collects that this platform cannot sense. */
export function unavailableUnits(plan: SensingPlan): SensingUnit[] {
  return plan.units.filter((u) => !u.available).map((u) => u.unit);
}

/**
 * Whether sensing may keep a participant from taking part. It never does: a participant on a platform that cannot sense
 * everything the study asks for still answers every questionnaire. (Researchers see who could not be sensed through the
 * `unavailable` state each web participant reports, lib/sensingReport.ts.) Kept as a function so the rule has one home and
 * a test, not so that it can be switched on by accident.
 */
export function sensingBlocksParticipation(_plan: SensingPlan): boolean {
  return false;
}
