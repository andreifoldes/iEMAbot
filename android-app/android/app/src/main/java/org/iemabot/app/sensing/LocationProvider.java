package org.iemabot.app.sensing;

import android.Manifest;
import android.annotation.SuppressLint;
import android.app.PendingIntent;
import android.content.Context;
import android.content.Intent;
import android.content.pm.PackageManager;
import android.location.LocationManager;
import android.os.Build;
import android.provider.Settings;

import androidx.core.content.ContextCompat;

import com.google.android.gms.location.LocationRequest;
import com.google.android.gms.location.LocationServices;
import com.google.android.gms.location.Priority;

import java.util.List;

/**
 * Position fixes in three tiers, chosen at run time (LocationTier) with a real fallback when one does not work:
 * <ol>
 *   <li>gms: Google's fused location client, balanced power and accuracy;</li>
 *   <li>platform: LocationManager with the system's fused provider (Android 12+) or the network provider;</li>
 *   <li>raw: the GPS provider, plus the passive provider (fixes other apps asked for, at no cost).</li>
 * </ol>
 * The updates are registered with a PendingIntent for LocationReceiver, so they keep arriving with the app closed; it is
 * registered while the sensor's window is open and unregistered when it closes. The tier that is registered is remembered
 * (SensingConfig prefs) and goes out with every row.
 */
final class LocationProvider extends BaseProvider {
    private static final String KEY_TIER = "location.tier";
    private static final String KEY_SIGNATURE = "location.registration";
    private static final String KEY_REGISTERED_AT = "location.registeredAt";
    private static final int REQUEST_CODE = 7311;
    private static final int REQUEST_CODE_PASSIVE = 7312;
    static final String EXTRA_PASSIVE = "org.iemabot.app.sensing.PASSIVE";

    @Override
    public String unit() {
        return Units.LOCATION;
    }

    @Override
    public boolean available(Context ctx) {
        return !candidates(ctx).isEmpty();
    }

    @Override
    public String tier(Context ctx) {
        return LocationTier.effective(SensingConfig.prefs(ctx).getString(KEY_TIER, null), candidates(ctx));
    }

    private static List<String> candidates(Context ctx) {
        // The Google Play build has no background location: outside a `response` window nothing could be recorded with the app closed.
        SensingConfig cfg = SensingConfig.load(ctx);
        String window = cfg == null ? Units.defaultWindow(Units.LOCATION) : cfg.window(Units.LOCATION);
        if (!LocationNeeds.windowSupported(Distribution.backgroundLocation(), window)) return new java.util.ArrayList<>();
        boolean gms = ActivityTracker.playServicesAvailable(ctx);
        boolean fused = false;
        boolean network = false;
        boolean gps = false;
        try {
            LocationManager lm = (LocationManager) ctx.getSystemService(Context.LOCATION_SERVICE);
            if (lm != null) {
                List<String> all = lm.getAllProviders();
                fused = Build.VERSION.SDK_INT >= 31 && all.contains(LocationManager.FUSED_PROVIDER);
                network = all.contains(LocationManager.NETWORK_PROVIDER);
                gps = all.contains(LocationManager.GPS_PROVIDER);
            }
        } catch (RuntimeException ignored) {
            // no providers known: only Play services (if any) is left
        }
        List<String> found = LocationTier.candidates(gms, fused, network, gps);
        // Debug builds only: the tiers can be narrowed by hand to test the fallbacks (DebugTiers).
        found.removeIf(t -> !DebugTiers.allows(ctx, "debug.locationTiers", t));
        return found;
    }

    @Override
    public List<String> needs(Context ctx) {
        if (!available(ctx)) return new java.util.ArrayList<>(); // nothing the participant could grant would make it work
        SensingConfig cfg = SensingConfig.load(ctx);
        String window = cfg == null ? Units.defaultWindow(Units.LOCATION) : cfg.window(Units.LOCATION);
        return LocationNeeds.compute(granted(ctx, Manifest.permission.ACCESS_FINE_LOCATION), granted(ctx, Manifest.permission.ACCESS_COARSE_LOCATION),
                granted(ctx, Manifest.permission.ACCESS_BACKGROUND_LOCATION), Build.VERSION.SDK_INT, window, false);
    }

    static boolean granted(Context ctx, String permission) {
        return ContextCompat.checkSelfPermission(ctx, permission) == PackageManager.PERMISSION_GRANTED;
    }

    private static boolean hasLocationPermission(Context ctx) {
        return granted(ctx, Manifest.permission.ACCESS_FINE_LOCATION) || granted(ctx, Manifest.permission.ACCESS_COARSE_LOCATION);
    }

    private static PendingIntent pendingIntent(Context ctx, boolean passive) {
        Intent intent = new Intent(ctx, LocationReceiver.class);
        if (passive) intent.putExtra(EXTRA_PASSIVE, true);
        // The system adds the fixes to the intent, so it has to stay mutable.
        int flags = PendingIntent.FLAG_UPDATE_CURRENT | (Build.VERSION.SDK_INT >= 31 ? PendingIntent.FLAG_MUTABLE : 0);
        return PendingIntent.getBroadcast(ctx, passive ? REQUEST_CODE_PASSIVE : REQUEST_CODE, intent, flags);
    }

    private static long intervalMs(SensingConfig cfg) {
        return Math.max(1, cfg.locationMinutes) * 60_000L;
    }

