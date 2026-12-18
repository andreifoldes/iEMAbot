package org.iemabot.app.sensing;

import android.content.Context;
import android.content.SharedPreferences;

import org.json.JSONArray;
import org.json.JSONObject;

import java.io.BufferedReader;
import java.io.File;
import java.io.FileOutputStream;
import java.io.FileInputStream;
import java.io.InputStreamReader;
import java.io.IOException;
import java.io.OutputStreamWriter;
import java.io.Writer;
import java.nio.charset.StandardCharsets;
import java.util.ArrayList;
import java.util.List;

/**
 * The recording windows of each sensor on this phone. One window is open per sensor while it records (SensingRuntime begins and
 * ends them); each finished window is
 * <ul>
 *   <li>queued for the server (windows.pending, sent with phone_sensing_state.php), so the researcher can tell a quiet window
 *       from one that was never recorded, and</li>
 *   <li>kept in a history (windows.history, 14 days) that sources read after the fact (usage, calls) filter by: only what
 *       happened inside a window the sensor was allowed to record is kept.</li>
 * </ul>
 * Files live in files/sensing_state, apart from the data batches.
 */
final class WindowLog {
    private static final String DIR = "sensing_state";
    private static final String PENDING = "windows.pending";
    private static final String HISTORY = "windows.history";
    private static final String PREFS = "esmira_sensing_windows";
    private static final long KEEP_MS = 14L * 86400_000L;

    private WindowLog() {}

    /** A window that is open now. */
    static final class Open {
        final String unit;
        final String mode;
        /** When recording really began (not before the sensor was ready). */
        final long start;
        /** Identifies the window across reconciles (the start of the window as the study defines it). */
        final long key;
        long expectedEnd;
        final long questionnaireId;
        final long promptTime;

        Open(String unit, String mode, long start, long key, long expectedEnd, long questionnaireId, long promptTime) {
            this.unit = unit;
            this.mode = mode;
            this.start = start;
            this.key = key;
            this.expectedEnd = expectedEnd;
            this.questionnaireId = questionnaireId;
            this.promptTime = promptTime;
        }
    }

    private static SharedPreferences prefs(Context ctx) {
        return ctx.getSharedPreferences(PREFS, Context.MODE_PRIVATE);
    }

    private static File dir(Context ctx) {
        File d = new File(ctx.getFilesDir(), DIR);
        if (!d.isDirectory()) //noinspection ResultOfMethodCallIgnored
            d.mkdirs();
        return d;
    }

    static synchronized Open open(Context ctx, String unit) {
        SharedPreferences p = prefs(ctx);
        long start = p.getLong(unit + ".start", 0);
        if (start <= 0) return null;
        return new Open(unit, p.getString(unit + ".mode", WindowMath.CONTINUOUS), start, p.getLong(unit + ".key", start), p.getLong(unit + ".end", start),
                p.getLong(unit + ".qid", 0), p.getLong(unit + ".prompt", 0));
    }

    static synchronized void begin(Context ctx, String unit, String mode, long start, long key, long expectedEnd, long questionnaireId, long promptTime) {
        prefs(ctx).edit().putLong(unit + ".start", start).putLong(unit + ".key", key).putString(unit + ".mode", mode).putLong(unit + ".end", expectedEnd)
                .putLong(unit + ".qid", questionnaireId).putLong(unit + ".prompt", promptTime).commit();
    }

    static synchronized void extend(Context ctx, String unit, long expectedEnd) {
        prefs(ctx).edit().putLong(unit + ".end", expectedEnd).commit();
    }

