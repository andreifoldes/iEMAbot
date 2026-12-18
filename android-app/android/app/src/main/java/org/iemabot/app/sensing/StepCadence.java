package org.iemabot.app.sensing;

/**
 * Tier 2 (platform): turns the steps counted since the previous reading into still / walking / running. Pure logic.
 *
 * Cadence = steps per minute averaged over the time since the last reading (about a minute). Thresholds (chosen, not validated
 * against a labelled data set; they are a first estimate and fast walking or slow jogging around 140-160 steps/min is the grey zone):
 * <ul>
 *   <li>below {@link #WALK_MIN_SPM} (30): still</li>
 *   <li>{@link #WALK_MIN_SPM} up to {@link #RUN_MIN_SPM} (150): walking</li>
 *   <li>{@link #RUN_MIN_SPM} and above: running</li>
 * </ul>
 * The trigger sensors only shift the walking floor: the phone reported "stationary" and no motion since the last reading, so a
 * few stray steps do not count (floor 60); it reported "motion" in the interval (floor 20). It cannot tell vehicle or bicycle.
 */
final class StepCadence {
    enum Hint { NONE, STATIONARY, MOTION }

    static final double WALK_MIN_SPM = 30;
    static final double WALK_MIN_SPM_STATIONARY_HINT = 60;
    static final double WALK_MIN_SPM_MOTION_HINT = 20;
    static final double RUN_MIN_SPM = 150;
    /** Readings closer than this say too little about a cadence; further apart than this (Doze, app killed) the average misleads. */
    static final long MIN_ELAPSED_MS = 20_000;
    static final long MAX_ELAPSED_MS = 15 * 60_000L;

    private StepCadence() {}

    /** "still", "walking", "running", or null when it cannot be told (no steps delta, readings too close or too far apart). */
    static String classify(long steps, long elapsedMs, Hint hint) {
        if (steps < 0 || elapsedMs < MIN_ELAPSED_MS || elapsedMs > MAX_ELAPSED_MS) return null;
        double cadence = steps * 60_000.0 / elapsedMs;
        if (cadence >= RUN_MIN_SPM) return MotionTransitions.RUNNING;
        double walkMin = WALK_MIN_SPM;
        if (hint == Hint.STATIONARY) walkMin = WALK_MIN_SPM_STATIONARY_HINT;
        else if (hint == Hint.MOTION) walkMin = WALK_MIN_SPM_MOTION_HINT;
        return cadence >= walkMin ? MotionTransitions.WALKING : MotionTransitions.STILL;
    }

    /**
     * What the one-shot trigger sensors say about the interval that began at `sinceMs`. `stationaryAt` / `motionAt` are the times
     * (epoch ms, 0 = never) their last events fired. Motion in the interval wins; "stationary" counts only when it was detected
     * before the interval began and nothing moved since; anything else is no hint.
     */
    static Hint hint(long stationaryAt, long motionAt, long sinceMs) {
        if (motionAt > 0 && motionAt >= sinceMs) return Hint.MOTION;
        if (stationaryAt > 0 && stationaryAt <= sinceMs && stationaryAt >= motionAt) return Hint.STATIONARY;
        return Hint.NONE;
    }
}
