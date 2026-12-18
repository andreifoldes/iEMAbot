package org.iemabot.app.sensing;

/** When start() (called again on every reconcile) has to register the location updates again and when it can leave them as they are. */
final class LocationRegistration {
    /** Registrations get lost (force stop, update, reboot of Play services): renew at least this often. */
    static final long MAX_AGE_MS = 6L * 3600_000L;

    private LocationRegistration() {}

    static String signature(String tier, long intervalMs, long bootCount) {
        return tier + "|" + intervalMs + "|" + bootCount;
    }

    static boolean needed(String previousSignature, long previousAt, String signature, long now) {
        if (previousSignature == null || !previousSignature.equals(signature)) return true;
        return previousAt <= 0 || now < previousAt || now - previousAt >= MAX_AGE_MS;
    }
}
