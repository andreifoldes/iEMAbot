import { SectionContent } from "../site/SectionContent";
import m, { Vnode } from "mithril";
import { Lang } from "../singletons/Lang";
import { BindObservable, ConstrainedNumberTransformer } from "../components/BindObservable";
import { DashRow } from "../components/DashRow";
import { DashElement } from "../components/DashElement";
import { SectionData } from "../site/SectionData";
import { Requests } from "../singletons/Requests";
import { FILE_ADMIN, FILE_PHONE_SENSING_DATA } from "../constants/urls";
import downloadSvg from "../../imgs/icons/download.svg?raw";
import {
	estimateAccelerometer, formatBytes, formatCount, scheduledPromptsPerDay, studyDays, DB_BYTES_PER_SAMPLE
} from "../helpers/AccelerometerEstimate";
import { Study } from "../data/study/Study";
import {
	consentTextMissing, continuousAccelerometerPerDay, effectiveWindow, isOptionalUnit, setOptionalUnit, SENSING_UNITS, SensingUnit, WINDOW_MODES
} from "../helpers/PhoneSensingUnits";

interface StreamInfo {
	participants: number
	/** Newest upload of this stream (ms), null when nothing has arrived */
	lastUpload: number | null
}

interface PhoneSensingInfo {
	streams: Record<string, StreamInfo>
}

/** Same order and names as backend/PhoneSensingStore.php::STREAMS */
const STREAMS = ["prompts", "activity", "accelerometer", "usage_daily", "screen_daily", "usage_events", "battery", "light", "screen", "steps", "location", "wifi", "calls"]

/**
 * Study-level admin panel for phone sensing in the native Android app: ambient light at each prompt,
 * activity recognition, raw accelerometer windows around prompts and app usage (screen time), plus how
 * many participants have sent each kind of data and the download.
 */
/** Expected total above which the accelerometer estimate is highlighted. */
const LARGE_TOTAL_BYTES = 10e9

export class Content extends SectionContent {
	private readonly info: PhoneSensingInfo
	// Only for the accelerometer estimate, not saved with the study. null = derived from the study.
	private estimateParticipants = 100
	private estimateDays: number | null = null
	private estimatePromptsPerDay: number | null = null

	public static preLoad(sectionData: SectionData): Promise<any>[] {
		return [
			Requests.loadJson(`${FILE_ADMIN}?type=GetPhoneSensingInfo&study_id=${sectionData.getStaticInt("id") ?? 0}`),
			sectionData.getStudyPromise()
		]
	}

	constructor(sectionData: SectionData, info: PhoneSensingInfo) {
		super(sectionData)
		this.info = info ?? { streams: {} }
		this.info.streams = this.info.streams ?? {}
	}

	public title(): string {
		return Lang.get("phone_sensing")
	}

	private checkbox(obs: Parameters<typeof BindObservable>[0], title: string, info: string): Vnode<any, any> {
		return <label class="noTitle noDesc">
			<input type="checkbox" {...BindObservable(obs)} />
			<span>{title}</span>
			<small>{info}</small>
		</label>
	}

	/** A checkbox that is not bound to one observable (the caller reads and writes the value). */
	private plainCheckbox(checked: boolean, onChange: (checked: boolean) => void, title: string, info: string): Vnode<any, any> {
		return <label class="noTitle noDesc">
			<input type="checkbox" checked={checked} onchange={(e: Event) => onChange((e.target as HTMLInputElement).checked)} />
			<span>{title}</span>
			<small>{info}</small>
		</label>
	}

	private windowObservable(study: Study, unit: SensingUnit): Parameters<typeof BindObservable>[0] {
		switch(unit) {
			case "light": return study.phoneSensingWindowLight
			case "activity": return study.phoneSensingWindowActivity
			case "accelerometer": return study.phoneSensingWindowAccelerometer
			case "usage": return study.phoneSensingWindowUsage
			case "battery": return study.phoneSensingWindowBattery
			case "screen": return study.phoneSensingWindowScreen
			case "steps": return study.phoneSensingWindowSteps
			case "location": return study.phoneSensingWindowLocation
			case "wifi": return study.phoneSensingWindowWifi
			case "calls": return study.phoneSensingWindowCalls
		}
	}

