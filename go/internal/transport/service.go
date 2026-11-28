// Package transport is ScourJet's Go transport for the Ujeebu calls a pass asks for: one admission controller per key,
// fair between the accounts and passes sharing it (package fetch), every send written to the send log before it leaves
// and after it is answered, under the credit reservation PHP made for the call (package ledger), and answered back to
// PHP with the body, the status, Ujeebu's credit header and the timings (protocol.go).
//
// Go owns the mechanics: admission (starts a second, in flight per key and per kind, a site's spacing and cap), the
// 429s told apart (the key's rate: a back-off on the key, then a cooldown; its monthly cap: the key paused, its calls
// answered with that 429 unsent; a target site's own limit: that site held on that key only; a crawl's 429: answered,
// it is the account's two jobs), Retry-After honoured, one send budget per call across every retry cause, a send only
// while the reservation still covers it. PHP keeps the meaning: what to call, the step-ups, the classification of the
// content, the credit rules, the page cache.
package transport

import (
	"context"
	"crypto/tls"
	"crypto/x509"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"net"
	"net/http"
	"net/http/httptrace"
	"strings"
	"sync"
	"sync/atomic"
	"syscall"
	"time"

	"scourjet/sjd/internal/fetch"
	"scourjet/sjd/internal/ledger"
)

// Config is the service's settings; zero values take the defaults (Defaults).
type Config struct {
	Hosts            []string      // the hosts calls may go to (Ujeebu's API: api.ujeebu.com)
	Limits           fetch.Limits  // each key's limits (PHP's numbers: 1 start a second, 2 searches and 4 page reads in flight)
	Ceiling          LimitsHint    // PHP's hints for a key are never above these
	MaxTimeout       time.Duration // the longest a send may take, whatever the call asks
	DialTimeout      time.Duration
	MaxResponse      int64 // bytes of an answer read at most
	Retention        time.Duration
	RetentionBytes   int64
	MaxQueuedPerPass int
	MaxQueued        int
	Cooldown         time.Duration // a key's pause after 429s its back-off did not clear (a longer Retry-After wins)
	MaxCooldown      time.Duration
	MaxWait          time.Duration // a Retry-After beyond this is a cooldown, not a wait before a retry
	SiteCooldown     time.Duration // a target site's hold on a key after it rate-limited Ujeebu (400, error_code 429)
	KeyCapPause      time.Duration // a key at its monthly cap is not sent on for this long
	Backoff          func(attempt int) time.Duration
	SpoolPath        string
	SpoolMax         int
	Client           *http.Client
	Logger           *slog.Logger
}

// Defaults fills c's zero values.
func (c Config) Defaults() Config {
	if len(c.Hosts) == 0 {
		c.Hosts = []string{"api.ujeebu.com"}
	}
	if c.Limits.RatePerSec == 0 && c.Limits.InFlight == 0 && c.Limits.KindInFlight == nil {
		c.Limits = fetch.Limits{RatePerSec: 1, KindInFlight: map[string]int{"search": 2, "pages": 4, "crawl": 2}, SiteSpacing: 250 * time.Millisecond, SiteInFlight: 2}
	}
	if c.Ceiling.Search == 0 {
		c.Ceiling.Search = 16
	}
	if c.Ceiling.Pages == 0 {
		c.Ceiling.Pages = 32
	}
	if c.Ceiling.RatePerSec == 0 {
		c.Ceiling.RatePerSec = 10
	}
	def := func(d *time.Duration, v time.Duration) {
		if *d == 0 {
			*d = v
		}
	}
	def(&c.MaxTimeout, 300*time.Second)
	def(&c.DialTimeout, 12*time.Second)
	def(&c.Retention, 10*time.Minute)
	def(&c.Cooldown, 60*time.Second)
	def(&c.MaxCooldown, 300*time.Second)
	def(&c.MaxWait, 60*time.Second)
	def(&c.SiteCooldown, 30*time.Second)
	def(&c.KeyCapPause, 15*time.Minute)
	if c.MaxResponse == 0 {
		c.MaxResponse = 64 << 20
	}
	if c.RetentionBytes == 0 {
		c.RetentionBytes = 256 << 20
	}
	if c.MaxQueuedPerPass == 0 {
		c.MaxQueuedPerPass = 16
	}
	if c.MaxQueued == 0 {
		c.MaxQueued = 4096
	}
	if c.SpoolMax == 0 {
		c.SpoolMax = 10000
	}
	if c.Backoff == nil {
		c.Backoff = func(attempt int) time.Duration { return time.Duration(1<<attempt) * time.Second }
	}
	if c.Logger == nil {
		c.Logger = slog.New(slog.NewJSONHandler(io.Discard, nil))
	}
	return c
}

