package schedule_test

import (
	"context"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"sync"
	"testing"
	"time"

	"scourjet/sjd/internal/ledger/ledgertest"
	"scourjet/sjd/internal/schedule"
)

var ctx = context.Background()

// fakeClock is a time the test moves.
type fakeClock struct {
	mu sync.Mutex
	t  time.Time
}

func (c *fakeClock) Now() time.Time      { c.mu.Lock(); defer c.mu.Unlock(); return c.t }
func (c *fakeClock) Set(t time.Time)     { c.mu.Lock(); c.t = t; c.mu.Unlock() }
func (c *fakeClock) Add(d time.Duration) { c.mu.Lock(); c.t = c.t.Add(d); c.mu.Unlock() }

// fakePHP is the PHP side: its schedules, and one start per occurrence remembered (as RefreshScheduling::start does).
type fakePHP struct {
	mu        sync.Mutex
	on        bool
	schedules []schedule.Schedule
	answer    func(dataset string) (string, error) // what a new occurrence becomes (started by default)
	starts    []string                             // the occurrences PHP was asked to start, in order
	started   map[string]schedule.Started          // what each became (PHP's memory)
}

func newPHP(on bool, s ...schedule.Schedule) *fakePHP {
	return &fakePHP{on: on, schedules: s, started: map[string]schedule.Started{}}
}

func (p *fakePHP) Schedules(context.Context) (schedule.Listing, error) {
	p.mu.Lock()
	defer p.mu.Unlock()
	return schedule.Listing{On: p.on, Schedules: append([]schedule.Schedule(nil), p.schedules...)}, nil
}

func (p *fakePHP) Start(_ context.Context, dataset, occurrence string) (schedule.Started, error) {
	p.mu.Lock()
	defer p.mu.Unlock()
	p.starts = append(p.starts, occurrence)
	if s, ok := p.started[occurrence]; ok {
		s.Already = true
		return s, nil
	}
	result := "started"
	if p.answer != nil {
		r, err := p.answer(dataset)
		if err != nil {
			return schedule.Started{}, err
		}
		result = r
	}
	s := schedule.Started{Result: result}
	if result == "started" {
		s.Search = "search-" + occurrence
	}
	p.started[occurrence] = s
	return s, nil
}

func (p *fakePHP) asked() []string {
	p.mu.Lock()
	defer p.mu.Unlock()
	return append([]string(nil), p.starts...)
}

func (p *fakePHP) set(f func(p *fakePHP)) { p.mu.Lock(); f(p); p.mu.Unlock() }

func must(t *testing.T, err error) {
	t.Helper()
	if err != nil {
		t.Fatal(err)
	}
}

func at(t *testing.T, s string) time.Time {
	t.Helper()
	v, err := time.Parse(time.RFC3339, s)
	must(t, err)
	return v
}

func newScheduler(t *testing.T, php schedule.PHP, clock schedule.Clock, owner string, store *schedule.Store) *schedule.Scheduler {
	t.Helper()
	return schedule.New(store, php, clock, schedule.Config{Owner: owner, Jitter: 10 * time.Minute, Lease: 5 * time.Minute, StartsPerTick: 4, MaxAttempts: 3, RetryBase: time.Minute})
}

func storeOf(t *testing.T) *schedule.Store {
	t.Helper()
	s := ledgertest.Store(t)
	return schedule.NewStore(s.Pool())
}

// ── slots ──

func TestSlotsAreDailyWeeklyOnMondaysMonthlyOnTheFirstInTheirTimezone(t *testing.T) {
	berlin, err := schedule.Location("Europe/Berlin")
	must(t, err)
	now := at(t, "2026-11-26T07:30:00Z") // a Thursday, 08:30 in Berlin (CET, +1)
	for _, c := range []struct {
		freq, clock string
		loc         *time.Location
		want        string
	}{
		{"daily", "06:00", berlin, "2026-11-26T05:00:00Z"},
		{"daily", "09:00", berlin, "2026-11-25T08:00:00Z"}, // not yet today: yesterday's
		{"weekly", "09:00", time.UTC, "2026-11-23T09:00:00Z"},
		{"weekly", "06:00", berlin, "2026-11-23T05:00:00Z"},
		{"monthly", "06:00", berlin, "2026-11-01T05:00:00Z"},
		{"monthly", "06:00", time.UTC, "2026-11-01T06:00:00Z"},
	} {
		got, ok := schedule.MostRecentSlot(c.freq, c.clock, c.loc, now)
		if !ok || !got.Equal(at(t, c.want)) {
			t.Errorf("%s %s %s: got %v, want %s", c.freq, c.clock, c.loc, got.UTC(), c.want)
		}
	}
	// On a Monday before its time: last Monday's. On the 1st before its time: last month's.
	if got, _ := schedule.MostRecentSlot("weekly", "09:00", time.UTC, at(t, "2026-11-30T08:59:00Z")); !got.Equal(at(t, "2026-11-23T09:00:00Z")) {
		t.Errorf("weekly before its time on a Monday: %v", got)
	}
	if got, _ := schedule.MostRecentSlot("monthly", "09:00", time.UTC, at(t, "2027-01-01T08:00:00Z")); !got.Equal(at(t, "2026-12-01T09:00:00Z")) {
		t.Errorf("monthly before its time on the 1st: %v", got)
	}
	if _, ok := schedule.MostRecentSlot("hourly", "09:00", time.UTC, now); ok {
		t.Error("an unknown frequency has no slot")
	}
}

