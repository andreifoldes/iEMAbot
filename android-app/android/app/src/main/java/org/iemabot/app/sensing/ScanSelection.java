package org.iemabot.app.sensing;

import java.util.ArrayList;
import java.util.List;

/** Which Wi-Fi scan results to record (pure, JVM-tested). */
final class ScanSelection {
    /** At most this many access points go into one scan; a busy place shows hundreds. */
    static final int MAX_ACCESS_POINTS = 60;

    private ScanSelection() {}

    /** Indices of the `n` strongest signals (levels in dBm, higher is stronger), strongest first; ties keep their order. */
    static int[] strongest(int[] levels, int n) {
        List<Integer> idx = new ArrayList<>(levels.length);
        for (int i = 0; i < levels.length; i++) idx.add(i);
        idx.sort((a, b) -> Integer.compare(levels[b], levels[a])); // List.sort is stable
        int count = Math.max(0, Math.min(n, levels.length));
        int[] out = new int[count];
        for (int i = 0; i < count; i++) out[i] = idx.get(i);
        return out;
    }

    /**
     * Is this scan new? The system hands back its newest cached scan every time; the same scan twice is not new data. `newest` is
     * the newest ScanResult timestamp of the list (microseconds since boot), `recorded` the one last written (-1: none yet, 0 is a value).
     * An empty list is never new (no results, or the location switch is off).
     */
    static boolean isNew(int resultCount, long newest, long recorded) {
        return resultCount > 0 && newest != recorded;
    }
}