// Service is the transport: one per server.
type Service struct {
	cfg    Config
	store  *ledger.Store
	hosts  map[string]bool
	client *http.Client
	log    *slog.Logger
	spool  *spool
	kept   *retention
	m      metrics

	mu        sync.Mutex
	sched     *fetch.Scheduler
	waiting   map[string]*waiter            // op id => its call while it waits for admission
	byPass    map[string]map[string]*waiter // pass => its calls waiting
	live      map[string]*liveOp            // op id => the call being made (a resubmit joins it)
	hints     map[string]LimitsHint         // key id => PHP's numbers for it
	keyCaps   map[string]keyCap             // key id => its monthly cap answer, while it holds
	cancelled map[string]time.Time          // passes cancelled (the ledger is the authority; this answers fast)
	closing   bool

	poke  chan struct{}
	stop  chan struct{}
	calls sync.WaitGroup
}

type waiter struct {
	job  *fetch.Job
	pass string
	ch   chan string // "admitted" (its slots are held), or why it was taken out of the queue
}

type liveOp struct {
	payload string
	done    chan struct{}
	res     *CallResult
	body    []byte
}

type keyCap struct {
	until time.Time
	body  []byte
}

// New is a service over store; Start runs its dispatcher.
func New(cfg Config, store *ledger.Store) (*Service, error) {
	cfg = cfg.Defaults()
	sp, err := newSpool(cfg.SpoolPath, cfg.SpoolMax)
	if err != nil {
		return nil, fmt.Errorf("the spool: %w", err)
	}
	s := &Service{cfg: cfg, store: store, hosts: map[string]bool{}, log: cfg.Logger, spool: sp, kept: newRetention(cfg.Retention, cfg.RetentionBytes),
		waiting: map[string]*waiter{}, byPass: map[string]map[string]*waiter{}, live: map[string]*liveOp{}, hints: map[string]LimitsHint{},
		keyCaps: map[string]keyCap{}, cancelled: map[string]time.Time{}, poke: make(chan struct{}, 1), stop: make(chan struct{})}
	for _, h := range cfg.Hosts {
		s.hosts[strings.ToLower(h)] = true
	}
	s.client = cfg.Client
	if s.client == nil {
		tr := http.DefaultTransport.(*http.Transport).Clone()
		tr.DialContext = (&net.Dialer{Timeout: cfg.DialTimeout, KeepAlive: 30 * time.Second}).DialContext
		tr.MaxIdleConnsPerHost = 32
		tr.Proxy = nil
		s.client = &http.Client{Transport: tr, CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}
	}
	s.sched = fetch.NewScheduler(s.limitsOf)
	return s, nil
}

// Hosts are the hosts the service sends to.
func (s *Service) Hosts() []string { return append([]string(nil), s.cfg.Hosts...) }

// Recover applies what the spool kept, then ends what the last run left live (ledger.Recover). Run once, before Start.
func (s *Service) Recover(ctx context.Context) error {
	if s.spool.busy() {
		if err := s.spool.flush(ctx, s.store); err != nil {
			return fmt.Errorf("the spool did not apply: %w", err)
		}
	}
	sends, ops, err := s.store.Recover(ctx)
	if err != nil {
		return err
	}
	if sends > 0 || ops > 0 {
		s.log.Warn("recovered what the last run left", "sends_unknown", sends, "ops_ended", ops)
	}
	return nil
}

// Start runs the dispatcher (admission in real time) and the spool's flusher until Shutdown.
func (s *Service) Start() {
	go s.dispatch()
	go s.flushLoop()
}

func (s *Service) limitsOf(key string) fetch.Limits {
	l := s.cfg.Limits
	h, ok := s.hints[key]
	if !ok {
		return l
	}
	kinds := map[string]int{}
	for k, v := range l.KindInFlight {
		kinds[k] = v
	}
	if h.Search > 0 {
		kinds["search"] = h.Search
	}
	if h.Pages > 0 {
		kinds["pages"] = h.Pages
	}
	l.KindInFlight = kinds
	if h.RatePerSec > 0 {
		l.RatePerSec = h.RatePerSec
	}
	return l
}