func TestASlotTheClocksSkipRunsAtTheNextValidMinuteAndARepeatedOneOnce(t *testing.T) {
	berlin, err := schedule.Location("Europe/Berlin")
	must(t, err)
	// 2027-03-28: Berlin goes from 02:00 CET to 03:00 CEST; 02:30 does not exist that day.
	got, _ := schedule.MostRecentSlot("daily", "02:30", berlin, at(t, "2027-03-28T04:00:00Z"))
	if !got.Equal(at(t, "2027-03-28T01:00:00Z")) || got.In(berlin).Format("15:04") != "03:00" {
		t.Fatalf("the gap's slot: %v (%s), want 03:00 CEST", got.UTC(), got.In(berlin).Format("15:04 MST"))
	}
	// 2026-10-25: Berlin goes from 03:00 CEST back to 02:00 CET; 02:30 happens twice. Ticks across both make one occurrence.
	store := storeOf(t)
	clock := &fakeClock{t: at(t, "2026-10-25T00:20:00Z")} // 02:20 CEST
	php := newPHP(true, schedule.Schedule{Dataset: "ds1", Workspace: "w", Frequency: "daily", Time: "02:30", Timezone: "Europe/Berlin", LastRunAt: "2026-10-24T00:30:00Z"})
	s := schedule.New(store, php, clock, schedule.Config{Owner: "a", Jitter: -1})
	for i := 0; i < 16; i++ { // to 03:00 CET, ten-minute ticks
		_, err := s.Tick(ctx)
		must(t, err)
		clock.Add(10 * time.Minute)
	}
	if a := php.asked(); len(a) != 1 {
		t.Fatalf("the repeated 02:30 started %d times: %v", len(a), a)
	}
}

// ── occurrences ──

func TestADueSlotStartsOnceAfterItsJitterAndACoveredSlotNever(t *testing.T) {
	store := storeOf(t)
	clock := &fakeClock{t: at(t, "2026-11-30T09:00:30Z")} // just past Monday 09:00
	php := newPHP(true,
		schedule.Schedule{Dataset: "due", Workspace: "w", Frequency: "weekly", Time: "09:00", LastRunAt: "2026-11-23T09:04:00Z"},
		schedule.Schedule{Dataset: "covered", Workspace: "w", Frequency: "weekly", Time: "09:00", LastRunAt: "2026-11-30T09:00:10Z"})
	s := newScheduler(t, php, clock, "a", store)
	jitter := schedule.JitterOf("due", at(t, "2026-11-30T09:00:00Z"), 10*time.Minute)

	r, err := s.Tick(ctx)
	must(t, err)
	if r.Created != 1 {
		t.Fatalf("created %d occurrences, want 1 (the covered slot has none)", r.Created)
	}
	if jitter > 30*time.Second && len(php.asked()) != 0 {
		t.Fatalf("started before its jitter (%v) passed", jitter)
	}
	clock.Set(at(t, "2026-11-30T09:00:00Z").Add(jitter))
	for i := 0; i < 3; i++ {
		_, err := s.Tick(ctx)
		must(t, err)
		clock.Add(time.Minute)
	}
	if a := php.asked(); len(a) != 1 || a[0] != "due:2026-11-30T09:00:00Z" {
		t.Fatalf("starts %v, want the one occurrence once", a)
	}
	o, err := store.Get(ctx, "due:2026-11-30T09:00:00Z")
	must(t, err)
	if o.State != "started" || o.SearchID != "search-due:2026-11-30T09:00:00Z" || o.Attempts != 1 {
		t.Fatalf("occurrence %+v", o)
	}
	// The jitter spreads slots, the same for a slot every time.
	if schedule.JitterOf("due", at(t, "2026-11-30T09:00:00Z"), 10*time.Minute) != jitter || jitter >= 10*time.Minute {
		t.Fatal("the jitter is not the slot's own, within its bound")
	}
}