	/** Whether the study collects the sensor (usage is a mode, the others a checkbox). */
	private collects(study: Study, unit: SensingUnit): boolean {
		switch(unit) {
			case "light": return study.phoneSensingLight.get()
			case "activity": return study.phoneSensingActivity.get()
			case "accelerometer": return study.phoneSensingAccelerometer.get()
			case "usage": return study.phoneSensingUsage.get() != ""
			case "battery": return study.phoneSensingBattery.get()
			case "screen": return study.phoneSensingScreen.get()
			case "steps": return study.phoneSensingSteps.get()
			case "location": return study.phoneSensingLocation.get()
			case "wifi": return study.phoneSensingWifi.get()
			case "calls": return study.phoneSensingCalls.get()
		}
	}

	/** "The participant decides" and "Records": what every collected sensor lets the researcher choose. */
	private consentAndWindowView(study: Study, unit: SensingUnit): Vnode<any, any> | null {
		if(!this.collects(study, unit))
			return null
		const windowObs = this.windowObservable(study, unit)
		return <div class="horizontal hAlignStart spacingTop">
			<div class="spacingRight">
				{this.plainCheckbox(
					isOptionalUnit(study.phoneSensingOptional, unit),
					(checked) => setOptionalUnit(study.phoneSensingOptional, unit, checked),
					Lang.get("phone_sensing_optional"), Lang.get("phone_sensing_optional_info")
				)}
			</div>
			<label>
				<small>{Lang.get("phone_sensing_window_info")}</small>
				<select {...BindObservable(windowObs)}>
					<option value="">{Lang.get("phone_sensing_window_default")}</option>
					{WINDOW_MODES.map((mode) => <option value={mode}>{Lang.getDynamic(`phone_sensing_window_${mode}`)}</option>)}
				</select>
			</label>
		</div>
	}

	private privacyNote(key: "phone_sensing_privacy_location" | "phone_sensing_privacy_wifi" | "phone_sensing_privacy_calls"): Vnode<any, any> {
		return <small class="spacingTop">{Lang.get(key)}</small>
	}

	/** One sensor: its switch, what it needs to know, and the choices every sensor has. */
	private unitView(study: Study, unit: SensingUnit, content: Vnode<any, any>, extra?: Vnode<any, any> | null | false): Vnode<any, any> {
		return DashRow(
			DashElement("stretched", {
				content: <div class="vertical hAlignStart">
					{content}
					{extra}
					{this.consentAndWindowView(study, unit)}
				</div>
			})
		)
	}

	private streamsView(): Vnode<any, any> {
		const streams = this.info.streams
		const hasData = STREAMS.some((s) => (streams[s]?.participants ?? 0) > 0)
		const studyId = this.getStudyOrThrow().id.get().toString()
		return <div class="vertical hAlignStart">
			<label class="noTitle"><span>{Lang.getWithColon("phone_sensing_data")}</span></label>
			{hasData
				? <div>
					<table><tbody>
						<tr>
							<th>{Lang.get("phone_sensing_stream")}</th>
							<th class="spacingLeft">{Lang.get("wearables_participants")}</th>
							<th class="spacingLeft">{Lang.get("phone_sensing_last_upload")}</th>
						</tr>
						{STREAMS.map((s) => {
							const info = streams[s]
							return <tr>
								<td>{s}.csv</td>
								<td class="spacingLeft">{info?.participants ?? 0}</td>
								<td class="spacingLeft">{info?.lastUpload ? new Date(info.lastUpload).toLocaleString() : "-"}</td>
							</tr>
						})}
					</tbody></table>
					<a class="spacingTop" href={FILE_PHONE_SENSING_DATA.replace("%1", studyId)} download="phone_sensing.zip">
						{m.trust(downloadSvg)}<span class="spacingLeft">phone_sensing.zip</span>
					</a>
				</div>
				: <small>{Lang.get("phone_sensing_no_data")}</small>}
		</div>
	}

