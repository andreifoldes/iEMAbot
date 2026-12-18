package org.iemabot.app.sensing;

import android.content.Context;

import java.util.ArrayList;
import java.util.List;

/** App usage (usage_daily, usage_events, screen_daily): read after the fact by UsageCollector from Android's usage statistics. */
final class UsageProvider extends BaseProvider {
    @Override
    public String unit() {
        return Units.USAGE;
    }

    @Override
    public boolean available(Context ctx) {
        return true;
    }

    @Override
    public String tier(Context ctx) {
        return TIER_PLATFORM;
    }

    @Override
    public List<String> needs(Context ctx) {
        List<String> n = new ArrayList<>();
        if (!UsageCollector.hasAccess(ctx)) n.add("usage_access");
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
    public void skipTo(Context ctx, long now) {
        UsageCollector.skipTo(ctx, now);
    }

    @Override
    public boolean collect(Context ctx, SensingConfig cfg, long from, long to, List<long[]> intervals) {
        if (cfg == null || !cfg.on(Units.USAGE)) return true;
        return UsageCollector.collect(ctx, cfg, to, intervals);
    }
}
