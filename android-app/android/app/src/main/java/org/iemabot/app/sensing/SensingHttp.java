package org.iemabot.app.sensing;

import org.json.JSONObject;

import java.io.ByteArrayOutputStream;
import java.io.InputStream;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.nio.charset.StandardCharsets;
import java.util.Scanner;
import java.util.zip.GZIPOutputStream;

/** The one way phone sensing talks to the server: a gzip-compressed JSON POST to one of the server's api files. */
final class SensingHttp {
    /** ESMira server protocol version this client speaks (Main::SERVER_VERSION). */
    static final int PROTOCOL_VERSION = 12;
    /** Version of the row formats (PhoneSensingStore::STREAMS) this build writes; sent with every batch. */
    static final int SPEC_VERSION = 1;

    private SensingHttp() {}

    /** The common start of every request body: study, participant and device. Ends with a comma-less field so callers append `,"x":...`. */
    static String bodyStart(SensingConfig cfg, String appVersion) {
        return "{\"studyId\":" + cfg.studyId
                + ",\"userId\":" + JSONObject.quote(cfg.userId)
                + ",\"accessKey\":" + JSONObject.quote(cfg.accessKey == null ? "" : cfg.accessKey)
                + (cfg.deviceToken == null || cfg.deviceToken.isEmpty() ? "" : ",\"deviceToken\":" + JSONObject.quote(cfg.deviceToken))
                + ",\"serverVersion\":" + PROTOCOL_VERSION
                + ",\"appVersion\":" + JSONObject.quote(appVersion == null ? "" : appVersion)
                + ",\"deviceModel\":" + JSONObject.quote(DeviceInfo.model())
                + ",\"osVersion\":" + JSONObject.quote(DeviceInfo.os());
    }

    /**
     * POST `body` to `<server>/api/<file>`. Returns the whole answer, or null when the server did not accept the request
     * (offline, error status, `success` false): the caller keeps what it sent and tries again later.
     */
    static JSONObject post(SensingConfig cfg, String file, String body) throws Exception {
        ByteArrayOutputStream gz = new ByteArrayOutputStream();
        try (GZIPOutputStream out = new GZIPOutputStream(gz)) {
            out.write(body.getBytes(StandardCharsets.UTF_8));
        }
        HttpURLConnection c = (HttpURLConnection) new URL(cfg.server + "api/" + file).openConnection();
        try {
            c.setConnectTimeout(15000);
            c.setReadTimeout(30000);
            c.setRequestMethod("POST");
            c.setRequestProperty("Content-Type", "application/json");
            c.setRequestProperty("Content-Encoding", "gzip");
            c.setDoOutput(true);
            c.setFixedLengthStreamingMode(gz.size());
            try (OutputStream os = c.getOutputStream()) {
                gz.writeTo(os);
            }
            if (c.getResponseCode() != 200) return null;
            JSONObject res;
            try (InputStream is = c.getInputStream(); Scanner s = new Scanner(is, "UTF-8").useDelimiter("\\A")) {
                res = new JSONObject(s.hasNext() ? s.next() : "{}");
            }
            return res.optBoolean("success", false) ? res : null;
        } finally {
            c.disconnect();
        }
    }
}
