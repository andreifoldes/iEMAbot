package org.iemabot.app.sensing;

import static org.junit.Assert.assertEquals;

import org.junit.Test;

public class DeviceInfoTest {
    @Test
    public void modelJoinsManufacturerAndModel() {
        assertEquals("samsung SM-A528B", DeviceInfo.model("samsung", "SM-A528B"));
        assertEquals("Google Pixel 7 Pro", DeviceInfo.model("Google", "Pixel 7 Pro"));
        assertEquals("OnePlus CPH2449", DeviceInfo.model("OnePlus", "CPH2449"));
    }

    @Test
    public void modelDoesNotRepeatTheManufacturer() {
        assertEquals("HUAWEI P30", DeviceInfo.model("HUAWEI", "HUAWEI P30"));
        assertEquals("samsung-SM-A528B", DeviceInfo.model("samsung", "samsung-SM-A528B"));
        assertEquals("xiaomi 2201123G", DeviceInfo.model("Xiaomi", "xiaomi 2201123G")); // the comparison ignores case, the model is kept as reported
    }

    @Test
    public void modelCopesWithMissingParts() {
        assertEquals("samsung", DeviceInfo.model("samsung", ""));
        assertEquals("samsung", DeviceInfo.model("samsung", null));
        assertEquals("SM-A528B", DeviceInfo.model(null, "SM-A528B"));
        assertEquals("SM-A528B", DeviceInfo.model("", "SM-A528B"));
        assertEquals("", DeviceInfo.model(null, null));
    }

    @Test
    public void modelTidiesWhitespace() {
        assertEquals("Xiaomi Redmi Note 11", DeviceInfo.model("  Xiaomi ", "Redmi \t Note\n11"));
        assertEquals("Google Pixel 7", DeviceInfo.model(" Google ", "  Pixel   7 "));
    }

    @Test
    public void osNamesReleaseAndApiLevel() {
        assertEquals("Android 14 (API 34)", DeviceInfo.os("14", 34));
        assertEquals("Android 15 (API 35)", DeviceInfo.os(" 15 ", 35));
    }

    @Test
    public void osCopesWithMissingParts() {
        assertEquals("Android (API 34)", DeviceInfo.os("", 34));
        assertEquals("Android (API 34)", DeviceInfo.os(null, 34));
        assertEquals("Android 14", DeviceInfo.os("14", 0));
        assertEquals("", DeviceInfo.os(null, 0));
    }
}
