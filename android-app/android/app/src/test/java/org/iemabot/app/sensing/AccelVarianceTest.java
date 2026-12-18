package org.iemabot.app.sensing;

import static org.junit.Assert.assertEquals;
import static org.junit.Assert.assertNull;
import static org.junit.Assert.assertTrue;

import org.junit.Test;

public class AccelVarianceTest {
    /** n samples of 9.81 + amplitude * (+1, -1, +1, ...), i.e. variance amplitude^2. */
    private static double[] square(int n, double amplitude) {
        double[] v = new double[n];
        for (int i = 0; i < n; i++) v[i] = 9.81 + (i % 2 == 0 ? amplitude : -amplitude);
        return v;
    }

    @Test
    public void magnitudeIgnoresOrientation() {
        assertEquals(9.81, AccelVariance.magnitude(0, 0, 9.81), 1e-9);
        assertEquals(9.81, AccelVariance.magnitude(9.81, 0, 0), 1e-9);
        assertEquals(5, AccelVariance.magnitude(3, 4, 0), 1e-9);
    }

    @Test
    public void varianceOfKnownValues() {
        assertEquals(0, AccelVariance.variance(new double[] {2, 2, 2}), 1e-12);
        assertEquals(1, AccelVariance.variance(new double[] {1, 3}), 1e-12);
        assertTrue(Double.isNaN(AccelVariance.variance(new double[0])));
        assertTrue(Double.isNaN(AccelVariance.variance(new double[] {1, Double.NaN})));
    }

    @Test
    public void bands() {
        assertEquals("still", AccelVariance.classify(square(100, 0)));
        assertEquals("still", AccelVariance.classify(square(100, 0.5))); // var 0.25
        assertEquals("walking", AccelVariance.classify(square(100, 1.0))); // var 1
        assertEquals("walking", AccelVariance.classify(square(100, 3.0))); // var 9
        assertEquals("running", AccelVariance.classify(square(100, 4.0))); // var 16
    }

    @Test
    public void boundariesAreInclusiveAtTheUpperBand() {
        assertEquals("walking", AccelVariance.classify(square(100, Math.sqrt(AccelVariance.STILL_MAX_VAR))));
        assertEquals("running", AccelVariance.classify(square(100, Math.sqrt(AccelVariance.RUN_MIN_VAR) + 1e-6)));
    }

    @Test
    public void tooFewOrBadSamplesGiveNothing() {
        assertNull(AccelVariance.classify(null));
        assertNull(AccelVariance.classify(square(AccelVariance.MIN_SAMPLES - 1, 3)));
        double[] bad = square(50, 3);
        bad[10] = Double.NaN;
        assertNull(AccelVariance.classify(bad));
    }
}
