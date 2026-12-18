package org.iemabot.app.sensing;

import java.nio.charset.StandardCharsets;
import java.security.GeneralSecurityException;

import javax.crypto.Mac;
import javax.crypto.spec.SecretKeySpec;

/**
 * Identifiers that must not leave the phone in the clear (Wi-Fi access points, phone numbers) go out as a keyed hash: an
 * HMAC-SHA-256 with a random key that never leaves this device (so the same number or access point has the same hash on
 * this phone, and different participants' hashes cannot be matched), cut to 8 bytes (16 hex characters).
 */
final class Hashing {
    private Hashing() {}

    static String hash(byte[] key, String value) {
        try {
            Mac mac = Mac.getInstance("HmacSHA256");
            mac.init(new SecretKeySpec(key, "HmacSHA256"));
            byte[] d = mac.doFinal(value.getBytes(StandardCharsets.UTF_8));
            StringBuilder sb = new StringBuilder(16);
            for (int i = 0; i < 8; i++) sb.append(String.format("%02x", d[i] & 0xff));
            return sb.toString();
        } catch (GeneralSecurityException e) {
            throw new IllegalStateException(e); // HmacSHA256 exists on every Java and Android
        }
    }

    /** A phone number as the same number in any notation: digits only, a leading + kept ("+44 7700 900-123" = "+447700900123"). */
    static String normalizeNumber(String number) {
        if (number == null) return "";
        String trimmed = number.trim();
        StringBuilder sb = new StringBuilder();
        for (int i = 0; i < trimmed.length(); i++) {
            char c = trimmed.charAt(i);
            if (Character.isDigit(c) || (c == '+' && sb.length() == 0)) sb.append(c);
        }
        return sb.toString();
    }

    /** An access point's BSSID in one spelling: lower case, no separators. */
    static String normalizeBssid(String bssid) {
        return bssid == null ? "" : bssid.toLowerCase(java.util.Locale.ROOT).replaceAll("[^0-9a-f]", "");
    }
}
