package transport

import (
	"context"
	"fmt"
	"net/http"
	"net/url"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"scourjet/sjd/internal/fakeujeebu"
	"scourjet/sjd/internal/fetch"
	"scourjet/sjd/internal/ledger"
	"scourjet/sjd/internal/ledger/ledgertest"
)

// The transport's tests run the real service, in this process, over a ledger of their own (a fresh schema in the dev
// database) and a fake Ujeebu on this machine: nothing leaves it, and nothing is paid.

type harness struct {
	t     *testing.T
	svc   *Service
	store *ledger.Store
	fake  *fakeujeebu.Fake
	seq   atomic.Int64
}

func newHarness(t *testing.T, cfg Config) *harness {
	t.Helper()
	store := ledgertest.Store(t)
	fake := fakeujeebu.New(1)
	t.Cleanup(fake.Close)
	cfg.Hosts = []string{fake.Host()}
	if cfg.Limits.KindInFlight == nil && cfg.Limits.RatePerSec == 0 && cfg.Limits.InFlight == 0 {
		cfg.Limits = fetch.Limits{KindInFlight: map[string]int{"search": 2, "pages": 4, "crawl": 2}}
	}
	if cfg.Backoff == nil {
		cfg.Backoff = func(int) time.Duration { return 20 * time.Millisecond }
	}
	if cfg.Cooldown == 0 {
		cfg.Cooldown = 200 * time.Millisecond
	}
	svc, err := New(cfg, store)
	if err != nil {
		t.Fatal(err)
	}
	if err := svc.Recover(context.Background()); err != nil {
		t.Fatal(err)
	}
	svc.Start()
	t.Cleanup(func() {
		ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
		defer cancel()
		svc.Shutdown(ctx) //nolint:errcheck
	})
	return &harness{t: t, svc: svc, store: store, fake: fake}
}

type callOpt func(*CallRequest)

func guarded(r *CallRequest) {
	r.Reservation.GuardFile, r.Reservation.Ticket = "/storage/guards/d/s.json", r.Reservation.ID
}

func (h *harness) req(pass, account, path string, params url.Values, opts ...callOpt) *CallRequest {
	n := h.seq.Add(1)
	r := &CallRequest{OpID: fmt.Sprintf("%s/%04d", pass, n), PassID: pass, Account: account, Method: "GET",
		URL: h.fake.URL(path) + "?" + params.Encode(), Headers: map[string]string{"ApiKey": "secret-key"},
		TimeoutS: 5, Reservation: ReservationIn{ID: fmt.Sprintf("t-%s-%d", pass, n), Worst: 10, OwnerPID: 4242, OwnerStart: 1}}
	for _, o := range opts {
		o(r)
	}
	return r
}

func page(u string) url.Values { return url.Values{"url": {u}} }

func (h *harness) call(r *CallRequest) (*CallResult, []byte) {
	h.t.Helper()
	res, body, err := h.svc.Call(context.Background(), r)
	if err != nil {
		h.t.Fatalf("call %s: %v", r.OpID, err)
	}
	return res, body
}

func (h *harness) summary(pass string) ledger.Summary {
	h.t.Helper()
	s, err := h.store.Summarize(context.Background(), pass)
	if err != nil {
		h.t.Fatal(err)
	}
	return s
}

func TestACallIsSentLoggedAndAnsweredWithItsCredits(t *testing.T) {
	h := newHarness(t, Config{})
	h.fake.Script = func(r *http.Request, n int) fakeujeebu.Reply {
		return fakeujeebu.Reply{Status: 200, Body: `{"markdown":"# hi"}`, Credits: 5}
	}
	res, body := h.call(h.req("p1", "a", "/markdown", page("https://example.com/x")))
	if res.State != "answered" || res.Status != 200 || string(body) != `{"markdown":"# hi"}` {
		t.Fatalf("result %+v body %s", res, body)
	}
	if res.Credits != 5 || res.Headers["Ujb-Credits"] != "5" || len(res.Sends) != 1 || res.Sends[0].State != "confirmed" {
		t.Fatalf("credits and sends %+v", res)
	}
	s := h.summary("p1")
	if s.Sends["confirmed"] != 1 || s.SendCredits != 5 || s.Ops["answered"] != 1 || s.Reservations["settled"] != 1 || s.Charged != 5 {
		t.Fatalf("ledger %+v", s)
	}
	if got := h.fake.KeysSeen()["secret-key"]; got != 1 {
		t.Fatalf("the key reached Ujeebu %d times", got)
	}
	var keyInLedger int
	h.store.Pool().QueryRow(context.Background(), `SELECT COUNT(*) FROM ops WHERE key_id = 'secret-key' OR payload_hash LIKE '%secret%'`).Scan(&keyInLedger) //nolint:errcheck
	if keyInLedger != 0 {
		t.Fatal("the key is in the ledger")
	}
}

