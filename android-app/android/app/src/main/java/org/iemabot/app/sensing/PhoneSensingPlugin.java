package org.iemabot.app.sensing;

import android.Manifest;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.net.Uri;
import android.os.Build;
import android.provider.Settings;

import com.getcapacitor.JSArray;
import com.getcapacitor.JSObject;
import com.getcapacitor.PermissionState;
import com.getcapacitor.Plugin;
import com.getcapacitor.PluginCall;
import com.getcapacitor.PluginMethod;
import com.getcapacitor.annotation.CapacitorPlugin;
import com.getcapacitor.annotation.Permission;
import com.getcapacitor.annotation.PermissionCallback;

import org.json.JSONArray;
import org.json.JSONObject;

import java.util.List;

/**
 * JS bridge for phone sensing (web-pwa/src/lib/phoneSensing.ts). The web layer hands over the study's
 * phoneSensing* settings and the upcoming prompt times on every app start (configure), reports each
 * opened / submitted questionnaire (promptEvent), and asks for the permissions the study needs.
 */
@CapacitorPlugin(
        name = "PhoneSensing",
        permissions = {
                @Permission(alias = "activity", strings = { Manifest.permission.ACTIVITY_RECOGNITION }),
                @Permission(alias = "location", strings = { Manifest.permission.ACCESS_FINE_LOCATION, Manifest.permission.ACCESS_COARSE_LOCATION }),
                @Permission(alias = "backgroundLocation", strings = { Manifest.permission.ACCESS_BACKGROUND_LOCATION }),
                @Permission(alias = "calls", strings = { Manifest.permission.READ_CALL_LOG }),
        }
)
public class PhoneSensingPlugin extends Plugin {
    /** How long the accelerometer keeps recording after a questionnaire was opened if it is never submitted. */
    private static final long OPEN_QUESTIONNAIRE_MAX_MS = 30 * 60000L;
    private static final long LIGHT_SAMPLE_MS = 1500;

    @PluginMethod
    public void configure(PluginCall call) {
        String server = call.getString("server");
        String userId = call.getString("userId");
        long studyId = call.getData().optLong("studyId", 0);
        if (server == null || userId == null || studyId <= 0 || !server.startsWith("http")) {
            call.reject("server, userId and studyId are required");
            return;
        }
        if (!server.endsWith("/")) server += "/";
        Context ctx = getContext();
        SharedPreferences prefs = SensingConfig.prefs(ctx);
        boolean sameTarget = server.equals(prefs.getString("server", null))
                && userId.equals(prefs.getString("userId", null))
                && studyId == prefs.getLong("studyId", 0);
        if (!sameTarget) {
            // Another participant or study: nothing collected for the previous one belongs to this one. Stop what is running for
            // them first (a recording in progress would otherwise write into the new participant's queue), then wipe.
            PhoneSensing.stopAll(ctx);
        }

        String usage = call.getString("usage", "");
        if (!"daily".equals(usage) && !"events".equals(usage) && !"both".equals(usage)) usage = "";
        JSONArray times = new JSONArray();
        JSArray promptTimes = call.getArray("promptTimes", new JSArray());
        for (int i = 0; i < promptTimes.length(); i++) {
            long t = promptTimes.optLong(i, 0);
            if (t > 0) times.put(t);
        }
        SharedPreferences.Editor e = prefs.edit()
                .putString("server", server)
                .putString("userId", userId)
                .putLong("studyId", studyId)
                .putString("accessKey", call.getString("accessKey", ""))
                .putString("deviceToken", call.getString("deviceToken", ""))
                .putBoolean("light", Boolean.TRUE.equals(call.getBoolean("light", false)))
                .putBoolean("activity", Boolean.TRUE.equals(call.getBoolean("activity", false)))
                .putBoolean("accelerometer", Boolean.TRUE.equals(call.getBoolean("accelerometer", false)))
                .putInt("accelBeforeMin", clamp(call.getInt("accelBeforeMin", 10), 0, 60))
                .putInt("accelAfterMin", clamp(call.getInt("accelAfterMin", 10), 0, 60))
                .putInt("accelHz", clamp(call.getInt("accelHz", 20), 1, 100))
                .putString("usage", usage)
                .putString("uploadNetwork", SensingConfig.normalizeNetwork(call.getString("uploadNetwork")))
                .putInt("wifiFallbackHours", SensingConfig.clampFallbackHours(call.getInt("wifiFallbackHours", 24)))
                .putString("promptTimes", times.toString())
                .putString("promptWindows", promptWindows(call.getArray("promptWindows", new JSArray())).toString())
                .putInt("locationMinutes", clamp(call.getInt("locationMinutes", 5), 1, 60))
                .putInt("wifiMinutes", clamp(call.getInt("wifiMinutes", 15), 5, 120))
                .putInt("lightMinutes", clamp(call.getInt("lightMinutes", 5), 1, 60))
                .putBoolean("locationCoarse", Boolean.TRUE.equals(call.getBoolean("locationCoarse", false)));
        // The per-sensor settings (consent mode and window of every sensor the study collects). A web layer from before them
        // sends none; the legacy flags then say what is collected.
        if (call.getData().has("units")) e.putString("units", call.getArray("units", new JSArray()).toString());
        else e.remove("units");
        // App usage is read from when it was first enabled on this device (consent), never further back.
        if (!usage.isEmpty() && !prefs.contains(UsageCollector.KEY_SINCE))
            e.putLong(UsageCollector.KEY_SINCE, System.currentTimeMillis());
        e.commit();

        if (SensingConfig.load(ctx) == null) {
            PhoneSensing.stopAll(ctx); // the study senses nothing (any more)
        } else {
            PhoneSensing.apply(ctx, true);
            SensingRuntime.reconcile(ctx, "configure");
            PhoneSensing.uploadSoon(ctx);
        }
        call.resolve(status(ctx));
    }

