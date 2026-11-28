package transport

import (
	"context"
	"encoding/base64"
	"encoding/json"
	"errors"
	"fmt"
	"net"
	"net/http"
	"os"
	"strconv"
	"time"

	"scourjet/sjd/internal/ledger"
)

// Version is the protocol's version, answered by /v1/health.
const Version = "sjtransport/1"

// Handler is the service's local API (protocol.go).
func (s *Service) Handler() http.Handler {
	mux := http.NewServeMux()
	mux.HandleFunc("POST /v1/call", s.handleCall)
	mux.HandleFunc("POST /v1/passes/{id}/cancel", s.handleCancel)
	mux.HandleFunc("POST /v1/ledger/settle", s.handleLedger("settle"))
	mux.HandleFunc("POST /v1/ledger/release", s.handleLedger("release"))
	mux.HandleFunc("POST /v1/ledger/claim", s.handleLedger("claim"))
	mux.HandleFunc("GET /v1/ledger/open", s.handleOpen)
	mux.HandleFunc("GET /v1/ledger/summary", s.handleSummary)
	mux.HandleFunc("GET /v1/health", s.handleHealth)
	mux.HandleFunc("GET /v1/metrics", s.handleMetrics)
	return mux
}

func writeJSON(w http.ResponseWriter, status int, v any) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	json.NewEncoder(w).Encode(v) //nolint:errcheck // the caller is gone, nothing to tell
}

func writeErr(w http.ResponseWriter, err error) {
	var ae *apiError
	if errors.As(err, &ae) {
		writeJSON(w, ae.Status, ae)
		return
	}
	if rf, ok := ledger.IsRefusal(err); ok {
		writeJSON(w, http.StatusConflict, &apiError{Code: rf.Code, Msg: rf.Msg})
		return
	}
	writeJSON(w, http.StatusServiceUnavailable, &apiError{Code: "ledger_unavailable", Msg: "the ledger did not answer"})
}

func (s *Service) handleCall(w http.ResponseWriter, r *http.Request) {
	var req CallRequest
	dec := json.NewDecoder(http.MaxBytesReader(w, r.Body, maxBodyBytes+maxURLBytes+(1<<20)))
	if err := dec.Decode(&req); err != nil {
		writeJSON(w, http.StatusBadRequest, &apiError{Code: "bad_request", Msg: "the call is not JSON the transport reads"})
		return
	}
	res, body, err := s.Call(r.Context(), &req)
	if err != nil {
		writeErr(w, err)
		return
	}
	meta, _ := json.Marshal(res)
	w.Header().Set(ResultHeader, base64.StdEncoding.EncodeToString(meta))
	w.Header().Set("Content-Type", "application/octet-stream")
	w.Header().Set("Content-Length", strconv.Itoa(len(body)))
	w.WriteHeader(http.StatusOK)
	w.Write(body) //nolint:errcheck // a caller gone resubmits by op id
}

func (s *Service) handleCancel(w http.ResponseWriter, r *http.Request) {
	var in struct {
		Reason string `json:"reason"`
	}
	json.NewDecoder(http.MaxBytesReader(w, r.Body, 1<<16)).Decode(&in) //nolint:errcheck // a reason is optional
	pass := r.PathValue("id")
	if pass == "" || len(pass) > maxIDBytes {
		writeJSON(w, http.StatusBadRequest, &apiError{Code: "bad_request", Msg: "a pass id"})
		return
	}
	n, err := s.Cancel(r.Context(), pass, in.Reason)
	if err != nil {
		writeErr(w, err)
		return
	}
	writeJSON(w, http.StatusOK, map[string]any{"pass_id": pass, "cancelled": true, "queued_dropped": n})
}

