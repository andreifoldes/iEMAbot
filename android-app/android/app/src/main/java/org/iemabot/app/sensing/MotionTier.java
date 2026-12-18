package org.iemabot.app.sensing;

/** Which way the motion (activity) sensor works on this phone. Pure logic, no Android classes. */
final class MotionTier {
    /** After Google activity recognition failed to register, it is not tried again for this long (the other tiers carry on meanwhile). */
    static final long GMS_RETRY_MS = 6 * 3_600_000L;

    private MotionTier() {}

    /**
     * The best tier that works right now: Google Activity Recognition (gms) first, then the platform's step counter, then short
     * accelerometer bursts (raw), else none. Values are SensorProvider.TIER_*.
     */
    static String pick(boolean gmsWorks, boolean hasStepCounter, boolean hasAccelerometer) {
        if (gmsWorks) return SensorProvider.TIER_GMS;
        if (hasStepCounter) return SensorProvider.TIER_PLATFORM;
        if (hasAccelerometer) return SensorProvider.TIER_RAW;
        return SensorProvider.TIER_NONE;
    }

    /** Did Google activity recognition fail to register recently (failedAt = epoch ms of the failure, 0 for never)? */
    static boolean failureRecent(long failedAt, long now) {
        return failedAt > 0 && now >= failedAt && now - failedAt < GMS_RETRY_MS;
    }

    /** Tiers 1 and 2 read the activity-recognition-protected sources (Play services, step counter); tier 3 needs no permission. */
    static boolean needsPermission(String tier) {
        return SensorProvider.TIER_GMS.equals(tier) || SensorProvider.TIER_PLATFORM.equals(tier);
    }
}
