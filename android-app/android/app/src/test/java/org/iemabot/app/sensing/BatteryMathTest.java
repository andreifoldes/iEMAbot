package org.iemabot.app.sensing;

import static org.junit.Assert.assertEquals;

import org.junit.Test;

public class BatteryMathTest {
    @Test
    public void levelIsRoundedPercent() {
        assertEquals(50, BatteryMath.levelPercent(50, 100));
        assertEquals(33, BatteryMath.levelPercent(1, 3));
        assertEquals(67, BatteryMath.levelPercent(2, 3));
        assertEquals(100, BatteryMath.levelPercent(255, 255));
        assertEquals(0, BatteryMath.levelPercent(0, 100));
    }

    @Test
    public void levelStaysWithinRangeOrIsRejected() {
        assertEquals(100, BatteryMath.levelPercent(120, 100));
        assertEquals(-1, BatteryMath.levelPercent(-1, 100));
        assertEquals(-1, BatteryMath.levelPercent(50, 0));
        assertEquals(-1, BatteryMath.levelPercent(50, -1));
    }

    @Test
    public void chargingIsChargingOrFull() {
        assertEquals(1, BatteryMath.charging(2));
        assertEquals(1, BatteryMath.charging(5));
        assertEquals(0, BatteryMath.charging(3)); // discharging
        assertEquals(0, BatteryMath.charging(4)); // not charging
        assertEquals(0, BatteryMath.charging(-1));
    }

    @Test
    public void pluggedNames() {
        assertEquals("", BatteryMath.pluggedName(0));
        assertEquals("ac", BatteryMath.pluggedName(1));
        assertEquals("usb", BatteryMath.pluggedName(2));
        assertEquals("wireless", BatteryMath.pluggedName(4));
        assertEquals("dock", BatteryMath.pluggedName(8));
        assertEquals("ac", BatteryMath.pluggedName(1 | 2));
        assertEquals("usb", BatteryMath.pluggedName(2 | 4));
    }
}
