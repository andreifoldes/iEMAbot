package org.iemabot.app.sensing;

import java.util.ArrayList;
import java.util.List;

/**
 * Which way of getting a position this phone can use, best first (pure, tested on the JVM; LocationProvider feeds it what it
 * found on the phone):
 * <ol>
 *   <li>gms: Google's fused location (Play services);</li>
 *   <li>platform: Android's own fused provider (API 31+) or the network provider (Wi-Fi and cell towers);</li>
 *   <li>raw: GPS (plus the passive provider, which only passes on what other apps asked for).</li>
 * </ol>
 */
final class LocationTier {
    private LocationTier() {}

    /** The tiers that could work here, best first (empty: this phone cannot locate itself). */
    static List<String> candidates(boolean gmsAvailable, boolean fusedProviderAvailable, boolean networkAvailable, boolean gpsAvailable) {
        List<String> out = new ArrayList<>(3);
        if (gmsAvailable) out.add(SensorProvider.TIER_GMS);
        if (fusedProviderAvailable || networkAvailable) out.add(SensorProvider.TIER_PLATFORM);
        if (gpsAvailable) out.add(SensorProvider.TIER_RAW);
        return out;
    }

    /** The best tier, or TIER_NONE. */
    static String pick(boolean gmsAvailable, boolean fusedProviderAvailable, boolean networkAvailable, boolean gpsAvailable) {
        List<String> c = candidates(gmsAvailable, fusedProviderAvailable, networkAvailable, gpsAvailable);
        return c.isEmpty() ? SensorProvider.TIER_NONE : c.get(0);
    }

    /** The tier to report: the one that was registered last when it still is possible, else the best one. */
    static String effective(String remembered, List<String> candidates) {
        if (remembered != null && candidates.contains(remembered)) return remembered;
        return candidates.isEmpty() ? SensorProvider.TIER_NONE : candidates.get(0);
    }

    /** The candidates that come after `failed`: where to fall back to when registering in that tier did not work. */
    static List<String> after(String failed, List<String> candidates) {
        int i = candidates.indexOf(failed);
        return new ArrayList<>(candidates.subList(i + 1, candidates.size()));
    }
}
