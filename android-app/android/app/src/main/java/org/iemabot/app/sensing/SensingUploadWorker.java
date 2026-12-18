package org.iemabot.app.sensing;

import android.content.Context;
import android.net.ConnectivityManager;

import androidx.annotation.NonNull;
import androidx.work.Worker;
import androidx.work.WorkerParameters;

import org.json.JSONArray;
import org.json.JSONObject;

import java.io.BufferedReader;
import java.io.ByteArrayOutputStream;
import java.io.File;
import java.io.FileInputStream;
import java.io.InputStream;
import java.io.InputStreamReader;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.nio.charset.StandardCharsets;
import java.util.List;
import java.util.Scanner;
import java.util.zip.GZIPOutputStream;

/**
 * Background round, about every hour while online (WorkManager): collects app usage, renews the
 * activity-recognition registration and the next accelerometer alarm (both can get lost), then uploads
 * every queued batch to api/phone_sensing.php, one request per batch, gzip-compressed. A batch is deleted
 * once the server has it (or says it never will); anything else leaves it for the next round.
 * On a metered network (mobile data, or a Wi-Fi the phone treats as metered such as a hotspot) the
 * upload follows the study's rule (SensingConfig.uploadNetwork): held back, it waits for Wi-Fi.
 */
public class SensingUploadWorker extends Worker {
    static final String WORK_NAME = "esmira-phone-sensing";
    /** One-off round that waits for an unmetered network (PhoneSensing.uploadOnWifi). */
    static final String WIFI_WORK_NAME = "esmira-phone-sensing-wifi";
    /** Last time the server accepted a batch (epoch ms), shown in the app's Phone sensing panel. */
    static final String KEY_LAST_UPLOAD = "lastUpload";
    /** ESMira server protocol version this client speaks (Main::SERVER_VERSION). */
    private static final int PROTOCOL_VERSION = 12;

    public SensingUploadWorker(@NonNull Context context, @NonNull WorkerParameters params) {
        super(context, params);
    }

    @NonNull
    @Override
    public Result doWork() {
        Context ctx = getApplicationContext();
        SensingConfig cfg = SensingConfig.load(ctx);
        if (cfg == null) return Result.success();

        // Windows, providers and the accelerometer alarm first; then what is read after the fact; then what the server must know
        // before it sees any data (the participant's choices), and only then the data.
        SensingRuntime.reconcile(ctx, "round");
        AccelerometerService.schedule(ctx, cfg, false);
        SensingRuntime.collectRetrospective(ctx, cfg);
        if (leftMeanwhile(ctx, cfg)) return Result.success();

        String stateStatus = StateSync.run(ctx, cfg);
        if (leftMeanwhile(ctx, cfg)) return Result.success();
        if ("withdrawn".equals(stateStatus)) {
            PhoneSensing.stopAll(ctx);
            return Result.success();
        }
        if ("other_device".equals(stateStatus)) return Result.success();

        SensingStore.sealAll(ctx);
        List<File> ready = SensingStore.ready(ctx);
        if (ready.isEmpty()) return Result.success();
        // Oldest first: once the oldest batch has waited long enough, everything goes (it catches up).
        long waited = System.currentTimeMillis() - ready.get(0).lastModified();
        if (isMetered(ctx) && !cfg.mayUseMetered(waited)) {
            PhoneSensing.uploadOnWifi(ctx);
            return Result.success();
        }
        for (File batch : ready) {
            // Data of a sensor the participant decides on waits until the server has their choice: without it the server would
            // treat the data as not agreed to, and the phone would delete it.
            // Checked for every batch: a choice made while the round runs is not known to the server yet either.
            if (leftMeanwhile(ctx, cfg)) return Result.success();
            if (ConsentStore.hasPending(ctx) && usesOptionalSensor(cfg, SensingStore.parse(batch)[0])) continue;
            String status;
            try {
                status = upload(cfg, batch);
            } catch (Exception e) {
                return Result.success(); // offline or server trouble: the next round tries again
            }
            if (status == null) return Result.success();
            if ("other_device".equals(status)) {
                // Another device holds this participant id (a study that allows one device per id). What was collected
                // here is kept, not deleted: the batches go out in a later round once this device holds the id again.
                return Result.success();
            }
            if ("withdrawn".equals(status)) {
                PhoneSensing.stopAll(ctx);
                return Result.success();
            }
            if ("ok".equals(status) || "duplicate".equals(status))
                SensingConfig.prefs(ctx).edit().putLong(KEY_LAST_UPLOAD, System.currentTimeMillis()).apply();
            //noinspection ResultOfMethodCallIgnored
            batch.delete(); // ok, duplicate, disabled, rejected
        }
        return Result.success();
    }

    /**
     * The participant left, or the study or participant changed, while this round was running (stopAll cancels the work but cannot
     * interrupt a round that is in the middle of something): stop at once, so that nothing is recreated or sent after the wipe.
     */
    private boolean leftMeanwhile(Context ctx, SensingConfig started) {
        if (isStopped()) return true;
        SensingConfig now = SensingConfig.load(ctx);
        return now == null || !now.userId.equals(started.userId) || now.studyId != started.studyId;
    }

    private static boolean usesOptionalSensor(SensingConfig cfg, String stream) {
        for (String unit : Units.unitsOfStream(stream)) if (cfg.collects(unit) && Units.CONSENT_OPTIONAL.equals(cfg.consent(unit))) return true;
        return false;
    }

    /** Mobile data, or a Wi-Fi Android counts as metered. Unknown counts as metered (the safe side). */
    private static boolean isMetered(Context ctx) {
        ConnectivityManager cm = (ConnectivityManager) ctx.getSystemService(Context.CONNECTIVITY_SERVICE);
        return cm == null || cm.isActiveNetworkMetered();
    }

    /** Upload one batch; returns the server's status, or null when it did not accept it (try later). */
    private String upload(SensingConfig cfg, File batch) throws Exception {
        String[] parts = SensingStore.parse(batch);
        StringBuilder rows = new StringBuilder();
        try (BufferedReader r = new BufferedReader(new InputStreamReader(new FileInputStream(batch), StandardCharsets.UTF_8))) {
            String line;
            while ((line = r.readLine()) != null) {
                try {
                    new JSONArray(line); // skips a line cut short when the app was killed mid-write
                } catch (Exception e) {
                    continue;
                }
                if (rows.length() > 0) rows.append(',');
                rows.append(line);
            }
        }
        if (rows.length() == 0) return "ok"; // nothing usable in it

        String[] units = Units.unitsOfStream(parts[0]);
        String windowMode = !parts[3].isEmpty() ? parts[3] : (units.length > 0 ? cfg.window(units[0]) : "");
        String body = SensingHttp.bodyStart(cfg, StateSync.appVersion(getApplicationContext()))
                + ",\"stream\":" + JSONObject.quote(parts[0])
                + ",\"batchId\":" + JSONObject.quote(parts[1])
                + ",\"source\":" + JSONObject.quote(parts[2])
                + ",\"specVersion\":" + SensingHttp.SPEC_VERSION
                + ",\"windowMode\":" + JSONObject.quote(windowMode)
                + ",\"rows\":[" + rows + "]}";
        JSONObject res = SensingHttp.post(cfg, "phone_sensing.php", body);
        if (res == null) return null;
        JSONObject data = res.optJSONObject("dataset");
        return data == null ? null : data.optString("status", null);
    }
}
