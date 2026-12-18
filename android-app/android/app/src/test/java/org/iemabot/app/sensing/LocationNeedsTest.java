package org.iemabot.app.sensing;

import static org.junit.Assert.assertEquals;
import static org.junit.Assert.assertTrue;

import java.util.Arrays;
import java.util.Collections;

import org.junit.Test;

public class LocationNeedsTest {
    @Test
    public void noLocationPermissionAsksForLocationFirstOnly() {
        assertEquals(Collections.singletonList("location"), LocationNeeds.compute(false, false, false, 34, "continuous", false));
    }

    @Test
    public void coarseIsEnoughForLocationButNotForWifiScans() {
        assertTrue(LocationNeeds.compute(false, true, true, 34, "continuous", false).isEmpty());
        assertEquals(Collections.singletonList("location"), LocationNeeds.compute(false, true, true, 34, "continuous", true));
    }

    @Test
    public void backgroundLocationIsNeededFromAndroid10UnlessTheWindowIsResponse() {
        assertEquals(Collections.singletonList("background_location"), LocationNeeds.compute(true, true, false, 29, "continuous", false));
        assertEquals(Collections.singletonList("background_location"), LocationNeeds.compute(true, true, false, 34, "availability", false));
        assertTrue(LocationNeeds.compute(true, true, false, 28, "continuous", false).isEmpty());
        assertTrue(LocationNeeds.compute(true, true, false, 34, "response", false).isEmpty());
        assertTrue(LocationNeeds.compute(true, true, true, 34, "continuous", false).isEmpty());
    }

    @Test
    public void locationComesBeforeBackground() {
        assertEquals(Arrays.asList("location"), LocationNeeds.compute(false, false, false, 34, "availability", true));
    }
}
