package schedule

import (
	"context"
	"errors"
	"time"

	"github.com/jackc/pgx/v5"
	"github.com/jackc/pgx/v5/pgxpool"
)

// Store is the schedule occurrences in the Go service's Postgres (migration 002, applied with the ledger's). Every time
// is the caller's (its clock), never the database's, so a test runs it on a fake clock.
type Store struct {
	pool *pgxpool.Pool
}

// NewStore is the occurrences on pool (the ledger's: ledger.Store.Pool).
func NewStore(pool *pgxpool.Pool) *Store { return &Store{pool: pool} }

// Occurrence is one schedule slot that came due.
type Occurrence struct {
	ID         string
	Dataset    string
	Workspace  string
	Slot       time.Time
	DueAt      time.Time
	RunAfter   time.Time
	State      string
	Owner      string
	Generation int
	Attempts   int
	Result     string
	SearchID   string
	Error      string
}

// ErrStale is a completion under a lease another scheduler has since taken (its generation moved on): not written.
var ErrStale = errors.New("the occurrence's lease was taken over: its answer is not written")

// Ensure records the occurrence of a slot (nothing when it exists); true when it was new.
func (s *Store) Ensure(ctx context.Context, o Occurrence, now time.Time) (bool, error) {
	tag, err := s.pool.Exec(ctx, `INSERT INTO schedule_occurrences (id, dataset_id, workspace, slot, due_at, run_after, state, created_at, updated_at)
		VALUES ($1, $2, $3, $4, $5, $5, 'due', $6, $6) ON CONFLICT DO NOTHING`, o.ID, o.Dataset, o.Workspace, o.Slot, o.DueAt, now)
	if err != nil {
		return false, err
	}
	return tag.RowsAffected() == 1, nil
}

// Supersede ends the occurrences of a dataset not started yet whose slot is not keep (its schedule changed, or was turned
// off: keep zero); the number ended.
func (s *Store) Supersede(ctx context.Context, dataset string, keep time.Time, now time.Time) (int64, error) {
	tag, err := s.pool.Exec(ctx, `UPDATE schedule_occurrences SET state = 'superseded', updated_at = $3, owner = NULL, lease_until = NULL
		WHERE dataset_id = $1 AND state = 'due' AND ($2::timestamptz IS NULL OR slot <> $2)`, dataset, nullTime(keep), now)
	if err != nil {
		return 0, err
	}
	return tag.RowsAffected(), nil
}

// SupersedeAllBut ends the occurrences not started yet of every dataset not in datasets (no schedule any more).
func (s *Store) SupersedeAllBut(ctx context.Context, datasets []string, now time.Time) (int64, error) {
	tag, err := s.pool.Exec(ctx, `UPDATE schedule_occurrences SET state = 'superseded', updated_at = $2, owner = NULL, lease_until = NULL
		WHERE state = 'due' AND NOT (dataset_id = ANY($1))`, datasets, now)
	if err != nil {
		return 0, err
	}
	return tag.RowsAffected(), nil
}

// Claim takes up to n occurrences that may start now (due and past run_after, or leased under a lease that ran out),
// fairly between workspaces (each workspace's oldest first, then the next of each), for owner until now+lease: each
// taken one's generation and attempts grow. Short: no call is made while it holds a row.
func (s *Store) Claim(ctx context.Context, owner string, n int, lease time.Duration, now time.Time) ([]Occurrence, error) {
	if n <= 0 {
		return nil, nil
	}
	rows, err := s.pool.Query(ctx, `WITH ready AS (
			SELECT id, row_number() OVER (PARTITION BY workspace ORDER BY due_at, id) AS turn, due_at
			FROM schedule_occurrences
			WHERE (state = 'due' AND run_after <= $1) OR (state = 'leased' AND lease_until < $1)
		), pick AS (
			-- The state is checked again on the row as it is locked: one another scheduler took meanwhile is not taken twice.
			SELECT o.id FROM schedule_occurrences o JOIN ready r ON r.id = o.id
			WHERE (o.state = 'due' AND o.run_after <= $1) OR (o.state = 'leased' AND o.lease_until < $1)
			ORDER BY r.turn, r.due_at, o.id LIMIT $2 FOR UPDATE OF o SKIP LOCKED
		)
		UPDATE schedule_occurrences o SET state = 'leased', owner = $3, lease_until = $4, generation = o.generation + 1,
			attempts = o.attempts + 1, updated_at = $1
		FROM pick WHERE o.id = pick.id AND ((o.state = 'due' AND o.run_after <= $1) OR (o.state = 'leased' AND o.lease_until < $1))
		RETURNING o.id, o.dataset_id, o.workspace, o.slot, o.due_at, o.run_after, o.state, o.owner, o.generation, o.attempts`,
		now, n, owner, now.Add(lease))
	if err != nil {
		return nil, err
	}
	defer rows.Close()
	var out []Occurrence
	for rows.Next() {
		var o Occurrence
		var ow *string
		if err := rows.Scan(&o.ID, &o.Dataset, &o.Workspace, &o.Slot, &o.DueAt, &o.RunAfter, &o.State, &ow, &o.Generation, &o.Attempts); err != nil {
			return nil, err
		}
		if ow != nil {
			o.Owner = *ow
		}
		out = append(out, o)
	}
	return out, rows.Err()
}

