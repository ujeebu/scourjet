package fetch

import (
	"testing"
	"time"
)

var t0 = time.Unix(1_800_000_000, 0)

func at(s float64) time.Time { return t0.Add(time.Duration(s * float64(time.Second))) }

func ids(js []*Job) []string {
	out := []string{}
	for _, j := range js {
		out = append(out, j.ID)
	}
	return out
}

func eq(t *testing.T, got, want []string) {
	t.Helper()
	if len(got) != len(want) {
		t.Fatalf("got %v, want %v", got, want)
	}
	for i := range got {
		if got[i] != want[i] {
			t.Fatalf("got %v, want %v", got, want)
		}
	}
}

func TestStartsAreSpacedByTheKeysRate(t *testing.T) {
	s := NewScheduler(Same(Limits{RatePerSec: 2, InFlight: 10}))
	for _, id := range []string{"a", "b", "c"} {
		s.Submit(&Job{ID: id, Key: "k"})
	}
	start, wake := s.Dispatch(at(0))
	eq(t, ids(start), []string{"a"})
	if !wake.Equal(at(0.5)) {
		t.Fatalf("next start at %v, want +0.5 s", wake.Sub(t0))
	}
	start, _ = s.Dispatch(at(0.4))
	eq(t, ids(start), nil)
	start, _ = s.Dispatch(at(0.5))
	eq(t, ids(start), []string{"b"})
}

func TestNoMoreThanTheInFlightCapUntilOneIsDone(t *testing.T) {
	s := NewScheduler(Same(Limits{InFlight: 2}))
	jobs := []*Job{{ID: "a", Key: "k"}, {ID: "b", Key: "k"}, {ID: "c", Key: "k"}}
	for _, j := range jobs {
		s.Submit(j)
	}
	start, wake := s.Dispatch(at(0))
	eq(t, ids(start), []string{"a", "b"})
	if !wake.IsZero() {
		t.Fatal("waits on a slot, not on time")
	}
	s.Done(jobs[0])
	start, _ = s.Dispatch(at(1))
	eq(t, ids(start), []string{"c"})
	if s.InFlight("k") != 2 || s.Queued() != 0 {
		t.Fatalf("in flight %d, queued %d", s.InFlight("k"), s.Queued())
	}
}

func TestDemandGoesBeforePrefetchAndAPromotedPrefetchJumpsAhead(t *testing.T) {
	s := NewScheduler(Same(Limits{InFlight: 1}))
	s.Submit(&Job{ID: "p1", Key: "k", Class: Prefetch, Pass: "x"})
	s.Submit(&Job{ID: "p2", Key: "k", Class: Prefetch, Pass: "x"})
	s.Submit(&Job{ID: "d1", Key: "k", Class: Demand, Pass: "x"})
	start, _ := s.Dispatch(at(0))
	eq(t, ids(start), []string{"d1"})
	s.Done(start[0])
	if !s.Promote("p2", "k") {
		t.Fatal("p2 is queued")
	}
	start, _ = s.Dispatch(at(1))
	eq(t, ids(start), []string{"p2"})
	if start[0].Class != Demand {
		t.Fatal("promoted to demand")
	}
	if s.Promote("p2", "k") {
		t.Fatal("p2 is out: nothing to promote")
	}
}

func TestThePassesOfAKeyTakeTurns(t *testing.T) {
	s := NewScheduler(Same(Limits{}))
	for _, id := range []string{"a1", "a2", "a3"} {
		s.Submit(&Job{ID: id, Key: "k", Pass: "a"})
	}
	s.Submit(&Job{ID: "b1", Key: "k", Pass: "b"})
	start, _ := s.Dispatch(at(0))
	eq(t, ids(start), []string{"a1", "b1", "a2", "a3"})
}

func TestASpacedSiteLetsAnotherSiteGoFirst(t *testing.T) {
	s := NewScheduler(Same(Limits{SiteSpacing: 250 * time.Millisecond}))
	s.Submit(&Job{ID: "a1", Key: "k", Site: "a.test"})
	s.Submit(&Job{ID: "a2", Key: "k", Site: "a.test"})
	s.Submit(&Job{ID: "b1", Key: "k", Site: "b.test"})
	start, wake := s.Dispatch(at(0))
	eq(t, ids(start), []string{"a1", "b1"})
	if !wake.Equal(at(0.25)) {
		t.Fatalf("a2 at %v, want +0.25 s", wake.Sub(t0))
	}
	start, _ = s.Dispatch(at(0.25))
	eq(t, ids(start), []string{"a2"})
}

func TestASitesInFlightCap(t *testing.T) {
	s := NewScheduler(Same(Limits{SiteInFlight: 1}))
	a1 := &Job{ID: "a1", Key: "k", Site: "a.test"}
	s.Submit(a1)
	s.Submit(&Job{ID: "a2", Key: "k", Site: "a.test"})
	start, _ := s.Dispatch(at(0))
	eq(t, ids(start), []string{"a1"})
	s.Done(a1)
	start, _ = s.Dispatch(at(0))
	eq(t, ids(start), []string{"a2"})
}

