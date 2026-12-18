package org.iemabot.app.sensing;

import android.content.Context;

import java.util.Collections;
import java.util.List;

/** Shared bits of the providers: remembering the time of the newest reading, which the sensor state reports. */
abstract class BaseProvider implements SensorProvider {
    static long lastSampleAt(Context ctx, String unit) {
        return SensingConfig.prefs(ctx).getLong("lastSample." + unit, 0);
    }

    /** Call when a reading was taken (so the researcher can see how long a sensor has been silent). */
    static void sampled(Context ctx, String unit, long time) {
        SensingConfig.prefs(ctx).edit().putLong("lastSample." + unit, time).apply();
    }

    @Override
    public List<String> needs(Context ctx) {
        return Collections.emptyList();
    }
}