	private numberField(label: string, value: number, set: (v: number) => void, min: number): Vnode<any, any> {
		return <label class="spacingRight">
			<small>{label}</small>
			<input type="number" min={min} value={value}
				oninput={(e: InputEvent) => set(Math.max(min, parseInt((e.target as HTMLInputElement).value) || min))} />
		</label>
	}

	/** Warning with an estimate of how much raw accelerometer data the settings produce. */
	private accelerometerEstimateView(study: Study): Vnode<any, any> {
		const scheduled = scheduledPromptsPerDay(study)
		const promptsPerDay = this.estimatePromptsPerDay ?? Math.max(1, scheduled)
		const days = this.estimateDays ?? (studyDays(study) || 30)
		// Recorded all day, the window is the whole day and the prompts do not matter.
		const continuous = effectiveWindow("accelerometer", study.phoneSensingWindowAccelerometer.get()) == "continuous"
		const e = estimateAccelerometer({
			beforeMin: continuous ? 24 * 60 : study.phoneSensingAccelBeforeMin.get(),
			afterMin: continuous ? 0 : study.phoneSensingAccelAfterMin.get(),
			hz: study.phoneSensingAccelHz.get(),
			promptsPerDay: continuous ? 1 : promptsPerDay,
			participants: this.estimateParticipants,
			days: days,
		})
		return <div class="vertical hAlignStart">
			<label class="noTitle"><span>{Lang.getWithColon("phone_sensing_estimate")}</span>
				<small>{Lang.get("phone_sensing_estimate_info", DB_BYTES_PER_SAMPLE)}</small></label>
			<div class="horizontal hAlignStart">
				{!continuous && this.numberField(Lang.get("phone_sensing_estimate_prompts", scheduled), promptsPerDay, (v) => this.estimatePromptsPerDay = v, 1)}
				{this.numberField(Lang.get("phone_sensing_estimate_participants"), this.estimateParticipants, (v) => this.estimateParticipants = v, 1)}
				{this.numberField(Lang.get("phone_sensing_estimate_days"), days, (v) => this.estimateDays = v, 1)}
			</div>
			<ul class="spacingTop">
				{!continuous && <li>{Lang.get("phone_sensing_estimate_per_prompt", formatCount(e.samplesPerPrompt), formatBytes(e.dbBytesPerPrompt))}</li>}
				<li>{Lang.get("phone_sensing_estimate_per_day", formatBytes(e.dbBytesPerParticipantDay), formatBytes(e.uploadBytesPerParticipantDay))}</li>
				<li><b>{Lang.get("phone_sensing_estimate_total", formatCount(e.totalSamples), formatBytes(e.totalDbBytes))}</b></li>
			</ul>
			{e.totalDbBytes >= LARGE_TOTAL_BYTES && <small><b>{Lang.get("phone_sensing_estimate_large")}</b></small>}
		</div>
	}

	/** When the app may upload: any connection, Wi-Fi with a mobile-data fallback, or Wi-Fi only. */
	private uploadNetworkView(study: Study): Vnode<any, any> {
		const network = study.phoneSensingUploadNetwork.get()
		const participantChoice = network !== "wifi_only" && study.phoneSensingParticipantNetwork.get()
		return <div class="vertical hAlignStart">
			<label class="noTitle">
				<span>{Lang.getWithColon("phone_sensing_upload")}</span>
				<small>{Lang.get("phone_sensing_upload_info")}</small>
			</label>
			<select {...BindObservable(study.phoneSensingUploadNetwork)}>
				<option value="any">{Lang.get("phone_sensing_upload_any")}</option>
				<option value="wifi_preferred">{Lang.get("phone_sensing_upload_wifi_preferred")}</option>
				<option value="wifi_only">{Lang.get("phone_sensing_upload_wifi_only")}</option>
			</select>
			{(network === "wifi_preferred" || participantChoice) &&
				<label class="spacingTop">
					<small>{Lang.get("phone_sensing_upload_fallback_hours")}</small>
					<input type="number" min="1" max="168" {...BindObservable(study.phoneSensingWifiFallbackHours, new ConstrainedNumberTransformer(1, 168))} />
				</label>
			}
			{network === "wifi_only" && <small class="spacingTop"><b>{Lang.get("phone_sensing_upload_wifi_only_warning")}</b></small>}
			{network !== "wifi_only" &&
				<div class="spacingTop">
					{this.checkbox(study.phoneSensingParticipantNetwork, Lang.get("phone_sensing_participant_network"), Lang.get("phone_sensing_participant_network_info"))}
				</div>
			}
		</div>
	}

