package org.iemabot.app.sensing;

import static org.junit.Assert.assertFalse;
import static org.junit.Assert.assertTrue;

import org.junit.Test;

public class LocationRegistrationTest {
    private static final long T = 1_000_000_000L;

    @Test
    public void aFreshRegistrationWithTheSameSettingsIsLeftAlone() {
        String s = LocationRegistration.signature("gms", 300_000, 7);
        assertFalse(LocationRegistration.needed(s, T, s, T + 60_000));
    }

    @Test
    public void anotherTierIntervalOrBootRegistersAgain() {
        String s = LocationRegistration.signature("gms", 300_000, 7);
        assertTrue(LocationRegistration.needed(s, T, LocationRegistration.signature("platform", 300_000, 7), T + 1));
        assertTrue(LocationRegistration.needed(s, T, LocationRegistration.signature("gms", 600_000, 7), T + 1));
        assertTrue(LocationRegistration.needed(s, T, LocationRegistration.signature("gms", 300_000, 8), T + 1));
        assertTrue(LocationRegistration.needed(null, 0, s, T));
    }

    @Test
    public void anOldRegistrationIsRenewed() {
        String s = LocationRegistration.signature("raw", 300_000, 1);
        assertTrue(LocationRegistration.needed(s, T, s, T + LocationRegistration.MAX_AGE_MS));
        assertTrue(LocationRegistration.needed(s, T, s, T - 1)); // the clock went back
    }
}
