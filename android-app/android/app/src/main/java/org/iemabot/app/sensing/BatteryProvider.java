package org.iemabot.app.sensing;

import android.content.Context;
import android.content.Intent;
import android.content.IntentFilter;
import android.os.BatteryManager;
import android.os.PowerManager;

import org.json.JSONArray;

/**
 * Battery level, charging state, power source and battery saver every 15 minutes. Reads the sticky battery broadcast (no
 * receiver is registered), so it needs no permission and costs next to nothing.
 */
final class BatteryProvider extends BaseProvider {
    private static final long POLL_MS = 15 * 60_000L;

    @Override
    public String unit() {
        return Units.BATTERY;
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
    public void start(Context ctx, SensingConfig cfg, long until) {}

    @Override
    public void stop(Context ctx, SensingConfig cfg) {}

    @Override
    public long pollIntervalMs(SensingConfig cfg) {
        return POLL_MS;
    }

    @Override
    public void tick(Context ctx, SensingConfig cfg, long now) {
        if (!cfg.on(Units.BATTERY)) return;
        Intent i = ctx.registerReceiver(null, new IntentFilter(Intent.ACTION_BATTERY_CHANGED));
        if (i == null) return;
        int level = BatteryMath.levelPercent(i.getIntExtra(BatteryManager.EXTRA_LEVEL, -1), i.getIntExtra(BatteryManager.EXTRA_SCALE, -1));
        if (level < 0) return;
        int charging = BatteryMath.charging(i.getIntExtra(BatteryManager.EXTRA_STATUS, -1));
        String plugged = BatteryMath.pluggedName(i.getIntExtra(BatteryManager.EXTRA_PLUGGED, 0));
        PowerManager pm = (PowerManager) ctx.getSystemService(Context.POWER_SERVICE);
        int powerSave = pm != null && pm.isPowerSaveMode() ? 1 : 0;
        SensingStore.append(ctx, "battery", new JSONArray().put(now).put(level).put(charging).put(plugged).put(powerSave),
                TIER_PLATFORM, cfg.window(Units.BATTERY));
        sampled(ctx, Units.BATTERY, now);
    }
}
