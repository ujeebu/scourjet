package transport

import (
	"sync"
	"time"
)

// retention keeps each call's answer a while after it is given (Config.Retention, at most Config.RetentionBytes of
// bodies, the oldest going first), so a resubmit after a lost answer gets the same answer, never a second send. Past
// it, a resubmit is answered from the ledger's figures with body_expired: an expired body is never a licence to fetch.
type retention struct {
	ttl time.Duration
	max int64

	mu    sync.Mutex
	items map[string]*kept
	order []string
	bytes int64
}

type kept struct {
	payload string
	res     *CallResult
	body    []byte
	at      time.Time
}

func newRetention(ttl time.Duration, max int64) *retention {
	return &retention{ttl: ttl, max: max, items: map[string]*kept{}}
}

func (r *retention) put(opID, payload string, res *CallResult, body []byte, now time.Time) {
	if res == nil {
		return
	}
	r.mu.Lock()
	defer r.mu.Unlock()
	if old, ok := r.items[opID]; ok {
		r.bytes -= int64(len(old.body))
	} else {
		r.order = append(r.order, opID)
	}
	r.items[opID] = &kept{payload: payload, res: res, body: body, at: now}
	r.bytes += int64(len(body))
	for r.bytes > r.max && len(r.order) > 1 {
		r.drop(r.order[0])
		r.order = r.order[1:]
	}
}

func (r *retention) drop(opID string) {
	if k, ok := r.items[opID]; ok {
		r.bytes -= int64(len(k.body))
		delete(r.items, opID)
	}
}

func (r *retention) get(opID, payload string) (*CallResult, []byte, bool) {
	r.mu.Lock()
	defer r.mu.Unlock()
	k, ok := r.items[opID]
	if !ok || k.payload != payload || time.Since(k.at) > r.ttl {
		return nil, nil, false
	}
	return k.res, k.body, true
}

// clear forgets every answer (as a restart of the transport does).
func (r *retention) clear() {
	r.mu.Lock()
	defer r.mu.Unlock()
	r.items, r.order, r.bytes = map[string]*kept{}, nil, 0
}

func (r *retention) sweep(now time.Time) {
	r.mu.Lock()
	defer r.mu.Unlock()
	i := 0
	for ; i < len(r.order); i++ {
		k, ok := r.items[r.order[i]]
		if ok && now.Sub(k.at) <= r.ttl {
			break
		}
		r.drop(r.order[i])
	}
	r.order = r.order[i:]
}
