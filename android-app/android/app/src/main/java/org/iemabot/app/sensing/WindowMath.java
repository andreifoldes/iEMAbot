package org.iemabot.app.sensing;

import java.util.Arrays;
import java.util.Comparator;

/**
 * When a sensor records, for the three recording windows a study can ask for:
 * <ul>
 *   <li>continuous: the whole local day (the window is the calendar day, so a day is one entry in the window record)</li>
 *   <li>availability: from a questionnaire's signal until it can no longer be answered, with optional padding; overlapping
 *       windows of several questionnaires are one</li>
 *   <li>response: from opening a questionnaire until it is submitted or closed, plus the padding after; a questionnaire left
 *       open for ever stops counting after maxOpenMs</li>
 * </ul>
 * Pure functions of their input (epoch milliseconds), tested on the JVM; the Android side only feeds them the clock, the
 * study's prompt windows and the questionnaire state.
 */
final class WindowMath {
    static final String CONTINUOUS = "continuous";
    static final String AVAILABILITY = "availability";
    static final String RESPONSE = "response";

    /** Everything a window depends on. Unset parts are 0 / empty. */
    static final class Spec {
        String mode = CONTINUOUS;
        /** Upcoming questionnaire windows [start, end], any order. */
        long[][] prompts = new long[0][];
        /** When the questionnaire in front of the participant was opened (0: none open) and when it was closed (0: not closed). */
        long responseOpenSince = 0;
        long responseClosedAt = 0;
        long padBeforeMs = 0;
        long padAfterMs = 0;
        /** A questionnaire that was opened and never closed counts for this long. */
        long maxOpenMs = 30 * 60_000L;
        /** The local calendar day around `now`, for continuous. */
        long dayStart = 0;
        long dayEnd = Long.MAX_VALUE;
    }

    private WindowMath() {}

    static String normalize(String mode, String fallback) {
        if (CONTINUOUS.equals(mode) || AVAILABILITY.equals(mode) || RESPONSE.equals(mode)) return mode;
        return fallback;
    }

    /** The window [start, end) that contains `now`, or null when the sensor should not record now. */
    static long[] current(Spec s, long now) {
        switch (s.mode) {
            case AVAILABILITY:
                for (long[] w : merged(s)) if (now >= w[0] && now < w[1]) return w;
                return null;
            case RESPONSE:
                return responseWindow(s, now);
            default:
                return now >= s.dayStart && now < s.dayEnd ? new long[] {s.dayStart, s.dayEnd} : null;
        }
    }

    /**
     * The next instant after `now` at which the answer of current() can change by itself (a window opens or closes), or
     * Long.MAX_VALUE. A response window also changes when the questionnaire is opened or closed, which the app tells us.
     */
    static long nextChange(Spec s, long now) {
        switch (s.mode) {
            case AVAILABILITY: {
                long next = Long.MAX_VALUE;
                for (long[] w : merged(s)) {
                    if (now >= w[0] && now < w[1]) return w[1];
                    if (w[0] > now) next = Math.min(next, w[0]);
                }
                return next;
            }
            case RESPONSE: {
                long[] w = responseWindow(s, now);
                return w == null ? Long.MAX_VALUE : w[1];
            }
            default:
                return s.dayEnd > now ? s.dayEnd : Long.MAX_VALUE;
        }
    }

    private static long[] responseWindow(Spec s, long now) {
        if (s.responseOpenSince <= 0 || now < s.responseOpenSince) return null;
        boolean closed = s.responseClosedAt >= s.responseOpenSince;
        long end = closed ? s.responseClosedAt + s.padAfterMs : s.responseOpenSince + s.maxOpenMs + s.padAfterMs;
        return now < end ? new long[] {s.responseOpenSince, end} : null;
    }

    /** The prompt windows with their padding, sorted, overlapping or touching ones joined. */
    static long[][] merged(Spec s) {
        long[][] w = new long[s.prompts.length][];
        for (int i = 0; i < w.length; i++) w[i] = new long[] {s.prompts[i][0] - s.padBeforeMs, Math.max(s.prompts[i][1], s.prompts[i][0]) + s.padAfterMs};
        Arrays.sort(w, Comparator.comparingLong(a -> a[0]));
        long[][] out = new long[w.length][];
        int n = 0;
        for (long[] x : w) {
            if (n > 0 && x[0] <= out[n - 1][1]) out[n - 1][1] = Math.max(out[n - 1][1], x[1]);
            else out[n++] = new long[] {x[0], x[1]};
        }
        return Arrays.copyOf(out, n);
    }
}
