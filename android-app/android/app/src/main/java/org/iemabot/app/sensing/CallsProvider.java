package org.iemabot.app.sensing;

import android.Manifest;
import android.content.Context;
import android.content.pm.PackageManager;
import android.database.Cursor;
import android.os.Build;
import android.provider.CallLog;

import org.json.JSONArray;

import java.util.ArrayList;
import java.util.List;

/**
 * Calls (calls stream), read after the fact from Android's call log: one row per call that overlaps a recording window, with
 * its start, duration in seconds, direction and a keyed hash of the number. Only the date, duration, type and number columns
 * are read; the number is hashed on the spot, and names (also cached ones), message content and every other column are never
 * touched.
 */
final class CallsProvider extends BaseProvider {
    @Override
    public String unit() {
        return Units.CALLS;
    }

    @Override
    public boolean available(Context ctx) {
        if (!Distribution.callLog()) return false; // the Google Play build has no call-log permission
        PackageManager pm = ctx.getPackageManager();
        if (pm.hasSystemFeature(PackageManager.FEATURE_TELEPHONY)) return true;
        return Build.VERSION.SDK_INT >= 33 && pm.hasSystemFeature(PackageManager.FEATURE_TELEPHONY_CALLING);
    }

    @Override
    public String tier(Context ctx) {
        return available(ctx) ? TIER_PLATFORM : TIER_NONE;
    }

    private static boolean granted(Context ctx) {
        return ctx.checkSelfPermission(Manifest.permission.READ_CALL_LOG) == PackageManager.PERMISSION_GRANTED;
    }

    @Override
    public List<String> needs(Context ctx) {
        List<String> n = new ArrayList<>();
        if (available(ctx) && !granted(ctx)) n.add("calls"); // in the Google Play build the permission does not exist: nothing to ask for
        return n;
    }

    @Override
    public void start(Context ctx, SensingConfig cfg, long until) {}

    @Override
    public void stop(Context ctx, SensingConfig cfg) {}

    @Override
    public boolean retrospective() {
        return true;
    }

    @Override
    public boolean collect(Context ctx, SensingConfig cfg, long from, long to, List<long[]> intervals) {
        if (cfg == null || !cfg.on(Units.CALLS)) return true;
        if (!granted(ctx)) return false;
        if (to <= from) return true;
        byte[] key = DeviceKey.get(ctx);
        String window = cfg.window(Units.CALLS);
        long newest = 0;
        try (Cursor c = ctx.getContentResolver().query(
                CallLog.Calls.CONTENT_URI,
                new String[] {CallLog.Calls.DATE, CallLog.Calls.DURATION, CallLog.Calls.TYPE, CallLog.Calls.NUMBER},
                CallLog.Calls.DATE + " >= ? AND " + CallLog.Calls.DATE + " < ?",
                new String[] {String.valueOf(from), String.valueOf(to)},
                CallLog.Calls.DATE + " ASC")) {
            if (c == null) return false;
            while (c.moveToNext()) {
                long start = c.getLong(0);
                long durationS = c.getLong(1);
                if (!CallRules.overlaps(intervals, start, durationS)) continue;
                SensingStore.append(ctx, "calls", new JSONArray()
                        .put(start)
                        .put(Math.max(0, durationS))
                        .put(CallRules.direction(c.getInt(2)))
                        .put(CallRules.contact(key, c.getString(3))), TIER_PLATFORM, window);
                newest = Math.max(newest, start);
            }
        } catch (SecurityException | IllegalArgumentException e) {
            return false; // permission revoked meanwhile, or this phone's call log provider refuses: try again later
        }
        if (newest > 0) sampled(ctx, Units.CALLS, newest);
        return true;
    }
}
