package org.iemabot.app.sensing;

import android.content.Context;
import android.content.SharedPreferences;

import org.json.JSONArray;
import org.json.JSONObject;

import java.util.ArrayList;
import java.util.Collections;
import java.util.HashMap;
import java.util.List;
import java.util.Map;

/**
 * What the study asks this device to sense, as handed over by the web layer (PhoneSensingPlugin.configure) and kept in
 * SharedPreferences so the background parts (alarms, worker, receivers) can run without the app.
 * Mirrors the study fields phoneSensing* (src/frontend/ts/data/study/Study.ts).
 *
 * Two questions per sensor ("unit", see Units) are kept apart:
 * <ul>
 *   <li>{@link #collects}: does the study collect it at all;</li>
 *   <li>{@link #on}: may it record now: the study collects it and, if the participant decides on it, they have switched it on
 *       (ConsentStore). The legacy flags {@link #light}, {@link #activity}, {@link #accelerometer} and {@link #usage} are this
 *       second answer, so the code written before consent existed respects it without being changed.</li>
 * </ul>
 */
final class SensingConfig {
    static final String PREFS = "esmira_sensing";

    final String server;
    final long studyId;
    final String userId;
    final String accessKey;
    /** Which device this is (handed over by the web layer); "" when unknown. Sent so a study that allows an id on one device only can tell. */
    final String deviceToken;
    /** Study collects the sensor AND (it is required OR the participant switched it on). */
    final boolean light;
    final boolean activity;
    final boolean accelerometer;
    final int accelBeforeMin;
    final int accelAfterMin;
    final int accelHz;
    /** "", "daily", "events" or "both"; "" as well while the participant has app usage switched off. */
    final String usage;
    /** When batches may go over a metered network (mobile data): "any", "wifi_preferred" or "wifi_only". */
    final String uploadNetwork;
    /** With "wifi_preferred": how long a batch waits for an unmetered network before mobile data is used. */
    final int wifiFallbackHours;
    /** Upcoming scheduled prompts (epoch ms, ascending): the accelerometer records around these. */
    final List<Long> promptTimes;
    /** When each upcoming questionnaire can be answered [start, end] (epoch ms), the "availability" window of every sensor. */
    final long[][] promptWindows;
    /** Sampling intervals (minutes) of the sensors that are read at intervals, and whether positions are rounded to about 100 m. */
    final int locationMinutes;
    final int wifiMinutes;
    final int lightMinutes;
    final boolean locationCoarse;

    private final Map<String, String> consentModes = new HashMap<>();
    private final Map<String, String> windows = new HashMap<>();
    private final Map<String, Boolean> participantOn = new HashMap<>();

    private SensingConfig(Context ctx, SharedPreferences p) {
        server = p.getString("server", null);
        studyId = p.getLong("studyId", 0);
        userId = p.getString("userId", null);
        accessKey = p.getString("accessKey", "");
        deviceToken = p.getString("deviceToken", "");
        accelBeforeMin = p.getInt("accelBeforeMin", 10);
        accelAfterMin = p.getInt("accelAfterMin", 10);
        accelHz = p.getInt("accelHz", 20);
        uploadNetwork = normalizeNetwork(p.getString("uploadNetwork", null));
        wifiFallbackHours = clampFallbackHours(p.getInt("wifiFallbackHours", 24));
        locationMinutes = p.getInt("locationMinutes", 5);
        wifiMinutes = p.getInt("wifiMinutes", 15);
        lightMinutes = p.getInt("lightMinutes", 5);
        locationCoarse = p.getBoolean("locationCoarse", false);
        promptTimes = longList(p.getString("promptTimes", "[]"));
        promptWindows = pairs(p.getString("promptWindows", "[]"));

        // The units the study collects: the list the web layer sends, or (settings saved by an older app version) the legacy flags.
        boolean legacyLight = p.getBoolean("light", false);
        boolean legacyActivity = p.getBoolean("activity", false);
        boolean legacyAccel = p.getBoolean("accelerometer", false);
        String legacyUsage = p.getString("usage", "");
        parseUnits(p.getString("units", null));
        if (!p.contains("units")) {
            if (legacyLight) consentModes.put(Units.LIGHT, Units.CONSENT_REQUIRED);
            if (legacyActivity) consentModes.put(Units.ACTIVITY, Units.CONSENT_REQUIRED);
            if (legacyAccel) consentModes.put(Units.ACCELEROMETER, Units.CONSENT_REQUIRED);
            if (!legacyUsage.isEmpty()) consentModes.put(Units.USAGE, Units.CONSENT_REQUIRED);
        }
        for (String unit : consentModes.keySet()) participantOn.put(unit, ConsentPolicy.on(consentModes.get(unit), ConsentStore.state(ctx, unit)));

        light = on(Units.LIGHT);
        activity = on(Units.ACTIVITY);
        accelerometer = on(Units.ACCELEROMETER);
        usage = on(Units.USAGE) ? legacyUsage : "";
    }

