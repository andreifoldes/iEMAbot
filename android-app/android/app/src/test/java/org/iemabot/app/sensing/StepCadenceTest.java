package org.iemabot.app.sensing;

import static org.junit.Assert.assertEquals;
import static org.junit.Assert.assertNull;

import org.junit.Test;

public class StepCadenceTest {
    private static final long MIN = 60_000L;
    private static final StepCadence.Hint NONE = StepCadence.Hint.NONE;

    @Test
    public void cadenceBandsWithoutHint() {
        assertEquals("still", StepCadence.classify(0, MIN, NONE));
        assertEquals("still", StepCadence.classify(29, MIN, NONE));
        assertEquals("walking", StepCadence.classify(30, MIN, NONE));
        assertEquals("walking", StepCadence.classify(110, MIN, NONE));
        assertEquals("walking", StepCadence.classify(149, MIN, NONE));
        assertEquals("running", StepCadence.classify(150, MIN, NONE));
        assertEquals("running", StepCadence.classify(180, MIN, NONE));
    }

    @Test
    public void cadenceIsPerMinuteWhateverTheInterval() {
        assertEquals("walking", StepCadence.classify(120, 2 * MIN, NONE)); // 60/min
        assertEquals("still", StepCadence.classify(20, 2 * MIN, NONE)); // 10/min
        assertEquals("walking", StepCadence.classify(45, 90_000, NONE)); // 30/min
    }

    @Test
    public void stationaryHintRaisesTheWalkingFloor() {
        assertEquals("still", StepCadence.classify(45, MIN, StepCadence.Hint.STATIONARY));
        assertEquals("walking", StepCadence.classify(60, MIN, StepCadence.Hint.STATIONARY));
        assertEquals("running", StepCadence.classify(160, MIN, StepCadence.Hint.STATIONARY)); // steps win
    }

    @Test
    public void motionHintLowersTheWalkingFloor() {
        assertEquals("walking", StepCadence.classify(20, MIN, StepCadence.Hint.MOTION));
        assertEquals("still", StepCadence.classify(19, MIN, StepCadence.Hint.MOTION));
        assertEquals("still", StepCadence.classify(0, MIN, StepCadence.Hint.MOTION)); // moved without steps: cannot say vehicle
    }

    @Test
    public void unusableIntervalsGiveNothing() {
        assertNull(StepCadence.classify(-1, MIN, NONE)); // reboot or no earlier reading (StepMath.delta)
        assertNull(StepCadence.classify(50, 19_999, NONE));
        assertNull(StepCadence.classify(50, StepCadence.MAX_ELAPSED_MS + 1, NONE));
        assertEquals("walking", StepCadence.classify(50 * 15, StepCadence.MAX_ELAPSED_MS, NONE));
    }

    @Test
    public void triggerHints() {
        long since = 1000;
        assertEquals(StepCadence.Hint.NONE, StepCadence.hint(0, 0, since));
        assertEquals(StepCadence.Hint.STATIONARY, StepCadence.hint(500, 0, since));
        assertEquals(StepCadence.Hint.STATIONARY, StepCadence.hint(500, 400, since));
        assertEquals(StepCadence.Hint.MOTION, StepCadence.hint(500, 1500, since)); // moved during the interval
        assertEquals(StepCadence.Hint.MOTION, StepCadence.hint(0, 1000, since));
        assertEquals(StepCadence.Hint.NONE, StepCadence.hint(1500, 400, since)); // became stationary only during the interval
        assertEquals(StepCadence.Hint.NONE, StepCadence.hint(300, 500, since)); // moved after it was still, before the interval
    }
}
