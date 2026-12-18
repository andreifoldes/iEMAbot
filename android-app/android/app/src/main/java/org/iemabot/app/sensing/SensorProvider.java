package org.iemabot.app.sensing;

import android.content.Context;

import java.util.List;

/**
 * One sensor ("unit", see Units) on this phone. Each unit has one provider; a provider that can sense a unit in more than one
 * way picks the best working way at run time and reports it as its tier:
 * <ul>
 *   <li>{@link #TIER_GMS}: Google Play services (fused location, activity recognition)</li>
 *   <li>{@link #TIER_PLATFORM}: Android's own APIs, no Google services (the system's fused or network location, the
 *       significant-motion and step sensors)</li>
 *   <li>{@link #TIER_RAW}: the most basic way (GPS and passive location, motion worked out from the accelerometer)</li>
 *   <li>{@link #TIER_NONE}: this phone cannot sense it</li>
 * </ul>
 * The tier goes to the server with every batch (sensor_batches.source) and with the sensor state, so the data can be read
 * knowing how it was taken.
 *
 * SensingRuntime calls {@link #start} when the sensor's recording window opens and {@link #stop} when it closes (or the
 * participant switches the sensor off). Providers never decide on windows or consent themselves. All calls must be quick (a
 * receiver may be waiting): hand long work to a thread of your own, and never block for more than a few seconds in {@link #tick}.
 * Rows go to SensingStore.append(ctx, stream, row, tier, window).
 */
interface SensorProvider {
    String TIER_GMS = "gms";
    String TIER_PLATFORM = "platform";
    String TIER_RAW = "raw";
    String TIER_NONE = "none";

    /** The unit this provider senses (Units.*). */
    String unit();

    /** Can this phone sense it at all with some tier (the hardware or provider exists)? Not about permissions. */
    boolean available(Context ctx);

    /** The tier that would be (or is) used now: TIER_*. TIER_NONE exactly when !available(). */
    String tier(Context ctx);

    /**
     * Permissions the participant still has to grant, in the order to ask, using the names of the web layer's PermissionKind:
     * "activity", "location", "background_location", "calls", "usage_access". Empty when the sensor is ready.
     */
    List<String> needs(Context ctx);

    /** The window opened (or is still open: called again on every reconcile, so be idempotent). `until` is its expected end. */
    void start(Context ctx, SensingConfig cfg, long until);

    /** The window closed or the sensor was switched off. Idempotent; must release everything started. */
    void stop(Context ctx, SensingConfig cfg);

    /** Interval of {@link #tick} in ms while the window is open; 0 for sensors that push (registered updates) or are read after the fact. */
    default long pollIntervalMs(SensingConfig cfg) {
        return 0;
    }

    /** Take a reading now (poll-based sensors). Called on a background thread, about every pollIntervalMs while the window is open. */
    default void tick(Context ctx, SensingConfig cfg, long now) {}

    /** For {@link #retrospective} sensors that keep cursors of their own: move them to `now`, so nothing before it is ever read. */
    default void skipTo(Context ctx, long now) {}

    /** Sensors read after the fact (usage, screen, calls): see {@link #collect}. */
    default boolean retrospective() {
        return false;
    }

    /**
     * For {@link #retrospective} sensors: write rows for what happened in [from, to) inside `intervals` (the stretches in which
     * the sensor was allowed to record, see WindowLog.intervals), then return true so the runtime moves its cursor to `to`.
     * Return false to try the same stretch again next round (e.g. the permission is missing). Called from the upload worker.
     */
    default boolean collect(Context ctx, SensingConfig cfg, long from, long to, List<long[]> intervals) {
        return true;
    }
}
