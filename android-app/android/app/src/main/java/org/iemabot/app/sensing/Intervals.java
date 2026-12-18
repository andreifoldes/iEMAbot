package org.iemabot.app.sensing;

import java.util.List;

/** Rules for "did this happen while the sensor was allowed to record?" over WindowLog.intervals ([start, end) pairs). No Android classes. */
final class Intervals {
    private Intervals() {}

    /** Is the instant inside one of the half-open intervals [start, end)? */
    static boolean contains(List<long[]> intervals, long time) {
        if (intervals == null) return false;
        for (long[] i : intervals) if (time >= i[0] && time < i[1]) return true;
        return false;
    }

    /**
     * Does the stretch [start, end] touch one of the intervals? A call that began before a window and ran into it counts, one that
     * ended exactly when the window opened counts, one that began exactly when the window closed does not.
     */
    static boolean touches(List<long[]> intervals, long start, long end) {
        if (intervals == null) return false;
        long last = Math.max(start, end);
        for (long[] i : intervals) if (start < i[1] && last >= i[0]) return true;
        return false;
    }
}
