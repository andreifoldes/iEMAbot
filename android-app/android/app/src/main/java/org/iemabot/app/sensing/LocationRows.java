package org.iemabot.app.sensing;

import java.util.Locale;

/**
 * One position fix as the strings of a `location` row (columns time, lat, lon, accuracy_m, altitude_m, speed_ms, bearing,
 * provider after the time). Pure and Android-free so the rounding rules are tested on the JVM. A number the phone did not give
 * is NaN here and an empty string in the row.
 */
final class LocationRows {
    private LocationRows() {}

    static String[] values(boolean coarse, double lat, double lon, double accuracyM, double altitudeM, double speedMs, double bearing, String androidProvider) {
        if (coarse) {
            // About 100 m: positions rounded to 3 decimals, never claimed to be more accurate than that, nothing else about the movement.
            double acc = Double.isNaN(accuracyM) ? 0 : accuracyM;
            return new String[] {
                    number(Coarsen.degrees(lat), 3), number(Coarsen.degrees(lon), 3), number(Coarsen.accuracy(acc), 0), "", "", "",
                    providerName(androidProvider),
            };
        }
        return new String[] {
                number(lat, 6), number(lon, 6), number(accuracyM, 1), number(altitudeM, 1), number(speedMs, 2), number(bearing, 1),
                providerName(androidProvider),
        };
    }

    /** The provider column: fused, gps, network or passive ("" for anything else). */
    static String providerName(String p) {
        if (p == null) return "";
        String s = p.toLowerCase(Locale.ROOT);
        return s.equals("fused") || s.equals("gps") || s.equals("network") || s.equals("passive") ? s : "";
    }

    /** A number with at most `decimals` decimals ("" for NaN and infinity), always with a dot, trailing zeros dropped. */
    static String number(double v, int decimals) {
        if (Double.isNaN(v) || Double.isInfinite(v)) return "";
        String s = String.format(Locale.ROOT, "%." + decimals + "f", v);
        if (decimals > 0 && s.indexOf('.') >= 0) {
            int end = s.length();
            while (end > 0 && s.charAt(end - 1) == '0') end--;
            if (end > 0 && s.charAt(end - 1) == '.') end--;
            s = s.substring(0, end);
        }
        return s.equals("-0") ? "0" : s;
    }
}