    @Override
    public void start(Context ctx, SensingConfig cfg, long until) {
        if (cfg == null || !hasLocationPermission(ctx)) return;
        List<String> candidates = candidates(ctx);
        long interval = intervalMs(cfg);
        long now = System.currentTimeMillis();
        android.content.SharedPreferences prefs = SensingConfig.prefs(ctx);
        String remembered = prefs.getString(KEY_TIER, null);
        String signature = remembered == null ? "" : LocationRegistration.signature(remembered, interval, bootCount(ctx));
        if (remembered != null && candidates.contains(remembered)
                && !LocationRegistration.needed(prefs.getString(KEY_SIGNATURE, null), prefs.getLong(KEY_REGISTERED_AT, 0), signature, now)) {
            return; // still registered as it should be
        }
        register(ctx, interval, candidates);
    }

    /** Try the tiers in order until one registers; remember which. */
    @SuppressLint("MissingPermission") // checked by hasLocationPermission() before start() gets here
    private static void register(Context ctx, long interval, List<String> candidates) {
        unregister(ctx); // never two registrations of different tiers
        for (String tier : candidates) {
            if (registerTier(ctx, tier, interval)) {
                remember(ctx, tier, interval);
                return;
            }
        }
        SensingConfig.prefs(ctx).edit().remove(KEY_TIER).remove(KEY_SIGNATURE).apply();
    }

    private static void remember(Context ctx, String tier, long interval) {
        SensingConfig.prefs(ctx).edit()
                .putString(KEY_TIER, tier)
                .putString(KEY_SIGNATURE, LocationRegistration.signature(tier, interval, bootCount(ctx)))
                .putLong(KEY_REGISTERED_AT, System.currentTimeMillis())
                .apply();
    }

    @SuppressLint("MissingPermission") // only called after the permission check in start()
    private static boolean registerTier(Context ctx, String tier, long interval) {
        try {
            switch (tier) {
                case TIER_GMS:
                    return registerGms(ctx, interval);
                case TIER_PLATFORM:
                    return registerPlatform(ctx, interval);
                case TIER_RAW:
                    return registerRaw(ctx, interval);
                default:
                    return false;
            }
        } catch (Throwable t) {
            return false; // SecurityException, no Play services class, provider gone: the next tier gets its turn
        }
    }

    @SuppressLint("MissingPermission")
    private static boolean registerGms(Context ctx, long interval) {
        if (!ActivityTracker.playServicesAvailable(ctx)) return false;
        LocationRequest request = new LocationRequest.Builder(Priority.PRIORITY_BALANCED_POWER_ACCURACY, interval)
                .setMinUpdateIntervalMillis(interval / 2)
                .build();
        final Context app = ctx.getApplicationContext();
        LocationServices.getFusedLocationProviderClient(ctx)
                .requestLocationUpdates(request, pendingIntent(ctx, false))
                .addOnFailureListener(e -> {
                    // The registration is asynchronous: when Play services refuses it later, fall back to the next tier.
                    SensingConfig cfg = SensingConfig.load(app);
                    if (cfg == null || WindowLog.open(app, Units.LOCATION) == null) return;
                    long iv = intervalMs(cfg);
                    register(app, iv, LocationTier.after(TIER_GMS, candidates(app)));
                });
        return true;
    }

    @SuppressLint("MissingPermission")
    private static boolean registerPlatform(Context ctx, long interval) {
        LocationManager lm = (LocationManager) ctx.getSystemService(Context.LOCATION_SERVICE);
        if (lm == null) return false;
        List<String> all = lm.getAllProviders();
        String provider = Build.VERSION.SDK_INT >= 31 && all.contains(LocationManager.FUSED_PROVIDER) ? LocationManager.FUSED_PROVIDER
                : all.contains(LocationManager.NETWORK_PROVIDER) ? LocationManager.NETWORK_PROVIDER : null;
        if (provider == null) return false;
        lm.requestLocationUpdates(provider, interval, 0f, pendingIntent(ctx, false));
        return true;
    }

    @SuppressLint("MissingPermission")
    private static boolean registerRaw(Context ctx, long interval) {
        LocationManager lm = (LocationManager) ctx.getSystemService(Context.LOCATION_SERVICE);
        if (lm == null) return false;
        List<String> all = lm.getAllProviders();
        if (!all.contains(LocationManager.GPS_PROVIDER)) return false;
        lm.requestLocationUpdates(LocationManager.GPS_PROVIDER, interval, 0f, pendingIntent(ctx, false));
        if (all.contains(LocationManager.PASSIVE_PROVIDER)) {
            try {
                lm.requestLocationUpdates(LocationManager.PASSIVE_PROVIDER, interval, 0f, pendingIntent(ctx, true));
            } catch (RuntimeException ignored) {
                // GPS alone is enough
            }
        }
        return true;
    }

    @Override
    public void stop(Context ctx, SensingConfig cfg) {
        unregister(ctx);
        SensingConfig.prefs(ctx).edit().remove(KEY_SIGNATURE).remove(KEY_REGISTERED_AT).apply(); // the tier stays: it is what was last used
    }

    /** Remove whatever any tier registered (removing what is not registered does nothing). */
    private static void unregister(Context ctx) {
        for (boolean passive : new boolean[] {false, true}) {
            PendingIntent pi = pendingIntent(ctx, passive);
            try {
                LocationServices.getFusedLocationProviderClient(ctx).removeLocationUpdates(pi);
            } catch (Throwable ignored) {
                // no Play services
            }
            try {
                LocationManager lm = (LocationManager) ctx.getSystemService(Context.LOCATION_SERVICE);
                if (lm != null) lm.removeUpdates(pi);
            } catch (RuntimeException ignored) {
                // nothing to remove
            }
        }
    }

    /** Changes when the phone reboots (a reboot drops the registrations); 0 where unknown. */
    private static long bootCount(Context ctx) {
        try {
            return Settings.Global.getInt(ctx.getContentResolver(), "boot_count", 0);
        } catch (RuntimeException e) {
            return 0;
        }
    }
}
