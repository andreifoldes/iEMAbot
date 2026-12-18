package org.iemabot.app.sensing;

import android.content.Context;
import android.content.pm.ApplicationInfo;

/**
 * Debug builds only (a release build is not debuggable): lets a tester narrow which provider tiers a sensor may use, to run the
 * fallbacks on a phone or emulator that has the best one. Set the preference named by `key` in esmira_sensing.xml to a list of
 * tiers (for example "raw"); with none set, or in a release build, every tier is allowed.
 */
final class DebugTiers {
    private DebugTiers() {}

    /**
     * Debug builds only: a step counter that a tester controls, for phones and emulators that have no step-counter sensor. The value is
     * the number in the file files/debug-step-counter (a file, not a preference, because the app caches its preferences and would not
     * see a value changed from outside). Null when there is none, and always in a release build.
     */
    static Long fakeStepCounter(Context ctx) {
        if ((ctx.getApplicationInfo().flags & ApplicationInfo.FLAG_DEBUGGABLE) == 0) return null;
        java.io.File f = new java.io.File(ctx.getFilesDir(), "debug-step-counter");
        if (!f.exists()) return null;
        try (java.io.BufferedReader r = new java.io.BufferedReader(new java.io.FileReader(f))) {
            return Long.parseLong(r.readLine().trim());
        } catch (Exception e) {
            return null;
        }
    }

    static boolean allows(Context ctx, String key, String tier) {
        if ((ctx.getApplicationInfo().flags & ApplicationInfo.FLAG_DEBUGGABLE) == 0) return true;
        String only = SensingConfig.prefs(ctx).getString(key, null);
        return only == null || only.contains(tier);
    }
}
