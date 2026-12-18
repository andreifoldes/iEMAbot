package org.iemabot.app.sensing;

import android.content.Context;

/**
 * The raw accelerometer. The recording itself is AccelerometerService (a short foreground service). In an `availability` window it
 * is armed around the prompts by AccelerometerService.schedule (with the study's before/after minutes) and while a questionnaire is
 * open by PhoneSensingPlugin.promptEvent; for the other windows this provider starts it for the window.
 */
final class AccelerometerProvider extends BaseProvider {
    @Override
    public String unit() {
        return Units.ACCELEROMETER;
    }

    @Override
    public boolean available(Context ctx) {
        return AccelerometerService.available(ctx);
    }

    @Override
    public String tier(Context ctx) {
        return available(ctx) ? TIER_PLATFORM : TIER_NONE;
    }

    @Override
    public void start(Context ctx, SensingConfig cfg, long until) {
        AccelerometerService.request(ctx, until, false);
    }

    @Override
    public void stop(Context ctx, SensingConfig cfg) {
        AccelerometerService.stop(ctx); // the window ended or the sensor was switched off: no recording goes on past it
    }
}