func TestKeysHaveLimitsOfTheirOwn(t *testing.T) {
	s := NewScheduler(func(k string) Limits {
		if k == "slow" {
			return Limits{RatePerSec: 1}
		}
		return Limits{}
	})
	for _, id := range []string{"s1", "s2"} {
		s.Submit(&Job{ID: id, Key: "slow"})
	}
	for _, id := range []string{"f1", "f2"} {
		s.Submit(&Job{ID: id, Key: "fast"})
	}
	start, _ := s.Dispatch(at(0))
	eq(t, ids(start), []string{"s1", "f1", "f2"})
}

func TestAccountsTakeTurnsBeforeTheirPasses(t *testing.T) {
	// Account a has three passes with two requests each, account b one pass: b is not starved behind a's passes.
	s := NewScheduler(Same(Limits{InFlight: 1}))
	for _, p := range []string{"a1", "a2", "a3"} {
		s.Submit(&Job{ID: p + "-1", Key: "k", Account: "a", Pass: p})
		s.Submit(&Job{ID: p + "-2", Key: "k", Account: "a", Pass: p})
	}
	s.Submit(&Job{ID: "b1-1", Key: "k", Account: "b", Pass: "b1"})
	s.Submit(&Job{ID: "b1-2", Key: "k", Account: "b", Pass: "b1"})
	var order []string
	for i := 0; i < 8; i++ {
		start, _ := s.Dispatch(at(float64(i)))
		if len(start) != 1 {
			t.Fatalf("step %d started %v", i, ids(start))
		}
		order = append(order, start[0].ID)
		s.Done(start[0])
	}
	eq(t, order, []string{"a1-1", "b1-1", "a2-1", "b1-2", "a3-1", "a1-2", "a2-2", "a3-2"})
}

func TestAKindAtItsCapLetsAnotherKindGo(t *testing.T) {
	s := NewScheduler(Same(Limits{KindInFlight: map[string]int{"search": 1, "pages": 2}}))
	s.Submit(&Job{ID: "s1", Key: "k", Kind: "search", Pass: "x"})
	s.Submit(&Job{ID: "s2", Key: "k", Kind: "search", Pass: "x"})
	s.Submit(&Job{ID: "p1", Key: "k", Kind: "pages", Pass: "x"})
	s.Submit(&Job{ID: "p2", Key: "k", Kind: "pages", Pass: "x"})
	s.Submit(&Job{ID: "p3", Key: "k", Kind: "pages", Pass: "x"})
	start, _ := s.Dispatch(at(0))
	eq(t, ids(start), []string{"s1", "p1", "p2"})
	s.Done(start[0])
	start, _ = s.Dispatch(at(1))
	eq(t, ids(start), []string{"s2"})
}

func TestAHeldKeyStartsNothingUntilItsHoldEnds(t *testing.T) {
	s := NewScheduler(Same(Limits{}))
	s.HoldKey("k", at(5))
	s.HoldKey("k", at(3)) // an earlier hold never shortens a later one
	s.Submit(&Job{ID: "a", Key: "k"})
	s.Submit(&Job{ID: "b", Key: "other"})
	start, wake := s.Dispatch(at(1))
	eq(t, ids(start), []string{"b"})
	if !wake.Equal(at(5)) {
		t.Fatalf("wake %v, want +5 s", wake.Sub(t0))
	}
	start, _ = s.Dispatch(at(5))
	eq(t, ids(start), []string{"a"})
}

func TestAHeldSiteWaitsWhileOtherSitesGo(t *testing.T) {
	s := NewScheduler(Same(Limits{}))
	s.HoldSite("k", "slow.example", at(30))
	s.Submit(&Job{ID: "a", Key: "k", Site: "slow.example"})
	s.Submit(&Job{ID: "b", Key: "k", Site: "fast.example"})
	start, wake := s.Dispatch(at(0))
	eq(t, ids(start), []string{"b"})
	if !wake.Equal(at(30)) {
		t.Fatalf("wake %v, want +30 s", wake.Sub(t0))
	}
	start, _ = s.Dispatch(at(30))
	eq(t, ids(start), []string{"a"})
}

func TestARemovedJobNeverStartsAndARequeuedOneKeepsItsTurn(t *testing.T) {
	s := NewScheduler(Same(Limits{InFlight: 1}))
	a := &Job{ID: "a", Key: "k", Pass: "x"}
	s.Submit(a)
	s.Submit(&Job{ID: "b", Key: "k", Pass: "x"})
	s.Submit(&Job{ID: "c", Key: "k", Pass: "x"})
	if !s.Remove("b", "k") || s.Remove("b", "k") {
		t.Fatal("b is removed once")
	}
	start, _ := s.Dispatch(at(0))
	eq(t, ids(start), []string{"a"})
	s.Done(a)
	s.Requeue(a) // sent once, to be sent again: before c
	start, _ = s.Dispatch(at(1))
	eq(t, ids(start), []string{"a"})
	if s.Queued() != 1 {
		t.Fatalf("queued %d, want 1 (c)", s.Queued())
	}
}
