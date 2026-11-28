package sim

import (
	"math"
	"testing"
	"time"

	"scourjet/sjd/internal/fetch"
)

func ip(i int) *int { return &i }

func near(t *testing.T, got, want float64, what string) {
	t.Helper()
	if math.Abs(got-want) > 1e-6 {
		t.Fatalf("%s: %.4f s, want %.4f s", what, got, want)
	}
}

var l = fetch.Limits{RatePerSec: 10, InFlight: 4, SiteSpacing: 250 * time.Millisecond}

func TestOneCallAtATimeTakesTheSumOfItsCallsAndTheAccountsPacing(t *testing.T) {
	calls := []Call{
		{I: 0, Kind: "resolve", Latency: 0.2},
		{I: 1, Kind: "resolve", Latency: 0.2},
		{I: 2, Kind: "ai", Latency: 1.0},
		{I: 3, Kind: "read", Host: "a.test", URL: "https://a.test/1", Latency: 3.0},
	}
	near(t, Run(calls, "seq", fetch.Limits{RatePerSec: 1, InFlight: 4}, nil).Wall, 1.2+1.0+3.0, "a start a second: the second resolve waits 0.8 s")
	near(t, Run(calls, "seq", l, nil).Wall, 4.4, "ten a second: no wait")
}

func TestTheWideCeilingSendsANamedPageAheadWhenItsNamerIsAnswered(t *testing.T) {
	calls := []Call{
		{I: 10, Kind: "serp", Latency: 2},
		{I: 11, Kind: "ai", Latency: 3},
		{I: 12, Kind: "read", Host: "a.test", URL: "https://a.test/", Latency: 2, KnownAfter: ip(10)},
		{I: 13, Kind: "read", Host: "b.test", URL: "https://b.test/", Latency: 2, KnownAfter: ip(10)},
		{I: 14, Kind: "read", Host: "a.test", URL: "https://a.test/", Latency: 4, KnownAfter: ip(10)}, // a step-up: never sent ahead
	}
	near(t, Run(calls, "seq", l, nil).Wall, 13, "one after another")
	o := Run(calls, "go-wide", l, nil)
	// Both pages out at 2.0 and 2.1, answered by 4.1 while the AI call runs to 5; the step-up after: 9.
	near(t, o.Wall, 9, "the two pages behind the AI call")
	if o.Prefetched != 2 || o.Joined != 0 {
		t.Fatalf("%+v", o)
	}
	near(t, Run(calls, "go-wide-ai", l, nil).Wall, 13, "named by a search, not an AI answer: nothing sent ahead")
	near(t, Run(calls, "go-wide-serp", l, nil).Wall, 9, "named by a search")
}

func TestPHPsReadAheadWaitsForItsBatchAndGoGoesOnAndJoins(t *testing.T) {
	calls := []Call{
		{I: 0, Kind: "serp", Latency: 1},
		{I: 1, Kind: "read", Host: "a.test", URL: "https://a.test/1", Latency: 2},
		{I: 2, Kind: "ai", Latency: 1},
		{I: 3, Kind: "read", Host: "b.test", URL: "https://b.test/2", Latency: 2},
		{I: 4, Kind: "ai", Latency: 1},
	}
	batches := []Batch{{URLs: []string{"https://a.test/1", "https://b.test/2", "https://c.test/never"}, Latencies: []float64{2, 2, 5}}}
	near(t, Run(calls, "seq", l, nil).Wall, 7, "one after another")
	p := Run(calls, "php-par", fetch.Limits{RatePerSec: 10, InFlight: 4}, batches)
	// The batch from 1.0: three out (1.0, 1.1, 1.2), the pass waits for all: the page it never reads ends at 6.2.
	near(t, p.Wall, 8.2, "PHP waits for the whole batch, its waste too")
	if p.Waste != 1 {
		t.Fatalf("%+v", p)
	}
	g := Run(calls, "go-seam", fetch.Limits{RatePerSec: 10, InFlight: 4}, batches)
	// Sent ahead at 1.0: the pass waits on the first page (to 3.0), its AI call to 4.0, the second page is in (3.1): 5.0.
	near(t, g.Wall, 5, "Go goes on and waits on a page only when it reaches it")
	if g.Joined != 1 || g.Prefetched != 2 || g.Waste != 1 {
		t.Fatalf("%+v", g)
	}
}

func TestAPageAnEarlierPassNamedIsSentAheadAsThePassStartsOnlyInTheWidest(t *testing.T) {
	calls := []Call{
		{I: 20, Kind: "ai", Latency: 4},
		{I: 21, Kind: "read", Host: "a.test", URL: "https://a.test/", Latency: 3, KnownAfter: ip(7)},
	}
	near(t, Run(calls, "go-wide", l, nil).Wall, 7, "named in another pass: not sent ahead")
	near(t, Run(calls, "go-wide-x", l, nil).Wall, 4, "sent ahead as the pass starts, in by the AI call's end")
}

func TestSearchesAtOnceShareTheKeysSlotsAndTakeTurns(t *testing.T) {
	read := func(i int, host string) Call {
		return Call{I: i, Kind: "read", Host: host, URL: "https://" + host + "/", Latency: 2}
	}
	a := Search{Passes: [][]Call{{read(0, "a.test"), read(1, "a2.test")}, {{I: 2, Kind: "ai", Latency: 1}}}}
	b := Search{Passes: [][]Call{{read(0, "b.test")}}}
	one := RunFleet([]Search{a, b}, "seq", fetch.Limits{InFlight: 1})
	// One slot: A's first read (0-2), B's read (2-4: the passes take turns), A's second (4-6), then A's second pass (6-7).
	near(t, one[1].End, 4, "B waits its turn")
	near(t, one[0].Passes[0].Wall, 6, "A's first pass")
	near(t, one[0].End, 7, "A's second pass after its first")
	two := RunFleet([]Search{a, b}, "seq", fetch.Limits{InFlight: 2})
	near(t, two[1].End, 2, "a slot each")
	near(t, two[0].End, 5, "A alone after")
}

func TestAQueuedPrefetchThePassReachesGoesFirst(t *testing.T) {
	calls := []Call{
		{I: 0, Kind: "serp", Latency: 1},
		{I: 1, Kind: "read", Host: "a.test", URL: "https://a.test/1", Latency: 5, KnownAfter: ip(0)},
		{I: 2, Kind: "read", Host: "b.test", URL: "https://b.test/2", Latency: 1, KnownAfter: ip(0)},
		{I: 3, Kind: "read", Host: "c.test", URL: "https://c.test/3", Latency: 1, KnownAfter: ip(0)},
	}
	// One in flight: after the search, a.test/1 out (to 6); the pass waits on it; then b, c queued behind each other.
	o := Run(calls, "go-wide", fetch.Limits{InFlight: 1}, nil)
	near(t, o.Wall, 8, "no faster than one at a time with one slot")
	if o.Joined != 3 {
		t.Fatalf("%+v", o)
	}
}
