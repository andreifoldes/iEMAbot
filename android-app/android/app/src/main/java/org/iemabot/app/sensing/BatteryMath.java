package org.iemabot.app.sensing;

/** Battery arithmetic with no Android classes (so it is tested on the JVM); the flag values are those of android.os.BatteryManager. */
final class BatteryMath {
    static final int STATUS_CHARGING = 2;
    static final int STATUS_FULL = 5;
    static final int PLUGGED_AC = 1;
    static final int PLUGGED_USB = 2;
    static final int PLUGGED_WIRELESS = 4;
    static final int PLUGGED_DOCK = 8;

    private BatteryMath() {}

    /** Charge in percent, rounded and kept within 0..100; -1 when the phone reports no usable level or scale. */
    static int levelPercent(int level, int scale) {
        if (level < 0 || scale <= 0) return -1;
        long p = Math.round(level * 100.0 / scale);
        return (int) Math.max(0, Math.min(100, p));
    }

    /** 1 while charging or full on a charger, else 0. */
    static int charging(int status) {
        return status == STATUS_CHARGING || status == STATUS_FULL ? 1 : 0;
    }

    /** The power source from the BATTERY_PLUGGED_* flags: "ac", "usb", "wireless", "dock", or "" when on battery. */
    static String pluggedName(int flags) {
        if ((flags & PLUGGED_AC) != 0) return "ac";
        if ((flags & PLUGGED_USB) != 0) return "usb";
        if ((flags & PLUGGED_WIRELESS) != 0) return "wireless";
        if ((flags & PLUGGED_DOCK) != 0) return "dock";
        return "";
    }
}
