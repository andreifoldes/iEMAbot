package org.iemabot.app.sensing;

import static org.junit.Assert.assertArrayEquals;
import static org.junit.Assert.assertEquals;
import static org.junit.Assert.assertNull;

import org.junit.Test;

public class WindowMathTest {
    private static final long MIN = 60_000L;

    private static WindowMath.Spec spec(String mode, long[]... prompts) {
        WindowMath.Spec s = new WindowMath.Spec();
        s.mode = mode;
        s.prompts = prompts;
        return s;
    }

    @Test
    public void continuousIsTheCalendarDay() {
        WindowMath.Spec s = spec(WindowMath.CONTINUOUS);
        s.dayStart = 1000;
        s.dayEnd = 5000;
        assertArrayEquals(new long[] {1000, 5000}, WindowMath.current(s, 3000));
        assertNull(WindowMath.current(s, 5000));
        assertEquals(5000, WindowMath.nextChange(s, 3000));
    }

    @Test
    public void availabilityFollowsEachQuestionnaireWindowAndMergesOverlaps() {
        WindowMath.Spec s = spec(WindowMath.AVAILABILITY, new long[] {100 * MIN, 130 * MIN}, new long[] {20 * MIN, 40 * MIN}, new long[] {120 * MIN, 150 * MIN});
        assertNull(WindowMath.current(s, 10 * MIN));
        assertEquals(20 * MIN, WindowMath.nextChange(s, 10 * MIN));
        assertArrayEquals(new long[] {20 * MIN, 40 * MIN}, WindowMath.current(s, 30 * MIN));
        assertEquals(40 * MIN, WindowMath.nextChange(s, 30 * MIN));
        assertNull(WindowMath.current(s, 60 * MIN));
        assertEquals(100 * MIN, WindowMath.nextChange(s, 60 * MIN));
        // the two that overlap are one window
        assertArrayEquals(new long[] {100 * MIN, 150 * MIN}, WindowMath.current(s, 125 * MIN));
        assertEquals(Long.MAX_VALUE, WindowMath.nextChange(s, 150 * MIN));
    }

    @Test
    public void availabilityPaddingWidensAndJoinsWindows() {
        WindowMath.Spec s = spec(WindowMath.AVAILABILITY, new long[] {50 * MIN, 60 * MIN}, new long[] {70 * MIN, 80 * MIN});
        s.padBeforeMs = 5 * MIN;
        s.padAfterMs = 5 * MIN;
        assertArrayEquals(new long[] {45 * MIN, 85 * MIN}, WindowMath.current(s, 65 * MIN)); // 65 + 5 touches 65 .. one window
        assertNull(WindowMath.current(s, 44 * MIN));
    }

    @Test
    public void aPromptWithAnEndBeforeItsStartIsTreatedAsEmpty() {
        WindowMath.Spec s = spec(WindowMath.AVAILABILITY, new long[] {50 * MIN, 10 * MIN});
        assertNull(WindowMath.current(s, 30 * MIN));
        assertNull(WindowMath.current(s, 50 * MIN - 1));
    }

    @Test
    public void responseRunsFromOpeningToClosingPlusPadding() {
        WindowMath.Spec s = spec(WindowMath.RESPONSE);
        assertNull(WindowMath.current(s, 10 * MIN));
        s.responseOpenSince = 10 * MIN;
        assertArrayEquals(new long[] {10 * MIN, 40 * MIN}, WindowMath.current(s, 12 * MIN)); // open, capped at maxOpenMs
        assertNull(WindowMath.current(s, 41 * MIN));
        s.responseClosedAt = 15 * MIN;
        s.padAfterMs = 2 * MIN;
        assertArrayEquals(new long[] {10 * MIN, 17 * MIN}, WindowMath.current(s, 16 * MIN));
        assertNull(WindowMath.current(s, 17 * MIN));
        assertEquals(17 * MIN, WindowMath.nextChange(s, 16 * MIN));
        assertNull(WindowMath.current(s, 9 * MIN)); // before it was opened
    }

    @Test
    public void aClosedQuestionnaireFromEarlierIsNotMistakenForTheCurrentOne() {
        WindowMath.Spec s = spec(WindowMath.RESPONSE);
        s.responseOpenSince = 100 * MIN; // opened again after an earlier closing
        s.responseClosedAt = 50 * MIN;
        assertArrayEquals(new long[] {100 * MIN, 130 * MIN}, WindowMath.current(s, 105 * MIN));
    }

    @Test
    public void normalizeKeepsOnlyKnownModes() {
        assertEquals("response", WindowMath.normalize("response", "continuous"));
        assertEquals("continuous", WindowMath.normalize("weekly", "continuous"));
        assertEquals("availability", WindowMath.normalize(null, "availability"));
    }

    @Test
    public void unitsHaveTheDefaultWindowsOfTheServer() {
        assertEquals("response", Units.defaultWindow(Units.LIGHT));
        assertEquals("availability", Units.defaultWindow(Units.ACCELEROMETER));
        for (String u : new String[] {Units.ACTIVITY, Units.USAGE, Units.BATTERY, Units.SCREEN, Units.STEPS, Units.LOCATION, Units.WIFI, Units.CALLS})
            assertEquals(u, "continuous", Units.defaultWindow(u));
        assertEquals(10, Units.ALL.length);
    }
}
