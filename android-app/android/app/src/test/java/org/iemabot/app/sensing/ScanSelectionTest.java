package org.iemabot.app.sensing;

import static org.junit.Assert.assertArrayEquals;
import static org.junit.Assert.assertEquals;
import static org.junit.Assert.assertFalse;
import static org.junit.Assert.assertTrue;

import org.junit.Test;

public class ScanSelectionTest {
    @Test
    public void theStrongestComeFirst() {
        assertArrayEquals(new int[] {2, 0, 3}, ScanSelection.strongest(new int[] {-60, -90, -40, -70}, 3));
    }

    @Test
    public void tiesKeepTheirOrderAndAllAreReturnedWhenFewer() {
        assertArrayEquals(new int[] {0, 2, 1}, ScanSelection.strongest(new int[] {-50, -80, -50}, 10));
        assertArrayEquals(new int[] {0, 1}, ScanSelection.strongest(new int[] {-50, -50}, 5));
    }

    @Test
    public void emptyAndZeroGiveNothing() {
        assertEquals(0, ScanSelection.strongest(new int[0], 60).length);
        assertEquals(0, ScanSelection.strongest(new int[] {-50}, 0).length);
        assertEquals(0, ScanSelection.strongest(new int[] {-50}, -3).length);
    }

    @Test
    public void atMostSixtyAccessPointsAreKept() {
        int[] levels = new int[100];
        for (int i = 0; i < levels.length; i++) levels[i] = -30 - i; // index 0 is strongest
        int[] top = ScanSelection.strongest(levels, ScanSelection.MAX_ACCESS_POINTS);
        assertEquals(60, top.length);
        assertEquals(0, top[0]);
        assertEquals(59, top[59]);
    }

    @Test
    public void theSameScanTwiceIsNotNew() {
        assertTrue(ScanSelection.isNew(5, 123_456L, -1));
        assertFalse(ScanSelection.isNew(5, 123_456L, 123_456L));
        assertTrue(ScanSelection.isNew(5, 123_999L, 123_456L));
    }

    @Test
    public void aScanWithoutResultsIsNeverNew() {
        assertFalse(ScanSelection.isNew(0, Long.MIN_VALUE, -1));
    }

    @Test
    public void aTimestampOfZeroCountsAsAValue() {
        assertTrue(ScanSelection.isNew(1, 0, -1));
        assertFalse(ScanSelection.isNew(1, 0, 0));
    }
}
