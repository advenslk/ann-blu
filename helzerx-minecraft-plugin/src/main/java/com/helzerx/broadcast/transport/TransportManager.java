package com.helzerx.broadcast.transport;

import com.google.gson.Gson;
import com.google.gson.JsonArray;
import com.google.gson.JsonElement;
import com.google.gson.JsonObject;
import com.helzerx.broadcast.HelzerXBroadcastPlugin;
import com.helzerx.broadcast.auth.HmacRequestSigner;
import com.helzerx.broadcast.model.AnnouncementPayload;
import com.helzerx.broadcast.state.DeliveryDedupeCache;
import okhttp3.*;
import okhttp3.sse.EventSource;
import okhttp3.sse.EventSourceListener;
import okhttp3.sse.EventSources;
import org.bukkit.Bukkit;

import java.net.URI;
import java.util.ArrayList;
import java.util.List;
import java.util.concurrent.*;
import java.util.concurrent.atomic.AtomicBoolean;
import java.util.concurrent.atomic.AtomicInteger;

public final class TransportManager {
    private static final MediaType JSON = MediaType.get("application/json; charset=utf-8");

    private final HelzerXBroadcastPlugin plugin;
    private final String baseUrl;
    private final String basePath;
    private final HmacRequestSigner signer;
    private final DeliveryDedupeCache dedupeCache;
    private final Gson gson = new Gson();
    private final OkHttpClient httpClient;
    private final ScheduledExecutorService executor;
    private final ConcurrentLinkedQueue<JsonObject> ackQueue = new ConcurrentLinkedQueue<>();

    private final AtomicBoolean running = new AtomicBoolean(false);
    private final AtomicBoolean pollingFallback = new AtomicBoolean(false);
    private final AtomicInteger sseFailures = new AtomicInteger(0);
    private volatile EventSource activeSse;
    private volatile String lastEventId;

    public TransportManager(
            HelzerXBroadcastPlugin plugin,
            String baseUrl,
            String keyId,
            String secret
    ) {
        this.plugin = plugin;
        this.baseUrl = baseUrl.endsWith("/") ? baseUrl.substring(0, baseUrl.length() - 1) : baseUrl;
        this.basePath = URI.create(this.baseUrl).getPath();
        this.signer = new HmacRequestSigner(keyId, secret);
        this.dedupeCache = new DeliveryDedupeCache(1000);

        int connectTimeout = plugin.getConfig().getInt("api.connect-timeout-seconds", 10);
        int readTimeout = plugin.getConfig().getInt("api.read-timeout-seconds", 60);

        this.httpClient = new OkHttpClient.Builder()
                .connectTimeout(connectTimeout, TimeUnit.SECONDS)
                .readTimeout(readTimeout, TimeUnit.SECONDS)
                .retryOnConnectionFailure(true)
                .build();

        this.executor = Executors.newScheduledThreadPool(2, r -> {
            Thread t = new Thread(r, "HelzerX-Broadcast-IO");
            t.setDaemon(true);
            return t;
        });
    }

    public void start() {
        if (!running.compareAndSet(false, true)) {
            return;
        }

        executor.execute(this::registerAndConnect);

        int heartbeatSec = plugin.getConfig().getInt("transport.heartbeat-interval-seconds", 30);
        executor.scheduleAtFixedRate(this::sendHeartbeat, heartbeatSec, heartbeatSec, TimeUnit.SECONDS);

        int pollSec = plugin.getConfig().getInt("transport.poll-interval-seconds", 15);
        executor.scheduleAtFixedRate(() -> {
            if (pollingFallback.get()) {
                pollOnce();
            }
            flushAcks();
        }, pollSec, pollSec, TimeUnit.SECONDS);

        int probeSec = plugin.getConfig().getInt("transport.sse-probe-interval-seconds", 120);
        executor.scheduleAtFixedRate(() -> {
            if (pollingFallback.get() && running.get()) {
                plugin.getLogger().info("Probing HelzerX SSE stream recovery...");
                connectSse();
            }
        }, probeSec, probeSec, TimeUnit.SECONDS);
    }

    public void shutdown() {
        running.set(false);
        if (activeSse != null) {
            activeSse.cancel();
        }
        flushAcks();
        executor.shutdownNow();
        httpClient.dispatcher().executorService().shutdown();
        httpClient.connectionPool().evictAll();
    }

    public boolean isSseConnected() {
        return activeSse != null && !pollingFallback.get();
    }

    private void registerAndConnect() {
        try {
            JsonObject body = new JsonObject();
            body.addProperty("plugin_version", plugin.getDescription().getVersion());
            body.addProperty("game_software", Bukkit.getName() + " " + Bukkit.getMinecraftVersion());
            body.addProperty("online_players", Bukkit.getOnlinePlayers().size());

            String raw = gson.toJson(body);
            Request req = signer.sign(
                    new Request.Builder().url(baseUrl + "/register").post(RequestBody.create(raw, JSON)),
                    "POST",
                    basePath + "/register",
                    raw
            ).build();

            try (Response resp = httpClient.newCall(req).execute()) {
                if (resp.isSuccessful() && resp.body() != null) {
                    JsonObject json = gson.fromJson(resp.body().string(), JsonObject.class);
                    if (json.has("pending") && json.get("pending").isJsonArray()) {
                        for (JsonElement el : json.getAsJsonArray("pending")) {
                            handleIncoming(gson.fromJson(el, AnnouncementPayload.class));
                        }
                    }
                    if ("true".equalsIgnoreCase(resp.header("X-HX-Key-Rotation-Required"))) {
                        plugin.getLogger().warning("HelzerX Broadcast credential is in rotation grace period. Update key_id/secret soon.");
                    }
                } else {
                    plugin.getLogger().warning("Registration returned HTTP " + resp.code());
                }
            }
        } catch (Exception e) {
            plugin.getLogger().warning("HelzerX registration failed: " + e.getMessage());
        }

        if ("poll".equalsIgnoreCase(plugin.getConfig().getString("transport.mode", "auto"))) {
            pollingFallback.set(true);
        } else {
            connectSse();
        }
    }

