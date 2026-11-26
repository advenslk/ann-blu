package main

import (
	"crypto/hmac"
	"crypto/sha256"
	"crypto/tls"
	"crypto/x509"
	"encoding/hex"
	"encoding/json"
	"io"
	"log"
	"math"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"
	"sync"
	"time"
)

type RebootRequest struct {
	ExecutionID string `json:"execution_id"`
	NodeUUID    string `json:"node_uuid"`
	Reason      string `json:"reason"`
	Timestamp   int64  `json:"timestamp"`
}

var (
	execMu       sync.Mutex
	localNodeID  string
	sharedSecret string
	stateDir     string
)

func main() {
	listenAddr := envOr("HX_AGENT_LISTEN", "0.0.0.0:8449")
	nodeIDPath := envOr("HX_NODE_ID_FILE", "/etc/helzerx/node.id")
	stateDir = envOr("HX_STATE_DIR", "/var/lib/helzerx/executed_reboots")
	sharedSecret = os.Getenv("HX_NODE_AGENT_SECRET")
	if sharedSecret == "" {
		log.Fatal("HX_NODE_AGENT_SECRET is required")
	}

	rawNodeID, err := os.ReadFile(nodeIDPath)
	if err != nil {
		log.Fatalf("failed reading node ID file %s: %v", nodeIDPath, err)
	}
	localNodeID = strings.TrimSpace(string(rawNodeID))
	if err := os.MkdirAll(stateDir, 0700); err != nil {
		log.Fatalf("failed creating state directory: %v", err)
	}

	mux := http.NewServeMux()
	mux.HandleFunc("/v1/health", func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(http.StatusOK)
		_, _ = w.Write([]byte(`{"status":"ok"}`))
	})
	mux.HandleFunc("/v1/reboot", handleReboot)

	srv := &http.Server{
		Addr:              listenAddr,
		Handler:           mux,
		ReadHeaderTimeout: 5 * time.Second,
	}

	certFile := os.Getenv("HX_TLS_CERT")
	keyFile := os.Getenv("HX_TLS_KEY")
	caFile := os.Getenv("HX_TLS_CLIENT_CA")

	if certFile != "" && keyFile != "" {
		tlsCfg := &tls.Config{MinVersion: tls.VersionTLS12}
		if caFile != "" {
			caPem, err := os.ReadFile(caFile)
			if err != nil {
				log.Fatalf("failed reading client CA: %v", err)
			}
			pool := x509.NewCertPool()
			pool.AppendCertsFromPEM(caPem)
			tlsCfg.ClientCAs = pool
			tlsCfg.ClientAuth = tls.RequireAndVerifyClientCert
		}
		srv.TLSConfig = tlsCfg
		log.Printf("HelzerX Node Agent listening with TLS on %s (node=%s)", listenAddr, localNodeID)
		log.Fatal(srv.ListenAndServeTLS(certFile, keyFile))
	}

	log.Printf("HelzerX Node Agent listening on %s (node=%s)", listenAddr, localNodeID)
	log.Fatal(srv.ListenAndServe())
}

func handleReboot(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		http.Error(w, "method not allowed", http.StatusMethodNotAllowed)
		return
	}

	tsHeader := r.Header.Get("X-HX-Agent-Timestamp")
	sigHeader := strings.ToLower(r.Header.Get("X-HX-Agent-Signature"))
	ts, err := strconv.ParseInt(tsHeader, 10, 64)
	if err != nil || math.Abs(float64(time.Now().Unix()-ts)) > 15 {
		http.Error(w, "timestamp expired or invalid", http.StatusUnauthorized)
		return
	}

	body, err := io.ReadAll(io.LimitReader(r.Body, 8192))
	if err != nil {
		http.Error(w, "invalid body", http.StatusBadRequest)
		return
	}

	mac := hmac.New(sha256.New, []byte(sharedSecret))
	mac.Write([]byte(tsHeader + "\n"))
	mac.Write(body)
	expected := hex.EncodeToString(mac.Sum(nil))
	if !hmac.Equal([]byte(expected), []byte(sigHeader)) {
		http.Error(w, "invalid HMAC signature", http.StatusUnauthorized)
		return
	}

	var req RebootRequest
	if err := json.Unmarshal(body, &req); err != nil {
		http.Error(w, "malformed JSON", http.StatusBadRequest)
		return
	}

	if req.NodeUUID != localNodeID {
		http.Error(w, "node UUID mismatch", http.StatusForbidden)
		return
	}
	if req.ExecutionID == "" || strings.ContainsAny(req.ExecutionID, "/\\..") {
		http.Error(w, "invalid execution_id", http.StatusBadRequest)
		return
	}

	execMu.Lock()
	defer execMu.Unlock()

	markerPath := filepath.Join(stateDir, req.ExecutionID+".done")
	if _, err := os.Stat(markerPath); err == nil {
		http.Error(w, "duplicate execution_id rejected", http.StatusConflict)
		return
	}
	if err := os.WriteFile(markerPath, []byte(time.Now().UTC().Format(time.RFC3339)), 0600); err != nil {
		http.Error(w, "failed recording idempotency marker", http.StatusInternalServerError)
		return
	}

	log.Printf("Verified reboot authorized: execution=%s reason=%q", req.ExecutionID, req.Reason)
	w.WriteHeader(http.StatusAccepted)
	_, _ = w.Write([]byte(`{"status":"reboot_scheduled"}`))

	go func() {
		time.Sleep(2 * time.Second)
		cmd := exec.Command("/bin/systemctl", "reboot")
		if out, err := cmd.CombinedOutput(); err != nil {
			log.Printf("systemctl reboot failed: %v (%s)", err, string(out))
		}
	}()
}

func envOr(k, fallback string) string {
	if v := os.Getenv(k); v != "" {
		return v
	}
	return fallback
}
