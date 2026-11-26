package com.helzerx.broadcast.state;

import java.util.Collections;
import java.util.LinkedHashMap;
import java.util.Map;

public final class DeliveryDedupeCache {
    private final Map<String, Long> seen;

    public DeliveryDedupeCache(int maxCapacity) {
        this.seen = Collections.synchronizedMap(new LinkedHashMap<>(128, 0.75f, true) {
            @Override
            protected boolean removeEldestEntry(Map.Entry<String, Long> eldest) {
                return size() > maxCapacity;
            }
        });
    }

    public boolean markIfNew(String deliveryUuid) {
        if (deliveryUuid == null || deliveryUuid.isEmpty()) {
            return false;
        }
        synchronized (seen) {
            if (seen.containsKey(deliveryUuid)) {
                return false;
            }
            seen.put(deliveryUuid, System.currentTimeMillis());
            return true;
        }
    }
}
