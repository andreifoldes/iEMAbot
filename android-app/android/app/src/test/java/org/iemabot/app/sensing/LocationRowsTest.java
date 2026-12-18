package org.iemabot.app.sensing;

import static org.junit.Assert.assertArrayEquals;
import static org.junit.Assert.assertEquals;

import org.junit.Test;

public class LocationRowsTest {
    private static final double NA = Double.NaN;

    @Test
    public void aPreciseFixKeepsEverythingTheDeviceGave() {
        String[] v = LocationRows.values(false, 51.2430123456, -0.5890987654, 12.34, 70.0, 1.5, 270.0, "fused");
        assertArrayEquals(new String[] {"51.243012", "-0.589099", "12.3", "70", "1.5", "270", "fused"}, v);
    }

    @Test
    public void missingNumbersAreEmptyStrings() {
        String[] v = LocationRows.values(false, 51.0, 0.0, NA, NA, NA, NA, "network");
        assertArrayEquals(new String[] {"51", "0", "", "", "", "", "network"}, v);
    }

    @Test
    public void coarseFixIsRoundedAndLosesMovement() {
        String[] v = LocationRows.values(true, 51.2434567, -0.5896543, 8.0, 70.0, 1.5, 270.0, "gps");
        assertArrayEquals(new String[] {"51.243", "-0.59", "100", "", "", "", "gps"}, v);
    }

    @Test
    public void coarseAccuracyIsNeverBetterThan100mButWorseStaysWorse() {
        assertEquals("100", LocationRows.values(true, 1, 1, 5, NA, NA, NA, "gps")[2]);
        assertEquals("100", LocationRows.values(true, 1, 1, NA, NA, NA, NA, "gps")[2]);
        assertEquals("850", LocationRows.values(true, 1, 1, 850.4, NA, NA, NA, "network")[2]);
    }

    @Test
    public void coarseCoordinatesAreMultiplesOfTheStep() {
        String[] v = LocationRows.values(true, 12.34549, 99.9996, 50, NA, NA, NA, "fused");
        assertEquals("12.345", v[0]);
        assertEquals("100", v[1]);
    }

    @Test
    public void providerNamesAreFusedGpsNetworkOrPassive() {
        assertEquals("fused", LocationRows.providerName("fused"));
        assertEquals("gps", LocationRows.providerName("GPS"));
        assertEquals("network", LocationRows.providerName("network"));
        assertEquals("passive", LocationRows.providerName("passive"));
        assertEquals("", LocationRows.providerName("mock"));
        assertEquals("", LocationRows.providerName(null));
    }

    @Test
    public void numbersNeverUseACommaOrNegativeZero() {
        assertEquals("0", LocationRows.number(-0.0001, 3));
        assertEquals("", LocationRows.number(Double.POSITIVE_INFINITY, 1));
        assertEquals("1.5", LocationRows.number(1.5, 2));
    }
}
