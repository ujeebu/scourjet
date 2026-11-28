// Package schedule is ScourJet's scheduler of refreshes (Go step 5, the parked refresh_core): inside the Go service, it
// decides when each dataset's schedule comes due and asks PHP to start its refresh, once.
//
// Go owns the mechanics: the slots (daily, weekly on Mondays, monthly on the 1st, at HH:MM in the schedule's IANA timezone;
// slots.go), a jitter per slot so many schedules at one time do not start at once, an occurrence row per slot in Postgres
// (store.go) taken with a lease so two schedulers never start one twice, retries with a back-off, fairness between
// workspaces, and a log line for each decision. PHP keeps the meaning, through bin/scourjet-refresh.php (PHP): which
// datasets have a schedule and whether one may start now (a search active or waiting for its person is skipped), how a
// refresh starts (the search loop: the pass caps per server and account, the limits, the approvals), what it costs. PHP
// is told the occurrence id and remembers it, so an occurrence asked twice (a lost answer, a lease taken over) is one refresh.
//
// Only the most recent slot of each schedule is looked at: after downtime, one catch-up run, never one per missed slot. A
// slot the dataset's last run (manual or scheduled) already covers is not due. While PHP says the switch is off, nothing
// is started: the cron scheduler (bin/scourjet-scheduler.php) keeps the schedules, as before.
package schedule

import (
	"context"
	"crypto/sha256"
	"encoding/binary"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"sync"
	"time"
)

// Clock is the time the scheduler reads (a fake one in tests).
type Clock interface{ Now() time.Time }

// RealClock is the wall clock.
type RealClock struct{}

// Now is time.Now.
func (RealClock) Now() time.Time { return time.Now() }

// Schedule is one dataset's schedule as PHP says it.
type Schedule struct {
	Dataset   string `json:"dataset"`
	Workspace string `json:"workspace"`
	Frequency string `json:"frequency"`
	Time      string `json:"time"`
	Timezone  string `json:"timezone"`
	LastRunAt string `json:"last_run_at"`
	Active    bool   `json:"active"`
}

// Listing is PHP's answer to `schedules`: whether the switch is on, and the schedules that are.
type Listing struct {
	On        bool       `json:"on"`
	Schedules []Schedule `json:"schedules"`
}

// Started is PHP's answer to `start`: started, active, busy, llm_budget or disabled, with the search it started.
type Started struct {
	Result  string `json:"result"`
	Search  string `json:"search"`
	Already bool   `json:"already"`
}

// PHP is the PHP side of the scheduler.
type PHP interface {
	Schedules(ctx context.Context) (Listing, error)
	Start(ctx context.Context, dataset, occurrence string) (Started, error)
}

// Config is the scheduler's settings; zero values take the defaults.
type Config struct {
	Owner         string        // who holds a lease (host:pid)
	Jitter        time.Duration // a slot starts up to this much after it, the same delay for a slot every time (default 10m)
	Lease         time.Duration // how long a taken occurrence is held before another scheduler may take it (default 5m)
	StartsPerTick int           // occurrences started a tick at most (default 4)
	MaxAttempts   int           // tries before an occurrence fails (default 5)
	RetryBase     time.Duration // the first retry's wait; doubled each try, at most an hour (default 1m)
	Logger        *slog.Logger
}

func (c Config) withDefaults() Config {
	if c.Jitter < 0 {
		c.Jitter = 0
	} else if c.Jitter == 0 {
		c.Jitter = 10 * time.Minute
	}
	if c.Lease <= 0 {
		c.Lease = 5 * time.Minute
	}
	if c.StartsPerTick <= 0 {
		c.StartsPerTick = 4
	}
	if c.MaxAttempts <= 0 {
		c.MaxAttempts = 5
	}
	if c.RetryBase <= 0 {
		c.RetryBase = time.Minute
	}
	if c.Owner == "" {
		c.Owner = "sjtransport"
	}
	if c.Logger == nil {
		c.Logger = slog.New(slog.NewTextHandler(io.Discard, nil))
	}
	return c
}

