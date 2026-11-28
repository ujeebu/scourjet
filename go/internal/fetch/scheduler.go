// Package fetch is ScourJet's Go admission controller: who may send what to Ujeebu, and when.
//
// The Scheduler is deterministic and clock-free (every call is told the time), so the same code runs live (the
// transport service, real time) and in the step-0 simulation (sim, a virtual clock fed recorded latencies):
//
//   - per key (an Ujeebu key: one controller per key), at most Limits.RatePerSec starts a second (a start no sooner than
//     1/rate after the previous one, as PHP's SharedPacer spaces them), at most Limits.InFlight requests out at once,
//     and at most Limits.KindInFlight[kind] of one kind (search, pages, crawl) out at once;
//   - a key held (HoldKey: a back-off or a cooldown after its 429s) starts nothing before the hold ends;
//   - per target site, starts spaced by Limits.SiteSpacing (PHP's RetryingTransport keeps 0.25 s), at most
//     Limits.SiteInFlight out (0: no cap), and nothing while the site is held (HoldSite: it rate-limited the key);
//   - demand requests (a pass waits on them) before prefetch ones; within a class the accounts take turns, then the
//     passes of an account, each pass's requests first in, first out, so no account or pass can take every slot;
//   - a queued request whose site is spaced, held or full, or whose kind is full, lets one behind it go first.
//
// Nothing here sends, retries or bills: the transport service does the sending, PHP keeps the meaning.
package fetch

import (
	"time"
)

// Class orders a key's queue: demand first.
type Class int

const (
	// Demand is a request a pass waits on.
	Demand Class = iota
	// Prefetch is a request sent ahead of the pass's need for it.
	Prefetch
)

// Job is one request to admit.
type Job struct {
	ID      string
	Key     string // the Ujeebu key it is sent with (its limiter); never the key itself, a stand-in
	Site    string // the target site it reads (its spacing); "" for none
	Pass    string // the pass that asked for it (fairness between passes)
	Account string // the account the pass belongs to (fairness between accounts); "" for one shared
	Kind    string // its kind for the per-kind caps (search, pages, crawl); "" for none
	Class   Class
	// Payload is the caller's (the URL, headers, the recorded latency): the scheduler never reads it.
	Payload any
}

// Limits are one key's admission limits.
type Limits struct {
	RatePerSec   float64        // starts a second (0: no limit)
	InFlight     int            // requests out at once (0: no cap)
	KindInFlight map[string]int // requests of a kind out at once (a kind not named, or 0: no cap)
	SiteSpacing  time.Duration  // between two starts to one site (0: none)
	SiteInFlight int            // requests out to one site at once (0: no cap)
}

type passQueue struct {
	pass string
	jobs []*Job
}

type accountQueue struct {
	account string
	passes  []*passQueue
}

type keyState struct {
	nextStart time.Time
	holdUntil time.Time
	inFlight  int
	// classes[c] is the accounts with queued jobs of class c, in round-robin order, each with its passes in turn.
	classes      [2][]*accountQueue
	siteNext     map[string]time.Time
	siteHold     map[string]time.Time
	siteInFlight map[string]int
	kindInFlight map[string]int
}

// Scheduler admits jobs under each key's limits.
type Scheduler struct {
	limits func(key string) Limits
	keys   map[string]*keyState
	order  []string // keys, in the order first seen (dispatch visits them in turn)
	queued int
}

// NewScheduler admits under limits(key) for each key.
func NewScheduler(limits func(key string) Limits) *Scheduler {
	return &Scheduler{limits: limits, keys: map[string]*keyState{}}
}

// Same is a limits function giving every key l.
func Same(l Limits) func(string) Limits { return func(string) Limits { return l } }

func (s *Scheduler) key(k string) *keyState {
	ks, ok := s.keys[k]
	if !ok {
		ks = &keyState{siteNext: map[string]time.Time{}, siteHold: map[string]time.Time{}, siteInFlight: map[string]int{}, kindInFlight: map[string]int{}}
		s.keys[k] = ks
		s.order = append(s.order, k)
	}
	return ks
}

func classOf(j *Job) Class {
	if j.Class != Demand {
		return Prefetch
	}
	return Demand
}

