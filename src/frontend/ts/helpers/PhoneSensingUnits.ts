import { estimateAccelerometer } from "./AccelerometerEstimate";

/**
 * The sensors ("units") of the phone sensing panel, in the order the app lists them. Same ids and defaults as
 * web-pwa/src/lib/sensingCapabilities.ts and backend/PhoneSensingPolicy.php.
 */
export const SENSING_UNITS = ["light", "activity", "accelerometer", "usage", "battery", "screen", "steps", "location", "wifi", "calls"] as const
export type SensingUnit = typeof SENSING_UNITS[number]

export type WindowMode = "continuous" | "availability" | "response"
export const WINDOW_MODES: readonly WindowMode[] = ["continuous", "availability", "response"]

/** When a sensor records if the researcher chooses nothing (what it did before windows were configurable). */
export const DEFAULT_WINDOW: Readonly<Record<SensingUnit, WindowMode>> = {
	light: "response",
	activity: "continuous",
	accelerometer: "availability",
	usage: "continuous",
	battery: "continuous",
	screen: "continuous",
	steps: "continuous",
	location: "continuous",
	wifi: "continuous",
	calls: "continuous",
}

/** The window a sensor records in: the researcher's choice, or the default when it is empty or unknown. */
export function effectiveWindow(unit: SensingUnit, setting: string): WindowMode {
	return WINDOW_MODES.find((m) => m == setting) ?? DEFAULT_WINDOW[unit]
}

/**
 * Whether a study that collects phone sensors still lacks an informed-consent text. The app registers a participant with the server
 * when they consent and sends nothing before that, so a study without a text collects nothing from its participants. The text is
 * rich text, so markup and blanks do not count as text.
 */
export function consentTextMissing(anySensorOn: boolean, consentText: string): boolean {
	return anySensorOn && consentText.replace(/<[^>]*>/g, "").replace(/&nbsp;/g, " ").trim() == ""
}

/** The part of an observable string list that the optional-units switch needs. */
export interface StringListLike {
	get(): Array<{ get(): string }>
	push(value: string): unknown
	remove(index: number): unknown
}

export function isOptionalUnit(list: StringListLike, unit: SensingUnit): boolean {
	return list.get().some((entry) => entry.get() == unit)
}

/** Adds the unit to the list of units the participant decides on, or removes it. Does nothing when it is already so. */
export function setOptionalUnit(list: StringListLike, unit: SensingUnit, optional: boolean): void {
	const index = list.get().findIndex((entry) => entry.get() == unit)
	if(optional && index == -1)
		list.push(unit)
	else if(!optional && index != -1)
		list.remove(index)
}

/** Raw accelerometer recorded all day: samples and server size per participant and day (reuses the prompt-window estimate). */
export function continuousAccelerometerPerDay(hz: number): { samples: number, dbBytes: number } {
	const e = estimateAccelerometer({ beforeMin: 24 * 60, afterMin: 0, hz: hz, promptsPerDay: 1, participants: 1, days: 1 })
	return { samples: e.totalSamples, dbBytes: e.totalDbBytes }
}