// Scheduler decides and starts the refreshes due.
type Scheduler struct {
	store *Store
	php   PHP
	clock Clock
	cfg   Config
	mu    sync.Mutex // one tick at a time per scheduler (another scheduler may tick at once: the leases keep them apart)
	off   bool       // the switch was off at the last tick (said once when it turns)
}

// New is a scheduler over store, asking php, on clock.
func New(store *Store, php PHP, clock Clock, cfg Config) *Scheduler {
	if clock == nil {
		clock = RealClock{}
	}
	return &Scheduler{store: store, php: php, clock: clock, cfg: cfg.withDefaults()}
}

// Report is what one tick did.
type Report struct {
	On         bool
	Schedules  int
	Created    int
	Superseded int64
	Started    int
	Skipped    int
	Retried    int
	Failed     int
	Stale      int
}

// OccurrenceID is a slot's occurrence id: the dataset and the slot in UTC.
func OccurrenceID(dataset string, slot time.Time) string {
	return dataset + ":" + slot.UTC().Format(time.RFC3339)
}

// JitterOf is a slot's delay: the same for the same dataset and slot, so every scheduler agrees, spread over [0, max).
func JitterOf(dataset string, slot time.Time, max time.Duration) time.Duration {
	if max <= 0 {
		return 0
	}
	h := sha256.Sum256([]byte(OccurrenceID(dataset, slot)))
	return time.Duration(binary.BigEndian.Uint64(h[:8]) % uint64(max))
}

// Tick reads the schedules, records the occurrences that came due, and starts those whose time has come.
func (s *Scheduler) Tick(ctx context.Context) (Report, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	now := s.clock.Now()
	var r Report
	listing, err := s.php.Schedules(ctx)
	if err != nil {
		s.cfg.Logger.Warn("schedules: PHP did not answer", "err", err.Error())
		return r, err
	}
	r.On = listing.On
	if !listing.On {
		if !s.off {
			s.cfg.Logger.Info("schedules: refresh_core is off, the cron scheduler keeps the schedules")
		}
		s.off = true
		return r, nil
	}
	if s.off {
		s.cfg.Logger.Info("schedules: refresh_core is on, this scheduler starts the refreshes")
	}
	s.off = false
	r.Schedules = len(listing.Schedules)

	// 1. The occurrence of each schedule's most recent slot, unless its last run covers it; earlier ones not started end.
	names := make([]string, 0, len(listing.Schedules))
	for _, sc := range listing.Schedules {
		names = append(names, sc.Dataset)
		loc, err := Location(sc.Timezone)
		if err != nil {
			s.cfg.Logger.Warn("schedule: unknown timezone, UTC used", "dataset", sc.Dataset, "timezone", sc.Timezone)
			loc = time.UTC
		}
		slot, ok := MostRecentSlot(sc.Frequency, sc.Time, loc, now)
		if !ok {
			s.cfg.Logger.Warn("schedule: unknown frequency", "dataset", sc.Dataset, "frequency", sc.Frequency)
			continue
		}
		// A slot its last run covers (a run the person started since it came due) has nothing pending; else only its own.
		isCovered := covered(sc.LastRunAt, slot)
		keep := slot
		if isCovered {
			keep = time.Time{}
		}
		n, err := s.store.Supersede(ctx, sc.Dataset, keep, now)
		if err != nil {
			return r, err
		}
		r.Superseded += n
		if isCovered {
			continue
		}
		due := slot.Add(JitterOf(sc.Dataset, slot, s.cfg.Jitter))
		o := Occurrence{ID: OccurrenceID(sc.Dataset, slot), Dataset: sc.Dataset, Workspace: sc.Workspace, Slot: slot, DueAt: due}
		created, err := s.store.Ensure(ctx, o, now)
		if err != nil {
			return r, err
		}
		if created {
			r.Created++
			s.cfg.Logger.Info("schedule: occurrence due", "occurrence", o.ID, "workspace", sc.Workspace, "slot", slot.UTC().Format(time.RFC3339),
				"local", slot.Format("2006-01-02 15:04 MST"), "starts_at", due.UTC().Format(time.RFC3339))
		}
	}
	n, err := s.store.SupersedeAllBut(ctx, names, now)
	if err != nil {
		return r, err
	}
	r.Superseded += n

	// 2. The occurrences whose time has come, taken under a lease, fairly between workspaces, a few a tick.
	taken, err := s.store.Claim(ctx, s.cfg.Owner, s.cfg.StartsPerTick, s.cfg.Lease, now)
	if err != nil {
		return r, err
	}
	for _, o := range taken {
		s.start(ctx, o, &r)
	}
	return r, nil
}