func (s *Service) clampHint(h LimitsHint) LimitsHint {
	c := s.cfg.Ceiling
	if h.Search > c.Search {
		h.Search = c.Search
	}
	if h.Pages > c.Pages {
		h.Pages = c.Pages
	}
	if h.RatePerSec > c.RatePerSec {
		h.RatePerSec = c.RatePerSec
	}
	return h
}

func (s *Service) wake() {
	select {
	case s.poke <- struct{}{}:
	default:
	}
}

func (s *Service) dispatch() {
	timer := time.NewTimer(time.Hour)
	defer timer.Stop()
	for {
		s.mu.Lock()
		start, wake := s.sched.Dispatch(time.Now())
		for _, j := range start {
			w := j.Payload.(*waiter)
			s.unwait(w)
			w.ch <- "admitted"
		}
		s.mu.Unlock()
		if !timer.Stop() {
			select {
			case <-timer.C:
			default:
			}
		}
		if !wake.IsZero() {
			timer.Reset(time.Until(wake))
		} else {
			timer.Reset(time.Hour)
		}
		select {
		case <-s.poke:
		case <-timer.C:
		case <-s.stop:
			return
		}
	}
}

func (s *Service) flushLoop() {
	t := time.NewTicker(2 * time.Second)
	defer t.Stop()
	for {
		select {
		case <-s.stop:
			return
		case <-t.C:
			if s.spool.busy() {
				ctx, cancel := context.WithTimeout(context.Background(), 10*time.Second)
				if err := s.spool.flush(ctx, s.store); err != nil {
					s.log.Warn("the ledger still does not take the spooled outcomes", "waiting", s.spool.size())
				}
				cancel()
			}
			s.kept.sweep(time.Now())
		}
	}
}

// unwait forgets w as waiting (the lock held).
func (s *Service) unwait(w *waiter) {
	delete(s.waiting, w.job.ID)
	if m := s.byPass[w.pass]; m != nil {
		delete(m, w.job.ID)
		if len(m) == 0 {
			delete(s.byPass, w.pass)
		}
	}
}

// takeOut removes the waiting calls match says from the queue, each told why (the lock held).
func (s *Service) takeOut(match func(*waiter) bool, why string) int {
	n := 0
	for _, w := range s.waiting {
		if match(w) && s.sched.Remove(w.job.ID, w.job.Key) {
			s.unwait(w)
			w.ch <- why
			n++
		}
	}
	return n
}

// errorf is an answer that is no call's: a bad request, a conflict, the ledger down.
type apiError struct {
	Status int    `json:"-"`
	Code   string `json:"code"`
	Msg    string `json:"error"`
}

func (e *apiError) Error() string { return e.Code + ": " + e.Msg }