	private accelerometerView(study: Study): Vnode<any, any> {
		const minutes = new ConstrainedNumberTransformer(0, 60)
		const hz = study.phoneSensingAccelHz.get()
		const continuous = effectiveWindow("accelerometer", study.phoneSensingWindowAccelerometer.get()) == "continuous"
		const perDay = continuousAccelerometerPerDay(hz)
		return <div class="vertical hAlignStart">
			{this.checkbox(study.phoneSensingAccelerometer, Lang.get("phone_sensing_accelerometer"), Lang.get("phone_sensing_accelerometer_info"))}
			{study.phoneSensingAccelerometer.get() &&
				<div class="horizontal hAlignStart spacingTop">
					<label class="spacingRight">
						<small>{Lang.get("phone_sensing_accel_before")}</small>
						<input type="number" min="0" max="60" {...BindObservable(study.phoneSensingAccelBeforeMin, minutes)} />
					</label>
					<label class="spacingRight">
						<small>{Lang.get("phone_sensing_accel_after")}</small>
						<input type="number" min="0" max="60" {...BindObservable(study.phoneSensingAccelAfterMin, minutes)} />
					</label>
					<label>
						<small>{Lang.get("phone_sensing_accel_hz")}</small>
						<input type="number" min="1" max="100" {...BindObservable(study.phoneSensingAccelHz, new ConstrainedNumberTransformer(1, 100))} />
					</label>
				</div>
			}
			{study.phoneSensingAccelerometer.get() && continuous &&
				<small class="spacingTop"><b>{Lang.get("phone_sensing_accel_continuous_warning", hz, formatCount(perDay.samples), formatBytes(perDay.dbBytes))}</b></small>
			}
		</div>
	}

	/** Intervals and privacy notes that belong to one sensor. */
	private unitExtras(study: Study, unit: SensingUnit): Vnode<any, any> | null {
		if(!this.collects(study, unit))
			return null
		switch(unit) {
			case "light":
				// Only a light that is read repeatedly has an interval.
				return effectiveWindow("light", study.phoneSensingWindowLight.get()) == "response" ? null : this.intervalField(study.phoneSensingLightMinutes, "phone_sensing_light_minutes", 1, 60)
			case "location":
				return <div class="vertical hAlignStart spacingTop">
					{this.intervalField(study.phoneSensingLocationMinutes, "phone_sensing_location_minutes", 1, 60)}
					<div class="spacingTop">
						{this.checkbox(study.phoneSensingLocationCoarse, Lang.get("phone_sensing_location_coarse"), Lang.get("phone_sensing_location_coarse_info"))}
					</div>
					{this.privacyNote("phone_sensing_privacy_location")}
				</div>
			case "wifi":
				return <div class="vertical hAlignStart spacingTop">
					{this.intervalField(study.phoneSensingWifiMinutes, "phone_sensing_wifi_minutes", 5, 120)}
					{this.privacyNote("phone_sensing_privacy_wifi")}
				</div>
			case "calls":
				return this.privacyNote("phone_sensing_privacy_calls")
			default:
				return null
		}
	}

	private intervalField(obs: Parameters<typeof BindObservable>[0], labelKey: "phone_sensing_light_minutes" | "phone_sensing_location_minutes" | "phone_sensing_wifi_minutes", min: number, max: number): Vnode<any, any> {
		return <label class="spacingTop">
			<small>{Lang.get(labelKey)}</small>
			<input type="number" min={min} max={max} {...BindObservable(obs, new ConstrainedNumberTransformer(min, max))} />
		</label>
	}

