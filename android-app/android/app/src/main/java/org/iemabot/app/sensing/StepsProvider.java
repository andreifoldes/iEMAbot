package org.iemabot.app.sensing;

import android.content.Context;

import org.json.JSONArray;

import java.util.Collections;
import java.util.List;

/**
 * Steps from the phone's cumulative step counter, read every 15 minutes: one row with the raw counter and the steps since the
 * previous reading (blank for the first reading and after a reboot). Android 10+ asks for the activity-recognition permission.
 * When the counter does not answer in time nothing is written: a gap.
 */
final class StepsProvider extends BaseProvider {
    private static final long POLL_MS = 15 * 60_000L;
    private static final long WAIT_MS = 3000;
    private static final String PREV_KEY = "steps.counter";

    @Override
    public String unit() {
        return Units.STEPS;
    }

    @Override
    public boolean available(Context ctx) {
        return StepCounterSampler.available(ctx);
    }

    @Override
    public String tier(Context ctx) {
        return available(ctx) ? TIER_PLATFORM : TIER_NONE;
    }

    @Override
    public List<String> needs(Context ctx) {
        return ActivityTracker.hasPermission(ctx) ? Collections.<String>emptyList() : Collections.singletonList("activity");
    }

    @Override
    public void start(Context ctx, SensingConfig cfg, long until) {}

    @Override
    public void stop(Context ctx, SensingConfig cfg) {}

    @Override
    public long pollIntervalMs(SensingConfig cfg) {
        return POLL_MS;
    }

    @Override
    public void tick(Context ctx, SensingConfig cfg, long now) {
        if (!cfg.on(Units.STEPS) || !ActivityTracker.hasPermission(ctx)) return;
        Long counter = readCounter(ctx);
        if (counter == null) return;
        long previous = SensingConfig.prefs(ctx).getLong(PREV_KEY, -1);
        long delta = StepMath.delta(previous, counter);
        JSONArray row = new JSONArray().put(now).put(delta < 0 ? "" : String.valueOf(delta)).put(counter);
        SensingStore.append(ctx, "steps", row, TIER_PLATFORM, cfg.window(Units.STEPS));
        SensingConfig.prefs(ctx).edit().putLong(PREV_KEY, counter).apply();
        sampled(ctx, Units.STEPS, now);
    }

    /** The counter now, or null when the phone has no step counter or it did not report within WAIT_MS. Blocking. */
    private static Long readCounter(Context ctx) {
        return StepCounterSampler.read(ctx, WAIT_MS);
    }
}
