package org.iemabot.app.sensing;

import android.content.Context;

import org.json.JSONArray;

/**
 * Ambient light (lux) at the study's interval while the light window is open. In the default `response` window nothing is read
 * on a timer: the readings are then the light_lux of the `prompts` rows (see PhoneSensingPlugin).
 */
final class LightProvider extends BaseProvider {
    private static final long READ_MS = 1500;

    @Override
    public String unit() {
        return Units.LIGHT;
    }

    @Override
    public boolean available(Context ctx) {
        return LightSampler.available(ctx);
    }

    @Override
    public String tier(Context ctx) {
        return available(ctx) ? TIER_PLATFORM : TIER_NONE;
    }

    @Override
    public void start(Context ctx, SensingConfig cfg, long until) {}

    @Override
    public void stop(Context ctx, SensingConfig cfg) {}

    @Override
    public long pollIntervalMs(SensingConfig cfg) {
        return LightPolling.intervalMs(cfg.window(Units.LIGHT), cfg.lightMinutes);
    }

    @Override
    public void tick(Context ctx, SensingConfig cfg, long now) {
        if (!cfg.on(Units.LIGHT) || pollIntervalMs(cfg) <= 0) return;
        Float lux = LightSampler.sample(ctx, READ_MS);
        if (lux == null || lux.isNaN() || lux.isInfinite() || lux < 0) return;
        SensingStore.append(ctx, "light", new JSONArray().put(now).put(String.valueOf(lux)), TIER_PLATFORM, cfg.window(Units.LIGHT));
        sampled(ctx, Units.LIGHT, now);
    }
}
