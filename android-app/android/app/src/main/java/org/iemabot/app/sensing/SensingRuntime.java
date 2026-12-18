package org.iemabot.app.sensing;

import android.app.AlarmManager;
import android.app.PendingIntent;
import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;
import android.os.Build;

import java.util.Calendar;
import java.util.List;

/**
 * Keeps every sensor in line with three things: the clock (its recording window), the study and the participant's consent. It is
 * the only place that starts and stops providers.
 *
 * {@link #reconcile} answers, per sensor the study collects: "should this record right now?" (consent is on AND a window is open
 * AND the phone can do it), begins or ends the window in WindowLog accordingly, starts or stops the provider, and sets one alarm
 * for the next moment any window opens or closes, plus one for the next reading of a poll-based sensor. It runs when the app
 * starts, when the web layer reconfigures it, when the participant changes a choice, when a questionnaire is opened or closed, at
 * every alarm, after a reboot and in every upload round, so a lost alarm only delays things until the next of these.
 */
final class SensingRuntime {
    static final String ACTION_EDGE = "org.iemabot.app.sensing.EDGE";
    static final String ACTION_TICK = "org.iemabot.app.sensing.TICK";
    private static final int EDGE_CODE = 7310;
    private static final int TICK_CODE = 7311;
    /** A poll tick never comes sooner than this after the last one, whatever the interval. */
    private static final long MIN_TICK_GAP_MS = 20_000;
    /** An alarm may fire a little early or late; a tick this close to due counts as due. */
    private static final long TICK_SLACK_MS = 5_000;
    /** Time one tick may spend taking readings (a receiver may keep the process only about ten seconds). */
    private static final long TICK_BUDGET_MS = 7_000;

    private SensingRuntime() {}

    /** The local calendar day around `now`: [midnight, next midnight). */
    static long[] day(long now) {
        Calendar c = Calendar.getInstance();
        c.setTimeInMillis(now);
        c.set(Calendar.HOUR_OF_DAY, 0);
        c.set(Calendar.MINUTE, 0);
        c.set(Calendar.SECOND, 0);
        c.set(Calendar.MILLISECOND, 0);
        long start = c.getTimeInMillis();
        c.add(Calendar.DAY_OF_YEAR, 1);
        return new long[] {start, c.getTimeInMillis()};
    }

    private static WindowMath.Spec spec(Context ctx, SensingConfig cfg, String unit, long now) {
        long[] day = day(now);
        WindowMath.Spec s = cfg.windowSpec(unit, day[0], day[1]);
        s.responseOpenSince = ResponseState.openSince(ctx);
        s.responseClosedAt = ResponseState.closedAt(ctx);
        return s;
    }

    /**
     * Bring the sensors in line with now. `reason` says why: "submitted" and "closed" end a response window as complete and
     * abandoned; "configure" and "boot" also stop providers that are not recording, in case an earlier run left one registered.
     */
    static synchronized void reconcile(Context ctx, String reason) {
        long now = System.currentTimeMillis();
        SensingConfig cfg = SensingConfig.load(ctx);
        if (cfg == null) {
            stopEverything(ctx);
            return;
        }
        boolean sweep = "configure".equals(reason) || "boot".equals(reason);
        long nextEdge = Long.MAX_VALUE;
        for (String unit : Units.ALL) {
            SensorProvider p = Providers.get(unit);
            if (p == null) continue;
            WindowLog.Open open = WindowLog.open(ctx, unit);
            if (!cfg.collects(unit)) {
                if (open != null) end(ctx, cfg, p, open, now, reason);
                continue;
            }
            WindowMath.Spec spec = spec(ctx, cfg, unit, now);
            long[] win = cfg.on(unit) ? WindowMath.current(spec, now) : null;
            boolean ready = win != null && p.available(ctx) && p.needs(ctx).isEmpty();
            if (ready) {
                if (open != null && open.key != win[0]) {
                    end(ctx, cfg, p, open, now, reason);
                    open = null;
                }
                if (open == null) {
                    long qid = WindowMath.RESPONSE.equals(spec.mode) ? ResponseState.questionnaireId(ctx) : 0;
                    long prompt = WindowMath.AVAILABILITY.equals(spec.mode) ? win[0] + (Units.ACCELEROMETER.equals(unit) ? cfg.accelBeforeMs() : 0) : 0;
                    // Recording begins now: a window that opened earlier (the day, or a questionnaire window) but in which the sensor was
                    // not ready (switched off, permission missing) is not claimed as recorded, and what happened before now is never
                    // read for it. win[0] only identifies the window.
                    WindowLog.begin(ctx, unit, spec.mode, Math.max(win[0], now), win[0], win[1], qid, prompt);
                    SensingConfig.prefs(ctx).edit().remove("lastTick." + unit).apply(); // a poll sensor reads right away
                    if (!SensingConfig.prefs(ctx).contains("enabledAt." + unit)) SensingConfig.prefs(ctx).edit().putLong("enabledAt." + unit, now).apply();
                } else {
                    WindowLog.extend(ctx, unit, win[1]);
                }
                try {
                    p.start(ctx, cfg, win[1]);
                } catch (Throwable ignored) {
                    // one sensor failing must not stop the others
                }
            } else if (open != null) {
                end(ctx, cfg, p, open, now, reason);
            } else if (sweep) {
                try {
                    p.stop(ctx, cfg);
                } catch (Throwable ignored) {
                    // see above
                }
            }
            nextEdge = Math.min(nextEdge, WindowMath.nextChange(spec, now));
        }
        scheduleEdge(ctx, nextEdge);
        scheduleTick(ctx, cfg, now);
    }

