/**
 * What the Phone sensing settings page shows for each sensor the study collects: its name, a line on what is recorded,
 * when it records, whether the participant decides, and what is still missing. Pure (no DOM, no plugin), so the rules
 * have tests; components/SensingUnitRow.tsx only draws the result. The state of each sensor comes from the Android app
 * (`UnitStatus`, lib/phoneSensing.ts).
 */

import type { EsmiraStudy } from '../types';
import type { PermissionKind, UnitStatus } from './phoneSensing.ts';
import { sensingPlan, type SensingUnit, type WindowMode } from './sensingCapabilities.ts';

/** Interface text (pwa_ keys) for each sensor: its name and one line on what is recorded. */
export const UNIT_TEXT: Readonly<Record<SensingUnit, { title: string; detail: string }>> = {
  light: { title: 'pwa_sensing_unit_light_title', detail: 'pwa_sensing_unit_light_detail' },
  activity: { title: 'pwa_sensing_unit_activity_title', detail: 'pwa_sensing_unit_activity_detail' },
  accelerometer: { title: 'pwa_sensing_unit_accelerometer_title', detail: 'pwa_sensing_unit_accelerometer_detail' },
  usage: { title: 'pwa_sensing_unit_usage_title', detail: 'pwa_sensing_unit_usage_detail' },
  battery: { title: 'pwa_sensing_unit_battery_title', detail: 'pwa_sensing_unit_battery_detail' },
  screen: { title: 'pwa_sensing_unit_screen_title', detail: 'pwa_sensing_unit_screen_detail' },
  steps: { title: 'pwa_sensing_unit_steps_title', detail: 'pwa_sensing_unit_steps_detail' },
  location: { title: 'pwa_sensing_unit_location_title', detail: 'pwa_sensing_unit_location_detail' },
  wifi: { title: 'pwa_sensing_unit_wifi_title', detail: 'pwa_sensing_unit_wifi_detail' },
  calls: { title: 'pwa_sensing_unit_calls_title', detail: 'pwa_sensing_unit_calls_detail' },
};

/** When a sensor records, in plain words. */
export const WINDOW_TEXT: Readonly<Record<WindowMode, string>> = {
  continuous: 'pwa_sensing_window_continuous',
  availability: 'pwa_sensing_window_availability',
  response: 'pwa_sensing_window_response',
};

/** What to say about a permission the sensor still needs, and the button that asks for it. */
export const NEED_TEXT: Readonly<Record<PermissionKind, { hint: string; button: string }>> = {
  activity: { hint: 'pwa_sensing_need_activity', button: 'pwa_sensing_allow_activity' },
  location: { hint: 'pwa_sensing_need_location', button: 'pwa_sensing_allow_location' },
  background_location: { hint: 'pwa_sensing_need_background_location', button: 'pwa_sensing_allow_background_location' },
  calls: { hint: 'pwa_sensing_need_calls', button: 'pwa_sensing_allow_calls' },
  usage_access: { hint: 'pwa_sensing_need_usage_access', button: 'pwa_sensing_allow_usage_access' },
};

/** The sensors that Google's services can sense better than Android's own (the phone reports a lesser tier for them only then). */
const HAS_BETTER_PROVIDER: readonly string[] = ['activity', 'location'];

/** A secondary line for a provider that is not the best one; nothing for the best tier or an unknown one. */
export const TIER_TEXT: Readonly<Record<string, string>> = {
  platform: 'pwa_sensing_tier_platform',
  raw: 'pwa_sensing_tier_raw',
};

export interface UnitRowModel {
  unit: SensingUnit;
  titleKey: string;
  detailKey: string;
  windowKey: string;
  /** The study requires it: shown locked, no switch. */
  locked: boolean;
  /** The participant decides and the phone can do it: show the switch. */
  hasSwitch: boolean;
  /** Recording now (required, or switched on). */
  on: boolean;
  /** The phone cannot sense this at all. */
  unavailable: boolean;
  /** The first permission still missing (the next one to ask for), only for a sensor that is on. */
  need: PermissionKind | null;
  /** Secondary "basic mode" line, only for a sensor that is on and works. */
  tierKey: string | null;
  lastSampleAt: number;
}

export function unitRowModel(u: UnitStatus): UnitRowModel {
  const unavailable = !u.available;
  return {
    unit: u.unit,
    titleKey: UNIT_TEXT[u.unit].title,
    detailKey: UNIT_TEXT[u.unit].detail,
    windowKey: WINDOW_TEXT[u.window],
    locked: u.consent === 'required',
    hasSwitch: u.consent === 'optional' && !unavailable,
    on: u.on,
    unavailable,
    need: u.on && !unavailable ? u.needs[0] ?? null : null,
    // Only a sensor that has a better provider (Google's) can be in a lesser mode; for the others Android's own API is the way.
    tierKey: u.on && !unavailable && HAS_BETTER_PROVIDER.includes(u.unit) ? TIER_TEXT[u.tier] ?? null : null,
    lastSampleAt: u.on && !unavailable && u.lastSampleAt > 0 ? u.lastSampleAt : 0,
  };
}

/**
 * The state shown right after the participant moves a switch, before the phone has answered. A required sensor
 * cannot be switched, so it is left as it is.
 */
export function withConsent(units: UnitStatus[], unit: SensingUnit, on: boolean): UnitStatus[] {
  return units.map((u) => (u.unit === unit && u.consent === 'optional' ? { ...u, on } : u));
}

/**
 * Web app: the study collects phone sensors but a browser cannot record them. A short note tells the participant so,
 * and that the questionnaires work as usual. The Android app shows the real list instead.
 */
export function showsWebSensingNote(study: EsmiraStudy | null | undefined, native: boolean): boolean {
  return !native && sensingPlan(study, 'web').units.length > 0;
}
