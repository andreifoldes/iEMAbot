package org.iemabot.app.sensing;

import static org.junit.Assert.assertEquals;
import static org.junit.Assert.assertFalse;
import static org.junit.Assert.assertNotEquals;
import static org.junit.Assert.assertTrue;

import java.nio.charset.StandardCharsets;

import org.junit.Test;

public class PrivacyHelpersTest {
    private static final byte[] KEY_A = "key-a-key-a-key-a-key-a-key-a-00".getBytes(StandardCharsets.UTF_8);
    private static final byte[] KEY_B = "key-b-key-b-key-b-key-b-key-b-00".getBytes(StandardCharsets.UTF_8);

    @Test
    public void aHashIsStableOnOneDeviceAndSixteenHexCharacters() {
        String h = Hashing.hash(KEY_A, "+447700900123");
        assertEquals(16, h.length());
        assertTrue(h.matches("[0-9a-f]{16}"));
        assertEquals(h, Hashing.hash(KEY_A, "+447700900123"));
        assertNotEquals(h, Hashing.hash(KEY_A, "+447700900124"));
    }

    @Test
    public void anotherDeviceKeyGivesAnotherHashSoParticipantsCannotBeMatched() {
        assertNotEquals(Hashing.hash(KEY_A, "aabbccddeeff"), Hashing.hash(KEY_B, "aabbccddeeff"));
    }

    @Test
    public void knownAnswerForHmacSha256() {
        // HMAC-SHA256(key = "key", "The quick brown fox jumps over the lazy dog") = f7bc83f4 30538424 ...
        assertEquals("f7bc83f430538424", Hashing.hash("key".getBytes(StandardCharsets.UTF_8), "The quick brown fox jumps over the lazy dog"));
    }

    @Test
    public void numbersInAnyNotationHashTheSame() {
        assertEquals("+447700900123", Hashing.normalizeNumber("+44 7700 900-123"));
        assertEquals("+447700900123", Hashing.normalizeNumber(" +44(7700)900123 "));
        assertEquals("07700900123", Hashing.normalizeNumber("07700 900 123"));
        assertEquals("", Hashing.normalizeNumber(null));
        assertEquals("447700", Hashing.normalizeNumber("44+7700")); // a plus inside a number is not a prefix
    }

    @Test
    public void bssidsInAnySpellingHashTheSame() {
        assertEquals("aabbccddeeff", Hashing.normalizeBssid("AA:BB:CC:DD:EE:FF"));
        assertEquals("aabbccddeeff", Hashing.normalizeBssid("aa-bb-cc-dd-ee-ff"));
        assertEquals("", Hashing.normalizeBssid(null));
    }

    @Test
    public void coarsePositionsAreAboutOneHundredMetres() {
        assertEquals(51.243, Coarsen.degrees(51.24337), 1e-9);
        assertEquals(-0.590, Coarsen.degrees(-0.58971), 1e-9);
        assertEquals(100, Coarsen.accuracy(5), 0);
        assertEquals(250, Coarsen.accuracy(250), 0);
    }

    @Test
    public void stepDeltaNeedsAnEarlierReadingFromTheSameBoot() {
        assertEquals(42, StepMath.delta(1000, 1042));
        assertEquals(0, StepMath.delta(1000, 1000));
        assertEquals(-1, StepMath.delta(-1, 1042));
        assertEquals(-1, StepMath.delta(5000, 30)); // the phone restarted
    }

    @Test
    public void optionalSensorsStayOffUntilTheParticipantSwitchesThemOn() {
        assertTrue(ConsentPolicy.on(Units.CONSENT_REQUIRED, null));
        assertTrue(ConsentPolicy.on(Units.CONSENT_REQUIRED, "off")); // a stale choice does not turn a required sensor off
        assertFalse(ConsentPolicy.on(Units.CONSENT_OPTIONAL, null));
        assertFalse(ConsentPolicy.on(Units.CONSENT_OPTIONAL, "off"));
        assertTrue(ConsentPolicy.on(Units.CONSENT_OPTIONAL, "on"));
    }
}
