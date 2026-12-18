package org.iemabot.app.sensing;

import android.content.Context;
import android.content.SharedPreferences;

import org.json.JSONArray;

import java.util.ArrayList;
import java.util.List;

/**
 * Motion (still, walking, running, ...) in three tiers, the best one that works right now (MotionTier.pick):
 * <ul>
 *   <li>gms: Google Activity Recognition transitions (ActivityTracker): also on_bicycle and in_vehicle, works while the app is closed.</li>
 *   <li>platform (no Google services): about once a minute the step counter is read; steps per minute (StepCadence), with the
 *       stationary / motion trigger sensors as a hint, give still / walking / running.</li>
 *   <li>raw (no step counter): a 5 s accelerometer burst each minute, run by AccelerometerService (it needs a foreground service on
 *       Android 9+), classified by the variance of the magnitude (AccelVariance): still / walking / running.</li>
 * </ul>
 * The platform and raw tiers write the same transition rows as tier 1 ([time, activity, "exit"|"enter"]) when the classification
 * changes, and keep ActivityTracker.KEY_CURRENT / KEY_SINCE up to date for the prompt rows. The tier goes to the server as the source.
 */
final class ActivityProvider extends BaseProvider {
    private static final long POLL_MS = 60_000;
    private static final long STEP_READ_MS = 3_000;
    private static final long BURST_MS = 5_000;
    private static final int BURST_HZ = 20;

    /** The previous classification of tiers 2 and 3 ("" = none yet), and the step counter reading the next cadence is measured from. */
    private static final String KEY_LAST = "motionLast";
    private static final String KEY_STEPS = "motionSteps";
    private static final String KEY_STEPS_AT = "motionStepsAt";

    /** Set by start(): tier 1 pushes its transitions, so the runtime has nothing to poll. A new process polls (a quick no-op) until start() ran. */
    private static volatile boolean gmsActive = false;

    @Override
    public String unit() {
        return Units.ACTIVITY;
    }

    @Override
    public boolean available(Context ctx) {
        return !TIER_NONE.equals(tier(ctx));
    }

    @Override
    public String tier(Context ctx) {
        return MotionTier.pick(
                DebugTiers.allows(ctx, "debug.motionTiers", TIER_GMS) && ActivityTracker.gmsWorks(ctx),
                DebugTiers.allows(ctx, "debug.motionTiers", TIER_PLATFORM) && StepCounterSampler.available(ctx),
                DebugTiers.allows(ctx, "debug.motionTiers", TIER_RAW) && AccelerometerService.available(ctx));
    }

    @Override
    public List<String> needs(Context ctx) {
        List<String> n = new ArrayList<>();
        if (MotionTier.needsPermission(tier(ctx)) && !ActivityTracker.hasPermission(ctx)) n.add("activity");
        return n;
    }

    @Override
    public long pollIntervalMs(SensingConfig cfg) {
        return gmsActive ? 0 : POLL_MS;
    }

    @Override
    public void start(Context ctx, SensingConfig cfg, long until) {
        if (cfg == null || !cfg.activity) {
            stop(ctx, cfg);
            return;
        }
        String tier = tier(ctx);
        if (SensorProvider.TIER_GMS.equals(tier)) {
            if (ActivityTracker.sync(ctx, cfg)) { // registers (or renews) the transition updates
                gmsActive = true;
                stopPlatformTiers();
                clearFallbackState(ctx);
                return;
            }
            tier = tier(ctx); // the registration just failed (and is remembered): the fallback tiers take over
        }
        gmsActive = false;
        if (!SensorProvider.TIER_NONE.equals(tier)) ActivityTracker.sync(ctx, null); // make sure Play services is not also running
        if (SensorProvider.TIER_PLATFORM.equals(tier)) MotionTriggers.start(ctx);
        else MotionTriggers.stop();
    }

    @Override
    public void stop(Context ctx, SensingConfig cfg) {
        ActivityTracker.sync(ctx, null); // unregisters tier 1
        stopPlatformTiers();
        gmsActive = false;
        clearFallbackState(ctx);
    }

