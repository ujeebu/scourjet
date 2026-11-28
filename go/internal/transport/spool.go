package transport

import (
	"bufio"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"sync"

	"scourjet/sjd/internal/ledger"
)

// spool keeps the outcomes of sends (and the ends of their ops) that the ledger could not take when they came, because
// Postgres did not answer: in order, in a local file (fsync'd, one JSON line each) so a restart replays them before
// anything else, and applied to the ledger as soon as it answers again. It is bounded by the sends out when the
// database went away: no send begins without the ledger (BeginSend), so nothing new is ever spooled past those.
type spool struct {
	path string
	max  int

	mu      sync.Mutex
	pending []spoolEntry
}

type spoolEntry struct {
	Kind    string              `json:"kind"` // finish_send | finish_op
	SendID  int64               `json:"send_id,omitempty"`
	Send    *ledger.SendOutcome `json:"send,omitempty"`
	OpID    string              `json:"op_id,omitempty"`
	State   string              `json:"state,omitempty"`
	Status  int                 `json:"status,omitempty"`
	Outcome string              `json:"outcome,omitempty"`
}

var errSpoolFull = errors.New("the spool is full")

func newSpool(path string, max int) (*spool, error) {
	sp := &spool{path: path, max: max}
	if path == "" {
		return sp, nil
	}
	f, err := os.Open(path)
	if errors.Is(err, os.ErrNotExist) {
		return sp, nil
	}
	if err != nil {
		return nil, err
	}
	defer f.Close()
	sc := bufio.NewScanner(f)
	sc.Buffer(make([]byte, 64<<10), 1<<20)
	for sc.Scan() {
		var e spoolEntry
		if json.Unmarshal(sc.Bytes(), &e) == nil && e.Kind != "" {
			sp.pending = append(sp.pending, e)
		}
	}
	return sp, sc.Err()
}

// busy says whether entries wait (a new outcome then queues behind them, keeping their order).
func (sp *spool) busy() bool {
	sp.mu.Lock()
	defer sp.mu.Unlock()
	return len(sp.pending) > 0
}

func (sp *spool) size() int {
	sp.mu.Lock()
	defer sp.mu.Unlock()
	return len(sp.pending)
}

func (sp *spool) add(e spoolEntry) error {
	sp.mu.Lock()
	defer sp.mu.Unlock()
	if len(sp.pending) >= sp.max {
		return errSpoolFull
	}
	if sp.path != "" {
		f, err := os.OpenFile(sp.path, os.O_CREATE|os.O_WRONLY|os.O_APPEND, 0o600)
		if err != nil {
			return err
		}
		b, _ := json.Marshal(e)
		_, err = f.Write(append(b, '\n'))
		if err == nil {
			err = f.Sync()
		}
		if cerr := f.Close(); err == nil {
			err = cerr
		}
		if err != nil {
			return fmt.Errorf("the spool file: %w", err)
		}
	}
	sp.pending = append(sp.pending, e)
	return nil
}

// flush applies the waiting entries in order until one fails; the file is emptied once all are applied.
func (sp *spool) flush(ctx context.Context, store *ledger.Store) error {
	sp.mu.Lock()
	defer sp.mu.Unlock()
	for len(sp.pending) > 0 {
		e := sp.pending[0]
		var err error
		switch e.Kind {
		case "finish_send":
			err = store.FinishSend(ctx, e.SendID, *e.Send)
		case "finish_op":
			_, err = store.FinishOp(ctx, e.OpID, e.State, e.Status, e.Outcome)
		}
		if err != nil {
			return err
		}
		sp.pending = sp.pending[1:]
	}
	if sp.path != "" {
		if err := os.Remove(sp.path); err != nil && !errors.Is(err, os.ErrNotExist) {
			return err
		}
	}
	return nil
}