// Call makes one call and answers what it came to, and the body of its last answer.
func (s *Service) Call(ctx context.Context, req *CallRequest) (*CallResult, []byte, error) {
	d, err := derive(req, s.hosts, s.cfg.MaxTimeout)
	if err != nil {
		return nil, nil, &apiError{http.StatusBadRequest, "bad_request", err.Error()}
	}
	s.m.calls.Add(1)
	s.mu.Lock()
	if s.closing {
		s.mu.Unlock()
		return s.notSent(req.OpID, "shutting_down", "the transport is stopping"), nil, nil
	}
	if req.Limits != nil {
		s.hints[d.keyID] = s.clampHint(*req.Limits)
	}
	if lo, ok := s.live[req.OpID]; ok {
		s.mu.Unlock()
		if lo.payload != d.payload {
			return nil, nil, &apiError{http.StatusConflict, "payload_mismatch", "the op id was submitted with another payload"}
		}
		return s.join(ctx, lo)
	}
	lo := &liveOp{payload: d.payload, done: make(chan struct{})}
	s.live[req.OpID] = lo
	s.calls.Add(1)
	s.mu.Unlock()
	defer s.calls.Done()
	finish := func(res *CallResult, body []byte) {
		lo.res, lo.body = res, body
		s.kept.put(req.OpID, d.payload, res, body, time.Now())
		s.mu.Lock()
		delete(s.live, req.OpID)
		s.mu.Unlock()
		close(lo.done)
	}

	r := ledger.Reservation{ID: req.Reservation.ID, PassID: req.PassID, Account: req.Account, KeyID: d.keyID, Worst: req.Reservation.Worst,
		GuardFile: req.Reservation.GuardFile, Ticket: req.Reservation.Ticket, OwnerPID: req.Reservation.OwnerPID, OwnerStart: req.Reservation.OwnerStart}
	op := ledger.Op{OpID: req.OpID, PayloadHash: d.payload, ReservationID: r.ID, PassID: req.PassID, Account: req.Account, KeyID: d.keyID, Kind: d.kind,
		Endpoint: d.path, Method: req.Method, TargetHost: d.site, TargetHash: d.targetHash, Demand: d.demand, MaxSends: d.maxSends}
	existing, err := s.store.Submit(ctx, r, op)
	if err != nil {
		var res *CallResult
		var aerr error
		if rf, ok := ledger.IsRefusal(err); ok {
			switch rf.Code {
			case "cancelled":
				res = s.notSent(req.OpID, "cancelled", rf.Msg)
			case "reservation_closed":
				res = s.notSent(req.OpID, "refused", rf.Msg)
			default:
				aerr = &apiError{http.StatusConflict, rf.Code, rf.Msg}
			}
		} else {
			s.log.Error("the ledger did not take a call", "pass", req.PassID, "endpoint", d.path, "err", err.Error())
			aerr = &apiError{http.StatusServiceUnavailable, "ledger_unavailable", "the ledger did not answer: nothing was sent"}
		}
		s.mu.Lock()
		delete(s.live, req.OpID)
		s.mu.Unlock()
		lo.res = res
		if res == nil {
			lo.res = s.notSent(req.OpID, "refused", "the call was refused")
		}
		close(lo.done)
		return res, nil, aerr
	}
	if existing != nil {
		// Submitted before (by an earlier run of the transport, or answered and gone from memory): its answer if kept,
		// else its figures, never a second send.
		res, body := s.answerOf(ctx, req.OpID, d.payload, existing.State)
		finish(res, body)
		return res, body, nil
	}
	res, body := s.run(ctx, req, d)
	finish(res, body)
	return res, body, nil
}

func (s *Service) join(ctx context.Context, lo *liveOp) (*CallResult, []byte, error) {
	s.m.joins.Add(1)
	select {
	case <-lo.done:
	case <-ctx.Done():
		return nil, nil, &apiError{499, "gone", "the caller went away"}
	}
	res := *lo.res
	res.Joined = true
	return &res, lo.body, nil
}

func (s *Service) answerOf(ctx context.Context, opID, payload, state string) (*CallResult, []byte) {
	s.m.joins.Add(1)
	if res, body, ok := s.kept.get(opID, payload); ok {
		c := *res
		c.Joined = true
		return &c, body
	}
	rec, err := s.store.OpOf(ctx, opID)
	res := &CallResult{OpID: opID, Joined: true, BodyExpired: true, Sends: []SendInfo{}}
	if err != nil {
		res.State, res.NotSent, res.Reason = "not_sent", "refused", "the op's record could not be read"
		return res, nil
	}
	res.Credits, res.UnknownLiability, res.Status = rec.Credits, rec.Unknown, rec.Status
	switch rec.State {
	case "answered":
		res.State = "answered"
	case "failed":
		res.State = "failed"
		res.Error = &TransportError{Class: "other", Message: "the answer is no longer kept: " + rec.Outcome}
	case "queued", "active":
		// Live in the ledger but not in this transport: left by a run that stopped (Recover ends them at start).
		res.State, res.NotSent, res.Reason = "not_sent", "refused", "the op was left by an earlier run of the transport"
	default:
		res.State, res.NotSent, res.Reason = "not_sent", rec.State, rec.Outcome
	}
	return res, nil
}

func (s *Service) notSent(opID, why, reason string) *CallResult {
	s.m.notSent(why)
	return &CallResult{OpID: opID, State: "not_sent", NotSent: why, Reason: reason, Sends: []SendInfo{}}
}

// sendOut is one send's outcome.
type sendOut struct {
	status int
	header http.Header
	body   []byte
	terr   *TransportError
	wrote  bool
	ms     float64
}

