package org.iemabot.app.sensing;

/**
 * The sensors ("units") a study can collect, with the same ids and order as backend/PhoneSensingPolicy.php::UNITS and
 * web-pwa/src/lib/sensingCapabilities.ts. A unit is the unit of consent and of recording windows; it may feed several upload
 * streams (see PhoneSensingStore.php). No Android classes in here: it is tested on the JVM.
 */
final class Units {
    static final String LIGHT = "light";
    static final String ACTIVITY = "activity";
    static final String ACCELEROMETER = "accelerometer";
    static final String USAGE = "usage";
    static final String BATTERY = "battery";
    static final String SCREEN = "screen";
    static final String STEPS = "steps";
    static final String LOCATION = "location";
    static final String WIFI = "wifi";
    static final String CALLS = "calls";

    static final String[] ALL = {LIGHT, ACTIVITY, ACCELEROMETER, USAGE, BATTERY, SCREEN, STEPS, LOCATION, WIFI, CALLS};

    static final String CONSENT_REQUIRED = "required";
    static final String CONSENT_OPTIONAL = "optional";

    private Units() {}

    /** The units whose data arrives in an upload stream (PhoneSensingPolicy::UNITS on the server). */
    static String[] unitsOfStream(String stream) {
        switch (stream) {
            case "prompts": return new String[] {LIGHT, ACTIVITY, ACCELEROMETER};
            case "light": return new String[] {LIGHT};
            case "activity": return new String[] {ACTIVITY};
            case "accelerometer": return new String[] {ACCELEROMETER};
            case "usage_daily":
            case "screen_daily":
            case "usage_events": return new String[] {USAGE};
            case "battery": return new String[] {BATTERY};
            case "screen": return new String[] {SCREEN};
            case "steps": return new String[] {STEPS};
            case "location": return new String[] {LOCATION};
            case "wifi": return new String[] {WIFI};
            case "calls": return new String[] {CALLS};
            default: return new String[0];
        }
    }

    static boolean isUnit(String unit) {
        for (String u : ALL) if (u.equals(unit)) return true;
        return false;
    }

    /** The window a study gets when it sets none: what the app did before windows were configurable. */
    static String defaultWindow(String unit) {
        switch (unit) {
            case LIGHT: return WindowMath.RESPONSE;
            case ACCELEROMETER: return WindowMath.AVAILABILITY;
            default: return WindowMath.CONTINUOUS;
        }
    }
}