    private static void end(Context ctx, SensingConfig cfg, SensorProvider p, WindowLog.Open open, long now, String reason) {
        try {
            p.stop(ctx, cfg);
        } catch (Throwable ignored) {
            // see reconcile
        }
        // Only a window that follows the questionnaire (response) ends with it; the others end at their own end, or are cut short.
        boolean response = WindowMath.RESPONSE.equals(open.mode);
        String status;
        if (response && ResponseState.closedAt(ctx) >= open.start) {
            // How the questionnaire ended decides, not which reconcile happened to notice it first (an upload round can).
            status = ResponseState.submitted(ctx) ? "complete" : "abandoned";
        } else if (now >= open.expectedEnd) {
            status = "complete";
        } else {
            status = "truncated"; // switched off, permission lost, study changed
        }
        WindowLog.close(ctx, open.unit, Math.min(now, Math.max(open.expectedEnd, open.start)), status, "");
    }

    /** The participant left or the study senses nothing (any more): stop every sensor, drop the alarms and the window state. */
    static synchronized void stopEverything(Context ctx) {
        for (String unit : Units.ALL) {
            SensorProvider p = Providers.get(unit);
            if (p == null) continue;
            try {
                p.stop(ctx, null);
            } catch (Throwable ignored) {
                // see reconcile
            }
        }
        cancel(ctx, EDGE_CODE, ACTION_EDGE);
        cancel(ctx, TICK_CODE, ACTION_TICK);
    }

    // ── alarms ────────────────────────────────────────────────────

    private static PendingIntent pending(Context ctx, int code, String action) {
        Intent i = new Intent(ctx, Receiver.class).setAction(action);
        return PendingIntent.getBroadcast(ctx, code, i, PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE);
    }

    private static void cancel(Context ctx, int code, String action) {
        AlarmManager am = (AlarmManager) ctx.getSystemService(Context.ALARM_SERVICE);
        if (am != null) am.cancel(pending(ctx, code, action));
    }

    private static void set(Context ctx, int code, String action, long at) {
        AlarmManager am = (AlarmManager) ctx.getSystemService(Context.ALARM_SERVICE);
        if (am == null) return;
        PendingIntent pi = pending(ctx, code, action);
        if (Build.VERSION.SDK_INT >= 31 && !am.canScheduleExactAlarms()) am.setAndAllowWhileIdle(AlarmManager.RTC_WAKEUP, at, pi);
        else am.setExactAndAllowWhileIdle(AlarmManager.RTC_WAKEUP, at, pi);
    }

    private static void scheduleEdge(Context ctx, long at) {
        if (at == Long.MAX_VALUE) cancel(ctx, EDGE_CODE, ACTION_EDGE);
        else set(ctx, EDGE_CODE, ACTION_EDGE, Math.max(at, System.currentTimeMillis() + 1000));
    }

    private static long lastTick(Context ctx, String unit) {
        return SensingConfig.prefs(ctx).getLong("lastTick." + unit, 0);
    }

    private static void scheduleTick(Context ctx, SensingConfig cfg, long now) {
        long next = Long.MAX_VALUE;
        for (String unit : Units.ALL) {
            SensorProvider p = Providers.get(unit);
            if (p == null || WindowLog.open(ctx, unit) == null) continue;
            long interval = p.pollIntervalMs(cfg);
            if (interval <= 0) continue;
            next = Math.min(next, lastTick(ctx, unit) + interval);
        }
        if (next == Long.MAX_VALUE) cancel(ctx, TICK_CODE, ACTION_TICK);
        else set(ctx, TICK_CODE, ACTION_TICK, Math.max(next, now + 2000));
    }

