package org.iemabot.app.sensing;

import android.Manifest;
import android.annotation.SuppressLint;
import android.content.Context;
import android.content.pm.PackageManager;
import android.net.wifi.ScanResult;
import android.net.wifi.WifiInfo;
import android.net.wifi.WifiManager;
import android.os.Build;

import org.json.JSONArray;

import java.util.List;

/**
 * Wi-Fi access points around the phone, from the system's scans: one row per access point (the 60 strongest) with a hash of
 * its BSSID (HMAC with this device's own key, Hashing; the name (SSID) and the plain BSSID are never recorded), the signal in
 * dBm, the frequency in MHz, and whether the phone is connected to it. A poll sensor: every wifiMinutes minutes it asks for a
 * scan (Android throttles that: a few per 2 minutes in the foreground, about one per 30 minutes in the background) and reads
 * the newest scan the system has; the same scan is never written twice.
 */
final class WifiProvider extends BaseProvider {
    private static final String KEY_LAST_SCAN = "wifi.lastScan";

    @Override
    public String unit() {
        return Units.WIFI;
    }

    private static WifiManager manager(Context ctx) {
        return (WifiManager) ctx.getApplicationContext().getSystemService(Context.WIFI_SERVICE);
    }

    @Override
    public boolean available(Context ctx) {
        SensingConfig cfg = SensingConfig.load(ctx);
        String window = cfg == null ? Units.defaultWindow(Units.WIFI) : cfg.window(Units.WIFI);
        // The Google Play build has no background location, which scan results need while the app is closed.
        return LocationNeeds.windowSupported(Distribution.backgroundLocation(), window)
                && manager(ctx) != null && ctx.getPackageManager().hasSystemFeature(PackageManager.FEATURE_WIFI);
    }

    @Override
    public String tier(Context ctx) {
        return available(ctx) ? TIER_PLATFORM : TIER_NONE;
    }

    @Override
    public java.util.List<String> needs(Context ctx) {
        if (!available(ctx)) return new java.util.ArrayList<>(); // nothing the participant could grant would make it work
        SensingConfig cfg = SensingConfig.load(ctx);
        String window = cfg == null ? Units.defaultWindow(Units.WIFI) : cfg.window(Units.WIFI);
        // From Android 10 the scan results need the precise location permission.
        return LocationNeeds.compute(LocationProvider.granted(ctx, Manifest.permission.ACCESS_FINE_LOCATION),
                LocationProvider.granted(ctx, Manifest.permission.ACCESS_COARSE_LOCATION),
                LocationProvider.granted(ctx, Manifest.permission.ACCESS_BACKGROUND_LOCATION), Build.VERSION.SDK_INT, window,
                Build.VERSION.SDK_INT >= 29);
    }

    @Override
    public void start(Context ctx, SensingConfig cfg, long until) {}

    @Override
    public void stop(Context ctx, SensingConfig cfg) {}

    @Override
    public long pollIntervalMs(SensingConfig cfg) {
        return Math.max(1, cfg.wifiMinutes) * 60_000L;
    }

    @Override
    @SuppressLint({"MissingPermission", "deprecation"}) // permission checked through needs(); startScan and getConnectionInfo are deprecated but the only way to read them
    public void tick(Context ctx, SensingConfig cfg, long now) {
        if (!cfg.on(Units.WIFI) || !needs(ctx).isEmpty()) return;
        WifiManager wm = manager(ctx);
        if (wm == null) return;
        try {
            wm.startScan(); // may be refused (throttled): the cached scan below is read anyway
        } catch (RuntimeException ignored) {
            // not allowed now
        }
        List<ScanResult> results;
        try {
            results = wm.getScanResults();
        } catch (SecurityException e) {
            return;
        }
        if (results == null || results.isEmpty()) return; // also what the system gives while its location switch is off
        long newest = Long.MIN_VALUE;
        for (ScanResult r : results) newest = Math.max(newest, r.timestamp);
        long recorded = SensingConfig.prefs(ctx).getLong(KEY_LAST_SCAN, -1);
        if (!ScanSelection.isNew(results.size(), newest, recorded)) return;

        String connected = "";
        try {
            WifiInfo info = wm.getConnectionInfo();
            if (info != null) connected = Hashing.normalizeBssid(info.getBSSID());
        } catch (RuntimeException ignored) {
            // no connection info
        }
        int[] levels = new int[results.size()];
        for (int i = 0; i < levels.length; i++) levels[i] = results.get(i).level;
        byte[] key = DeviceKey.get(ctx);
        String tier = tier(ctx);
        String window = cfg.window(Units.WIFI);
        for (int i : ScanSelection.strongest(levels, ScanSelection.MAX_ACCESS_POINTS)) {
            ScanResult r = results.get(i);
            String bssid = Hashing.normalizeBssid(r.BSSID);
            if (bssid.isEmpty()) continue;
            JSONArray row = new JSONArray().put(now).put(Hashing.hash(key, bssid)).put(r.level).put(r.frequency)
                    .put(!connected.isEmpty() && connected.equals(bssid) ? 1 : 0);
            SensingStore.append(ctx, Units.WIFI, row, tier, window);
        }
        SensingConfig.prefs(ctx).edit().putLong(KEY_LAST_SCAN, newest).apply();
        sampled(ctx, Units.WIFI, now);
    }
}
