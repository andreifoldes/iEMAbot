package org.iemabot.app.sensing;

import android.content.Context;
import android.hardware.Sensor;
import android.hardware.SensorManager;
import android.hardware.TriggerEvent;
import android.hardware.TriggerEventListener;

/**
 * Tier 2 hint: the platform's one-shot STATIONARY_DETECT and MOTION_DETECT sensors (where the phone has them). Each fires once and has
 * to be requested again, so after a "stationary" event only "motion" is armed and the other way round. The times of the last events
 * feed StepCadence.hint. Process-local: a new process starts without events (no hint) until start() runs again.
 */
final class MotionTriggers {
    private static final Object LOCK = new Object();
    private static SensorManager sm;
    private static Sensor stationarySensor;
    private static Sensor motionSensor;
    private static boolean started = false;
    private static volatile long stationaryAt = 0;
    private static volatile long motionAt = 0;

    private static final TriggerEventListener STATIONARY = new TriggerEventListener() {
        @Override
        public void onTrigger(TriggerEvent event) {
            stationaryAt = System.currentTimeMillis();
            synchronized (LOCK) {
                if (started && sm != null && motionSensor != null) sm.requestTriggerSensor(MOTION, motionSensor);
            }
        }
    };

    private static final TriggerEventListener MOTION = new TriggerEventListener() {
        @Override
        public void onTrigger(TriggerEvent event) {
            motionAt = System.currentTimeMillis();
            synchronized (LOCK) {
                if (started && sm != null && stationarySensor != null) sm.requestTriggerSensor(STATIONARY, stationarySensor);
            }
        }
    };

    private MotionTriggers() {}

    /** Arm the trigger sensors the phone has. Idempotent. */
    static void start(Context ctx) {
        synchronized (LOCK) {
            if (started) return;
            sm = (SensorManager) ctx.getApplicationContext().getSystemService(Context.SENSOR_SERVICE);
            if (sm == null) return;
            stationarySensor = sm.getDefaultSensor(Sensor.TYPE_STATIONARY_DETECT);
            motionSensor = sm.getDefaultSensor(Sensor.TYPE_MOTION_DETECT);
            try {
                if (stationarySensor != null) sm.requestTriggerSensor(STATIONARY, stationarySensor);
                if (motionSensor != null) sm.requestTriggerSensor(MOTION, motionSensor);
                started = true;
            } catch (RuntimeException ignored) {
                // a hint only: carry on without it
            }
        }
    }

    /** Cancel whatever is armed. Idempotent. */
    static void stop() {
        synchronized (LOCK) {
            if (!started) return;
            started = false;
            try {
                if (stationarySensor != null) sm.cancelTriggerSensor(STATIONARY, stationarySensor);
                if (motionSensor != null) sm.cancelTriggerSensor(MOTION, motionSensor);
            } catch (RuntimeException ignored) {
                // already gone
            }
        }
    }

    static StepCadence.Hint hint(long sinceMs) {
        return StepCadence.hint(stationaryAt, motionAt, sinceMs);
    }
}
