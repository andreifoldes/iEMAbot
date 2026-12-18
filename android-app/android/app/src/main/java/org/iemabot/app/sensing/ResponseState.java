package org.iemabot.app.sensing;

import android.content.Context;
import android.content.SharedPreferences;

/**
 * Which questionnaire the participant has in front of them, as the web layer reports it (PhoneSensingPlugin.promptEvent): the
 * "response" recording window runs from opening it to submitting or closing it.
 */
final class ResponseState {
    private static final String PREFS = "esmira_sensing_response";

    private ResponseState() {}

    private static SharedPreferences prefs(Context ctx) {
        return ctx.getSharedPreferences(PREFS, Context.MODE_PRIVATE);
    }

    static void opened(Context ctx, long questionnaireId, long now) {
        prefs(ctx).edit().putLong("openSince", now).putLong("closedAt", 0).putBoolean("submitted", false).putLong("questionnaireId", questionnaireId).commit();
    }

    /** The questionnaire was submitted (true) or left without submitting (false). */
    static void closed(Context ctx, long now, boolean submitted) {
        SharedPreferences p = prefs(ctx);
        if (p.getLong("openSince", 0) > 0 && p.getLong("closedAt", 0) == 0) p.edit().putLong("closedAt", now).putBoolean("submitted", submitted).commit();
    }

    /** How the last questionnaire ended (only meaningful when closedAt() is set). */
    static boolean submitted(Context ctx) {
        return prefs(ctx).getBoolean("submitted", false);
    }

    static long openSince(Context ctx) {
        return prefs(ctx).getLong("openSince", 0);
    }

    static long closedAt(Context ctx) {
        return prefs(ctx).getLong("closedAt", 0);
    }

    static long questionnaireId(Context ctx) {
        return prefs(ctx).getLong("questionnaireId", 0);
    }

    static void clear(Context ctx) {
        prefs(ctx).edit().clear().commit();
    }
}
