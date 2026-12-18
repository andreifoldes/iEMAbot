package org.iemabot.app.sensing;

/**
 * Tier 3 (raw): classifies a short accelerometer burst (about 5 s at 20 Hz) by the variance of the acceleration magnitude
 * sqrt(x^2+y^2+z^2) in m/s^2. Using the magnitude removes gravity and the phone's orientation. Pure logic.
 *
 * Thresholds on the variance (m^2/s^4; first estimates, not validated against labelled data):
 * <ul>
 *   <li>below {@link #STILL_MAX_VAR} (0.5, std about 0.7): still (on a table, in a hand, a smooth ride)</li>
 *   <li>{@link #STILL_MAX_VAR} up to {@link #RUN_MIN_VAR} (12, std about 3.5): walking</li>
 *   <li>{@link #RUN_MIN_VAR} and above: running</li>
 * </ul>
 * It cannot tell a bumpy vehicle ride or a fidgeting hand from walking, and a phone in a bag may read lower than in a pocket.
 */
final class AccelVariance {
    static final double STILL_MAX_VAR = 0.5;
    static final double RUN_MIN_VAR = 12.0;
    /** Fewer samples than this (the sensor was slow or the burst cut short) say nothing. */
    static final int MIN_SAMPLES = 20;

    private AccelVariance() {}

    static double magnitude(double x, double y, double z) {
        return Math.sqrt(x * x + y * y + z * z);
    }

    /** Population variance of the values; NaN for an empty or non-finite input. */
    static double variance(double[] v) {
        if (v == null || v.length == 0) return Double.NaN;
        double sum = 0;
        for (double d : v) {
            if (Double.isNaN(d) || Double.isInfinite(d)) return Double.NaN;
            sum += d;
        }
        double mean = sum / v.length;
        double sq = 0;
        for (double d : v) sq += (d - mean) * (d - mean);
        return sq / v.length;
    }

    /** "still", "walking", "running" for a burst of acceleration magnitudes, or null when there are too few usable samples. */
    static String classify(double[] magnitudes) {
        if (magnitudes == null || magnitudes.length < MIN_SAMPLES) return null;
        double var = variance(magnitudes);
        if (Double.isNaN(var)) return null;
        if (var < STILL_MAX_VAR) return MotionTransitions.STILL;
        return var >= RUN_MIN_VAR ? MotionTransitions.RUNNING : MotionTransitions.WALKING;
    }
}
