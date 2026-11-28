package transport

import (
	"sync"
	"sync/atomic"
)

// metrics are the service's counters (GET /v1/metrics).
type metrics struct {
	calls, joins            atomic.Int64
	credits, unknown        atomic.Int64
	r429, q429, t429, c429  atomic.Int64
	confirmed, unknownSends atomic.Int64
	notSentSends            atomic.Int64

	mu        sync.Mutex
	notSentBy map[string]int64
}

func (m *metrics) notSent(why string) {
	m.mu.Lock()
	defer m.mu.Unlock()
	if m.notSentBy == nil {
		m.notSentBy = map[string]int64{}
	}
	m.notSentBy[why]++
}

// Snapshot is the counters as JSON gives them.
func (m *metrics) snapshot() map[string]any {
	m.mu.Lock()
	ns := map[string]int64{}
	for k, v := range m.notSentBy {
		ns[k] = v
	}
	m.mu.Unlock()
	return map[string]any{
		"calls": m.calls.Load(), "joins": m.joins.Load(),
		"credits_confirmed": m.credits.Load(), "unknown_liability": m.unknown.Load(),
		"sends":    map[string]int64{"confirmed": m.confirmed.Load(), "unknown": m.unknownSends.Load(), "not_sent": m.notSentSends.Load()},
		"429s":     map[string]int64{"rate": m.r429.Load(), "key_cap": m.q429.Load(), "target_site": m.t429.Load(), "crawl_busy": m.c429.Load()},
		"not_sent": ns,
	}
}

func (m *metrics) sent(state string) {
	switch state {
	case "confirmed":
		m.confirmed.Add(1)
	case "unknown":
		m.unknownSends.Add(1)
	case "not_sent":
		m.notSentSends.Add(1)
	}
}
