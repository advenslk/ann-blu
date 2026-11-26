package com.helzerx.broadcast.auth;

import okhttp3.Request;

import javax.crypto.Mac;
import javax.crypto.spec.SecretKeySpec;
import java.nio.charset.StandardCharsets;
import java.security.MessageDigest;
import java.time.Instant;
import java.util.HexFormat;
import java.util.UUID;

public final class HmacRequestSigner {
    private final String keyId;
    private final byte[] secretBytes;

    public HmacRequestSigner(String keyId, String secret) {
        this.keyId = keyId;
        this.secretBytes = secret.getBytes(StandardCharsets.UTF_8);
    }

    public Request.Builder sign(Request.Builder builder, String method, String pathWithQuery, String rawBody) {
        try {
            String timestamp = String.valueOf(Instant.now().getEpochSecond());
            String nonce = UUID.randomUUID().toString().replace("-", "");
            String bodyHash = sha256Hex(rawBody == null ? "" : rawBody);

            String canonical = String.join("\n",
                    method.toUpperCase(),
                    pathWithQuery,
                    timestamp,
                    nonce,
                    bodyHash
            );

            Mac mac = Mac.getInstance("HmacSHA256");
            mac.init(new SecretKeySpec(secretBytes, "HmacSHA256"));
            String signature = HexFormat.of().formatHex(mac.doFinal(canonical.getBytes(StandardCharsets.UTF_8)));

            return builder
                    .header("X-HX-Key-Id", keyId)
                    .header("X-HX-Timestamp", timestamp)
                    .header("X-HX-Nonce", nonce)
                    .header("X-HX-Signature", signature);
        } catch (Exception e) {
            throw new IllegalStateException("Failed to sign HelzerX API request", e);
        }
    }

    private static String sha256Hex(String input) throws Exception {
        MessageDigest digest = MessageDigest.getInstance("SHA-256");
        byte[] hash = digest.digest(input.getBytes(StandardCharsets.UTF_8));
        return HexFormat.of().formatHex(hash);
    }
}
