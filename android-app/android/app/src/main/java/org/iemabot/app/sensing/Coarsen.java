package org.iemabot.app.sensing;

/** Rounding positions on the phone, before they are stored, when a study asks for coarse locations (about 100 m). */
final class Coarsen {
    /** Three decimals of a degree: 111 m of latitude. */
    static final double STEP = 0.001;
    /** A coarse position is never reported as more accurate than this. */
    static final double MIN_ACCURACY_M = 100;

    private Coarsen() {}

    static double degrees(double value) {
        return Math.round(value / STEP) * STEP;
    }

    static double accuracy(double meters) {
        return Math.max(meters, MIN_ACCURACY_M);
    }
}