// Submit queues j at the back of its pass's queue.
func (s *Scheduler) Submit(j *Job) { s.enqueue(j, false) }

// Requeue queues j at the front of its pass's queue (a request sent once and to be sent again keeps its turn).
func (s *Scheduler) Requeue(j *Job) { s.enqueue(j, true) }

func (s *Scheduler) enqueue(j *Job, front bool) {
	ks := s.key(j.Key)
	c := classOf(j)
	var aq *accountQueue
	for _, q := range ks.classes[c] {
		if q.account == j.Account {
			aq = q
			break
		}
	}
	if aq == nil {
		aq = &accountQueue{account: j.Account}
		if front {
			ks.classes[c] = append([]*accountQueue{aq}, ks.classes[c]...)
		} else {
			ks.classes[c] = append(ks.classes[c], aq)
		}
	}
	s.queued++
	for _, pq := range aq.passes {
		if pq.pass == j.Pass {
			if front {
				pq.jobs = append([]*Job{j}, pq.jobs...)
			} else {
				pq.jobs = append(pq.jobs, j)
			}
			return
		}
	}
	pq := &passQueue{pass: j.Pass, jobs: []*Job{j}}
	if front {
		aq.passes = append([]*passQueue{pq}, aq.passes...)
	} else {
		aq.passes = append(aq.passes, pq)
	}
}

// Promote turns a queued prefetch job into a demand one (a pass now waits on it): it moves to the front of its pass's
// demand queue. False when it is not queued (already out, or never submitted).
func (s *Scheduler) Promote(id string, key string) bool {
	ks, ok := s.keys[key]
	if !ok {
		return false
	}
	j := ks.take(Prefetch, func(j *Job) bool { return j.ID == id })
	if j == nil {
		return false
	}
	s.queued--
	j.Class = Demand
	s.enqueue(j, true)
	return true
}

// Remove takes the queued job id of key out of the queue (it will not start). False when it is not queued.
func (s *Scheduler) Remove(id string, key string) bool {
	ks, ok := s.keys[key]
	if !ok {
		return false
	}
	for c := range ks.classes {
		if j := ks.take(Class(c), func(j *Job) bool { return j.ID == id }); j != nil {
			s.queued--
			return true
		}
	}
	return false
}

// take removes and returns the first queued job of class c that match says, keeping the turns of the others.
func (ks *keyState) take(c Class, match func(*Job) bool) *Job {
	for ai, aq := range ks.classes[c] {
		for pi, pq := range aq.passes {
			for i, j := range pq.jobs {
				if !match(j) {
					continue
				}
				pq.jobs = append(pq.jobs[:i], pq.jobs[i+1:]...)
				if len(pq.jobs) == 0 {
					aq.passes = append(aq.passes[:pi], aq.passes[pi+1:]...)
				}
				if len(aq.passes) == 0 {
					ks.classes[c] = append(ks.classes[c][:ai], ks.classes[c][ai+1:]...)
				}
				return j
			}
		}
	}
	return nil
}

// HoldKey starts nothing on key before until (a later hold wins over an earlier one).
func (s *Scheduler) HoldKey(key string, until time.Time) {
	ks := s.key(key)
	if until.After(ks.holdUntil) {
		ks.holdUntil = until
	}
}

// HeldUntil is when key's hold ends (zero: none).
func (s *Scheduler) HeldUntil(key string) time.Time {
	if ks, ok := s.keys[key]; ok {
		return ks.holdUntil
	}
	return time.Time{}
}

// HoldSite starts nothing to site on key before until.
func (s *Scheduler) HoldSite(key, site string, until time.Time) {
	if site == "" {
		return
	}
	ks := s.key(key)
	if until.After(ks.siteHold[site]) {
		ks.siteHold[site] = until
	}
}

// Queued is the number of jobs waiting.
func (s *Scheduler) Queued() int { return s.queued }