// run makes the call: admission, sends and their retries, under the ledger.
func (s *Service) run(ctx context.Context, req *CallRequest, d *derived) (*CallResult, []byte) {
	began := time.Now()
	res := &CallResult{OpID: req.OpID, Sends: []SendInfo{}}
	bg := context.WithoutCancel(ctx)
	end := func(state string, status int, outcome string) {
		t, err := s.finishOp(bg, req.OpID, state, status, outcome)
		if err == nil {
			res.Credits, res.UnknownLiability = t.Credits, t.Unknown
		} else {
			// The ledger will hold these once its spool applies; the answer says what the sends were.
			res.Credits, res.UnknownLiability = 0, 0
			for _, si := range res.Sends {
				if si.State == "confirmed" {
					res.Credits += si.Credits
				} else if si.State == "unknown" {
					res.UnknownLiability += req.Reservation.Worst
				}
			}
		}
		res.Ms = ms(time.Since(began))
		s.m.credits.Add(int64(res.Credits))
		s.m.unknown.Add(int64(res.UnknownLiability))
	}
	notSent := func(why, reason, opState string) (*CallResult, []byte) {
		s.m.notSent(why)
		res.State, res.NotSent, res.Reason = "not_sent", why, reason
		end(opState, 0, why)
		return res, nil
	}

	// A key at its monthly cap: the gateway's own answer, unsent, until the pause ends.
	s.mu.Lock()
	kc, capped := s.keyCaps[d.keyID]
	if capped && time.Now().After(kc.until) {
		delete(s.keyCaps, d.keyID)
		capped = false
	}
	held := s.sched.HeldUntil(d.keyID)
	s.mu.Unlock()
	if capped {
		res.Status, res.Headers = http.StatusTooManyRequests, map[string]string{"Content-Type": "application/json"}
		r, _ := notSent("key_capped", "the key reached its monthly cap", "refused")
		return r, kc.body
	}
	if req.Optional && time.Now().Before(held) {
		res.Status, res.Headers = http.StatusTooManyRequests, map[string]string{"Content-Type": "application/json"}
		r, _ := notSent("cooling_down", "an optional call is not sent while the key cools down", "refused")
		return r, []byte(fmt.Sprintf(`{"error":"%s is cooling down after rate limiting"}`, d.host))
	}

	class := fetch.Demand
	if !d.demand {
		class = fetch.Prefetch
	}
	job := &fetch.Job{ID: req.OpID, Key: d.keyID, Site: d.site, Pass: req.PassID, Account: req.Account, Kind: d.kind, Class: class}
	var last *sendOut
	answered := func() (*CallResult, []byte) {
		if last.terr != nil {
			res.State, res.Error = "failed", last.terr
			end("failed", last.status, last.terr.Class)
			return res, nil
		}
		res.State, res.Status = "answered", last.status
		res.Headers = flatHeaders(last.header)
		end("answered", last.status, "")
		// The answer's credit header says what every send of the call billed, as PHP books one call.
		res.Headers["Ujb-Credits"] = fmt.Sprint(res.Credits)
		return res, last.body
	}
	for attempt := 0; ; attempt++ {
		t0 := time.Now()
		why := s.admit(ctx, job, d.latest, attempt > 0)
		if attempt == 0 {
			res.WaitMs += ms(time.Since(t0))
		} else {
			res.RetryWaitMs += ms(time.Since(t0))
		}
		if why != "admitted" {
			if last != nil {
				res.Notices = append(res.Notices, "not sent again: "+why)
				return answered()
			}
			if why == "key_capped" {
				s.mu.Lock()
				kc := s.keyCaps[d.keyID]
				s.mu.Unlock()
				res.Status, res.Headers = http.StatusTooManyRequests, map[string]string{"Content-Type": "application/json"}
				r, _ := notSent("key_capped", "the key reached its monthly cap", "refused")
				return r, kc.body
			}
			opState := map[string]string{"cancelled": "cancelled", "expired": "expired", "dropped": "dropped"}[why]
			if opState == "" {
				opState = "refused"
			}
			return notSent(why, "not admitted: "+why, opState)
		}
		sendID, n, err := s.store.BeginSend(bg, req.OpID)
		if err != nil {
			s.release(job)
			code := "ledger_unavailable"
			if rf, ok := ledger.IsRefusal(err); ok {
				code = rf.Code
			}
			if last != nil {
				res.Notices = append(res.Notices, "not sent again: "+code)
				return answered()
			}
			if code == "cancelled" {
				return notSent("cancelled", "the pass is cancelled", "cancelled")
			}
			return notSent("refused", "the ledger refused the send: "+code, "refused")
		}
		out := s.send(d, req)
		s.release(job)
		last = out
		info := SendInfo{N: n, Ms: out.ms, WaitMs: ms(time.Since(t0)) - out.ms}
		so := ledger.SendOutcome{Ms: out.ms, Bytes: len(out.body)}
		switch {
		case out.terr != nil && !out.wrote:
			so.State, so.Error = "not_sent", out.terr.Class
		case out.terr != nil && out.status == 0:
			so.State, so.Error = "unknown", out.terr.Class
		default:
			so.State, so.Status, so.Credits = "confirmed", out.status, credits(out.header)
			if out.terr != nil {
				so.Error = out.terr.Class
			}
		}
		if out.status == http.StatusBadRequest {
			so.ProviderErrorCode = providerErrorCode(out.body)
		}
		ra := -1.0
		if out.header != nil {
			ra = retryAfter(out.header, time.Now())
			if ra >= 0 {
				so.RetryAfter = ra
			}
		}
		info.State, info.Status, info.Credits, info.ProviderErrorCode, info.RetryAfterS, info.Error = so.State, so.Status, so.Credits, so.ProviderErrorCode, so.RetryAfter, so.Error
		res.Sends = append(res.Sends, info)
		s.m.sent(so.State)
		s.finishSend(sendID, so)

		if out.terr != nil {
			// A send that never left (its connection was never made in time) is tried once more, as PHP retries a timeout;
			// one that left may have been billed: the reservation no longer covers another (the ledger refuses it).
			if !out.wrote && out.terr.Class == "timeout" && attempt == 0 && attempt+1 < d.maxSends {
				continue
			}
			return answered()
		}
		switch {
		case out.status == http.StatusTooManyRequests && isKeyCap(out.status, out.body):
			s.m.q429.Add(1)
			s.capKey(d.keyID, out.body)
			res.Notices = append(res.Notices, "the key reached its monthly cap: paused")
			return answered()
		case out.status == http.StatusTooManyRequests && (req.Optional || d.kind == "crawl"):
			s.m.c429.Add(1)
			return answered()
		case out.status == http.StatusTooManyRequests:
			s.m.r429.Add(1)
			wait := s.cfg.Backoff(attempt)
			if ra >= 0 {
				wait = time.Duration(ra * float64(time.Second))
			}
			if wait > s.cfg.MaxWait || attempt+1 >= d.maxSends || (!d.latest.IsZero() && time.Now().Add(wait).After(d.latest)) {
				cool := s.coolDown(d.keyID, ra)
				res.Notices = append(res.Notices, fmt.Sprintf("Ujeebu rate limit: the key cools down %ds", int(cool.Seconds()+0.5)))
				return answered()
			}
			s.mu.Lock()
			s.sched.HoldKey(d.keyID, time.Now().Add(wait))
			s.mu.Unlock()
			continue
		case out.status == http.StatusBadRequest && so.ProviderErrorCode == 429 && d.site != d.host:
			s.m.t429.Add(1)
			s.mu.Lock()
			s.sched.HoldSite(d.keyID, d.site, time.Now().Add(s.cfg.SiteCooldown))
			s.mu.Unlock()
			return answered()
		default:
			return answered()
		}
	}
}

