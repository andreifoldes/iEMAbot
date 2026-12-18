package org.iemabot.app.sensing;

import android.content.Context;
import android.hardware.Sensor;
import android.hardware.SensorEvent;
import android.hardware.SensorEventListener;
import android.hardware.SensorManager;
import android.os.Handler;
import android.os.HandlerThread;

import java.util.concurrent.CountDownLatch;
import java.util.concurrent.TimeUnit;

/**
 * One reading of the cumulative step counter (steps since the last reboot). The sensor reports on change and delivers its latest
 * value right after registering. Blocking (up to maxMs): call it off the main thread. On Android 10+ it needs the activity permission.
 */
final class StepCounterSampler {
    private StepCounterSampler() {}

    static boolean available(Context ctx) {
        if (DebugTiers.fakeStepCounter(ctx) != null) return true;
        SensorManager sm = (SensorManager) ctx.getSystemService(Context.SENSOR_SERVICE);
        return sm != null && sm.getDefaultSensor(Sensor.TYPE_STEP_COUNTER) != null;
    }

    /** The counter now, or null when the phone has none, it was not allowed, or it did not answer within maxMs. */
    static Long read(Context ctx, long maxMs) {
        Long fake = DebugTiers.fakeStepCounter(ctx);
        if (fake != null) return fake;
        SensorManager sm = (SensorManager) ctx.getSystemService(Context.SENSOR_SERVICE);
        Sensor sensor = sm == null ? null : sm.getDefaultSensor(Sensor.TYPE_STEP_COUNTER);
        if (sensor == null) return null;

        final long[] value = {-1};
        final CountDownLatch latch = new CountDownLatch(1);
        HandlerThread thread = new HandlerThread("step-sample");
        thread.start();
        SensorEventListener listener = new SensorEventListener() {
            @Override
            public void onSensorChanged(SensorEvent event) {
                if (latch.getCount() == 0) return;
                value[0] = (long) event.values[0];
                latch.countDown();
            }

            @Override
            public void onAccuracyChanged(Sensor s, int accuracy) {}
        };
        try {
            if (!sm.registerListener(listener, sensor, SensorManager.SENSOR_DELAY_NORMAL, new Handler(thread.getLooper()))) return null;
            if (!latch.await(maxMs, TimeUnit.MILLISECONDS)) return null;
            return value[0] >= 0 ? value[0] : null;
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
            return null;
        } catch (RuntimeException e) {
            return null; // e.g. SecurityException when the activity permission is missing
        } finally {
            sm.unregisterListener(listener);
            thread.quitSafely();
        }
    }
}