// Finish writes what a taken occurrence became (state started, skipped or failed; its result, search or error), under the
// generation it was taken with: ErrStale when another scheduler has taken it since.
func (s *Store) Finish(ctx context.Context, id string, generation int, state, result, searchID, errText string, now time.Time) error {
	tag, err := s.pool.Exec(ctx, `UPDATE schedule_occurrences SET state = $3, result = NULLIF($4, ''), search_id = NULLIF($5, ''), error = NULLIF($6, ''),
		owner = NULL, lease_until = NULL, updated_at = $7 WHERE id = $1 AND generation = $2 AND state = 'leased'`,
		id, generation, state, result, searchID, errText, now)
	if err != nil {
		return err
	}
	if tag.RowsAffected() == 0 {
		return ErrStale
	}
	return nil
}

// Retry puts a taken occurrence back as due, not before runAfter (a try that failed), under its generation.
func (s *Store) Retry(ctx context.Context, id string, generation int, runAfter time.Time, errText string, now time.Time) error {
	tag, err := s.pool.Exec(ctx, `UPDATE schedule_occurrences SET state = 'due', run_after = $3, error = NULLIF($4, ''), owner = NULL, lease_until = NULL,
		updated_at = $5 WHERE id = $1 AND generation = $2 AND state = 'leased'`, id, generation, runAfter, errText, now)
	if err != nil {
		return err
	}
	if tag.RowsAffected() == 0 {
		return ErrStale
	}
	return nil
}

// Get is one occurrence (pgx.ErrNoRows when there is none).
func (s *Store) Get(ctx context.Context, id string) (Occurrence, error) {
	var o Occurrence
	var owner, result, search, errText *string
	err := s.pool.QueryRow(ctx, `SELECT id, dataset_id, workspace, slot, due_at, run_after, state, owner, generation, attempts, result, search_id, error
		FROM schedule_occurrences WHERE id = $1`, id).Scan(&o.ID, &o.Dataset, &o.Workspace, &o.Slot, &o.DueAt, &o.RunAfter, &o.State, &owner,
		&o.Generation, &o.Attempts, &result, &search, &errText)
	o.Owner, o.Result, o.SearchID, o.Error = deref(owner), deref(result), deref(search), deref(errText)
	return o, err
}

// List is the occurrences of a dataset ("" every dataset), newest slot first.
func (s *Store) List(ctx context.Context, dataset string) ([]Occurrence, error) {
	rows, err := s.pool.Query(ctx, `SELECT id FROM schedule_occurrences WHERE $1 = '' OR dataset_id = $1 ORDER BY slot DESC, id`, dataset)
	if err != nil {
		return nil, err
	}
	var ids []string
	for rows.Next() {
		var id string
		if err := rows.Scan(&id); err != nil {
			rows.Close()
			return nil, err
		}
		ids = append(ids, id)
	}
	rows.Close()
	if err := rows.Err(); err != nil {
		return nil, err
	}
	out := make([]Occurrence, 0, len(ids))
	for _, id := range ids {
		o, err := s.Get(ctx, id)
		if err != nil && !errors.Is(err, pgx.ErrNoRows) {
			return nil, err
		}
		if err == nil {
			out = append(out, o)
		}
	}
	return out, nil
}

// Prune removes the occurrences that ended before now-keep (the open ones stay).
func (s *Store) Prune(ctx context.Context, keep time.Duration, now time.Time) (int64, error) {
	tag, err := s.pool.Exec(ctx, `DELETE FROM schedule_occurrences WHERE state NOT IN ('due', 'leased') AND updated_at < $1`, now.Add(-keep))
	if err != nil {
		return 0, err
	}
	return tag.RowsAffected(), nil
}

func deref(p *string) string {
	if p == nil {
		return ""
	}
	return *p
}

func nullTime(t time.Time) any {
	if t.IsZero() {
		return nil
	}
	return t
}