    /** [[start, end], ...] of the upcoming questionnaire windows, dropping what is not a window. */
    private static JSONArray promptWindows(JSArray in) {
        JSONArray out = new JSONArray();
        for (int i = 0; i < in.length(); i++) {
            JSONObject w = in.optJSONObject(i);
            long start = w == null ? 0 : w.optLong("start", 0);
            long end = w == null ? 0 : w.optLong("end", 0);
            if (start > 0 && end >= start) out.put(new JSONArray().put(start).put(end));
        }
        return out;
    }

    private static int clamp(Integer v, int min, int max) {
        return Math.max(min, Math.min(max, v == null ? min : v));
    }

    /** The participant switched "Wait for Wi-Fi" in the Phone sensing panel (the web layer checks the study allows it). */
    @PluginMethod
    public void setUploadNetwork(PluginCall call) {
        Context ctx = getContext();
        SensingConfig.prefs(ctx).edit()
                .putString("uploadNetwork", SensingConfig.normalizeNetwork(call.getString("uploadNetwork")))
                .putInt("wifiFallbackHours", SensingConfig.clampFallbackHours(call.getInt("wifiFallbackHours", 24)))
                .commit();
        if (SensingConfig.load(ctx) != null) PhoneSensing.uploadSoon(ctx);
        call.resolve(status(ctx));
    }

    @PluginMethod
    public void status(PluginCall call) {
        call.resolve(status(getContext()));
    }

    private JSObject status(Context ctx) {
        JSObject s = new JSObject();
        s.put("configured", SensingConfig.load(ctx) != null);
        s.put("lightSensor", LightSampler.available(ctx));
        s.put("accelerometer", AccelerometerService.available(ctx));
        s.put("playServices", ActivityTracker.playServicesAvailable(ctx));
        s.put("activityPermission", activityPermission());
        s.put("usageAccess", UsageCollector.hasAccess(ctx));
        s.put("pendingBatches", SensingStore.pendingCount(ctx));
        SharedPreferences prefs = SensingConfig.prefs(ctx);
        s.put("lastUpload", prefs.getLong(SensingUploadWorker.KEY_LAST_UPLOAD, 0));
        s.put("uploadNetwork", SensingConfig.normalizeNetwork(prefs.getString("uploadNetwork", null)));
        s.put("wifiFallbackHours", SensingConfig.clampFallbackHours(prefs.getInt("wifiFallbackHours", 24)));
        s.put("units", unitsJson(ctx));
        return s;
    }

