package org.iemabot.app.sensing;

import android.app.usage.UsageEvents;
import android.app.usage.UsageStatsManager;
import android.content.Context;

import org.json.JSONArray;

import java.util.ArrayList;
import java.util.List;

/**
 * Screen on / off and lock / unlock (screen stream), read after the fact from Android's usage statistics (which keep these
 * events for about a week) and kept only when they happened inside a recording window. Needs the Usage access permission.
 */
final class ScreenProvider extends BaseProvider {
    @Override
    public String unit() {
        return Units.SCREEN;
    }

    @Override
    public boolean available(Context ctx) {
        return ctx.getSystemService(Context.USAGE_STATS_SERVICE) != null;
    }

    @Override
    public String tier(Context ctx) {
        return available(ctx) ? TIER_PLATFORM : TIER_NONE;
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
    public boolean collect(Context ctx, SensingConfig cfg, long from, long to, List<long[]> intervals) {
        if (cfg == null || !cfg.on(Units.SCREEN)) return true;
        if (!UsageCollector.hasAccess(ctx)) return false;
        if (to <= from) return true;
        UsageStatsManager usm = (UsageStatsManager) ctx.getSystemService(Context.USAGE_STATS_SERVICE);
        if (usm == null) return false;
        String window = cfg.window(Units.SCREEN);
        long newest = 0;
        UsageEvents events = usm.queryEvents(from, to);
        UsageEvents.Event e = new UsageEvents.Event();
        while (events != null && events.hasNextEvent()) {
            events.getNextEvent(e);
            String name = ScreenRules.eventName(e.getEventType());
            long t = e.getTimeStamp();
            if (name == null || t < from || t >= to || !ScreenRules.keep(intervals, t)) continue;
            SensingStore.append(ctx, "screen", new JSONArray().put(t).put(name), TIER_PLATFORM, window);
            newest = Math.max(newest, t);
        }
        if (newest > 0) sampled(ctx, Units.SCREEN, newest);
        return true;
    }
}
