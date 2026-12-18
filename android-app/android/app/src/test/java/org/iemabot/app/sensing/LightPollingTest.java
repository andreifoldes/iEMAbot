package org.iemabot.app.sensing;

import static org.junit.Assert.assertEquals;

import org.junit.Test;

public class LightPollingTest {
    @Test
    public void responseWindowHasNoTimer() {
        assertEquals(0, LightPolling.intervalMs(WindowMath.RESPONSE, 5));
    }

    @Test
    public void otherWindowsPollEveryConfiguredMinutes() {
        assertEquals(300_000L, LightPolling.intervalMs(WindowMath.CONTINUOUS, 5));
        assertEquals(600_000L, LightPolling.intervalMs(WindowMath.AVAILABILITY, 10));
    }

    @Test
    public void intervalIsAtLeastOneMinute() {
        assertEquals(60_000L, LightPolling.intervalMs(WindowMath.CONTINUOUS, 0));
    }
}
