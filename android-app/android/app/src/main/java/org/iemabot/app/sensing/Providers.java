package org.iemabot.app.sensing;

import java.util.HashMap;
import java.util.Map;

/** The provider of each unit. Add a sensor here and in Units; nothing else has to know about it. */
final class Providers {
    private static final Map<String, SensorProvider> BY_UNIT = new HashMap<>();

    static {
        for (SensorProvider p : new SensorProvider[] {
                new LightProvider(), new ActivityProvider(), new AccelerometerProvider(), new UsageProvider(), new BatteryProvider(),
                new ScreenProvider(), new StepsProvider(), new LocationProvider(), new WifiProvider(), new CallsProvider(),
        }) BY_UNIT.put(p.unit(), p);
    }

    private Providers() {}

    static SensorProvider get(String unit) {
        return BY_UNIT.get(unit);
    }
}
