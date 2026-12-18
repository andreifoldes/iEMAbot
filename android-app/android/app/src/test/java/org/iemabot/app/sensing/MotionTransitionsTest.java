package org.iemabot.app.sensing;

import static org.junit.Assert.assertArrayEquals;
import static org.junit.Assert.assertEquals;
import static org.junit.Assert.assertTrue;

import java.util.List;

import org.junit.Test;

public class MotionTransitionsTest {
    @Test
    public void firstClassificationIsOnlyAnEnter() {
        List<String[]> rows = MotionTransitions.rows("", "still");
        assertEquals(1, rows.size());
        assertArrayEquals(new String[] {"still", "enter"}, rows.get(0));
        assertEquals(1, MotionTransitions.rows(null, "walking").size());
    }

    @Test
    public void aChangeIsExitThenEnter() {
        List<String[]> rows = MotionTransitions.rows("still", "walking");
        assertEquals(2, rows.size());
        assertArrayEquals(new String[] {"still", "exit"}, rows.get(0));
        assertArrayEquals(new String[] {"walking", "enter"}, rows.get(1));
    }

    @Test
    public void noChangeOrNothingClassifiedWritesNothing() {
        assertTrue(MotionTransitions.rows("walking", "walking").isEmpty());
        assertTrue(MotionTransitions.rows("walking", null).isEmpty());
        assertTrue(MotionTransitions.rows("walking", "").isEmpty());
    }
}
