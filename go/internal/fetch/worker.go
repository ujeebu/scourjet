package fetch

import (
	"context"
	"time"
)

// Result is what a job came to: its outcome (an HTTP status or a transport error), its size, the credits the provider
// billed (its Ujb-credits header), and its timing: queued (submitted to started) and in flight (started to answered).
type Result struct {
	ID       string  `json:"id"`
	Status   int     `json:"status,omitempty"`
	Bytes    int     `json:"bytes"`
	Credits  string  `json:"credits,omitempty"`
	Error    string  `json:"error,omitempty"`
	BodyFile string  `json:"body_file,omitempty"`
	WaitMs   float64 `json:"wait_ms"`
	Ms       float64 `json:"ms"`
	Class    string  `json:"class"`
}

// Fetcher sends one job (its Payload) and says what it came to; it never retries (a retry is PHP's new request).
type Fetcher interface {
	Fetch(ctx context.Context, j *Job) Result
}

// FetcherFunc is a Fetcher of a function.
type FetcherFunc func(ctx context.Context, j *Job) Result

// Fetch calls f.
func (f FetcherFunc) Fetch(ctx context.Context, j *Job) Result { return f(ctx, j) }

type finished struct {
	job *Job
	res Result
}

// Worker runs the Scheduler in real time: jobs are submitted from any goroutine, started as the scheduler admits them,
// each sent by the Fetcher in a goroutine of its own, and answered on Results in the order they complete.
type Worker struct {
	sched   *Scheduler
	fetch   Fetcher
	submit  chan *Job
	promote chan [2]string
	results chan Result
}

// NewWorker runs s's admission with f's sends; buffer is how many results may wait unread.
func NewWorker(s *Scheduler, f Fetcher, buffer int) *Worker {
	return &Worker{sched: s, fetch: f, submit: make(chan *Job), promote: make(chan [2]string), results: make(chan Result, buffer)}
}

// Submit queues j (blocks until the worker takes it).
func (w *Worker) Submit(j *Job) { w.submit <- j }

// Promote makes a queued prefetch job a demand one (a pass now waits on it).
func (w *Worker) Promote(id, key string) { w.promote <- [2]string{id, key} }

// Results are the answered jobs, in the order they complete; closed when Run returns.
func (w *Worker) Results() <-chan Result { return w.results }

// Run admits and sends until ctx is done; the jobs already out are then waited for (their outcome, and what they cost,
// is known), the queued ones dropped (they cost nothing), and Results closed.
func (w *Worker) Run(ctx context.Context) {
	defer close(w.results)
	done := make(chan finished)
	queuedAt := map[string]time.Time{}
	startedAt := map[string]time.Time{}
	out := 0
	timer := time.NewTimer(time.Hour)
	timer.Stop()
	sendCtx := context.WithoutCancel(ctx)
	for {
		now := time.Now()
		start, wake := w.sched.Dispatch(now)
		for _, j := range start {
			startedAt[j.ID] = now
			out++
			go func(j *Job) { done <- finished{j, w.fetch.Fetch(sendCtx, j)} }(j)
		}
		timer.Stop()
		if !wake.IsZero() {
			timer.Reset(time.Until(wake))
		}
		select {
		case j := <-w.submit:
			queuedAt[j.ID] = time.Now()
			w.sched.Submit(j)
		case p := <-w.promote:
			w.sched.Promote(p[0], p[1])
		case f := <-done:
			out--
			w.sched.Done(f.job)
			w.results <- timed(f, queuedAt, startedAt)
		case <-timer.C:
		case <-ctx.Done():
			for out > 0 {
				f := <-done
				out--
				w.sched.Done(f.job)
				w.results <- timed(f, queuedAt, startedAt)
			}
			return
		}
	}
}

func timed(f finished, queuedAt, startedAt map[string]time.Time) Result {
	r := f.res
	r.ID = f.job.ID
	q, s := queuedAt[f.job.ID], startedAt[f.job.ID]
	r.WaitMs = float64(s.Sub(q)) / float64(time.Millisecond)
	r.Ms = float64(time.Since(q)) / float64(time.Millisecond)
	r.Class = "demand"
	if f.job.Class == Prefetch {
		r.Class = "prefetch"
	}
	delete(queuedAt, f.job.ID)
	delete(startedAt, f.job.ID)
	return r
}
