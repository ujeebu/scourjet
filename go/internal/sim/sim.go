// Package sim replays recorded passes (the PHP latency fake's trace: bin/battery.php --replay --latency --trace) through
// the fetch package's Scheduler on a virtual clock: each call takes its recorded latency, never real time, so a pass's
// wall time under a strategy and a set of Ujeebu limits is measured for free. Searches run one at a time (Run), or several
// at once on one key (RunFleet: the key's limits shared, as on a server running many passes).
//
// A pass is its calls in order, one after another (PHP is one action at a time). AI calls and other providers take their
// latency on the pass; every Ujeebu call (SERP, resolve, crawl, page reads) goes through the scheduler under the limits.
// The strategies differ only in which page reads are sent before the pass reaches them:
//
//   - seq: none (today: one call at a time; through the scheduler, so the account's pacing applies);
//   - go-wide: every page read whose address an earlier call of the pass named (known_after) sent ahead when that call
//     is answered; a ceiling: it knows which named pages the pass will read (hindsight), and no step-up is sent ahead
//     (only a page's first read);
//   - go-wide-serp, go-wide-ai, go-wide-page: go-wide for the pages named by a search answer, an AI answer, a page;
//   - go-wide-x: go-wide, and a page an earlier pass named sent ahead when the pass starts (the widest hindsight).
//
// Demand requests go before prefetch ones; a prefetch the pass reaches while still queued is promoted to demand.
package sim

import (
	"container/heap"
	"fmt"
	"time"

	"scourjet/sjd/internal/fetch"
)

// Call is one line of the trace.
type Call struct {
	I          int     `json:"i"`
	Pass       int     `json:"pass"`
	Kind       string  `json:"kind"`
	Path       string  `json:"path"`
	Host       string  `json:"host"`
	URL        string  `json:"url"`
	Key        string  `json:"key"`
	Latency    float64 `json:"latency"`
	KnownAfter *int    `json:"known_after"`
}

// Ujeebu is whether a call of this kind goes to Ujeebu (through the scheduler).
func Ujeebu(kind string) bool {
	switch kind {
	case "serp", "resolve", "crawl", "read", "read_failed":
		return true
	}
	return false
}

func isRead(kind string) bool { return kind == "read" || kind == "read_failed" }

// Strategies, in report order.
var Strategies = []string{"seq", "go-wide", "go-wide-serp", "go-wide-ai", "go-wide-page", "go-wide-x"}

// Outcome is a pass's wall time under a strategy, and what was sent ahead.
type Outcome struct {
	Wall       float64 `json:"wall"`
	Prefetched int     `json:"prefetched"`
	Joined     int     `json:"joined"`
	JoinWait   float64 `json:"join_wait"`
}

// Search is one search's passes, in order.
type Search struct {
	Passes [][]Call
}

// SearchOutcome is a search's passes' outcomes and when it ended (from the fleet's start).
type SearchOutcome struct {
	Passes []Outcome
	End    float64
}

// Run is one pass's wall time under a strategy, alone on the key; l the key's limits.
func Run(calls []Call, strategy string, l fetch.Limits) Outcome {
	return RunFleet([]Search{{Passes: [][]Call{calls}}}, strategy, l)[0].Passes[0]
}

