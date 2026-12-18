package org.iemabot.app.sensing;

import java.util.ArrayList;
import java.util.List;

/** Which location permissions the participant still has to grant for a sensor that reads the position or Wi-Fi scans (pure, JVM-tested). */
final class LocationNeeds {
    private LocationNeeds() {}

    /**
     * Can a sensor that reads the position or Wi-Fi scans work in this recording window? With background location it can in any
     * window; without it (the Google Play build) only in `response`, while the participant has the app open to answer.
     */
    static boolean windowSupported(boolean backgroundAllowed, String window) {
        return backgroundAllowed || WindowMath.RESPONSE.equals(window);
    }

    /**
     * @param fineRequired the sensor needs the precise permission (Wi-Fi scan results do from Android 10), not just any location
     * @param window the sensor's recording window: with "response" the app is on screen while it records, so the
     *               "all the time" location grant is not needed
     */
    static List<String> compute(boolean fine, boolean coarse, boolean background, int sdkInt, String window, boolean fineRequired) {
        List<String> out = new ArrayList<>(2);
        boolean have = fineRequired ? fine : (fine || coarse);
        if (!have) {
            out.add("location");
            return out;
        }
        if (sdkInt >= 29 && !background && !WindowMath.RESPONSE.equals(window)) out.add("background_location");
        return out;
    }
}