// Dispatch takes the jobs that may start at now (counted out until Done) and says when the next waiting one could
// (zero: none waits on time, only on a slot freed by Done, or nothing waits).
func (s *Scheduler) Dispatch(now time.Time) (start []*Job, wake time.Time) {
	for _, k := range s.order {
		ks := s.keys[k]
		l := s.limits(k)
		for {
			if !ks.hasQueued() {
				break
			}
			if l.InFlight > 0 && ks.inFlight >= l.InFlight {
				break
			}
			if now.Before(ks.holdUntil) {
				wake = earliest(wake, ks.holdUntil)
				break
			}
			if now.Before(ks.nextStart) {
				wake = earliest(wake, ks.nextStart)
				break
			}
			j, siteWake := ks.pick(now, l)
			if j == nil {
				if !siteWake.IsZero() {
					wake = earliest(wake, siteWake)
				}
				break
			}
			s.queued--
			ks.inFlight++
			if j.Kind != "" {
				ks.kindInFlight[j.Kind]++
			}
			if l.RatePerSec > 0 {
				ks.nextStart = now.Add(time.Duration(float64(time.Second) / l.RatePerSec))
			}
			if j.Site != "" {
				ks.siteInFlight[j.Site]++
				if l.SiteSpacing > 0 {
					ks.siteNext[j.Site] = now.Add(l.SiteSpacing)
				}
			}
			start = append(start, j)
		}
	}
	return start, wake
}

// Done gives back the slots a started job held.
func (s *Scheduler) Done(j *Job) {
	ks := s.key(j.Key)
	if ks.inFlight > 0 {
		ks.inFlight--
	}
	if j.Kind != "" && ks.kindInFlight[j.Kind] > 0 {
		ks.kindInFlight[j.Kind]--
	}
	if j.Site != "" && ks.siteInFlight[j.Site] > 0 {
		ks.siteInFlight[j.Site]--
	}
}

// InFlight is the number of a key's jobs out.
func (s *Scheduler) InFlight(key string) int {
	if ks, ok := s.keys[key]; ok {
		return ks.inFlight
	}
	return 0
}

func (ks *keyState) hasQueued() bool {
	return len(ks.classes[Demand]) > 0 || len(ks.classes[Prefetch]) > 0
}

// pick removes and returns the first job that may start now: demand before prefetch, the accounts of a class in turn,
// the passes of an account in turn, each pass's jobs in order, a job whose kind is full or whose site is spaced, held or
// full passed over. Else nil, and when a site's spacing or hold is what holds every job back, when the first could go.
func (ks *keyState) pick(now time.Time, l Limits) (*Job, time.Time) {
	var wake time.Time
	for c := range ks.classes {
		accounts := ks.classes[c]
		for ai := 0; ai < len(accounts); ai++ {
			aq := accounts[ai]
			for pi := 0; pi < len(aq.passes); pi++ {
				pq := aq.passes[pi]
				for i, j := range pq.jobs {
					if j.Kind != "" {
						if n := l.KindInFlight[j.Kind]; n > 0 && ks.kindInFlight[j.Kind] >= n {
							continue
						}
					}
					if j.Site != "" {
						if l.SiteInFlight > 0 && ks.siteInFlight[j.Site] >= l.SiteInFlight {
							continue
						}
						if until, ok := ks.siteHold[j.Site]; ok {
							if now.Before(until) {
								wake = earliest(wake, until)
								continue
							}
							delete(ks.siteHold, j.Site)
						}
						if next, ok := ks.siteNext[j.Site]; ok && now.Before(next) {
							wake = earliest(wake, next)
							continue
						}
					}
					pq.jobs = append(pq.jobs[:i], pq.jobs[i+1:]...)
					// Round robin: this pass goes to the back of its account, this account to the back of its class.
					passes := append(append([]*passQueue{}, aq.passes[:pi]...), aq.passes[pi+1:]...)
					if len(pq.jobs) > 0 {
						passes = append(passes, pq)
					}
					aq.passes = passes
					rest := append(append([]*accountQueue{}, accounts[:ai]...), accounts[ai+1:]...)
					if len(aq.passes) > 0 {
						rest = append(rest, aq)
					}
					ks.classes[c] = rest
					return j, time.Time{}
				}
			}
		}
	}
	return nil, wake
}

func earliest(a, b time.Time) time.Time {
	if a.IsZero() || (!b.IsZero() && b.Before(a)) {
		return b
	}
	return a
}