    /** Forget the previous classification and step baseline of tiers 2 and 3, and the current activity they set. */
    private static void clearFallbackState(Context ctx) {
        SharedPreferences p = SensingConfig.prefs(ctx);
        if (!p.contains(KEY_LAST) && !p.contains(KEY_STEPS)) return;
        boolean own = !p.getString(KEY_LAST, "").isEmpty();
        SharedPreferences.Editor e = p.edit().remove(KEY_LAST).remove(KEY_STEPS).remove(KEY_STEPS_AT);
        if (own) e.remove(ActivityTracker.KEY_CURRENT).remove(ActivityTracker.KEY_SINCE);
        e.apply();
    }

    private static void stopPlatformTiers() {
        MotionTriggers.stop();
        // A raw burst in flight ends by itself within seconds; its result is dropped once the window is closed (see onBurst).
    }

    @Override
    public void tick(Context ctx, SensingConfig cfg, long now) {
        if (cfg == null || !cfg.activity) return;
        String tier = tier(ctx);
        if (SensorProvider.TIER_PLATFORM.equals(tier)) tickPlatform(ctx, cfg, now);
        else if (SensorProvider.TIER_RAW.equals(tier)) AccelerometerService.requestBurst(ctx, BURST_MS, BURST_HZ); // result: onBurst
    }

    /** Tier 2: steps since the last tick (a quick, bounded read) -> cadence -> activity. */
    private void tickPlatform(Context ctx, SensingConfig cfg, long now) {
        if (!ActivityTracker.hasPermission(ctx)) return;
        Long steps = StepCounterSampler.read(ctx, STEP_READ_MS);
        if (steps == null) return;
        SharedPreferences p = SensingConfig.prefs(ctx);
        long last = p.getLong(KEY_STEPS, -1);
        long lastAt = p.getLong(KEY_STEPS_AT, 0);
        p.edit().putLong(KEY_STEPS, steps).putLong(KEY_STEPS_AT, now).apply();
        if (last < 0 || lastAt <= 0) return; // the first reading only sets the baseline
        String activity = StepCadence.classify(StepMath.delta(last, steps), now - lastAt, MotionTriggers.hint(lastAt));
        if (activity != null) record(ctx, cfg, TIER_PLATFORM, activity, now);
    }

    /**
     * Tier 3: AccelerometerService hands over the acceleration magnitudes of a finished burst (on its own thread). Dropped when the
     * window has closed meanwhile or the study / participant no longer allows the sensor.
     */
    static void onBurst(Context ctx, double[] magnitudes, long startedAt) {
        SensingConfig cfg = SensingConfig.load(ctx);
        if (cfg == null || !cfg.activity || WindowLog.open(ctx, Units.ACTIVITY) == null) return;
        String activity = AccelVariance.classify(magnitudes);
        if (activity != null) record(ctx, cfg, TIER_RAW, activity, startedAt);
    }

    /** Write the transition rows for a new classification (nothing when it did not change) and note the current activity. */
    private static void record(Context ctx, SensingConfig cfg, String tier, String activity, long time) {
        if (!cfg.activity) return;
        SharedPreferences p = SensingConfig.prefs(ctx);
        String previous = p.getString(KEY_LAST, "");
        List<String[]> rows = MotionTransitions.rows(previous, activity);
        String window = cfg.window(Units.ACTIVITY);
        for (String[] r : rows) SensingStore.append(ctx, "activity", new JSONArray().put(time).put(r[0]).put(r[1]), tier, window);
        SharedPreferences.Editor e = p.edit().putString(KEY_LAST, activity).putString(ActivityTracker.KEY_CURRENT, activity);
        if (!rows.isEmpty()) e.putLong(ActivityTracker.KEY_SINCE, time);
        e.apply();
        BaseProvider.sampled(ctx, Units.ACTIVITY, time);
    }
}