    /** Every sensor the study collects, as the web layer's UnitStatus: what was asked, whether it may record, how, and what is missing. */
    private static JSArray unitsJson(Context ctx) {
        JSArray out = new JSArray();
        SensingConfig cfg = SensingConfig.load(ctx);
        if (cfg == null) return out;
        for (String unit : Units.ALL) {
            SensorProvider p = Providers.get(unit);
            if (p == null || !cfg.collects(unit)) continue;
            JSObject u = new JSObject();
            u.put("unit", unit);
            u.put("consent", cfg.consent(unit));
            u.put("window", cfg.window(unit));
            u.put("on", cfg.on(unit));
            u.put("available", p.available(ctx));
            u.put("tier", p.tier(ctx));
            JSArray needs = new JSArray();
            List<String> n = p.needs(ctx);
            for (String kind : n) needs.put(kind);
            u.put("needs", needs);
            u.put("lastSampleAt", BaseProvider.lastSampleAt(ctx, unit));
            out.put(u);
        }
        return out;
    }

    private JSObject unitsResult() {
        JSObject r = new JSObject();
        r.put("units", unitsJson(getContext()));
        return r;
    }

    @PluginMethod
    public void units(PluginCall call) {
        call.resolve(unitsResult());
    }

    /** The participant switched an optional sensor on or off in Settings. Only sensors the study makes optional can be switched. */
    @PluginMethod
    public void setConsent(PluginCall call) {
        Context ctx = getContext();
        SensingConfig cfg = SensingConfig.load(ctx);
        String unit = call.getString("unit", "");
        Boolean on = call.getBoolean("on");
        if (cfg == null || on == null || !cfg.collects(unit) || !Units.CONSENT_OPTIONAL.equals(cfg.consent(unit))) {
            call.reject("This sensor cannot be switched");
            return;
        }
        long at = ConsentStore.set(ctx, unit, on, System.currentTimeMillis());
        if (on) SensingRuntime.consentedNow(ctx, unit, at); // nothing from before this moment is read for it
        SensingRuntime.reconcile(ctx, "consent");
        PhoneSensing.apply(ctx, true); // the accelerometer alarm, the activity registration and the like follow the new choice
        StateSync.soon(ctx);
        call.resolve(unitsResult());
    }

    /**
     * Ask for one kind of permission (the web layer's PermissionKind). Background location is not a dialog on Android 11+: the
     * participant chooses "Allow all the time" on the app's settings page, which is opened here.
     */
    @PluginMethod
    public void requestPermission(PluginCall call) {
        String kind = call.getString("kind", "");
        if (("calls".equals(kind) && !Distribution.callLog()) || ("background_location".equals(kind) && !Distribution.backgroundLocation())) {
            call.reject("This permission is not part of this build of the app");
            return;
        }
        String alias = null;
        switch (kind) {
            case "activity": alias = "activity"; break;
            case "location": alias = "location"; break;
            case "calls": alias = "calls"; break;
            case "background_location":
                if (Build.VERSION.SDK_INT >= 30) {
                    openAppSettings(call);
                    return;
                }
                alias = "backgroundLocation";
                break;
            case "usage_access":
                openUsageAccessSettings(call);
                return;
            default:
                call.reject("Unknown permission");
                return;
        }
        if (getPermissionState(alias) == PermissionState.GRANTED) permissionResult(call);
        else requestPermissionForAlias(alias, call, "permissionResult");
    }