// RunFleet runs the searches at once from time 0, every Ujeebu call of every one through one key's scheduler (the passes
// take turns), each search's passes one after another.
func RunFleet(searches []Search, strategy string, l fetch.Limits) []SearchOutcome {
	c := &clock{base: time.Unix(0, 0), sched: fetch.NewScheduler(fetch.Same(l)), jobs: map[string]*jobState{}}
	rs := make([]*runner, len(searches))
	for i, s := range searches {
		rs[i] = &runner{c: c, s: s, strategy: strategy, name: fmt.Sprintf("s%d", i)}
		rs[i].startPass(0)
	}
	for {
		// Each search goes as far as it can now.
		for moved := true; moved; {
			moved = false
			for _, r := range rs {
				if r.state == ready {
					r.advance()
					moved = true
				}
			}
		}
		running := false
		next := forever
		for _, r := range rs {
			if r.state == finished {
				continue
			}
			running = true
			if r.state == busy && r.busyUntil < next {
				next = r.busyUntil
			}
		}
		if !running {
			break
		}
		wake := c.dispatch()
		if f, ok := c.out.peek(); ok && f.end < next {
			next = f.end
		}
		if !wake.IsZero() {
			if w := wake.Sub(c.base); w > c.now && w < next {
				next = w
			}
		}
		if next == forever {
			panic("the simulation stalled: a pass waits on nothing")
		}
		c.now = next
		c.complete()
		for _, r := range rs {
			r.wake()
		}
	}
	out := make([]SearchOutcome, len(rs))
	for i, r := range rs {
		out[i] = SearchOutcome{Passes: r.outcomes, End: r.end.Seconds()}
	}
	return out
}

const forever = time.Duration(1<<62 - 1)

func secs(s float64) time.Duration { return time.Duration(s * float64(time.Second)) }

// ── the key: its scheduler, the virtual time, the requests out ──

type flight struct {
	end time.Duration
	job *fetch.Job
}

type flights []flight

func (f flights) Len() int { return len(f) }
func (f flights) Less(i, j int) bool {
	return f[i].end < f[j].end || (f[i].end == f[j].end && f[i].job.ID < f[j].job.ID)
}
func (f flights) Swap(i, j int) { f[i], f[j] = f[j], f[i] }
func (f *flights) Push(x any)   { *f = append(*f, x.(flight)) }
func (f *flights) Pop() any     { old := *f; x := old[len(old)-1]; *f = old[:len(old)-1]; return x }
func (f flights) peek() (flight, bool) {
	if len(f) == 0 {
		return flight{}, false
	}
	return f[0], true
}

type jobState struct {
	latency time.Duration
	done    bool
}

type clock struct {
	now   time.Duration
	base  time.Time
	sched *fetch.Scheduler
	out   flights
	jobs  map[string]*jobState
	next  int
}

func (c *clock) submit(pass, site string, class fetch.Class, latency float64) string {
	c.next++
	id := fmt.Sprintf("j%d", c.next)
	c.jobs[id] = &jobState{latency: secs(latency)}
	c.sched.Submit(&fetch.Job{ID: id, Key: "ujeebu", Site: site, Pass: pass, Class: class})
	return id
}

// dispatch starts what may start now; when the next waiting request's turn comes (zero: none waits on time).
func (c *clock) dispatch() time.Time {
	start, wake := c.sched.Dispatch(c.base.Add(c.now))
	for _, j := range start {
		heap.Push(&c.out, flight{end: c.now + c.jobs[j.ID].latency, job: j})
	}
	return wake
}

// complete answers the requests due by now.
func (c *clock) complete() {
	for {
		f, ok := c.out.peek()
		if !ok || f.end > c.now {
			return
		}
		heap.Pop(&c.out)
		c.sched.Done(f.job)
		c.jobs[f.job.ID].done = true
	}
}

// ── a search: its passes, one call at a time ──

const (
	ready = iota
	waiting
	busy
	finished
)

type plan struct {
	before map[int][]int // position => reads sent ahead before it
	after  map[int][]int // position of the naming call => reads sent ahead once it is answered
}

type runner struct {
	c        *clock
	s        Search
	strategy string
	name     string

	pass      int
	calls     []Call
	plan      plan
	p         int
	hooked    map[int]bool
	ahead     map[int]string
	state     int
	waitIDs   []string
	joined    bool
	joinFrom  time.Duration
	busyUntil time.Duration
	passStart time.Duration
	out       Outcome
	outcomes  []Outcome
	end       time.Duration
}

func (r *runner) startPass(i int) {
	if i >= len(r.s.Passes) {
		r.state = finished
		r.end = r.c.now
		return
	}
	r.pass, r.calls, r.p = i, r.s.Passes[i], 0
	r.plan = planFor(r.calls, r.strategy)
	r.hooked, r.ahead = map[int]bool{}, map[int]string{}
	r.out = Outcome{}
	r.passStart = r.c.now
	r.state = ready
}

