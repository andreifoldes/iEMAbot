package org.iemabot.app.sensing;

import static org.junit.Assert.assertEquals;
import static org.junit.Assert.assertFalse;
import static org.junit.Assert.assertTrue;

import org.junit.Test;

public class MotionTierTest {
    @Test
    public void picksTheBestWorkingTier() {
        assertEquals("gms", MotionTier.pick(true, true, true));
        assertEquals("gms", MotionTier.pick(true, false, false));
        assertEquals("platform", MotionTier.pick(false, true, true));
        assertEquals("platform", MotionTier.pick(false, true, false));
        assertEquals("raw", MotionTier.pick(false, false, true));
        assertEquals("none", MotionTier.pick(false, false, false));
    }

    @Test
    public void aFailedGmsRegistrationIsRememberedForSixHours() {
        long t = 1_000_000_000L;
        assertFalse(MotionTier.failureRecent(0, t));
        assertTrue(MotionTier.failureRecent(t, t));
        assertTrue(MotionTier.failureRecent(t, t + MotionTier.GMS_RETRY_MS - 1));
        assertFalse(MotionTier.failureRecent(t, t + MotionTier.GMS_RETRY_MS));
        assertFalse(MotionTier.failureRecent(t, t - 1)); // clock set back: try again
    }

    @Test
    public void onlyTiersOneAndTwoNeedThePermission() {
        assertTrue(MotionTier.needsPermission("gms"));
        assertTrue(MotionTier.needsPermission("platform"));
        assertFalse(MotionTier.needsPermission("raw"));
        assertFalse(MotionTier.needsPermission("none"));
    }
}