func TestAfterDowntimeOneCatchUpRunNotOnePerMissedSlot(t *testing.T) {
	store := storeOf(t)
	clock := &fakeClock{t: at(t, "2026-11-30T12:00:00Z")}
	// Daily, last run three weeks ago: one occurrence, today's.
	php := newPHP(true, schedule.Schedule{Dataset: "d", Workspace: "w", Frequency: "daily", Time: "06:00", LastRunAt: "2026-11-09T06:00:00Z"})
	s := schedule.New(store, php, clock, schedule.Config{Owner: "a", Jitter: -1})
	for i := 0; i < 5; i++ {
		_, err := s.Tick(ctx)
		must(t, err)
		clock.Add(time.Minute)
	}
	all, err := store.List(ctx, "d")
	must(t, err)
	if len(all) != 1 || all[0].ID != "d:2026-11-30T06:00:00Z" || len(php.asked()) != 1 {
		t.Fatalf("occurrences %+v, starts %v", all, php.asked())
	}
}

func TestTwoSchedulersOnOneDatabaseStartAnOccurrenceOnce(t *testing.T) {
	store := storeOf(t)
	clock := &fakeClock{t: at(t, "2026-11-30T10:00:00Z")}
	var scheds []schedule.Schedule
	for i := 0; i < 12; i++ {
		scheds = append(scheds, schedule.Schedule{Dataset: fmt.Sprintf("d%02d", i), Workspace: fmt.Sprintf("w%d", i%3), Frequency: "daily", Time: "06:00"})
	}
	php := newPHP(true, scheds...)
	a := schedule.New(store, php, clock, schedule.Config{Owner: "a", Jitter: -1, StartsPerTick: 3})
	b := schedule.New(store, php, clock, schedule.Config{Owner: "b", Jitter: -1, StartsPerTick: 3})
	for round := 0; round < 4; round++ {
		var wg sync.WaitGroup
		for _, s := range []*schedule.Scheduler{a, b, a, b} {
			wg.Add(1)
			go func(s *schedule.Scheduler) { defer wg.Done(); _, err := s.Tick(ctx); must(t, err) }(s)
		}
		wg.Wait()
		clock.Add(time.Minute)
	}
	seen := map[string]int{}
	for _, o := range php.asked() {
		seen[o]++
	}
	if len(seen) != 12 {
		t.Fatalf("%d of 12 occurrences started", len(seen))
	}
	for o, n := range seen {
		if n != 1 {
			t.Fatalf("%s asked %d times", o, n)
		}
	}
}

func TestStartsTakeTurnsBetweenWorkspaces(t *testing.T) {
	store := storeOf(t)
	clock := &fakeClock{t: at(t, "2026-11-30T10:00:00Z")}
	var scheds []schedule.Schedule
	for i := 0; i < 6; i++ {
		scheds = append(scheds, schedule.Schedule{Dataset: fmt.Sprintf("big%d", i), Workspace: "big", Frequency: "daily", Time: "06:00"})
	}
	scheds = append(scheds, schedule.Schedule{Dataset: "small0", Workspace: "small", Frequency: "daily", Time: "06:00"},
		schedule.Schedule{Dataset: "small1", Workspace: "small", Frequency: "daily", Time: "06:00"})
	php := newPHP(true, scheds...)
	s := schedule.New(store, php, clock, schedule.Config{Owner: "a", Jitter: -1, StartsPerTick: 4})
	r, err := s.Tick(ctx)
	must(t, err)
	small := 0
	for _, o := range php.asked() {
		if o[:5] == "small" {
			small++
		}
	}
	if r.Started != 4 || small != 2 {
		t.Fatalf("the first tick started %d, %d of the small workspace's: %v", r.Started, small, php.asked())
	}
}