func (r *runner) send(ps []int, class fetch.Class) {
	for _, p := range ps {
		if _, ok := r.ahead[p]; ok {
			continue
		}
		r.ahead[p] = r.c.submit(r.name, r.calls[p].Host, class, r.calls[p].Latency)
		r.out.Prefetched++
	}
}

// advance takes the pass as far as it goes now: to a call it must wait on, or the end of its passes.
func (r *runner) advance() {
	for r.state == ready {
		if r.p >= len(r.calls) {
			r.out.Wall = (r.c.now - r.passStart).Seconds()
			r.outcomes = append(r.outcomes, r.out)
			r.startPass(r.pass + 1)
			continue
		}
		p := r.p
		if ps, ok := r.plan.before[p]; ok && !r.hooked[p] {
			r.hooked[p] = true
			r.send(ps, fetch.Prefetch)
		}
		call := r.calls[p]
		switch id, ahead := r.ahead[p]; {
		case ahead:
			if r.c.jobs[id].done {
				r.finishCall()
				continue
			}
			r.out.Joined++
			r.c.sched.Promote(id, "ujeebu")
			r.wait([]string{id}, true)
		case Ujeebu(call.Kind):
			site := ""
			if isRead(call.Kind) {
				site = call.Host
			}
			r.wait([]string{r.c.submit(r.name, site, fetch.Demand, call.Latency)}, false)
		default:
			r.state, r.busyUntil = busy, r.c.now+secs(call.Latency)
		}
	}
}

func (r *runner) wait(ids []string, join bool) {
	r.state, r.waitIDs, r.joined, r.joinFrom = waiting, ids, join, r.c.now
}

// wake: what the pass waited on is in, or its own call's time is up.
func (r *runner) wake() {
	switch r.state {
	case busy:
		if r.c.now >= r.busyUntil {
			r.finishCall()
		}
	case waiting:
		for _, id := range r.waitIDs {
			if !r.c.jobs[id].done {
				return
			}
		}
		if r.joined {
			r.out.JoinWait += (r.c.now - r.joinFrom).Seconds()
		}
		r.finishCall()
	}
}

func (r *runner) finishCall() {
	if ps, ok := r.plan.after[r.p]; ok {
		r.send(ps, fetch.Prefetch)
	}
	r.p++
	r.waitIDs = nil
	r.state = ready
}

// planFor is which reads a strategy sends before the pass reaches them, and when.
func planFor(calls []Call, strategy string) plan {
	pl := plan{before: map[int][]int{}, after: map[int][]int{}}
	firstRead := map[string]int{}
	byI := map[int]int{}
	for p, call := range calls {
		byI[call.I] = p
		if isRead(call.Kind) && call.URL != "" {
			if _, ok := firstRead[call.URL]; !ok {
				firstRead[call.URL] = p
			}
		}
	}
	switch strategy {
	case "go-wide", "go-wide-serp", "go-wide-ai", "go-wide-page", "go-wide-x":
		for p, call := range calls {
			if !isRead(call.Kind) || call.KnownAfter == nil || firstRead[call.URL] != p {
				continue
			}
			q, ok := byI[*call.KnownAfter]
			if !ok && strategy == "go-wide-x" && len(calls) > 0 && *call.KnownAfter < calls[0].I {
				pl.before[0] = append(pl.before[0], p) // named in an earlier pass: sent ahead as the pass starts
				continue
			}
			if !ok || q >= p {
				continue // named in another pass, or not before it
			}
			namer := calls[q].Kind
			if (strategy == "go-wide-serp" && namer != "serp" && namer != "resolve") || (strategy == "go-wide-ai" && namer != "ai") ||
				(strategy == "go-wide-page" && !isRead(namer)) {
				continue
			}
			pl.after[q] = append(pl.after[q], p)
		}
	}
	return pl
}
