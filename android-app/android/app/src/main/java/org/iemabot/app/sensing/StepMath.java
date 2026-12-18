package org.iemabot.app.sensing;

/** Arithmetic on Android's cumulative step counter (steps since the last reboot). */
final class StepMath {
    private StepMath() {}

    /**
     * Steps between two readings of the counter, or -1 when it cannot be told: no earlier reading, or the counter went down
     * (the phone restarted, so the counter began again from zero).
     */
    static long delta(long previous, long current) {
        if (previous < 0 || current < previous) return -1;
        return current - previous;
    }
}