func TestAnActiveSearchIsSkippedAndAFailedStartIsRetriedThenGivenUp(t *testing.T) {
	store := storeOf(t)
	clock := &fakeClock{t: at(t, "2026-11-30T10:00:00Z")}
	php := newPHP(true, schedule.Schedule{Dataset: "busy", Workspace: "w", Frequency: "daily", Time: "06:00"},
		schedule.Schedule{Dataset: "broken", Workspace: "w", Frequency: "daily", Time: "06:00"})
	php.answer = func(d string) (string, error) {
		if d == "busy" {
			return "active", nil
		}
		return "", errors.New("PHP fatal error")
	}
	s := newScheduler(t, php, clock, "a", store)
	_, err := s.Tick(ctx)
	must(t, err)
	busy, err := store.Get(ctx, "busy:2026-11-30T06:00:00Z")
	must(t, err)
	if busy.State != "skipped" || busy.Result != "active" {
		t.Fatalf("busy: %+v", busy)
	}
	broken, err := store.Get(ctx, "broken:2026-11-30T06:00:00Z")
	must(t, err)
	if broken.State != "due" || !broken.RunAfter.Equal(at(t, "2026-11-30T10:01:00Z")) || broken.Error != "PHP fatal error" {
		t.Fatalf("broken after one try: %+v", broken)
	}
	// Not before its retry; then a minute, two minutes later; the third try fails it for good.
	_, err = s.Tick(ctx)
	must(t, err)
	if n := len(php.asked()); n != 2 {
		t.Fatalf("retried before its time: %v", php.asked())
	}
	for i := 0; i < 6; i++ {
		clock.Add(time.Minute)
		_, err := s.Tick(ctx)
		must(t, err)
	}
	broken, err = store.Get(ctx, "broken:2026-11-30T06:00:00Z")
	must(t, err)
	if broken.State != "failed" || broken.Attempts != 3 {
		t.Fatalf("broken after its tries: %+v", broken)
	}
	if n := len(php.asked()); n != 4 { // busy once, broken three times
		t.Fatalf("asked %v", php.asked())
	}
}

func TestALeaseThatRanOutIsTakenOverAndPHPStartsTheOccurrenceOnce(t *testing.T) {
	store := storeOf(t)
	clock := &fakeClock{t: at(t, "2026-11-30T10:00:00Z")}
	php := newPHP(true, schedule.Schedule{Dataset: "d", Workspace: "w", Frequency: "daily", Time: "06:00"})
	// Scheduler a asked PHP and died before writing the answer: its occurrence stays leased.
	_, err := store.Ensure(ctx, schedule.Occurrence{ID: "d:2026-11-30T06:00:00Z", Dataset: "d", Workspace: "w", Slot: at(t, "2026-11-30T06:00:00Z"),
		DueAt: at(t, "2026-11-30T06:00:00Z")}, clock.Now())
	must(t, err)
	taken, err := store.Claim(ctx, "a", 4, 5*time.Minute, clock.Now())
	must(t, err)
	if len(taken) != 1 {
		t.Fatalf("taken %d", len(taken))
	}
	_, err = php.Start(ctx, "d", taken[0].ID)
	must(t, err)

	b := newScheduler(t, php, clock, "b", store)
	_, err = b.Tick(ctx)
	must(t, err)
	if len(php.asked()) != 1 {
		t.Fatal("taken over while a's lease holds")
	}
	clock.Add(6 * time.Minute)
	r, err := b.Tick(ctx)
	must(t, err)
	o, err := store.Get(ctx, taken[0].ID)
	must(t, err)
	if r.Started != 1 || o.State != "started" || o.Generation != 2 || len(php.asked()) != 2 {
		t.Fatalf("after the lease ran out: report %+v, occurrence %+v, asked %v", r, o, php.asked())
	}
	// PHP remembered the occurrence: one refresh, answered again.
	if s := php.started[taken[0].ID]; s.Search != "search-"+taken[0].ID {
		t.Fatalf("PHP's memory %+v", s)
	}
	// a's late answer is refused: b's stands.
	if err := store.Finish(ctx, taken[0].ID, taken[0].Generation, "failed", "", "", "late", clock.Now()); !errors.Is(err, schedule.ErrStale) {
		t.Fatalf("a stale answer was written: %v", err)
	}
}

func TestAChangedOrRemovedScheduleEndsItsOccurrenceNotStartedYet(t *testing.T) {
	store := storeOf(t)
	clock := &fakeClock{t: at(t, "2026-11-30T09:00:30Z")}
	php := newPHP(true, schedule.Schedule{Dataset: "d", Workspace: "w", Frequency: "weekly", Time: "09:00", LastRunAt: "2026-11-23T09:01:00Z"},
		schedule.Schedule{Dataset: "e", Workspace: "w", Frequency: "weekly", Time: "09:00", LastRunAt: "2026-11-23T09:01:00Z"})
	s := schedule.New(store, php, clock, schedule.Config{Owner: "a", Jitter: time.Hour})
	_, err := s.Tick(ctx) // both occurrences wait for their jitter
	must(t, err)
	php.set(func(p *fakePHP) {
		p.schedules = []schedule.Schedule{{Dataset: "d", Workspace: "w", Frequency: "weekly", Time: "06:00", LastRunAt: "2026-11-23T09:01:00Z"}}
	})
	r, err := s.Tick(ctx)
	must(t, err)
	if r.Superseded != 2 {
		t.Fatalf("superseded %d, want the 09:00 occurrences of the changed and the removed schedules", r.Superseded)
	}
	for _, id := range []string{"d:2026-11-30T09:00:00Z", "e:2026-11-30T09:00:00Z"} {
		o, err := store.Get(ctx, id)
		must(t, err)
		if o.State != "superseded" {
			t.Fatalf("%s: %s", id, o.State)
		}
	}
}

