// Package fakeujeebu is a local stand-in for Ujeebu's API, for the transport's tests and its free measurement: it
// answers each request after a delay (a recorded latency), with the credits it bills in the Ujb-credits header, a 429
// at a set rate or by script, and counts what it received and billed, so a test checks the ledger against it.
package fakeujeebu

import (
	"fmt"
	"math/rand"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync"
	"time"
)

// Reply is one answer.
type Reply struct {
	Status     int
	Body       string
	Credits    int    // billed (the Ujb-credits header; counted in Billed when the answer is given or Charged is set)
	RetryAfter string // the Retry-After header, when set
	Delay      time.Duration
	// ChargeAnyway bills Credits even when the caller gives up before the answer (a call billed although the caller stopped waiting);
	// ChargeGone, when set, is what it bills then instead.
	ChargeAnyway bool
	ChargeGone   int
}

// Fake is the stand-in. Script, when set, answers each request (n: its number, from 1); else the defaults below do.
type Fake struct {
	Server *httptest.Server
	Script func(r *http.Request, n int) Reply

	// Defaults: Latency(target URL) the delay, CreditsFor(path) the credits of an answer, Rate429 the share of requests
	// answered 429 (Retry-After RetryAfter429), seeded by Seed.
	Latency       func(target string) time.Duration
	CreditsFor    func(path string) int
	Rate429       float64
	RetryAfter429 string
	// Scale, when set, makes a request's own _lat parameter (seconds, a recorded latency) its delay times Scale, and its
	// _st parameter its status (a failed read's 400); _op names the call (counted per op: no call is sent twice).
	Scale float64

	mu       sync.Mutex
	rng      *rand.Rand
	received int
	billed   int
	answered int
	r429     int
	byKey    map[string]int
	inFlight int
	maxIn    int
	byPath   map[string]int
	byTarget map[string]int
	byOp     map[string]int
	gone     int
}

// New starts a fake (seeded); Close stops it.
func New(seed int64) *Fake {
	f := &Fake{rng: rand.New(rand.NewSource(seed)), byKey: map[string]int{}, byPath: map[string]int{}, byTarget: map[string]int{}, byOp: map[string]int{}, RetryAfter429: "1"}
	f.Server = httptest.NewServer(http.HandlerFunc(f.serve))
	return f
}

// Close stops the server.
func (f *Fake) Close() { f.Server.Close() }

// Host is the fake's host:port (the transport's allowed host).
func (f *Fake) Host() string { return strings.TrimPrefix(f.Server.URL, "http://") }

// URL is the address of path on the fake.
func (f *Fake) URL(path string) string { return f.Server.URL + path }

func (f *Fake) serve(w http.ResponseWriter, r *http.Request) {
	f.mu.Lock()
	f.received++
	n := f.received
	f.byKey[r.Header.Get("ApiKey")]++
	f.byPath[r.URL.Path]++
	target := r.URL.Query().Get("url")
	f.byTarget[target]++
	if op := r.URL.Query().Get("_op"); op != "" {
		f.byOp[op]++
	}
	f.inFlight++
	if f.inFlight > f.maxIn {
		f.maxIn = f.inFlight
	}
	var rep Reply
	if f.Script != nil {
		f.mu.Unlock()
		rep = f.Script(r, n)
		f.mu.Lock()
	} else {
		rep = Reply{Status: 200, Body: fmt.Sprintf(`{"markdown":"page %d of %s"}`, n, target)}
		if f.Rate429 > 0 && f.rng.Float64() < f.Rate429 {
			rep = Reply{Status: 429, Body: `{"message":"API rate limit exceeded"}`, RetryAfter: f.RetryAfter429}
		} else if f.CreditsFor != nil {
			rep.Credits = f.CreditsFor(r.URL.Path)
		}
		if f.Latency != nil {
			rep.Delay = f.Latency(target)
		}
		if f.Scale > 0 {
			var lat float64
			fmt.Sscan(r.URL.Query().Get("_lat"), &lat) //nolint:errcheck // none: no delay
			rep.Delay = time.Duration(lat * f.Scale * float64(time.Second))
			if st := r.URL.Query().Get("_st"); st != "" && rep.Status == 200 {
				fmt.Sscan(st, &rep.Status) //nolint:errcheck
				rep.Body, rep.Credits = `{"error":"The URL could not be fetched","success":false}`, 0
			}
			rep.ChargeAnyway = true
			fmt.Sscan(r.URL.Query().Get("_chg"), &rep.ChargeGone) //nolint:errcheck // none: what the answer would bill
		}
	}
	if rep.Status == 429 {
		f.r429++
	}
	f.mu.Unlock()
	defer func() {
		f.mu.Lock()
		f.inFlight--
		f.mu.Unlock()
	}()
	if rep.Delay > 0 {
		select {
		case <-time.After(rep.Delay):
		case <-r.Context().Done():
			if rep.ChargeAnyway {
				c := rep.Credits
				if rep.ChargeGone > 0 {
					c = rep.ChargeGone
				}
				f.mu.Lock()
				f.billed += c
				f.gone += c
				f.mu.Unlock()
			}
			return
		}
	}
	if rep.Credits > 0 {
		w.Header().Set("Ujb-credits", fmt.Sprint(rep.Credits))
	}
	if rep.RetryAfter != "" {
		w.Header().Set("Retry-After", rep.RetryAfter)
	}
	w.Header().Set("Content-Type", "application/json")
	status := rep.Status
	if status == 0 {
		status = 200
	}
	f.mu.Lock()
	f.billed += rep.Credits
	f.answered++
	f.mu.Unlock()
	w.WriteHeader(status)
	w.Write([]byte(rep.Body)) //nolint:errcheck
}

// Counts is what the fake saw.
type Counts struct {
	Received    int            `json:"received"`
	Answered    int            `json:"answered"`
	Billed      int            `json:"billed"`
	BilledGone  int            `json:"billed_after_the_caller_gave_up"`
	R429        int            `json:"r429"`
	MaxInFlight int            `json:"max_in_flight"`
	ByPath      map[string]int `json:"by_path"`
}

// Counts are the fake's figures so far.
func (f *Fake) Counts() Counts {
	f.mu.Lock()
	defer f.mu.Unlock()
	bp := map[string]int{}
	for k, v := range f.byPath {
		bp[k] = v
	}
	return Counts{Received: f.received, Answered: f.answered, Billed: f.billed, BilledGone: f.gone, R429: f.r429, MaxInFlight: f.maxIn, ByPath: bp}
}

// ReceivedFor is how many requests named target (their url= parameter).
func (f *Fake) ReceivedFor(target string) int {
	f.mu.Lock()
	defer f.mu.Unlock()
	return f.byTarget[target]
}

// ByOp is how many requests each call (its _op parameter) sent.
func (f *Fake) ByOp() map[string]int {
	f.mu.Lock()
	defer f.mu.Unlock()
	out := map[string]int{}
	for k, v := range f.byOp {
		out[k] = v
	}
	return out
}

// KeysSeen is how many requests each key sent (the test checks a key went where it should).
func (f *Fake) KeysSeen() map[string]int {
	f.mu.Lock()
	defer f.mu.Unlock()
	out := map[string]int{}
	for k, v := range f.byKey {
		out[k] = v
	}
	return out
}
