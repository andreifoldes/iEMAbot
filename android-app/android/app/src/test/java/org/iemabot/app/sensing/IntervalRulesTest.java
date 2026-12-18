package org.iemabot.app.sensing;

import static org.junit.Assert.assertEquals;
import static org.junit.Assert.assertFalse;
import static org.junit.Assert.assertNull;
import static org.junit.Assert.assertTrue;

import java.nio.charset.StandardCharsets;
import java.util.Arrays;
import java.util.Collections;
import java.util.List;

import org.junit.Test;

public class IntervalRulesTest {
    private static final List<long[]> IV = Arrays.asList(new long[] {1000, 2000}, new long[] {5000, 6000});
    private static final byte[] KEY = "key-a-key-a-key-a-key-a-key-a-00".getBytes(StandardCharsets.UTF_8);

    @Test
    public void containsIsHalfOpen() {
        assertTrue(Intervals.contains(IV, 1000));
        assertTrue(Intervals.contains(IV, 1999));
        assertFalse(Intervals.contains(IV, 2000));
        assertFalse(Intervals.contains(IV, 3000));
        assertTrue(Intervals.contains(IV, 5500));
        assertFalse(Intervals.contains(Collections.<long[]>emptyList(), 1500));
        assertFalse(Intervals.contains(null, 1500));
    }

    @Test
    public void touchesCountsOverlapAndCallsThatRunIntoAWindow() {
        assertTrue(Intervals.touches(IV, 1200, 1300));
        assertTrue(Intervals.touches(IV, 500, 1500));   // started before, ran into it
        assertTrue(Intervals.touches(IV, 500, 1000));   // ended exactly when it opened
        assertFalse(Intervals.touches(IV, 500, 999));
        assertFalse(Intervals.touches(IV, 2000, 4000)); // began exactly when it closed
        assertTrue(Intervals.touches(IV, 1900, 5200));  // spans the gap
        assertFalse(Intervals.touches(IV, 3000, 4000));
        assertFalse(Intervals.touches(null, 1200, 1300));
    }

    @Test
    public void callOverlapUsesStartPlusDurationInSeconds() {
        assertTrue(CallRules.overlaps(IV, 900, 1));      // 900..1900
        assertFalse(CallRules.overlaps(IV, 900, 0));     // 900..900
        assertTrue(CallRules.overlaps(IV, 1500, 0));     // missed call, zero duration, inside
        assertTrue(CallRules.overlaps(IV, 4000, 2));     // 4000..6000
        assertFalse(CallRules.overlaps(IV, 2000, 2));    // 2000..4000, in the gap
        assertTrue(CallRules.overlaps(IV, 1500, -5));    // a negative duration is treated as zero
    }

    @Test
    public void callTypesMapToDirections() {
        assertEquals("incoming", CallRules.direction(1));
        assertEquals("outgoing", CallRules.direction(2));
        assertEquals("missed", CallRules.direction(3));
        assertEquals("voicemail", CallRules.direction(4));
        assertEquals("rejected", CallRules.direction(5));
        assertEquals("blocked", CallRules.direction(6));
        assertEquals("incoming", CallRules.direction(7));  // answered externally
        assertEquals("incoming", CallRules.direction(99));
        assertEquals("incoming", CallRules.direction(0));
    }

    @Test
    public void contactIsAKeyedHashOfTheNormalisedNumberOrUnknown() {
        String h = CallRules.contact(KEY, "+44 7700 900-123");
        assertTrue(h.matches("[0-9a-f]{16}"));
        assertEquals(h, CallRules.contact(KEY, "+447700900123"));
        assertEquals(Hashing.hash(KEY, "+447700900123"), h);
        assertEquals("unknown", CallRules.contact(KEY, null));
        assertEquals("unknown", CallRules.contact(KEY, ""));
        assertEquals("unknown", CallRules.contact(KEY, "  "));
        assertEquals("unknown", CallRules.contact(KEY, "-1"));
        assertEquals("unknown", CallRules.contact(KEY, "-2"));
        assertEquals("unknown", CallRules.contact(KEY, "Private number"));
        assertEquals("unknown", CallRules.contact(KEY, "+"));
        assertNull(CallRules.numberToHash("-3"));
    }

    @Test
    public void screenEventTypesMapToNames() {
        assertEquals("screen_on", ScreenRules.eventName(15));
        assertEquals("screen_off", ScreenRules.eventName(16));
        assertEquals("locked", ScreenRules.eventName(17));
        assertEquals("unlocked", ScreenRules.eventName(18));
        assertNull(ScreenRules.eventName(1));
        assertNull(ScreenRules.eventName(2));
        assertNull(ScreenRules.eventName(26));
    }

    @Test
    public void screenEventsAreKeptOnlyInsideIntervals() {
        assertTrue(ScreenRules.keep(IV, 1000));
        assertFalse(ScreenRules.keep(IV, 2000));
        assertFalse(ScreenRules.keep(IV, 4000));
    }
}
