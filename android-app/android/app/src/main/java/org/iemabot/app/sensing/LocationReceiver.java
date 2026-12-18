package org.iemabot.app.sensing;

import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;
import android.location.Location;
import android.location.LocationManager;
import android.os.Build;
import android.os.Parcelable;

import com.google.android.gms.location.LocationResult;

import org.json.JSONArray;

import java.util.ArrayList;
import java.util.List;

/**
 * Receives the position fixes that LocationProvider registered (from Play services or from LocationManager, which put them in
 * the intent in different ways) and writes one row per fix. Time of a row = the fix's own time.
 */
public final class LocationReceiver extends BroadcastReceiver {
    private static final String KEY_LAST_FIX = "location.lastFix";

    @Override
    public void onReceive(Context ctx, Intent intent) {
        SensingConfig cfg = SensingConfig.load(ctx);
        WindowLog.Open window = cfg == null ? null : WindowLog.open(ctx, Units.LOCATION);
        if (cfg == null || !cfg.on(Units.LOCATION) || window == null) return;
        boolean passive = intent.getBooleanExtra(LocationProvider.EXTRA_PASSIVE, false);
        String tier = new LocationProvider().tier(ctx);
        String windowMode = cfg.window(Units.LOCATION);
        long last = SensingConfig.prefs(ctx).getLong(KEY_LAST_FIX, 0);
        long newest = 0;
        for (Location loc : fixes(intent)) {
            // A fix taken before the window began (the passive provider hands over what other apps asked for, a provider may deliver
            // its last known position first) is not part of this recording.
            if (loc == null || loc.getTime() <= 0 || loc.getTime() == last || loc.getTime() < window.start) continue;
            double acc = loc.hasAccuracy() ? loc.getAccuracy() : Double.NaN;
            double alt = loc.hasAltitude() ? loc.getAltitude() : Double.NaN;
            double speed = loc.hasSpeed() ? loc.getSpeed() : Double.NaN;
            double bearing = loc.hasBearing() ? loc.getBearing() : Double.NaN;
            String[] v = LocationRows.values(cfg.locationCoarse, loc.getLatitude(), loc.getLongitude(), acc, alt, speed, bearing,
                    passive ? "passive" : loc.getProvider());
            JSONArray row = new JSONArray().put(loc.getTime());
            for (String s : v) row.put(s);
            SensingStore.append(ctx, Units.LOCATION, row, tier, windowMode);
            newest = Math.max(newest, loc.getTime());
        }
        if (newest > 0) {
            SensingConfig.prefs(ctx).edit().putLong(KEY_LAST_FIX, newest).apply();
            BaseProvider.sampled(ctx, Units.LOCATION, newest);
        }
    }

    @SuppressWarnings("deprecation")
    private static List<Location> fixes(Intent intent) {
        List<Location> out = new ArrayList<>();
        try {
            if (LocationResult.hasResult(intent)) {
                LocationResult r = LocationResult.extractResult(intent);
                if (r != null) out.addAll(r.getLocations());
                return out;
            }
        } catch (Throwable ignored) {
            // no Play services class: read the platform's extras
        }
        if (intent.getExtras() == null) return out;
        if (Build.VERSION.SDK_INT >= 31) {
            Parcelable[] many = intent.getParcelableArrayExtra(LocationManager.KEY_LOCATIONS);
            if (many != null) {
                for (Parcelable p : many) if (p instanceof Location) out.add((Location) p);
                if (!out.isEmpty()) return out;
            }
        }
        Object one = intent.getExtras().get(LocationManager.KEY_LOCATION_CHANGED);
        if (one instanceof Location) out.add((Location) one);
        return out;
    }
}
