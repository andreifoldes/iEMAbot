package org.iemabot.app.sensing;

import java.util.ArrayList;
import java.util.List;

/** Names of the activities tiers 2 and 3 report, and the transition rows they write like tier 1 does. Pure logic. */
final class MotionTransitions {
    static final String STILL = "still";
    static final String WALKING = "walking";
    static final String RUNNING = "running";

    private MotionTransitions() {}

    /**
     * The `activity` rows [activity, "exit"|"enter"] to write when the classification goes from `previous` ("" or null = none yet)
     * to `next`: nothing when unchanged (or when nothing was classified), only "enter" for the very first one, otherwise the exit
     * of the previous activity followed by the enter of the new one.
     */
    static List<String[]> rows(String previous, String next) {
        List<String[]> out = new ArrayList<>();
        if (next == null || next.isEmpty() || next.equals(previous)) return out;
        if (previous != null && !previous.isEmpty()) out.add(new String[] {previous, "exit"});
        out.add(new String[] {next, "enter"});
        return out;
    }
}