	private usageView(study: Study): Vnode<any, any> {
		return <div class="vertical hAlignStart">
			<label class="noTitle">
				<span>{Lang.getWithColon("phone_sensing_usage")}</span>
				<small>{Lang.get("phone_sensing_usage_info")}</small>
			</label>
			<select {...BindObservable(study.phoneSensingUsage)}>
				<option value="">{Lang.get("phone_sensing_usage_off")}</option>
				<option value="daily">{Lang.get("phone_sensing_usage_daily")}</option>
				<option value="events">{Lang.get("phone_sensing_usage_events")}</option>
				<option value="both">{Lang.get("phone_sensing_usage_both")}</option>
			</select>
		</div>
	}

	/** The sensor's own switch (and settings), by unit. */
	private unitContent(study: Study, unit: SensingUnit): Vnode<any, any> {
		switch(unit) {
			case "light": return this.checkbox(study.phoneSensingLight, Lang.get("phone_sensing_light"), Lang.get("phone_sensing_light_info"))
			case "activity": return this.checkbox(study.phoneSensingActivity, Lang.get("phone_sensing_activity"), Lang.get("phone_sensing_activity_info"))
			case "accelerometer": return this.accelerometerView(study)
			case "usage": return this.usageView(study)
			case "battery": return this.checkbox(study.phoneSensingBattery, Lang.get("phone_sensing_battery"), Lang.get("phone_sensing_battery_info"))
			case "screen": return this.checkbox(study.phoneSensingScreen, Lang.get("phone_sensing_screen"), Lang.get("phone_sensing_screen_info"))
			case "steps": return this.checkbox(study.phoneSensingSteps, Lang.get("phone_sensing_steps"), Lang.get("phone_sensing_steps_info"))
			case "location": return this.checkbox(study.phoneSensingLocation, Lang.get("phone_sensing_location"), Lang.get("phone_sensing_location_info"))
			case "wifi": return this.checkbox(study.phoneSensingWifi, Lang.get("phone_sensing_wifi"), Lang.get("phone_sensing_wifi_info"))
			case "calls": return this.checkbox(study.phoneSensingCalls, Lang.get("phone_sensing_calls"), Lang.get("phone_sensing_calls_info"))
		}
	}

	/** Does the study collect anything from the phone? (a sensor is switched on) */
	private anySensorOn(study: Study): boolean {
		return study.phoneSensingLight.get() || study.phoneSensingActivity.get() || study.phoneSensingAccelerometer.get()
			|| study.phoneSensingUsage.get() != "" || study.phoneSensingBattery.get() || study.phoneSensingScreen.get()
			|| study.phoneSensingSteps.get() || study.phoneSensingLocation.get() || study.phoneSensingWifi.get() || study.phoneSensingCalls.get()
	}

	public getView(): Vnode<any, any> {
		const study = this.getStudyOrThrow()

		return <div>
			{DashRow(
				DashElement("stretched", {
					content: <div class="vertical hAlignStart">
						<small>{Lang.get("phone_sensing_info")}</small>
					</div>
				})
			)}

			{consentTextMissing(this.anySensorOn(study), study.informedConsentForm.get()) && DashRow(
				DashElement("stretched", { highlight: true, content: <div class="vertical hAlignStart">
					<small><b>{Lang.get("phone_sensing_consent_warning")}</b></small>
				</div> })
			)}

			{SENSING_UNITS.map((unit) => [
				this.unitView(study, unit, this.unitContent(study, unit), this.unitExtras(study, unit)),
				unit == "accelerometer" && study.phoneSensingAccelerometer.get() && DashRow(
					DashElement("stretched", { highlight: true, content: this.accelerometerEstimateView(study) })
				)
			])}

			{DashRow(
				DashElement("stretched", { content: this.uploadNetworkView(study) })
			)}

			{DashRow(
				DashElement("stretched", { content: this.streamsView() })
			)}
		</div>
	}
}