    private void openAppSettings(PluginCall call) {
        Context ctx = getContext();
        try {
            ctx.startActivity(new Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.parse("package:" + ctx.getPackageName()))
                    .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK));
            call.resolve(unitsResult());
        } catch (Exception e) {
            call.reject("App settings are not available on this device");
        }
    }

    @PermissionCallback
    private void permissionResult(PluginCall call) {
        Context ctx = getContext();
        SensingRuntime.reconcile(ctx, "permission");
        PhoneSensing.apply(ctx, true);
        call.resolve(unitsResult());
    }

    /** "granted", "denied" or "prompt" (Android asks; before Android 10 it is granted at install). */
    private String activityPermission() {
        if (Build.VERSION.SDK_INT < 29) return "granted";
        PermissionState state = getPermissionState("activity");
        if (state == PermissionState.GRANTED) return "granted";
        if (state == PermissionState.DENIED) return "denied";
        return "prompt";
    }

    @PluginMethod
    public void requestActivityPermission(PluginCall call) {
        if ("granted".equals(activityPermission())) {
            activityPermissionResult(call);
            return;
        }
        requestPermissionForAlias("activity", call, "activityPermissionResult");
    }

    @PermissionCallback
    private void activityPermissionResult(PluginCall call) {
        Context ctx = getContext();
        SensingRuntime.reconcile(ctx, "permission"); // starts activity recognition (or its fallback) if it may record now
        call.resolve(status(ctx));
    }

    /** Opens Android's Usage access screen; the web layer re-reads the status when the app is visible again. */
    @PluginMethod
    public void openUsageAccessSettings(PluginCall call) {
        Context ctx = getContext();
        Intent intent = new Intent(Settings.ACTION_USAGE_ACCESS_SETTINGS)
                .setData(Uri.parse("package:" + ctx.getPackageName()))
                .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
        try {
            ctx.startActivity(intent); // straight to this app's switch where supported (Android 10+)
        } catch (Exception e) {
            try {
                ctx.startActivity(new Intent(Settings.ACTION_USAGE_ACCESS_SETTINGS).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK));
            } catch (Exception e2) {
                call.reject("Usage access settings are not available on this device");
                return;
            }
        }
        call.resolve();
    }

    /**
     * A questionnaire was opened ("opened") or finished ("submitted" / "closed"). Records a `prompts` row
     * with the ambient light and the current activity, and keeps the accelerometer recording while the
     * questionnaire is open and accelAfterMin after it.
     */
    @PluginMethod
    public void promptEvent(PluginCall call) {
        Context ctx = getContext();
        SensingConfig cfg = SensingConfig.load(ctx);
        String event = call.getString("event", "opened");
        long questionnaireId = call.getData().optLong("questionnaireId", 0);
        String questionnaire = call.getString("questionnaire", "");
        long now = System.currentTimeMillis();
        if (cfg == null) {
            call.resolve(new JSObject());
            return;
        }
        // The "response" window of every sensor runs from opening the questionnaire to submitting or closing it.
        if ("opened".equals(event)) ResponseState.opened(ctx, questionnaireId, now);
        else ResponseState.closed(ctx, now, "submitted".equals(event));
        SensingRuntime.reconcile(ctx, "opened".equals(event) ? "opened" : "submitted".equals(event) ? "submitted" : "closed");
        if (!cfg.prompts()) {
            call.resolve(new JSObject());
            return;
        }

        // The accelerometer is started and stopped with its window by SensingRuntime.reconcile above (AccelerometerProvider).

        new Thread(() -> {
            Float lux = cfg.light ? LightSampler.sample(ctx, LIGHT_SAMPLE_MS) : null;
            SharedPreferences prefs = SensingConfig.prefs(ctx);
            String activity = cfg.activity ? prefs.getString(ActivityTracker.KEY_CURRENT, "") : "";
            long since = cfg.activity && !activity.isEmpty() ? prefs.getLong(ActivityTracker.KEY_SINCE, 0) : 0;
            JSONArray row = new JSONArray()
                    .put(now)
                    .put(event)
                    .put(questionnaireId)
                    .put(questionnaire == null ? "" : questionnaire)
                    .put(lux == null ? "" : String.valueOf(lux))
                    .put(activity)
                    .put(since > 0 ? String.valueOf(since) : "");
            SensingStore.append(ctx, "prompts", row);
            if (!"opened".equals(event)) PhoneSensing.uploadSoon(ctx);
            JSObject res = new JSObject();
            if (lux != null) res.put("lightLux", lux.doubleValue());
            if (!activity.isEmpty()) res.put("activity", activity);
            call.resolve(res);
        }, "prompt-event").start();
    }

    /** Sign-out / leaving the study. */
    @PluginMethod
    public void cancel(PluginCall call) {
        PhoneSensing.stopAll(getContext());
        call.resolve(new JSObject());
    }
}