func TestADisallowedHostEndpointOrHeaderIsRefusedUnsent(t *testing.T) {
	h := newHarness(t, Config{})
	for name, mut := range map[string]callOpt{
		"another host":     func(r *CallRequest) { r.URL = "https://evil.example/markdown?url=x" },
		"another endpoint": func(r *CallRequest) { r.URL = h.fake.URL("/admin/keys") },
		"a header":         func(r *CallRequest) { r.Headers["Cookie"] = "x" },
		"no key":           func(r *CallRequest) { delete(r.Headers, "ApiKey") },
		"a wrong method":   func(r *CallRequest) { r.Method = "DELETE" },
	} {
		_, _, err := h.svc.Call(context.Background(), h.req("p1", "a", "/markdown", page("https://example.com/"), mut))
		if err == nil || !strings.Contains(err.Error(), "bad_request") {
			t.Fatalf("%s: %v", name, err)
		}
	}
	if h.fake.Counts().Received != 0 {
		t.Fatal("a refused call was sent")
	}
}

func TestA429StormBacksOffTheKeyThenCoolsItDown(t *testing.T) {
	h := newHarness(t, Config{Cooldown: 300 * time.Millisecond})
	h.fake.Script = func(r *http.Request, n int) fakeujeebu.Reply {
		if r.URL.Query().Get("url") == "https://ok.example/" && n > 2 {
			return fakeujeebu.Reply{Status: 200, Body: "{}", Credits: 5}
		}
		return fakeujeebu.Reply{Status: 429, Body: `{"message":"API rate limit exceeded"}`, RetryAfter: "0.05"}
	}
	// Two 429s, then an answer: three sends of one call, its credits the answer's.
	res, _ := h.call(h.req("p1", "a", "/markdown", page("https://ok.example/")))
	if res.State != "answered" || res.Status != 200 || len(res.Sends) != 3 || res.Credits != 5 || res.RetryWaitMs < 90 {
		t.Fatalf("result %+v", res)
	}
	// Always 429: the call's four sends, then the key cools down and the 429 is answered.
	res, _ = h.call(h.req("p1", "a", "/markdown", page("https://busy.example/")))
	if res.Status != 429 || len(res.Sends) != 4 || len(res.Notices) == 0 {
		t.Fatalf("storm %+v", res)
	}
	// The next call of the key, from another pass, waits the cooldown out.
	t0 := time.Now()
	h.fake.Script = func(*http.Request, int) fakeujeebu.Reply { return fakeujeebu.Reply{Status: 200, Body: "{}"} }
	res, _ = h.call(h.req("p2", "b", "/markdown", page("https://other.example/")))
	if res.State != "answered" || time.Since(t0) < 250*time.Millisecond {
		t.Fatalf("the cooldown was not waited out: %v, %+v", time.Since(t0), res)
	}
	s := h.summary("")
	if s.Sends["confirmed"] != 8 || h.fake.Counts().Received != 8 {
		t.Fatalf("sends %+v, fake %+v", s.Sends, h.fake.Counts())
	}
}

func TestAKeyAtItsMonthlyCapIsPausedAndItsCallsAnsweredUnsent(t *testing.T) {
	h := newHarness(t, Config{})
	h.fake.Script = func(*http.Request, int) fakeujeebu.Reply {
		return fakeujeebu.Reply{Status: 429, Body: `{"message":"This key reached its cap"}`}
	}
	res, _ := h.call(h.req("p1", "a", "/markdown", page("https://example.com/1")))
	if res.Status != 429 || len(res.Sends) != 1 {
		t.Fatalf("the cap is not retried: %+v", res)
	}
	res, body := h.call(h.req("p2", "a", "/serp", url.Values{"search": {"x"}}))
	if res.State != "not_sent" || res.NotSent != "key_capped" || res.Status != 429 || !strings.Contains(string(body), "reached its cap") {
		t.Fatalf("a call on a capped key: %+v %s", res, body)
	}
	if h.fake.Counts().Received != 1 {
		t.Fatalf("sent %d times", h.fake.Counts().Received)
	}
}

