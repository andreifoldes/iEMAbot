package org.iemabot.app.sensing;

import android.os.Build;

import java.util.Locale;

/**
 * The phone that is sending, as two short labels the server stores with the data (sensor_batches and sensor_device_state, see
 * PhoneSensingState::label()): who made it and which model ("samsung SM-A528B"), and the Android version ("Android 14 (API 34)").
 * They are manufacturer and model names from android.os.Build, the same for every phone of that kind: no serial number, IMEI or
 * Android ID. The two-argument forms take plain strings so they can be tested without a device.
 */
final class DeviceInfo {
    private DeviceInfo() {}

    /** Manufacturer and model, e.g. "samsung SM-A528B" or "Google Pixel 7 Pro"; the manufacturer is not repeated when the model starts with it. */
    static String model(String manufacturer, String model) {
        String maker = clean(manufacturer);
        String name = clean(model);
        if (name.isEmpty()) return maker;
        if (maker.isEmpty() || name.toLowerCase(Locale.ROOT).startsWith(maker.toLowerCase(Locale.ROOT))) return name;
        return maker + " " + name;
    }

    /** "Android 14 (API 34)"; just the API level when the release name is missing, "" when both are. */
    static String os(String release, int sdk) {
        String name = clean(release);
        String api = sdk > 0 ? "(API " + sdk + ")" : "";
        if (name.isEmpty()) return api.isEmpty() ? "" : "Android " + api;
        return api.isEmpty() ? "Android " + name : "Android " + name + " " + api;
    }

    /** Trimmed, with runs of whitespace collapsed; "" for null. */
    static String clean(String text) {
        return text == null ? "" : text.trim().replaceAll("\\s+", " ");
    }

    /** This phone's manufacturer and model. */
    static String model() {
        return model(Build.MANUFACTURER, Build.MODEL);
    }

    /** This phone's Android version. */
    static String os() {
        return os(Build.VERSION.RELEASE, Build.VERSION.SDK_INT);
    }
}