    private void parseUnits(String json) {
        if (json == null) return;
        try {
            JSONArray a = new JSONArray(json);
            for (int i = 0; i < a.length(); i++) {
                JSONObject o = a.getJSONObject(i);
                String unit = o.optString("unit", "");
                if (!Units.isUnit(unit)) continue;
                consentModes.put(unit, Units.CONSENT_OPTIONAL.equals(o.optString("consent")) ? Units.CONSENT_OPTIONAL : Units.CONSENT_REQUIRED);
                windows.put(unit, WindowMath.normalize(o.optString("window", ""), Units.defaultWindow(unit)));
            }
        } catch (Exception ignored) {
            // a broken list only costs the sensors until the app configures again
        }
    }

    private static List<Long> longList(String json) {
        List<Long> out = new ArrayList<>();
        try {
            JSONArray a = new JSONArray(json);
            for (int i = 0; i < a.length(); i++) out.add(a.getLong(i));
        } catch (Exception ignored) {
            // see parseUnits
        }
        Collections.sort(out);
        return out;
    }

    private static long[][] pairs(String json) {
        List<long[]> out = new ArrayList<>();
        try {
            JSONArray a = new JSONArray(json);
            for (int i = 0; i < a.length(); i++) {
                JSONArray w = a.getJSONArray(i);
                long start = w.getLong(0);
                long end = w.getLong(1);
                if (start > 0 && end >= start) out.add(new long[] {start, end});
            }
        } catch (Exception ignored) {
            // see parseUnits
        }
        return out.toArray(new long[0][]);
    }

    static String normalizeNetwork(String n) {
        return "any".equals(n) || "wifi_only".equals(n) ? n : "wifi_preferred";
    }

    static int clampFallbackHours(int h) {
        return Math.max(1, Math.min(168, h));
    }

    /** Whether a batch that has been waiting `waitedMs` may be sent over a metered network now. */
    boolean mayUseMetered(long waitedMs) {
        if ("any".equals(uploadNetwork)) return true;
        if ("wifi_only".equals(uploadNetwork)) return false;
        return waitedMs >= wifiFallbackHours * 3_600_000L;
    }

    static SharedPreferences prefs(Context ctx) {
        return ctx.getSharedPreferences(PREFS, Context.MODE_PRIVATE);
    }

    /** The current configuration, or null when this device is not sensing for anyone (the study collects nothing). */
    static SensingConfig load(Context ctx) {
        SensingConfig c = new SensingConfig(ctx, prefs(ctx));
        if (c.server == null || c.userId == null || c.studyId <= 0 || c.consentModes.isEmpty()) return null;
        return c;
    }

    /** Does the study collect this sensor at all? */
    boolean collects(String unit) {
        return consentModes.containsKey(unit);
    }

    /** "required" or "optional" (a sensor the study does not collect counts as required: nothing to decide). */
    String consent(String unit) {
        String m = consentModes.get(unit);
        return m == null ? Units.CONSENT_REQUIRED : m;
    }

    /** May this sensor record now (study collects it, and the participant has not switched an optional one off)? */
    boolean on(String unit) {
        Boolean b = participantOn.get(unit);
        return b != null && b;
    }

    /** The recording window of a sensor: the study's, else the default of that sensor. */
    String window(String unit) {
        String w = windows.get(unit);
        return w == null ? Units.defaultWindow(unit) : w;
    }

    /** The prompts the window maths needs, with the padding that belongs to the sensor (only the accelerometer has any). */
    WindowMath.Spec windowSpec(String unit, long dayStart, long dayEnd) {
        WindowMath.Spec s = new WindowMath.Spec();
        s.mode = window(unit);
        s.prompts = promptWindows;
        if (Units.ACCELEROMETER.equals(unit)) {
            // As documented since the accelerometer existed: from accelBeforeMin before each scheduled prompt until accelAfterMin after it.
            s.padBeforeMs = accelBeforeMs();
            s.padAfterMs = accelAfterMs();
            if (WindowMath.AVAILABILITY.equals(s.mode)) {
                long[][] around = new long[promptTimes.size()][];
                for (int i = 0; i < around.length; i++) around[i] = new long[] {promptTimes.get(i), promptTimes.get(i)};
                s.prompts = around;
            }
        }
        s.dayStart = dayStart;
        s.dayEnd = dayEnd;
        return s;
    }

    boolean usageDaily() {
        return "daily".equals(usage) || "both".equals(usage);
    }

    boolean usageEvents() {
        return "events".equals(usage) || "both".equals(usage);
    }

    /** One row per opened / submitted questionnaire (see PhoneSensingStore.php for when the server keeps it). */
    boolean prompts() {
        return light || activity || accelerometer;
    }

    boolean anyStream() {
        return prompts() || usageDaily() || usageEvents();
    }

    long accelBeforeMs() {
        return accelBeforeMin * 60000L;
    }

    long accelAfterMs() {
        return accelAfterMin * 60000L;
    }
}
