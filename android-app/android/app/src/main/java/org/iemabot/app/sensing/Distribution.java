package org.iemabot.app.sensing;

import org.iemabot.app.BuildConfig;

/**
 * Which build of the app this is. The Google Play build (Gradle build types debugPlay and releasePlay) is made without two permissions
 * that Google Play restricts: the call log (READ_CALL_LOG) and background location (ACCESS_BACKGROUND_LOCATION). The sensors that need
 * them report themselves as unavailable there, instead of asking for a permission the build does not have. Every other build keeps them.
 */
final class Distribution {
    private Distribution() {}

    /** Built for Google Play. */
    static boolean play() {
        return BuildConfig.PLAY_BUILD;
    }

    /** May a sensor read the call log? */
    static boolean callLog() {
        return !play();
    }

    /** May a sensor read the location while the app is closed? Without it, only while the participant has the app open. */
    static boolean backgroundLocation() {
        return !play();
    }
}