func (s *Service) handleLedger(what string) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var in struct {
			ID      string `json:"reservation_id"`
			Charged int    `json:"charged"`
			By      string `json:"by"`
		}
		if err := json.NewDecoder(http.MaxBytesReader(w, r.Body, 1<<16)).Decode(&in); err != nil || in.ID == "" || len(in.ID) > maxIDBytes || in.Charged < 0 {
			writeJSON(w, http.StatusBadRequest, &apiError{Code: "bad_request", Msg: "a reservation_id (and charged, at least 0)"})
			return
		}
		by := "pass"
		if in.By == "reconciler" {
			by = "reconciler"
		}
		var c ledger.Closed
		var err error
		switch what {
		case "settle":
			c, err = s.store.Settle(r.Context(), in.ID, in.Charged, by)
		case "release":
			c, err = s.store.Release(r.Context(), in.ID, by)
		case "claim":
			c, err = s.store.Claim(r.Context(), in.ID)
		}
		if err != nil {
			writeErr(w, err)
			return
		}
		writeJSON(w, http.StatusOK, map[string]any{"reservation_id": in.ID, "state": c.State, "charged": c.Charged, "was": c.Was})
	}
}

func (s *Service) handleOpen(w http.ResponseWriter, r *http.Request) {
	older, _ := strconv.ParseFloat(r.URL.Query().Get("older_than_s"), 64)
	open, err := s.store.Open(r.Context(), time.Duration(older*float64(time.Second)))
	if err != nil {
		writeErr(w, err)
		return
	}
	if open == nil {
		open = []ledger.OpenReservation{}
	}
	writeJSON(w, http.StatusOK, map[string]any{"open": open})
}

func (s *Service) handleSummary(w http.ResponseWriter, r *http.Request) {
	sum, err := s.store.Summarize(r.Context(), r.URL.Query().Get("pass"))
	if err != nil {
		writeErr(w, err)
		return
	}
	writeJSON(w, http.StatusOK, sum)
}

func (s *Service) handleHealth(w http.ResponseWriter, r *http.Request) {
	ctx, cancel := context.WithTimeout(r.Context(), 2*time.Second)
	defer cancel()
	s.mu.Lock()
	closing := s.closing
	s.mu.Unlock()
	if err := s.store.Ping(ctx); err != nil || closing {
		writeJSON(w, http.StatusServiceUnavailable, map[string]any{"ok": false, "version": Version, "closing": closing, "ledger": err == nil})
		return
	}
	writeJSON(w, http.StatusOK, map[string]any{"ok": true, "version": Version, "hosts": s.Hosts(), "spooled": s.spool.size()})
}

func (s *Service) handleMetrics(w http.ResponseWriter, r *http.Request) {
	out := s.m.snapshot()
	s.mu.Lock()
	keys := map[string]any{}
	for k := range s.hints {
		keys[k] = map[string]any{"in_flight": s.sched.InFlight(k)}
	}
	out["queued"] = s.sched.Queued()
	out["waiting_passes"] = len(s.byPass)
	out["live_calls"] = len(s.live)
	out["key_caps"] = len(s.keyCaps)
	s.mu.Unlock()
	out["keys"] = keys
	out["spooled"] = s.spool.size()
	writeJSON(w, http.StatusOK, out)
}

// Listen is a unix socket at path, mode 0600 (its owner, the app user, alone may use it). A socket left by an earlier
// run is removed first; any other file there is an error.
func Listen(path string) (net.Listener, error) {
	if fi, err := os.Lstat(path); err == nil {
		if fi.Mode()&os.ModeSocket == 0 {
			return nil, fmt.Errorf("%s exists and is no socket", path)
		}
		if err := os.Remove(path); err != nil {
			return nil, err
		}
	}
	l, err := net.Listen("unix", path)
	if err != nil {
		return nil, err
	}
	if err := os.Chmod(path, 0o600); err != nil {
		l.Close()
		return nil, err
	}
	return l, nil
}

// Server is the local API's HTTP server: a slow caller's headers are bounded, a call's answer is not (it can take
// minutes). Stop it after Shutdown has drained the calls out.
func (s *Service) Server() *http.Server {
	return &http.Server{Handler: s.Handler(), ReadHeaderTimeout: 10 * time.Second, IdleTimeout: 120 * time.Second}
}
