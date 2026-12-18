package org.iemabot.app.sensing;

import java.util.List;

/** Pure rules of the screen sensor (UsageEvents.Event type values are stable). No Android classes. */
final class ScreenRules {
    static final int SCREEN_INTERACTIVE = 15;
    static final int SCREEN_NON_INTERACTIVE = 16;
    static final int KEYGUARD_SHOWN = 17;
    static final int KEYGUARD_HIDDEN = 18;

    private ScreenRules() {}

    /** The screen stream's event name for a usage event type, or null when it is not a screen event. */
    static String eventName(int type) {
        switch (type) {
            case SCREEN_INTERACTIVE: return "screen_on";
            case SCREEN_NON_INTERACTIVE: return "screen_off";
            case KEYGUARD_SHOWN: return "locked";
            case KEYGUARD_HIDDEN: return "unlocked";
            default: return null;
        }
    }

    /** Keep an event only when its time is inside a stretch the sensor was allowed to record. */
    static boolean keep(List<long[]> intervals, long time) {
        return Intervals.contains(intervals, time);
    }
}