func TestARunThePersonStartedBeforeTheJitterPassedEndsThePendingOccurrence(t *testing.T) {
	store := storeOf(t)
	clock := &fakeClock{t: at(t, "2026-11-30T09:00:30Z")}
	php := newPHP(true, schedule.Schedule{Dataset: "d", Workspace: "w", Frequency: "weekly", Time: "09:00", LastRunAt: "2026-11-23T09:01:00Z"})
	s := schedule.New(store, php, clock, schedule.Config{Owner: "a", Jitter: time.Hour})
	_, err := s.Tick(ctx)
	must(t, err)
	// The person pressed Find more at 09:02: that run covers the slot.
	php.set(func(p *fakePHP) { p.schedules[0].LastRunAt = "2026-11-30T09:02:00Z" })
	clock.Set(at(t, "2026-11-30T10:30:00Z"))
	r, err := s.Tick(ctx)
	must(t, err)
	if r.Superseded != 1 || len(php.asked()) != 0 {
		t.Fatalf("report %+v, asked %v: a covered slot started a second refresh", r, php.asked())
	}
}

func TestWhileTheSwitchIsOffNothingIsRecordedOrStarted(t *testing.T) {
	store := storeOf(t)
	clock := &fakeClock{t: at(t, "2026-11-30T10:00:00Z")}
	php := newPHP(false, schedule.Schedule{Dataset: "d", Workspace: "w", Frequency: "daily", Time: "06:00"})
	s := newScheduler(t, php, clock, "a", store)
	r, err := s.Tick(ctx)
	must(t, err)
	all, err := store.List(ctx, "")
	must(t, err)
	if r.On || len(all) != 0 || len(php.asked()) != 0 {
		t.Fatalf("off: report %+v, occurrences %d, asked %v", r, len(all), php.asked())
	}
}

func TestOldEndedOccurrencesArePruned(t *testing.T) {
	store := storeOf(t)
	clock := &fakeClock{t: at(t, "2026-11-30T10:00:00Z")}
	php := newPHP(true, schedule.Schedule{Dataset: "d", Workspace: "w", Frequency: "daily", Time: "06:00"})
	s := schedule.New(store, php, clock, schedule.Config{Owner: "a", Jitter: -1})
	_, err := s.Tick(ctx)
	must(t, err)
	n, err := store.Prune(ctx, 30*24*time.Hour, clock.Now().Add(31*24*time.Hour))
	must(t, err)
	if n != 1 {
		t.Fatalf("pruned %d", n)
	}
}

// ── the PHP command ──

func TestTheCommandReadsPHPsLastLineAndItsErrors(t *testing.T) {
	dir := t.TempDir()
	script := filepath.Join(dir, "refresh.sh")
	must(t, os.WriteFile(script, []byte(`#!/bin/sh
case "$1" in
  schedules) echo "a warning first"; echo '{"on":true,"schedules":[{"dataset":"d","workspace":"w","frequency":"daily","time":"06:00","timezone":"Europe/Berlin","last_run_at":null,"active":false}]}' ;;
  start) if [ "$2" = "--dataset=bad" ]; then echo '{"error":"RuntimeException: Dataset not found: bad"}'; exit 1; fi
         echo "{\"result\":\"started\",\"search\":\"s1\",\"dataset\":\"${2#--dataset=}\",\"occurrence\":\"${3#--occurrence=}\"}" ;;
esac
`), 0o755))
	c := schedule.NewCommand(script)
	l, err := c.Schedules(ctx)
	must(t, err)
	if !l.On || len(l.Schedules) != 1 || l.Schedules[0].Timezone != "Europe/Berlin" {
		t.Fatalf("listing %+v", l)
	}
	s, err := c.Start(ctx, "d", "d:2026-11-30T05:00:00Z")
	must(t, err)
	if s.Result != "started" || s.Search != "s1" {
		t.Fatalf("started %+v", s)
	}
	if _, err := c.Start(ctx, "bad", "x"); err == nil || err.Error() != "RuntimeException: Dataset not found: bad" {
		t.Fatalf("a PHP error: %v", err)
	}
}