// admit queues the call's job and waits for its turn: "admitted" (its slots held until release), or why not.
func (s *Service) admit(ctx context.Context, job *fetch.Job, latest time.Time, requeue bool) string {
	w := &waiter{job: job, pass: job.Pass, ch: make(chan string, 1)}
	if !latest.IsZero() && !time.Now().Before(latest) {
		return "expired"
	}
	s.mu.Lock()
	switch {
	case s.closing:
		s.mu.Unlock()
		return "shutting_down"
	case !s.cancelled[job.Pass].IsZero():
		s.mu.Unlock()
		return "cancelled"
	case len(s.byPass[job.Pass]) >= s.cfg.MaxQueuedPerPass || s.sched.Queued() >= s.cfg.MaxQueued:
		s.mu.Unlock()
		return "queue_full"
	}
	if kc, ok := s.keyCaps[job.Key]; ok && time.Now().Before(kc.until) {
		s.mu.Unlock()
		return "key_capped"
	}
	job.Payload = w
	s.waiting[job.ID] = w
	if s.byPass[job.Pass] == nil {
		s.byPass[job.Pass] = map[string]*waiter{}
	}
	s.byPass[job.Pass][job.ID] = w
	if requeue {
		s.sched.Requeue(job)
	} else {
		s.sched.Submit(job)
	}
	s.mu.Unlock()
	s.wake()
	var expire <-chan time.Time
	if !latest.IsZero() {
		t := time.NewTimer(time.Until(latest))
		defer t.Stop()
		expire = t.C
	}
	select {
	case why := <-w.ch:
		return why
	case <-ctx.Done():
		return s.withdraw(w, "dropped")
	case <-expire:
		return s.withdraw(w, "expired")
	}
}

