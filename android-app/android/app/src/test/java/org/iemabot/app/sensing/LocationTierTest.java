package org.iemabot.app.sensing;

import static org.junit.Assert.assertEquals;
import static org.junit.Assert.assertTrue;

import java.util.Arrays;
import java.util.Collections;

import org.junit.Test;

public class LocationTierTest {
    @Test
    public void playServicesWinWhenPresent() {
        assertEquals("gms", LocationTier.pick(true, true, true, true));
        assertEquals("gms", LocationTier.pick(true, false, false, false));
    }

    @Test
    public void withoutPlayServicesTheSystemsFusedOrNetworkProviderIsNext() {
        assertEquals("platform", LocationTier.pick(false, true, false, true));
        assertEquals("platform", LocationTier.pick(false, false, true, true));
    }

    @Test
    public void gpsAloneIsTheRawTier() {
        assertEquals("raw", LocationTier.pick(false, false, false, true));
    }

    @Test
    public void nothingMeansNone() {
        assertEquals("none", LocationTier.pick(false, false, false, false));
        assertTrue(LocationTier.candidates(false, false, false, false).isEmpty());
    }

    @Test
    public void candidatesAreOrderedBestFirst() {
        assertEquals(Arrays.asList("gms", "platform", "raw"), LocationTier.candidates(true, false, true, true));
        assertEquals(Arrays.asList("platform", "raw"), LocationTier.candidates(false, true, true, true));
    }

    @Test
    public void fallbackContinuesAfterTheFailedTier() {
        assertEquals(Arrays.asList("platform", "raw"), LocationTier.after("gms", Arrays.asList("gms", "platform", "raw")));
        assertEquals(Collections.singletonList("raw"), LocationTier.after("platform", Arrays.asList("gms", "platform", "raw")));
        assertTrue(LocationTier.after("raw", Arrays.asList("gms", "platform", "raw")).isEmpty());
        // a tier that is no candidate (any more): everything is left to try
        assertEquals(Arrays.asList("platform", "raw"), LocationTier.after("gms", Arrays.asList("platform", "raw")));
    }

    @Test
    public void theRememberedTierIsReportedOnlyWhileStillPossible() {
        assertEquals("platform", LocationTier.effective("platform", Arrays.asList("gms", "platform")));
        assertEquals("gms", LocationTier.effective("raw", Arrays.asList("gms", "platform")));
        assertEquals("gms", LocationTier.effective(null, Arrays.asList("gms")));
        assertEquals("none", LocationTier.effective("gms", Collections.<String>emptyList()));
    }
}
