package org.iemabot.app.sensing;

/** When the light sensor takes its own readings (no Android classes: tested on the JVM). */
final class LightPolling {
    private LightPolling() {}

    /**
     * Interval of the periodic readings in ms. 0 in a response window: there the readings are the light_lux of the `prompts` rows
     * that PhoneSensingPlugin writes, so nothing is read on a timer.
     */
    static long intervalMs(String window, int minutes) {
        if (WindowMath.RESPONSE.equals(window)) return 0;
        return Math.max(1, minutes) * 60_000L;
    }
}