    /** Close the open window of a sensor at `end` with a status (complete | truncated | abandoned); queue and remember it. */
    static synchronized void close(Context ctx, String unit, long end, String status, String entryId) {
        Open o = open(ctx, unit);
        if (o == null) return;
        prefs(ctx).edit().remove(unit + ".start").remove(unit + ".key").remove(unit + ".mode").remove(unit + ".end").remove(unit + ".qid").remove(unit + ".prompt").commit();
        try {
            JSONObject w = new JSONObject().put("unit", unit).put("mode", o.mode).put("startTime", o.start).put("endTime", Math.max(end, o.start))
                    .put("questionnaireId", o.questionnaireId).put("promptTime", o.promptTime).put("entryId", entryId == null ? "" : entryId).put("status", status);
            append(new File(dir(ctx), PENDING), w);
            append(new File(dir(ctx), HISTORY), w);
        } catch (Exception ignored) {
            // the window record is best effort; the data itself is not affected
        }
        trimHistory(ctx, end);
    }

    private static void append(File f, JSONObject w) throws IOException {
        try (Writer out = new OutputStreamWriter(new FileOutputStream(f, true), StandardCharsets.UTF_8)) {
            out.write(w.toString());
            out.write('\n');
        }
    }

    private static List<JSONObject> read(File f) {
        List<JSONObject> out = new ArrayList<>();
        if (!f.exists()) return out;
        try (BufferedReader r = new BufferedReader(new InputStreamReader(new FileInputStream(f), StandardCharsets.UTF_8))) {
            String line;
            while ((line = r.readLine()) != null) {
                try {
                    out.add(new JSONObject(line));
                } catch (Exception ignored) {
                    // a line cut short when the app was killed
                }
            }
        } catch (IOException ignored) {
            // unreadable: treat as empty
        }
        return out;
    }

    private static void trimHistory(Context ctx, long now) {
        File f = new File(dir(ctx), HISTORY);
        if (!f.exists() || f.length() < 20_000) return;
        List<JSONObject> keep = new ArrayList<>();
        for (JSONObject w : read(f)) if (w.optLong("endTime") > now - KEEP_MS) keep.add(w);
        try (Writer out = new OutputStreamWriter(new FileOutputStream(f, false), StandardCharsets.UTF_8)) {
            for (JSONObject w : keep) out.write(w.toString() + "\n");
        } catch (IOException ignored) {
            // the next trim tries again
        }
    }

    /** Finished windows the server has not been told about, oldest first (at most `max`). */
    static synchronized JSONArray pending(Context ctx, int max) {
        JSONArray a = new JSONArray();
        for (JSONObject w : read(new File(dir(ctx), PENDING))) {
            if (a.length() >= max) break;
            a.put(w);
        }
        return a;
    }

    /** The server has the first `count` pending windows. */
    static synchronized void confirm(Context ctx, int count) {
        File f = new File(dir(ctx), PENDING);
        List<JSONObject> all = read(f);
        try (Writer out = new OutputStreamWriter(new FileOutputStream(f, false), StandardCharsets.UTF_8)) {
            for (int i = count; i < all.size(); i++) out.write(all.get(i).toString() + "\n");
        } catch (IOException ignored) {
            // they are sent again and the server ignores the repeat
        }
    }

    /**
     * The stretches inside [from, to) in which a sensor was allowed to record: its finished windows from the history plus the
     * window that is open now. For sources that are read after the fact.
     */
    static synchronized List<long[]> intervals(Context ctx, String unit, long from, long to) {
        List<long[]> out = new ArrayList<>();
        for (JSONObject w : read(new File(dir(ctx), HISTORY))) {
            if (!unit.equals(w.optString("unit"))) continue;
            long s = Math.max(w.optLong("startTime"), from);
            long e = Math.min(w.optLong("endTime"), to);
            if (e > s) out.add(new long[] {s, e});
        }
        Open o = open(ctx, unit);
        if (o != null) {
            long s = Math.max(o.start, from);
            if (to > s) out.add(new long[] {s, to});
        }
        return out;
    }

    static synchronized void clear(Context ctx) {
        prefs(ctx).edit().clear().commit();
        File[] files = dir(ctx).listFiles();
        if (files == null) return;
        for (File f : files) //noinspection ResultOfMethodCallIgnored
            f.delete();
    }
}
