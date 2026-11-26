package main

import (
	"context"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"log"
	"math"
	"net/http"
	"os"
	"strconv"
	"strings"
	"time"

	"github.com/redis/go-redis/v9"
)

type CachedCredential struct {
	ServerID int64  `json:"server_id"`
	Secret   string `json:"secret"`
	Status   string `json:"status"`
}

var (
	rdb         *redis.Client
	redisPrefix string
)

func main() {
	redisAddr := envOr("HX_REDIS_ADDR", "127.0.0.1:6379")
	redisPass := os.Getenv("HX_REDIS_PASSWORD")
	redisPrefix = envOr("HX_REDIS_PREFIX", "hx:")
	listenAddr := envOr("HX_SSE_LISTEN", "127.0.0.1:8090")

	rdb = redis.NewClient(&redis.Options{
		Addr:     redisAddr,
		Password: redisPass,
	})

	mux := http.NewServeMux()
	mux.HandleFunc("/api/helzerx/v1/plugin/stream", handleStream)
	mux.HandleFunc("/healthz", func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(http.StatusOK)
		_, _ = w.Write([]byte("ok"))
	})

	log.Printf("HelzerX SSE Edge Gateway listening on %s", listenAddr)
	log.Fatal(http.ListenAndServe(listenAddr, mux))
}

func handleStream(w http.ResponseWriter, r *http.Request) {
	ctx := r.Context()
	cred, err := authenticate(ctx, r)
	if err != nil {
		http.Error(w, err.Error(), http.StatusUnauthorized)
		return
	}

	flusher, ok := w.(http.Flusher)
	if !ok {
		http.Error(w, "streaming unsupported", http.StatusInternalServerError)
		return
	}

	w.Header().Set("Content-Type", "text/event-stream")
	w.Header().Set("Cache-Control", "no-cache, no-transform")
	w.Header().Set("X-Accel-Buffering", "no")
	w.Header().Set("Connection", "keep-alive")
	if cred.Status == "grace" {
		w.Header().Set("X-HX-Key-Rotation-Required", "true")
	}

	_, _ = fmt.Fprintf(w, ": connected server=%d\n\n", cred.ServerID)
	flusher.Flush()

	// Replay non-expired pending deliveries from Redis ZSET
	zkey := fmt.Sprintf("%spending:%d", redisPrefix, cred.ServerID)
	nowScore := fmt.Sprintf("%d", time.Now().Unix())
	pendingIDs, err := rdb.ZRangeByScore(ctx, zkey, &redis.ZRangeBy{
		Min: nowScore,
		Max: "+inf",
	}).Result()
	if err == nil {
		for _, deliveryUUID := range pendingIDs {
			payload, err := rdb.Get(ctx, fmt.Sprintf("%spayload:%s", redisPrefix, deliveryUUID)).Result()
			if err == nil && payload != "" {
				_, _ = fmt.Fprintf(w, "id: %s\nevent: announcement\ndata: %s\n\n", deliveryUUID, payload)
			}
		}
		flusher.Flush()
	}

	pubsub := rdb.Subscribe(ctx, fmt.Sprintf("%spubsub:server:%d", redisPrefix, cred.ServerID))
	defer pubsub.Close()

	ch := pubsub.Channel()
	pingTicker := time.NewTicker(25 * time.Second)
	defer pingTicker.Stop()

	for {
		select {
		case <-ctx.Done():
			return
		case <-pingTicker.C:
			_, _ = fmt.Fprint(w, ": ping\n\n")
			flusher.Flush()
		case msg, open := <-ch:
			if !open {
				return
			}
			var meta struct {
				DeliveryUUID string `json:"delivery_uuid"`
			}
			_ = json.Unmarshal([]byte(msg.Payload), &meta)
			if meta.DeliveryUUID == "" {
				meta.DeliveryUUID = strconv.FormatInt(time.Now().UnixNano(), 10)
			}
			_, _ = fmt.Fprintf(w, "id: %s\nevent: announcement\ndata: %s\n\n", meta.DeliveryUUID, msg.Payload)
			flusher.Flush()
		}
	}
}

func authenticate(ctx context.Context, r *http.Request) (*CachedCredential, error) {
	keyID := r.Header.Get("X-HX-Key-Id")
	tsStr := r.Header.Get("X-HX-Timestamp")
	nonce := r.Header.Get("X-HX-Nonce")
	sig := strings.ToLower(r.Header.Get("X-HX-Signature"))

	if keyID == "" || tsStr == "" || nonce == "" || sig == "" {
		return nil, fmt.Errorf("missing auth headers")
	}
	ts, err := strconv.ParseInt(tsStr, 10, 64)
	if err != nil || math.Abs(float64(time.Now().Unix()-ts)) > 30 {
		return nil, fmt.Errorf("timestamp outside skew")
	}

	rawCred, err := rdb.Get(ctx, fmt.Sprintf("%sedge_cred:%s", redisPrefix, keyID)).Result()
	if err != nil {
		return nil, fmt.Errorf("credential not found")
	}
	var cred CachedCredential
	if err := json.Unmarshal([]byte(rawCred), &cred); err != nil || (cred.Status != "active" && cred.Status != "grace") {
		return nil, fmt.Errorf("credential inactive")
	}

	bodyHash := sha256Hex("")
	canonical := strings.Join([]string{"GET", r.URL.RequestURI(), tsStr, nonce, bodyHash}, "\n")
	mac := hmac.New(sha256.New, []byte(cred.Secret))
	mac.Write([]byte(canonical))
	expected := hex.EncodeToString(mac.Sum(nil))
	if !hmac.Equal([]byte(expected), []byte(sig)) {
		return nil, fmt.Errorf("invalid signature")
	}

	nonceKey := fmt.Sprintf("%snonce:%s:%s", redisPrefix, keyID, nonce)
	ok, err := rdb.SetNX(ctx, nonceKey, "1", 90*time.Second).Result()
	if err != nil || !ok {
		return nil, fmt.Errorf("replay detected")
	}

	return &cred, nil
}

func sha256Hex(s string) string {
	sum := sha256.Sum256([]byte(s))
	return hex.EncodeToString(sum[:])
}

func envOr(k, fallback string) string {
	if v := os.Getenv(k); v != "" {
		return v
	}
	return fallback
}