    private synchronized void connectSse() {
        if (!running.get()) {
            return;
        }
        if (activeSse != null) {
            activeSse.cancel();
        }

        Request.Builder rb = new Request.Builder()
                .url(baseUrl + "/stream")
                .header("Accept", "text/event-stream");
        if (lastEventId != null) {
            rb.header("Last-Event-ID", lastEventId);
        }

        Request req = signer.sign(rb, "GET", basePath + "/stream", "").build();

        activeSse = EventSources.createFactory(httpClient).newEventSource(req, new EventSourceListener() {
            @Override
            public void onOpen(EventSource eventSource, Response response) {
                sseFailures.set(0);
                pollingFallback.set(false);
                plugin.getLogger().info("Connected to HelzerX Broadcast SSE stream.");
            }

            @Override
            public void onEvent(EventSource eventSource, String id, String type, String data) {
                if (id != null && !id.isEmpty()) {
                    lastEventId = id;
                }
                if ("announcement".equals(type) || type == null) {
                    try {
                        AnnouncementPayload payload = gson.fromJson(data, AnnouncementPayload.class);
                        handleIncoming(payload);
                    } catch (Exception e) {
                        plugin.getLogger().warning("Malformed announcement SSE payload: " + e.getMessage());
                    }
                }
            }

            @Override
            public void onFailure(EventSource eventSource, Throwable t, Response response) {
                if (!running.get()) {
                    return;
                }
                int fails = sseFailures.incrementAndGet();
                if (fails >= 3) {
                    pollingFallback.set(true);
                }
                long delaySec = Math.min(60, 1L << Math.min(fails, 6));
                long jitterMs = ThreadLocalRandom.current().nextLong(0, 1000);
                executor.schedule(() -> connectSse(), delaySec * 1000 + jitterMs, TimeUnit.MILLISECONDS);
            }
        });
    }

    private void pollOnce() {
        try {
            Request req = signer.sign(
                    new Request.Builder().url(baseUrl + "/poll").get(),
                    "GET",
                    basePath + "/poll",
                    ""
            ).build();

            try (Response resp = httpClient.newCall(req).execute()) {
                if (resp.isSuccessful() && resp.body() != null) {
                    JsonObject json = gson.fromJson(resp.body().string(), JsonObject.class);
                    if (json.has("deliveries") && json.get("deliveries").isJsonArray()) {
                        for (JsonElement el : json.getAsJsonArray("deliveries")) {
                            handleIncoming(gson.fromJson(el, AnnouncementPayload.class));
                        }
                    }
                }
            }
        } catch (Exception e) {
            plugin.getLogger().warning("HelzerX fallback poll error: " + e.getMessage());
        }
    }

    private void handleIncoming(AnnouncementPayload payload) {
        if (payload == null || payload.delivery_uuid == null) {
            return;
        }
        if (!dedupeCache.markIfNew(payload.delivery_uuid)) {
            queueAck(payload.delivery_uuid, Bukkit.getOnlinePlayers().size(), "acknowledged");
            return;
        }

        plugin.runOnMainThread(() -> {
            int count = plugin.getRenderer().renderOnMainThread(payload);
            if (count >= 0) {
                queueAck(payload.delivery_uuid, count, count > 0 ? "acknowledged" : "acknowledged_empty");
                executor.execute(this::flushAcks);
            }
        });
    }

    private void queueAck(String deliveryUuid, int onlinePlayers, String status) {
        JsonObject ack = new JsonObject();
        ack.addProperty("delivery_uuid", deliveryUuid);
        ack.addProperty("online_players", onlinePlayers);
        ack.addProperty("status", status);
        ackQueue.add(ack);
    }

    private void flushAcks() {
        if (ackQueue.isEmpty()) {
            return;
        }
        List<JsonObject> batch = new ArrayList<>();
        while (batch.size() < 50) {
            JsonObject item = ackQueue.poll();
            if (item == null) {
                break;
            }
            batch.add(item);
        }
        if (batch.isEmpty()) {
            return;
        }

        JsonObject body = new JsonObject();
        JsonArray arr = new JsonArray();
        batch.forEach(arr::add);
        body.add("acks", arr);

        String raw = gson.toJson(body);
        Request req = signer.sign(
                new Request.Builder().url(baseUrl + "/ack").post(RequestBody.create(raw, JSON)),
                "POST",
                basePath + "/ack",
                raw
        ).build();

        try (Response resp = httpClient.newCall(req).execute()) {
            if (!resp.isSuccessful()) {
                ackQueue.addAll(batch);
            }
        } catch (Exception e) {
            ackQueue.addAll(batch);
        }
    }

    private void sendHeartbeat() {
        if (!running.get()) {
            return;
        }
        try {
            JsonObject body = new JsonObject();
            body.addProperty("online_players", Bukkit.getOnlinePlayers().size());
            String raw = gson.toJson(body);

            Request req = signer.sign(
                    new Request.Builder().url(baseUrl + "/heartbeat").post(RequestBody.create(raw, JSON)),
                    "POST",
                    basePath + "/heartbeat",
                    raw
            ).build();

            try (Response ignored = httpClient.newCall(req).execute()) {
            }
        } catch (Exception ignored) {
        }
    }
}
