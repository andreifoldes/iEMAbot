package org.iemabot.app.sensing;

import android.content.Context;
import android.content.SharedPreferences;

import org.json.JSONArray;
import org.json.JSONObject;

/**
 * The participant's own choices for the sensors a study makes optional, kept on the phone (the phone, not the server, decides
 * what records) and queued for the server (phone_sensing_state.php), which keeps them as an append-only record. A choice has a
 * time that is strictly later than the previous one for the same sensor, so "on" and "off" never tie. No choice means "not
 * agreed yet": an optional sensor stays off.
 */
final class ConsentStore {
    private static final String PREFS = "esmira_sensing_consent";
    private static final String KEY_PENDING = "pending";

    private ConsentStore() {}

    private static SharedPreferences prefs(Context ctx) {
        return ctx.getSharedPreferences(PREFS, Context.MODE_PRIVATE);
    }

    /** "on", "off", or null when the participant has not decided. */
    static String state(Context ctx, String unit) {
        return prefs(ctx).getString("state." + unit, null);
    }

    static long changedAt(Context ctx, String unit) {
        return prefs(ctx).getLong("at." + unit, 0);
    }

    /** Record a choice (and queue it for the server). Returns the time it was recorded at. */
    static synchronized long set(Context ctx, String unit, boolean on, long now) {
        SharedPreferences p = prefs(ctx);
        long at = Math.max(now, p.getLong("at." + unit, 0) + 1);
        JSONArray pending;
        try {
            pending = new JSONArray(p.getString(KEY_PENDING, "[]"));
        } catch (Exception e) {
            pending = new JSONArray();
        }
        try {
            pending.put(new JSONObject().put("unit", unit).put("state", on ? "on" : "off").put("changedAt", at));
        } catch (Exception ignored) {
            // keys and values above cannot make an invalid object
        }
        p.edit().putString("state." + unit, on ? "on" : "off").putLong("at." + unit, at).putString(KEY_PENDING, pending.toString()).commit();
        return at;
    }

    /** Choices the server has not confirmed yet, oldest first. */
    static synchronized JSONArray pending(Context ctx) {
        try {
            return new JSONArray(prefs(ctx).getString(KEY_PENDING, "[]"));
        } catch (Exception e) {
            return new JSONArray();
        }
    }

    static boolean hasPending(Context ctx) {
        return pending(ctx).length() > 0;
    }

    /** The server has the first `count` pending choices. */
    static synchronized void confirm(Context ctx, int count) {
        JSONArray all = pending(ctx);
        JSONArray rest = new JSONArray();
        for (int i = count; i < all.length(); i++) rest.put(all.opt(i));
        prefs(ctx).edit().putString(KEY_PENDING, rest.toString()).commit();
    }

    /** Another participant or study, or the participant left: forget every choice. */
    static synchronized void clear(Context ctx) {
        prefs(ctx).edit().clear().commit();
    }
}
