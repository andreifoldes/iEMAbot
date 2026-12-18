package org.iemabot.app.sensing;

import java.util.List;

/** Pure rules of the calls sensor (android.provider.CallLog.Calls type values are stable constants). No Android classes. */
final class CallRules {
    static final String UNKNOWN_CONTACT = "unknown";

    private CallRules() {}

    /** CallLog.Calls.TYPE to the server's direction vocabulary; answered-externally counts as incoming, anything else too. */
    static String direction(int type) {
        switch (type) {
            case 2: return "outgoing";
            case 3: return "missed";
            case 4: return "voicemail";
            case 5: return "rejected";
            case 6: return "blocked";
            default: return "incoming"; // 1 incoming, 7 answered externally, anything newer
        }
    }

    /** Does the call (start in ms, duration in s) overlap a stretch the sensor was allowed to record? */
    static boolean overlaps(List<long[]> intervals, long startMs, long durationS) {
        return Intervals.touches(intervals, startMs, startMs + Math.max(0, durationS) * 1000L);
    }

    /**
     * The number to hash for a call, in one spelling, or null when the call has no usable number (empty, or the call log's
     * markers for unknown, private and payphone calls: "-1", "-2", "-3", or text without digits).
     */
    static String numberToHash(String rawNumber) {
        if (rawNumber == null) return null;
        String trimmed = rawNumber.trim();
        if (trimmed.isEmpty() || trimmed.equals("-1") || trimmed.equals("-2") || trimmed.equals("-3")) return null;
        String n = Hashing.normalizeNumber(trimmed);
        return n.replace("+", "").isEmpty() ? null : n;
    }

    /** The contact column of a row: the keyed hash of the number, or "unknown". */
    static String contact(byte[] key, String rawNumber) {
        String n = numberToHash(rawNumber);
        return n == null ? UNKNOWN_CONTACT : Hashing.hash(key, n);
    }
}
