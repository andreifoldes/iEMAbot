package org.iemabot.app.sensing;

import static org.junit.Assert.assertFalse;
import static org.junit.Assert.assertTrue;

import org.junit.Test;

public class PlayBuildRulesTest {
    @Test
    public void withBackgroundLocationEveryWindowWorks() {
        for (String w : new String[] {"continuous", "availability", "response"}) assertTrue(w, LocationNeeds.windowSupported(true, w));
    }

    @Test
    public void withoutItOnlyTheWindowWhileAnsweringWorks() {
        assertTrue(LocationNeeds.windowSupported(false, "response"));
        assertFalse(LocationNeeds.windowSupported(false, "continuous"));
        assertFalse(LocationNeeds.windowSupported(false, "availability"));
    }
}