// start asks PHP to start one taken occurrence and records what it became.
func (s *Scheduler) start(ctx context.Context, o Occurrence, r *Report) {
	log := s.cfg.Logger.With("occurrence", o.ID, "workspace", o.Workspace, "attempt", o.Attempts)
	ans, err := s.php.Start(ctx, o.Dataset, o.ID)
	now := s.clock.Now()
	var werr error
	switch {
	case err != nil && o.Attempts >= s.cfg.MaxAttempts:
		werr = s.store.Finish(ctx, o.ID, o.Generation, "failed", "", "", err.Error(), now)
		if werr == nil {
			r.Failed++
			log.Warn("schedule: refresh not started, given up", "err", err.Error())
		}
	case err != nil:
		wait := s.cfg.RetryBase << min(o.Attempts-1, 6)
		wait = min(wait, time.Hour)
		werr = s.store.Retry(ctx, o.ID, o.Generation, now.Add(wait), err.Error(), now)
		if werr == nil {
			r.Retried++
			log.Warn("schedule: refresh not started, tried again later", "err", err.Error(), "retry_in", wait.String())
		}
	case ans.Result == "started":
		werr = s.store.Finish(ctx, o.ID, o.Generation, "started", ans.Result, ans.Search, "", now)
		if werr == nil {
			r.Started++
			log.Info("schedule: refresh started", "search", ans.Search, "already", ans.Already)
		}
	default:
		werr = s.store.Finish(ctx, o.ID, o.Generation, "skipped", ans.Result, "", "", now)
		if werr == nil {
			r.Skipped++
			log.Info("schedule: refresh skipped", "why", ans.Result)
		}
	}
	if errors.Is(werr, ErrStale) {
		r.Stale++
		log.Warn("schedule: another scheduler took the occurrence over; its answer stands")
	} else if werr != nil {
		log.Warn("schedule: the occurrence's answer was not written; its lease runs out and it is taken again", "err", werr.Error())
	}
}

// Run ticks every `every` until ctx ends; a tick that fails is said and the next one goes on. A first tick at once.
func (s *Scheduler) Run(ctx context.Context, every time.Duration) {
	if every <= 0 {
		every = time.Minute
	}
	tick := func() {
		c, cancel := context.WithTimeout(ctx, every+2*time.Minute)
		defer cancel()
		if r, err := s.Tick(c); err == nil && (r.Created+r.Started+r.Skipped+r.Retried+r.Failed > 0 || r.Superseded > 0) {
			s.cfg.Logger.Info("schedule: tick", "schedules", r.Schedules, "created", r.Created, "started", r.Started, "skipped", r.Skipped,
				"retried", r.Retried, "failed", r.Failed, "superseded", r.Superseded)
		}
	}
	tick()
	t := time.NewTicker(every)
	defer t.Stop()
	for {
		select {
		case <-ctx.Done():
			return
		case <-t.C:
			tick()
		}
	}
}

// covered says whether the dataset's last run (an RFC 3339 time, "" none) started at or after the slot.
func covered(lastRunAt string, slot time.Time) bool {
	if lastRunAt == "" {
		return false
	}
	for _, layout := range []string{time.RFC3339Nano, time.RFC3339, "2006-01-02T15:04:05-0700", "2006-01-02 15:04:05"} {
		if t, err := time.Parse(layout, lastRunAt); err == nil {
			return !t.Before(slot)
		}
	}
	return false
}

// errString is a PHP failure's words, short.
func errString(prefix string, out []byte) error {
	s := string(out)
	if len(s) > 400 {
		s = s[:400]
	}
	return fmt.Errorf("%s: %s", prefix, s)
}