func TestATargetSitesOwnRateLimitHoldsThatSiteOnly(t *testing.T) {
	h := newHarness(t, Config{SiteCooldown: 300 * time.Millisecond})
	h.fake.Script = func(r *http.Request, n int) fakeujeebu.Reply {
		if n == 1 {
			return fakeujeebu.Reply{Status: 400, Body: `{"error":"rate limited by the site","error_code":429}`}
		}
		return fakeujeebu.Reply{Status: 200, Body: "{}"}
	}
	res, _ := h.call(h.req("p1", "a", "/markdown", page("https://slow.example/1")))
	if res.Status != 400 || len(res.Sends) != 1 {
		t.Fatalf("a site's refusal is answered once: %+v", res)
	}
	t0 := time.Now()
	h.call(h.req("p2", "b", "/markdown", page("https://fast.example/1")))
	if time.Since(t0) > 200*time.Millisecond {
		t.Fatal("another site waited")
	}
	t0 = time.Now()
	h.call(h.req("p2", "b", "/markdown", page("https://slow.example/2")))
	if time.Since(t0) < 200*time.Millisecond {
		t.Fatal("the site's hold was not kept")
	}
}

func TestASubmitAgainIsOneSendAndAnotherPayloadIsRefused(t *testing.T) {
	h := newHarness(t, Config{})
	release := make(chan struct{})
	h.fake.Script = func(*http.Request, int) fakeujeebu.Reply {
		<-release
		return fakeujeebu.Reply{Status: 200, Body: `{"markdown":"x"}`, Credits: 5}
	}
	r := h.req("p1", "a", "/markdown", page("https://example.com/dup"))
	var wg sync.WaitGroup
	results := make([]*CallResult, 3)
	for i := range results {
		wg.Add(1)
		go func(i int) {
			defer wg.Done()
			c := *r
			results[i], _, _ = h.svc.Call(context.Background(), &c)
		}(i)
	}
	time.Sleep(100 * time.Millisecond)
	close(release)
	wg.Wait()
	joined := 0
	for _, res := range results {
		if res == nil || res.State != "answered" || res.Credits != 5 {
			t.Fatalf("results %+v", results)
		}
		if res.Joined {
			joined++
		}
	}
	if joined != 2 || h.fake.Counts().Received != 1 {
		t.Fatalf("joined %d, sent %d", joined, h.fake.Counts().Received)
	}
	// After it is answered: the kept answer, still one send.
	c := *r
	res, body := h.call(&c)
	if !res.Joined || string(body) != `{"markdown":"x"}` || h.fake.Counts().Received != 1 {
		t.Fatalf("again %+v", res)
	}
	other := *r
	other.URL += "&js=1"
	_, _, err := h.svc.Call(context.Background(), &other)
	if err == nil || !strings.Contains(err.Error(), "payload_mismatch") {
		t.Fatalf("another payload: %v", err)
	}
	// Gone from memory (the transport restarted): the ledger's figures, never a second send.
	h.svc.kept.clear()
	c2 := *r
	res, body = h.call(&c2)
	if !res.BodyExpired || res.Credits != 5 || len(body) != 0 || h.fake.Counts().Received != 1 {
		t.Fatalf("expired %+v", res)
	}
}

func TestACancelDropsAPassesQueuedCallsAndNoSendBeginsAfterIt(t *testing.T) {
	h := newHarness(t, Config{Limits: fetch.Limits{KindInFlight: map[string]int{"pages": 1}}})
	release := make(chan struct{})
	h.fake.Script = func(*http.Request, int) fakeujeebu.Reply {
		<-release
		return fakeujeebu.Reply{Status: 200, Body: "{}", Credits: 5}
	}
	out := make(chan *CallResult, 3)
	for i := 0; i < 3; i++ {
		go func(i int) {
			res, _, _ := h.svc.Call(context.Background(), h.req("p1", "a", "/markdown", page(fmt.Sprintf("https://example.com/%d", i))))
			out <- res
		}(i)
		time.Sleep(30 * time.Millisecond)
	}
	n, err := h.svc.Cancel(context.Background(), "p1", "stopped")
	if err != nil || n != 2 {
		t.Fatalf("dropped %d, %v", n, err)
	}
	close(release)
	states := map[string]int{}
	for i := 0; i < 3; i++ {
		r := <-out
		states[r.State+":"+r.NotSent]++
	}
	if states["answered:"] != 1 || states["not_sent:cancelled"] != 2 {
		t.Fatalf("states %v", states)
	}
	res, _ := h.call(h.req("p1", "a", "/markdown", page("https://example.com/late")))
	if res.NotSent != "cancelled" {
		t.Fatalf("a call after the cancel: %+v", res)
	}
	if h.fake.Counts().Received != 1 {
		t.Fatalf("sent %d", h.fake.Counts().Received)
	}
	var after int
	h.store.Pool().QueryRow(context.Background(), `SELECT COUNT(*) FROM sends s, pass_cancels c WHERE c.pass_id = 'p1' AND s.pass_id = 'p1' AND s.started_at >= c.cancelled_at`).Scan(&after) //nolint:errcheck
	if after != 0 {
		t.Fatal("a send began after the committed cancel")
	}
}