// withdraw takes w out of the queue; admitted meanwhile, its slots are given back unused.
func (s *Service) withdraw(w *waiter, why string) string {
	s.mu.Lock()
	if s.sched.Remove(w.job.ID, w.job.Key) {
		s.unwait(w)
		s.mu.Unlock()
		return why
	}
	s.mu.Unlock()
	got := <-w.ch
	if got == "admitted" {
		s.release(w.job)
		return why
	}
	return got
}

func (s *Service) release(job *fetch.Job) {
	s.mu.Lock()
	s.sched.Done(job)
	s.mu.Unlock()
	s.wake()
}

func (s *Service) coolDown(key string, ra float64) time.Duration {
	cool := s.cfg.Cooldown
	if ra >= 0 {
		if d := time.Duration(ra * float64(time.Second)); d > cool {
			cool = d
		}
	}
	if cool > s.cfg.MaxCooldown {
		cool = s.cfg.MaxCooldown
	}
	s.mu.Lock()
	s.sched.HoldKey(key, time.Now().Add(cool))
	s.mu.Unlock()
	s.log.Warn("a key cools down after rate limiting", "key", key, "seconds", cool.Seconds())
	return cool
}

func (s *Service) capKey(key string, body []byte) {
	s.mu.Lock()
	s.keyCaps[key] = keyCap{until: time.Now().Add(s.cfg.KeyCapPause), body: append([]byte(nil), body...)}
	n := s.takeOut(func(w *waiter) bool { return w.job.Key == key }, "key_capped")
	s.mu.Unlock()
	s.log.Warn("a key reached its monthly cap: paused", "key", key, "queued_answered", n)
}

// Cancel commits the pass's cancel in the ledger first (no send of it begins after), then drops its queued calls.
func (s *Service) Cancel(ctx context.Context, pass, reason string) (int, error) {
	if err := s.store.CancelPass(ctx, pass, reason); err != nil {
		return 0, err
	}
	s.mu.Lock()
	s.cancelled[pass] = time.Now()
	for p, at := range s.cancelled {
		if time.Since(at) > 24*time.Hour {
			delete(s.cancelled, p)
		}
	}
	n := s.takeOut(func(w *waiter) bool { return w.pass == pass }, "cancelled")
	s.mu.Unlock()
	s.log.Info("a pass is cancelled", "pass", pass, "queued_dropped", n)
	return n, nil
}

// Shutdown stops taking calls, drops the queued ones (they cost nothing), and waits for the sends out until ctx ends.
func (s *Service) Shutdown(ctx context.Context) error {
	s.mu.Lock()
	if !s.closing {
		s.closing = true
		s.takeOut(func(*waiter) bool { return true }, "shutting_down")
	}
	s.mu.Unlock()
	done := make(chan struct{})
	go func() { s.calls.Wait(); close(done) }()
	var err error
	select {
	case <-done:
	case <-ctx.Done():
		err = ctx.Err()
	}
	select {
	case <-s.stop:
	default:
		close(s.stop)
	}
	if s.spool.busy() {
		fctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
		s.spool.flush(fctx, s.store) //nolint:errcheck // what stays is replayed at the next start
		cancel()
	}
	return err
}

func (s *Service) finishSend(id int64, so ledger.SendOutcome) {
	if !s.spool.busy() {
		ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
		err := s.store.FinishSend(ctx, id, so)
		cancel()
		if err == nil {
			return
		}
		s.log.Error("the ledger did not take a send's outcome: spooled", "err", err.Error())
	}
	if err := s.spool.add(spoolEntry{Kind: "finish_send", SendID: id, Send: &so}); err != nil {
		s.log.Error("a send's outcome is lost to the ledger: the send stays unknown", "err", err.Error())
	}
}

func (s *Service) finishOp(ctx context.Context, opID, state string, status int, outcome string) (ledger.Totals, error) {
	if !s.spool.busy() {
		c, cancel := context.WithTimeout(ctx, 5*time.Second)
		t, err := s.store.FinishOp(c, opID, state, status, outcome)
		cancel()
		if err == nil {
			return t, nil
		}
		s.log.Error("the ledger did not take a call's end: spooled", "err", err.Error())
	}
	if err := s.spool.add(spoolEntry{Kind: "finish_op", OpID: opID, State: state, Status: status, Outcome: outcome}); err != nil {
		s.log.Error("a call's end is lost to the ledger: it is ended at the next start", "err", err.Error())
	}
	return ledger.Totals{}, errors.New("spooled")
}

