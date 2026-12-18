package org.iemabot.app.sensing;

import android.content.Context;
import android.content.pm.PackageManager;
import android.os.PowerManager;

import org.json.JSONArray;
import org.json.JSONObject;

import java.util.List;

import androidx.work.Constraints;
import androidx.work.ExistingWorkPolicy;
import androidx.work.NetworkType;
import androidx.work.OneTimeWorkRequest;
import androidx.work.WorkManager;

/**
 * Tells the server what is not sensor data (api/phone_sensing_state.php): the participant's consent choices, how each sensor is
 * doing (provider tier, missing permission, battery optimisation, newest reading) and the recording windows that are over. Run
 * at the start of every upload round, before any data is sent: the server judges each reading by the consent that was on when it
 * was taken, so it has to know the choices first.
 */
final class StateSync {
    static final String WORK_NAME = "esmira-phone-sensing-state";
    private static final int MAX_WINDOWS = 150;

    private StateSync() {}

    static String appVersion(Context ctx) {
        try {
            String v = ctx.getPackageManager().getPackageInfo(ctx.getPackageName(), 0).versionName;
            return v == null ? "" : v.replaceAll("[^A-Za-z0-9_.+\\-]", "");
        } catch (PackageManager.NameNotFoundException e) {
            return "";
        }
    }

    /** A participant changed a choice: send it soon, without waiting for the hourly round. */
    static void soon(Context ctx) {
        Constraints online = new Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build();
        WorkManager.getInstance(ctx).enqueueUniqueWork(WORK_NAME, ExistingWorkPolicy.REPLACE,
                new OneTimeWorkRequest.Builder(SensingUploadWorker.class).setConstraints(online).build());
    }

    /** The sensor state as the server takes it: [{unit, tier, permission, batteryOpt, lastSampleAt}] for every sensor the study collects. */
    static JSONArray deviceState(Context ctx, SensingConfig cfg) {
        JSONArray a = new JSONArray();
        PowerManager pm = (PowerManager) ctx.getSystemService(Context.POWER_SERVICE);
        String battery = pm != null && pm.isIgnoringBatteryOptimizations(ctx.getPackageName()) ? "ok" : "restricted";
        for (String unit : Units.ALL) {
            SensorProvider p = Providers.get(unit);
            if (p == null || !cfg.collects(unit)) continue;
            List<String> needs = p.needs(ctx);
            try {
                a.put(new JSONObject().put("unit", unit).put("tier", p.tier(ctx))
                        .put("permission", needs.isEmpty() ? "granted" : needs.get(0)).put("batteryOpt", battery)
                        .put("lastSampleAt", BaseProvider.lastSampleAt(ctx, unit)));
            } catch (Exception ignored) {
                // the keys are fixed
            }
        }
        return a;
    }

    /**
     * Send pending consent choices, sensor state and finished windows.
     * @return the server's status: "ok", "withdrawn" (the participant left: stop everything), "other_device" (another device holds the id),
     *         or null when it could not be sent (offline, old server without the endpoint): everything stays queued
     */
    static String run(Context ctx, SensingConfig cfg) {
        try {
            JSONArray consent = ConsentStore.pending(ctx);
            JSONArray windows = WindowLog.pending(ctx, MAX_WINDOWS);
            String body = SensingHttp.bodyStart(cfg, appVersion(ctx))
                    + ",\"consent\":" + consent + ",\"deviceState\":" + deviceState(ctx, cfg) + ",\"windows\":" + windows + "}";
            JSONObject res = SensingHttp.post(cfg, "phone_sensing_state.php", body);
            if (res == null) return null;
            JSONObject data = res.optJSONObject("dataset");
            String status = data == null ? null : data.optString("status", null);
            if ("withdrawn".equals(status) || "other_device".equals(status)) return status;
            ConsentStore.confirm(ctx, consent.length());
            WindowLog.confirm(ctx, windows.length());
            return "ok";
        } catch (Exception e) {
            return null;
        }
    }
}