func TestUjeebuTimingOutAfterChargingLeavesTheSendUnknownAtItsWorst(t *testing.T) {
	h := newHarness(t, Config{})
	h.fake.Script = func(*http.Request, int) fakeujeebu.Reply {
		return fakeujeebu.Reply{Status: 200, Body: "{}", Credits: 5, Delay: 3 * time.Second, ChargeAnyway: true}
	}
	r := h.req("p1", "a", "/markdown", page("https://slow.example/"), guarded)
	r.TimeoutS = 1
	res, _ := h.call(r)
	if res.State != "failed" || res.Error == nil || res.Error.Class != "timeout" || !strings.Contains(res.Error.Message, "Operation timed out after") {
		t.Fatalf("result %+v", res)
	}
	if len(res.Sends) != 1 || res.Sends[0].State != "unknown" || res.UnknownLiability != 10 || res.Credits != 0 {
		t.Fatalf("a timed-out send is unknown, liable at the worst, not sent again: %+v", res)
	}
	time.Sleep(50 * time.Millisecond)
	// The pass's process died before it booked it: the reconciler settles it at the worst, covering what Ujeebu billed.
	c, err := h.store.Claim(context.Background(), r.Reservation.ID)
	if err != nil || c.State != "settled" || c.Charged != 10 {
		t.Fatalf("claim %+v %v", c, err)
	}
	if billed := h.fake.Counts().Billed; billed > c.Charged || h.fake.Counts().Received != 1 {
		t.Fatalf("billed %d against %d charged, sent %d", billed, c.Charged, h.fake.Counts().Received)
	}
}

func TestACallerThatGoesAwayWhileQueuedIsDroppedUnsent(t *testing.T) {
	h := newHarness(t, Config{Limits: fetch.Limits{KindInFlight: map[string]int{"pages": 1}}})
	release := make(chan struct{})
	h.fake.Script = func(*http.Request, int) fakeujeebu.Reply {
		<-release
		return fakeujeebu.Reply{Status: 200, Body: "{}"}
	}
	go h.svc.Call(context.Background(), h.req("p1", "a", "/markdown", page("https://example.com/1"))) //nolint:errcheck
	time.Sleep(50 * time.Millisecond)
	ctx, cancel := context.WithCancel(context.Background())
	r := h.req("p2", "a", "/markdown", page("https://example.com/2"), guarded)
	done := make(chan *CallResult)
	go func() { res, _, _ := h.svc.Call(ctx, r); done <- res }()
	time.Sleep(50 * time.Millisecond)
	cancel() // the PHP process died while its call was queued
	res := <-done
	close(release)
	if res.NotSent != "dropped" {
		t.Fatalf("result %+v", res)
	}
	c, err := h.store.Claim(context.Background(), r.Reservation.ID)
	if err != nil || c.State != "released" {
		t.Fatalf("claim %+v %v", c, err)
	}
}

func TestAnExpiredCallIsNotSent(t *testing.T) {
	h := newHarness(t, Config{})
	r := h.req("p1", "a", "/markdown", page("https://example.com/"))
	r.LatestStart = float64(time.Now().Add(-time.Second).Unix())
	res, _ := h.call(r)
	if res.NotSent != "expired" || h.fake.Counts().Received != 0 {
		t.Fatalf("result %+v", res)
	}
}