// send makes one HTTP request of the call, within its timeout, and classifies a failure.
func (s *Service) send(d *derived, req *CallRequest) *sendOut {
	ctx, cancel := context.WithTimeout(context.Background(), d.timeout)
	defer cancel()
	var wrote atomic.Bool
	trace := &httptrace.ClientTrace{WroteRequest: func(httptrace.WroteRequestInfo) { wrote.Store(true) }}
	var body io.Reader
	if req.Body != "" {
		body = strings.NewReader(req.Body)
	}
	t0 := time.Now()
	hr, err := http.NewRequestWithContext(httptrace.WithClientTrace(ctx, trace), req.Method, req.URL, body)
	if err != nil {
		return &sendOut{terr: &TransportError{Class: "other", Message: "the request could not be made"}}
	}
	for k, v := range req.Headers {
		hr.Header.Set(k, v)
	}
	resp, err := s.client.Do(hr)
	if err != nil {
		el := time.Since(t0)
		return &sendOut{terr: classify(err, d, el, 0), wrote: wrote.Load(), ms: ms(el)}
	}
	defer resp.Body.Close()
	b, err := io.ReadAll(io.LimitReader(resp.Body, s.cfg.MaxResponse+1))
	el := time.Since(t0)
	out := &sendOut{status: resp.StatusCode, header: resp.Header, body: b, wrote: true, ms: ms(el)}
	if err != nil {
		out.terr = classify(err, d, el, len(b))
		out.body = nil
	} else if int64(len(b)) > s.cfg.MaxResponse {
		out.terr = &TransportError{Class: "body", Message: fmt.Sprintf("the answer is over %d bytes", s.cfg.MaxResponse), AfterMs: ms(el), Bytes: len(b)}
		out.body = nil
	}
	return out
}

// classify says what a send that got no (whole) answer met, in the words PHP's classifiers read (libcurl's, where they
// are known: a timeout, a host that does not resolve, a refused connection, a reset).
func classify(err error, d *derived, el time.Duration, bytes int) *TransportError {
	t := &TransportError{AfterMs: ms(el), Bytes: bytes}
	host, port := d.host, "443"
	if h, p, e := net.SplitHostPort(d.host); e == nil {
		host, port = h, p
	}
	var dnsErr *net.DNSError
	var opErr *net.OpError
	var netErr net.Error
	var certErr *tls.CertificateVerificationError
	var unknownAuth x509.UnknownAuthorityError
	switch {
	case errors.Is(err, context.DeadlineExceeded) || (errors.As(err, &netErr) && netErr.Timeout()):
		t.Class, t.Message = "timeout", fmt.Sprintf("Operation timed out after %d milliseconds with %d bytes received", el.Milliseconds(), bytes)
	case errors.As(err, &dnsErr):
		t.Class, t.Message = "dns", "Could not resolve host: "+host
	case errors.As(err, &certErr) || errors.As(err, &unknownAuth) || strings.Contains(err.Error(), "tls:"):
		t.Class, t.Message = "tls", "SSL connect error"
	case errors.As(err, &opErr) && opErr.Op == "dial":
		why := "Couldn't connect to server"
		if errors.Is(err, syscall.ECONNREFUSED) {
			why = "Connection refused"
		}
		t.Class, t.Message = "connect", fmt.Sprintf("Failed to connect to %s port %s: %s", host, port, why)
	case errors.Is(err, syscall.ECONNRESET) || strings.Contains(err.Error(), "connection reset"):
		t.Class, t.Message = "reset", "Recv failure: Connection reset by peer"
	case errors.Is(err, io.ErrUnexpectedEOF) || errors.Is(err, io.EOF) || strings.Contains(err.Error(), "EOF"):
		t.Class, t.Message = "reset", "Empty reply from server"
	default:
		t.Class, t.Message = "other", "the transport's send failed"
	}
	if bytes > 0 && t.Class != "timeout" {
		t.Class = "body"
	}
	return t
}

func flatHeaders(h http.Header) map[string]string {
	out := map[string]string{}
	for k, v := range h {
		if len(v) == 0 || strings.EqualFold(k, "Set-Cookie") {
			continue
		}
		out[k] = v[0]
	}
	return out
}

func ms(d time.Duration) float64 { return float64(d.Microseconds()) / 1000 }
