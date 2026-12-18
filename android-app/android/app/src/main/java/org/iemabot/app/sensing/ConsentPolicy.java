package org.iemabot.app.sensing;

/** Whether a sensor may record: required ones always, optional ones only while the participant has them switched on. */
final class ConsentPolicy {
    private ConsentPolicy() {}

    /** @param participantState "on", "off" or null (the participant has not decided: an optional sensor stays off) */
    static boolean on(String consentMode, String participantState) {
        if (Units.CONSENT_OPTIONAL.equals(consentMode)) return "on".equals(participantState);
        return true;
    }
}