func TestPassesAndAccountsSharingAKeyTakeTurns(t *testing.T) {
	h := newHarness(t, Config{Limits: fetch.Limits{KindInFlight: map[string]int{"pages": 1}}})
	h.fake.Script = func(*http.Request, int) fakeujeebu.Reply {
		return fakeujeebu.Reply{Status: 200, Body: "{}", Credits: 1, Delay: 5 * time.Millisecond}
	}
	// Account a runs three passes, account b one; each pass keeps two calls waiting (a backlog: turns are only judged
	// between passes that wait, a pass busy elsewhere has no call to be given a turn) for a while.
	passes := map[string]string{"a1": "a", "a2": "a", "a3": "a", "b1": "b"}
	done := map[string]*atomic.Int64{}
	stop := time.Now().Add(1500 * time.Millisecond)
	var wg sync.WaitGroup
	for p, acct := range passes {
		done[p] = &atomic.Int64{}
		for caller := 0; caller < 2; caller++ {
			wg.Add(1)
			go func(p, acct string, caller int) {
				defer wg.Done()
				for time.Now().Before(stop) {
					h.call(h.req(p, acct, "/markdown", page(fmt.Sprintf("https://site-%s-%d.example/", p, caller))))
					done[p].Add(1)
				}
			}(p, acct, caller)
		}
	}
	wg.Wait()
	a := done["a1"].Load() + done["a2"].Load() + done["a3"].Load()
	b := done["b1"].Load()
	// The accounts take turns: b's one pass gets about as many calls as a's three together.
	if b*10 < a*7 || a*10 < b*7 {
		t.Fatalf("account a %d calls, account b %d", a, b)
	}
	for _, p := range []string{"a1", "a2", "a3"} {
		if n := done[p].Load(); n*10 < a/3*7 {
			t.Fatalf("pass %s starved: %d of %d", p, n, a)
		}
	}
	if h.fake.Counts().MaxInFlight > 1 {
		t.Fatalf("%d in flight at once, the cap is 1", h.fake.Counts().MaxInFlight)
	}
	s := h.summary("")
	if s.SendCredits != h.fake.Counts().Billed || s.Charged != s.SendCredits {
		t.Fatalf("ledger %d credits, charged %d, fake billed %d", s.SendCredits, s.Charged, h.fake.Counts().Billed)
	}
}

func TestAnOptionalCallIsAnsweredBusyWhileTheKeyCoolsDown(t *testing.T) {
	h := newHarness(t, Config{Cooldown: time.Second})
	h.fake.Script = func(*http.Request, int) fakeujeebu.Reply {
		return fakeujeebu.Reply{Status: 429, Body: `{"message":"API rate limit exceeded"}`, RetryAfter: "120"}
	}
	h.call(h.req("p1", "a", "/markdown", page("https://example.com/")))
	r := h.req("p1", "a", "/serp/resolve", nil)
	r.Method, r.URL, r.Body, r.Optional = "POST", h.fake.URL("/serp/resolve"), `{"organic_results":[]}`, true
	r.Headers["Content-Type"] = "application/json"
	res, body := h.call(r)
	if res.NotSent != "cooling_down" || res.Status != 429 || !strings.Contains(string(body), "cooling down") {
		t.Fatalf("result %+v %s", res, body)
	}
	if h.fake.Counts().Received != 1 {
		t.Fatalf("sent %d", h.fake.Counts().Received)
	}
}

func TestACrawlBusyAnswerIsNotRetriedNorHoldsTheKey(t *testing.T) {
	h := newHarness(t, Config{})
	h.fake.Script = func(r *http.Request, n int) fakeujeebu.Reply {
		if r.URL.Path == "/crawl" {
			return fakeujeebu.Reply{Status: 429, Body: `{"error":"two jobs already run"}`, RetryAfter: "5"}
		}
		return fakeujeebu.Reply{Status: 200, Body: "{}"}
	}
	r := h.req("p1", "a", "/crawl", nil)
	r.Method, r.URL, r.Body = "POST", h.fake.URL("/crawl"), `{"start_urls":["https://x.example/"]}`
	r.Headers["Content-Type"] = "application/json"
	r.Headers["Idempotency-Key"] = "job-12345678"
	res, _ := h.call(r)
	if res.Status != 429 || len(res.Sends) != 1 {
		t.Fatalf("result %+v", res)
	}
	t0 := time.Now()
	h.call(h.req("p1", "a", "/markdown", page("https://example.com/")))
	if time.Since(t0) > time.Second {
		t.Fatal("the crawl's 429 held the key")
	}
}
