package org.iemabot.app.sensing;

import android.content.Context;
import android.content.SharedPreferences;
import android.util.Base64;

import java.security.SecureRandom;

/**
 * The random key that identifiers are hashed with before they leave the phone (Hashing): Wi-Fi access points and phone numbers.
 * Made on first use, kept in the app's private storage (backups are off), never sent anywhere, and dropped when the participant
 * leaves the study, so a new participant on the same phone cannot be linked to the previous one.
 */
final class DeviceKey {
    private static final String PREFS = "esmira_sensing_key";
    private static final String KEY = "key";

    private DeviceKey() {}

    private static SharedPreferences prefs(Context ctx) {
        return ctx.getSharedPreferences(PREFS, Context.MODE_PRIVATE);
    }

    static synchronized byte[] get(Context ctx) {
        SharedPreferences p = prefs(ctx);
        String stored = p.getString(KEY, null);
        if (stored != null) {
            try {
                byte[] k = Base64.decode(stored, Base64.NO_WRAP);
                if (k.length == 32) return k;
            } catch (IllegalArgumentException ignored) {
                // a damaged value: make a new key
            }
        }
        byte[] k = new byte[32];
        new SecureRandom().nextBytes(k);
        p.edit().putString(KEY, Base64.encodeToString(k, Base64.NO_WRAP)).commit();
        return k;
    }

    static synchronized void clear(Context ctx) {
        prefs(ctx).edit().clear().commit();
    }
}
