package org.iemabot.app.sensing;

import static org.junit.Assert.assertEquals;

import org.junit.Test;

public class StepMathTest {
    @Test
    public void deltaIsDifference() {
        assertEquals(120, StepMath.delta(1000, 1120));
        assertEquals(0, StepMath.delta(1000, 1000));
    }

    @Test
    public void unknownWithoutPreviousOrAfterReboot() {
        assertEquals(-1, StepMath.delta(-1, 500));
        assertEquals(-1, StepMath.delta(1000, 40));
    }
}