    /**
     * Take the readings that are due: every poll-based sensor whose window is open and whose interval has passed. Runs on the
     * calling thread (a receiver's own thread, never the main one) and must stay under a few seconds.
     */
    static synchronized void tick(Context ctx) {
        // Synchronized with reconcile: a sensor switched off a moment ago has been stopped and is not read once more.
        long began = System.currentTimeMillis();
        long now = began;
        SensingConfig cfg = SensingConfig.load(ctx);
        if (cfg == null) return;
        for (String unit : Units.ALL) {
            SensorProvider p = Providers.get(unit);
            if (p == null || !cfg.on(unit) || WindowLog.open(ctx, unit) == null) continue;
            // The receiver that runs this may only keep the process alive for about ten seconds: what is still due after the
            // budget is read by the next tick, which reconcile schedules a moment later.
            if (System.currentTimeMillis() - began > TICK_BUDGET_MS) break;
            long interval = p.pollIntervalMs(cfg);
            if (interval <= 0 || now - lastTick(ctx, unit) < Math.max(interval - TICK_SLACK_MS, MIN_TICK_GAP_MS)) continue;
            SensingConfig.prefs(ctx).edit().putLong("lastTick." + unit, now).apply();
            try {
                p.tick(ctx, cfg, now);
            } catch (Throwable ignored) {
                // a failed reading is a gap in that sensor's data, nothing else
            }
        }
        reconcile(ctx, "tick");
    }

    /**
     * Sensors read after the fact: hand each one what happened since its cursor, restricted to the stretches it was allowed to
     * record. Called from the upload worker, before the batches are sent.
     */
    static void collectRetrospective(Context ctx, SensingConfig cfg) {
        long now = System.currentTimeMillis();
        for (String unit : Units.ALL) {
            SensorProvider p = Providers.get(unit);
            if (p == null || !p.retrospective() || !cfg.collects(unit)) continue;
            String key = "collected." + unit;
            // While the sensor is not allowed to record (an optional one the participant switched off) the cursor moves on, so what
            // happened in that time is never read afterwards when it is switched on again.
            if (!cfg.on(unit)) {
                SensingConfig.prefs(ctx).edit().putLong(key, now).apply();
                p.skipTo(ctx, now);
                continue;
            }
            long since = SensingConfig.prefs(ctx).getLong(key, 0);
            if (since == 0) since = firstEnabledAt(ctx, unit, now);
            // A continuous window is every moment since the cursor (a gap when the sensor was off cannot be inside it, see above);
            // the other windows are the stretches in the window log.
            List<long[]> intervals;
            if (WindowMath.CONTINUOUS.equals(cfg.window(unit))) {
                intervals = new java.util.ArrayList<>();
                if (now > since) intervals.add(new long[] {since, now});
            } else {
                intervals = WindowLog.intervals(ctx, unit, since, now);
            }
            if (intervals.isEmpty()) {
                SensingConfig.prefs(ctx).edit().putLong(key, now).apply();
                continue;
            }
            try {
                if (p.collect(ctx, cfg, since, now, intervals)) SensingConfig.prefs(ctx).edit().putLong(key, now).apply();
            } catch (Throwable ignored) {
                // tried again next round
            }
        }
    }

    /** When a sensor that is read after the fact started to count: when it first recorded, or (app usage before windows existed) when it was first enabled. */
    private static long firstEnabledAt(Context ctx, String unit, long now) {
        long t = SensingConfig.prefs(ctx).getLong("enabledAt." + unit, 0);
        if (t == 0 && Units.USAGE.equals(unit)) t = SensingConfig.prefs(ctx).getLong(UsageCollector.KEY_SINCE, 0);
        return t > 0 ? t : now;
    }

    /**
     * The participant has just switched a sensor on: what happened before this moment is none of its business. Sensors read after
     * the fact start from here, instead of from an older cursor that would reach back over the time it was off.
     */
    static void consentedNow(Context ctx, String unit, long now) {
        SensingConfig.prefs(ctx).edit().putLong("collected." + unit, now).apply();
        SensorProvider p = Providers.get(unit);
        if (p != null) p.skipTo(ctx, now);
    }

    /** Alarm receiver: a window opens or closes (EDGE) or a poll-based sensor is due (TICK). */
    public static class Receiver extends BroadcastReceiver {
        @Override
        public void onReceive(Context ctx, Intent intent) {
            final PendingResult result = goAsync();
            final Context app = ctx.getApplicationContext();
            final String action = intent.getAction();
            new Thread(() -> {
                try {
                    if (ACTION_TICK.equals(action)) tick(app);
                    else reconcile(app, "alarm");
                } finally {
                    result.finish();
                }
            }, "sensing-runtime").start();
        }
    }
}
