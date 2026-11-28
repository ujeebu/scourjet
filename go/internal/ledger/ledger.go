// Package ledger is the Go transport's durable record in Postgres: PHP's credit reservations as the transport sees them,
// each call (an op) made under one, every send of it to Ujeebu (the send log), and each reservation's settlement.
//
// PHP's credit rules stay authoritative: PHP reserves a call's worst before submitting it (its spend guard ticket), and
// books what it cost. The ledger records, durably and apart from any PHP process:
//
//   - the reservation (Submit, with the op that uses it: one op a reservation, at most);
//   - each send, before it leaves (BeginSend: state 'sending', refused when the pass is cancelled, the op's send budget
//     is used or the reservation no longer covers a send's worst) and after (FinishSend: 'confirmed' with the credits
//     Ujeebu's header billed, 'unknown' when it may have been billed, 'not_sent' when it never left);
//   - the op's end (FinishOp: confirmed credits and the unknown liability, a send whose outcome is unknown counting at
//     the reservation's worst), and the reservation's settlement: by the pass (Settle, what PHP booked), by the
//     reconciler for a pass whose process died (Claim), or by the ledger itself for a reservation no spend guard holds.
//
// Three figures stay apart: confirmed provider credits, the possible liability of unknown sends, and what PHP charged.
// A reservation is settled or released once (a closed one never changes); a send needs an open reservation.
package ledger

import (
	"context"
	"embed"
	"errors"
	"fmt"
	"io/fs"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/jackc/pgx/v5"
	"github.com/jackc/pgx/v5/pgxpool"
)

//go:embed migrations/*.sql
var migrations embed.FS

// Store is the ledger in one Postgres database (and schema).
type Store struct {
	pool *pgxpool.Pool
}

// Open connects with cfg (see Config); schema, when set, is the search_path the tables live in.
func Open(ctx context.Context, cfg *pgxpool.Config, schema string) (*Store, error) {
	if schema != "" {
		cfg.ConnConfig.RuntimeParams["search_path"] = schema
	}
	pool, err := pgxpool.NewWithConfig(ctx, cfg)
	if err != nil {
		return nil, err
	}
	return &Store{pool: pool}, nil
}

// Close closes the pool.
func (s *Store) Close() { s.pool.Close() }

// Ping says whether the database answers.
func (s *Store) Ping(ctx context.Context) error { return s.pool.Ping(ctx) }

// Pool is the store's pool (tests, the load measure).
func (s *Store) Pool() *pgxpool.Pool { return s.pool }

// Migrate applies the embedded migrations not applied yet, each in a transaction of its own, one migrator at a time.
func (s *Store) Migrate(ctx context.Context) error {
	if _, err := s.pool.Exec(ctx, `CREATE TABLE IF NOT EXISTS schema_migrations (version integer PRIMARY KEY, applied_at timestamptz NOT NULL DEFAULT now())`); err != nil {
		return err
	}
	names, err := fs.Glob(migrations, "migrations/*.sql")
	if err != nil {
		return err
	}
	sort.Strings(names)
	for _, name := range names {
		base := strings.TrimPrefix(name, "migrations/")
		v, err := strconv.Atoi(strings.SplitN(base, "_", 2)[0])
		if err != nil {
			return fmt.Errorf("migration %s: no version number", base)
		}
		sql, err := migrations.ReadFile(name)
		if err != nil {
			return err
		}
		if err := s.tx(ctx, func(tx pgx.Tx) error {
			if _, err := tx.Exec(ctx, `SELECT pg_advisory_xact_lock(7311001)`); err != nil {
				return err
			}
			var done bool
			if err := tx.QueryRow(ctx, `SELECT EXISTS (SELECT 1 FROM schema_migrations WHERE version = $1)`, v).Scan(&done); err != nil || done {
				return err
			}
			if _, err := tx.Exec(ctx, string(sql)); err != nil {
				return fmt.Errorf("migration %s: %w", base, err)
			}
			_, err := tx.Exec(ctx, `INSERT INTO schema_migrations (version) VALUES ($1)`, v)
			return err
		}); err != nil {
			return err
		}
	}
	return nil
}

func (s *Store) tx(ctx context.Context, fn func(pgx.Tx) error) error {
	tx, err := s.pool.Begin(ctx)
	if err != nil {
		return err
	}
	defer tx.Rollback(ctx) //nolint:errcheck // a committed transaction's rollback is a no-op
	if err := fn(tx); err != nil {
		return err
	}
	return tx.Commit(ctx)
}

// Refusal is a request the ledger turns down, and why (Code: cancelled, reservation_closed, reservation_of_another_pass,
// reservation_used, payload_mismatch, send_budget, reservation_spent, busy, has_charges, unknown_op).
type Refusal struct {
	Code string
	Msg  string
}

func (r *Refusal) Error() string { return r.Code + ": " + r.Msg }

func refuse(code, msg string) error { return &Refusal{Code: code, Msg: msg} }

// IsRefusal is err's Refusal, if it is one.
func IsRefusal(err error) (*Refusal, bool) {
	var r *Refusal
	ok := errors.As(err, &r)
	return r, ok
}

// Reservation is PHP's reservation of a call's worst, as the call carries it.
type Reservation struct {
	ID         string
	PassID     string
	Account    string
	KeyID      string
	Worst      int
	GuardFile  string // the spend guard file holding Ticket ("" for a ledger-only reservation: no guard)
	Ticket     string
	OwnerPID   int
	OwnerStart int64
}

// Op is one call made under a reservation.
type Op struct {
	OpID          string
	PayloadHash   string
	ReservationID string
	PassID        string
	Account       string
	KeyID         string
	Kind          string
	Endpoint      string
	Method        string
	TargetHost    string
	TargetHash    string
	Demand        bool
	MaxSends      int
}

// Existing is an op already submitted under the same op id and payload (a resubmit joins it).
type Existing struct {
	State string
}

func nullable(s string) any {
	if s == "" {
		return nil
	}
	return s
}

// passLock serialises a pass's cancel with the decision to send one of its calls (BeginSend): a send whose row is
// committed went before the cancel's commit, never after.
func passLock(ctx context.Context, tx pgx.Tx, pass string) error {
	_, err := tx.Exec(ctx, `SELECT pg_advisory_xact_lock(hashtextextended($1, 7311))`, pass)
	return err
}

// Submit records the reservation (new, or open already for this pass) and the op under it, queued. The same op id with
// the same payload is the op already there (Existing: a resubmit after a lost answer); with another payload, or another
// op under the same reservation, it is refused, as is a call of a cancelled pass or under a closed reservation.
func (s *Store) Submit(ctx context.Context, r Reservation, op Op) (*Existing, error) {
	var existing *Existing
	err := s.tx(ctx, func(tx pgx.Tx) error {
		// The op submitted before is that op, whatever came since (its reservation settled, its pass cancelled).
		var hash, was string
		err := tx.QueryRow(ctx, `SELECT payload_hash, state FROM ops WHERE op_id = $1`, op.OpID).Scan(&hash, &was)
		if err == nil {
			if hash != op.PayloadHash {
				return refuse("payload_mismatch", "the op id was submitted with another payload")
			}
			existing = &Existing{State: was}
			return nil
		}
		if !errors.Is(err, pgx.ErrNoRows) {
			return err
		}
		var cancelled bool
		if err := tx.QueryRow(ctx, `SELECT EXISTS (SELECT 1 FROM pass_cancels WHERE pass_id = $1)`, op.PassID).Scan(&cancelled); err != nil {
			return err
		}
		if cancelled {
			return refuse("cancelled", "the pass is cancelled")
		}
		if _, err := tx.Exec(ctx, `INSERT INTO reservations (id, pass_id, account, key_id, worst, guard_file, ticket, owner_pid, owner_start, state)
			VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, 'open') ON CONFLICT (id) DO NOTHING`,
			r.ID, r.PassID, r.Account, r.KeyID, r.Worst, nullable(r.GuardFile), nullable(r.Ticket), r.OwnerPID, r.OwnerStart); err != nil {
			return err
		}
		var pass, state string
		if err := tx.QueryRow(ctx, `SELECT pass_id, state FROM reservations WHERE id = $1 FOR UPDATE`, r.ID).Scan(&pass, &state); err != nil {
			return err
		}
		if state != "open" {
			return refuse("reservation_closed", "the reservation is "+state)
		}
		if pass != op.PassID {
			return refuse("reservation_of_another_pass", "the reservation belongs to another pass")
		}
		rows, err := tx.Query(ctx, `SELECT op_id, payload_hash, state FROM ops WHERE op_id = $1 OR reservation_id = $2 FOR UPDATE`, op.OpID, op.ReservationID)
		if err != nil {
			return err
		}
		type row struct{ id, hash, state string }
		var found []row
		for rows.Next() {
			var x row
			if err := rows.Scan(&x.id, &x.hash, &x.state); err != nil {
				rows.Close()
				return err
			}
			found = append(found, x)
		}
		rows.Close()
		if err := rows.Err(); err != nil {
			return err
		}
		for _, x := range found {
			if x.id == op.OpID {
				if x.hash != op.PayloadHash {
					return refuse("payload_mismatch", "the op id was submitted with another payload")
				}
				existing = &Existing{State: x.state}
				return nil
			}
		}
		if len(found) > 0 {
			return refuse("reservation_used", "another call already used the reservation")
		}
		_, err = tx.Exec(ctx, `INSERT INTO ops (op_id, payload_hash, reservation_id, pass_id, account, key_id, kind, endpoint, method, target_host, target_hash, demand, state, max_sends)
			VALUES ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10, $11, $12, 'queued', $13)`,
			op.OpID, op.PayloadHash, op.ReservationID, op.PassID, op.Account, op.KeyID, op.Kind, op.Endpoint, op.Method, op.TargetHost, op.TargetHash, op.Demand, op.MaxSends)
		return err
	})
	return existing, err
}

// BeginSend records the op's next send, state 'sending', before it leaves: only while the pass is not cancelled, the
// op's reservation is open and still covers a send at its worst (confirmed credits so far, and every send whose outcome
// is or may be unknown at the worst), and the op has sends left. The send's id.
func (s *Store) BeginSend(ctx context.Context, opID string) (int64, int, error) {
	var id int64
	var n int
	err := s.tx(ctx, func(tx pgx.Tx) error {
		var pass string
		if err := tx.QueryRow(ctx, `SELECT pass_id FROM ops WHERE op_id = $1`, opID).Scan(&pass); err != nil {
			if errors.Is(err, pgx.ErrNoRows) {
				return refuse("unknown_op", "no such op")
			}
			return err
		}
		if err := passLock(ctx, tx, pass); err != nil {
			return err
		}
		var cancelled bool
		if err := tx.QueryRow(ctx, `SELECT EXISTS (SELECT 1 FROM pass_cancels WHERE pass_id = $1)`, pass).Scan(&cancelled); err != nil {
			return err
		}
		if cancelled {
			return refuse("cancelled", "the pass is cancelled")
		}
		var opState, rState, rID string
		var maxSends, sends, worst int
		var account, keyID, endpoint, host, hash string
		if err := tx.QueryRow(ctx, `SELECT o.state, o.max_sends, o.sends, o.reservation_id, r.state, r.worst, o.account, o.key_id, o.endpoint, o.target_host, o.target_hash
			FROM ops o JOIN reservations r ON r.id = o.reservation_id WHERE o.op_id = $1 FOR UPDATE OF o, r`, opID).
			Scan(&opState, &maxSends, &sends, &rID, &rState, &worst, &account, &keyID, &endpoint, &host, &hash); err != nil {
			return err
		}
		if opState != "queued" && opState != "active" {
			return refuse("op_closed", "the op is "+opState)
		}
		if rState != "open" {
			return refuse("reservation_closed", "the reservation is "+rState)
		}
		if sends >= maxSends {
			return refuse("send_budget", fmt.Sprintf("the op used its %d sends", maxSends))
		}
		var used int
		// A send whose outcome is or may be unknown counts at the worst, and at least 1: even a free call's is never resent.
		if err := tx.QueryRow(ctx, `SELECT COALESCE(SUM(CASE WHEN state = 'confirmed' THEN credits WHEN state IN ('unknown', 'sending') THEN GREATEST($2::integer, 1) ELSE 0 END), 0)
			FROM sends WHERE op_id = $1`, opID, worst).Scan(&used); err != nil {
			return err
		}
		// The reservation covers one send at its worst: what is left (worst - used) must still be that, so a send goes
		// only after sends that billed nothing (a 429) and none whose outcome is unknown.
		if used > 0 {
			return refuse("reservation_spent", fmt.Sprintf("the reservation of %d credits no longer covers a send (%d used or at risk)", worst, used))
		}
		n = sends + 1
		if err := tx.QueryRow(ctx, `INSERT INTO sends (op_id, n, pass_id, account, key_id, endpoint, target_host, target_hash, state, started_at)
			VALUES ($1, $2, $3, $4, $5, $6, $7, $8, 'sending', clock_timestamp()) RETURNING id`,
			opID, n, pass, account, keyID, endpoint, host, hash).Scan(&id); err != nil {
			return err
		}
		_, err := tx.Exec(ctx, `UPDATE ops SET sends = $2, state = 'active', started_at = COALESCE(started_at, clock_timestamp()) WHERE op_id = $1`, opID, n)
		return err
	})
	return id, n, err
}

// OpRecord is an op as the ledger holds it (a resubmit whose answer is no longer kept is answered from it).
type OpRecord struct {
	State   string
	Status  int
	Outcome string
	Sends   int
	Credits int
	Unknown int
}

// OpOf is the op's record.
func (s *Store) OpOf(ctx context.Context, opID string) (OpRecord, error) {
	var r OpRecord
	var status *int
	var outcome *string
	err := s.pool.QueryRow(ctx, `SELECT state, status, outcome, sends, credits, unknown_liability FROM ops WHERE op_id = $1`, opID).
		Scan(&r.State, &status, &outcome, &r.Sends, &r.Credits, &r.Unknown)
	if errors.Is(err, pgx.ErrNoRows) {
		return r, refuse("unknown_op", "no such op")
	}
	r.Status = deref(status)
	if outcome != nil {
		r.Outcome = *outcome
	}
	return r, err
}

// SendOutcome is what a send came to.
type SendOutcome struct {
	State             string // confirmed | unknown | not_sent
	Status            int
	ProviderErrorCode int
	RetryAfter        float64
	Credits           int
	Bytes             int
	Ms                float64
	Error             string
}

// FinishSend records a send's outcome (once: a send no longer 'sending' is left as it is).
func (s *Store) FinishSend(ctx context.Context, sendID int64, o SendOutcome) error {
	_, err := s.pool.Exec(ctx, `UPDATE sends SET state = $2, status = $3, provider_error_code = $4, retry_after_s = $5, credits = $6, bytes = $7, ms = $8,
		error = $9, answered_at = clock_timestamp() WHERE id = $1 AND state = 'sending'`,
		sendID, o.State, nullInt(o.Status), nullInt(o.ProviderErrorCode), nullFloat(o.RetryAfter), o.Credits, o.Bytes, o.Ms, nullable(o.Error))
	return err
}

func nullInt(n int) any {
	if n == 0 {
		return nil
	}
	return n
}

func nullFloat(f float64) any {
	if f == 0 {
		return nil
	}
	return f
}

// Totals are an op's figures from its sends.
type Totals struct {
	Sends   int
	Credits int // confirmed provider credits
	Unknown int // possible liability: the reservation's worst for each send whose outcome is unknown
}

// FinishOp ends the op (answered, failed, dropped, expired, cancelled or refused) with its figures from its sends, and
// records them on its reservation. A reservation no spend guard holds (ledger-only) is closed here: settled at its
// confirmed credits (what the pass's meter books), or released when nothing was sent or is at risk.
func (s *Store) FinishOp(ctx context.Context, opID, state string, status int, outcome string) (Totals, error) {
	var t Totals
	err := s.tx(ctx, func(tx pgx.Tx) error {
		var rID string
		if err := tx.QueryRow(ctx, `SELECT reservation_id FROM ops WHERE op_id = $1 FOR UPDATE`, opID).Scan(&rID); err != nil {
			return err
		}
		var worst int
		var guard *string
		var rState string
		if err := tx.QueryRow(ctx, `SELECT worst, guard_file, state FROM reservations WHERE id = $1 FOR UPDATE`, rID).Scan(&worst, &guard, &rState); err != nil {
			return err
		}
		var unknownN int
		if err := tx.QueryRow(ctx, `SELECT COUNT(*), COALESCE(SUM(credits) FILTER (WHERE state = 'confirmed'), 0), COUNT(*) FILTER (WHERE state IN ('unknown', 'sending'))
			FROM sends WHERE op_id = $1`, opID).Scan(&t.Sends, &t.Credits, &unknownN); err != nil {
			return err
		}
		t.Unknown = unknownN * worst
		if _, err := tx.Exec(ctx, `UPDATE ops SET state = $2, status = $3, outcome = $4, credits = $5, unknown_liability = $6, finished_at = clock_timestamp() WHERE op_id = $1`,
			opID, state, nullInt(status), nullable(outcome), t.Credits, t.Unknown); err != nil {
			return err
		}
		if _, err := tx.Exec(ctx, `UPDATE reservations SET confirmed = $2, unknown_liability = $3 WHERE id = $1`, rID, t.Credits, t.Unknown); err != nil {
			return err
		}
		if guard == nil && rState == "open" {
			if t.Credits == 0 && t.Unknown == 0 {
				_, err := tx.Exec(ctx, `UPDATE reservations SET state = 'released', charged = 0, settled_by = 'go', closed_at = clock_timestamp() WHERE id = $1`, rID)
				return err
			}
			_, err := tx.Exec(ctx, `UPDATE reservations SET state = 'settled', charged = $2, settled_by = 'go', closed_at = clock_timestamp() WHERE id = $1`, rID, t.Credits)
			return err
		}
		return nil
	})
	return t, err
}

// Closed is a reservation's state after a settle, release or claim, and what was charged.
type Closed struct {
	State   string // open (busy: a call of it may still send) | settled | released
	Charged int
	Was     string // absent (a claim found none: a tombstone was written), open, closed
}

func liveOp(ctx context.Context, tx pgx.Tx, rID string) (bool, bool, error) {
	var state *string
	err := tx.QueryRow(ctx, `SELECT state FROM ops WHERE reservation_id = $1 FOR UPDATE`, rID).Scan(&state)
	if errors.Is(err, pgx.ErrNoRows) {
		return false, false, nil
	}
	if err != nil {
		return false, false, err
	}
	return true, *state == "queued" || *state == "active", nil
}

// Settle records what PHP booked for the reservation (by: pass, reconciler): once; refused (busy) while a call of it may
// still send. A reservation closed already is answered as it is.
func (s *Store) Settle(ctx context.Context, id string, charged int, by string) (Closed, error) {
	var c Closed
	err := s.tx(ctx, func(tx pgx.Tx) error {
		var state string
		var was *int
		if err := tx.QueryRow(ctx, `SELECT state, charged FROM reservations WHERE id = $1 FOR UPDATE`, id).Scan(&state, &was); err != nil {
			if errors.Is(err, pgx.ErrNoRows) {
				return refuse("unknown_reservation", "no such reservation")
			}
			return err
		}
		if state != "open" {
			c = Closed{State: state, Charged: deref(was), Was: "closed"}
			return nil
		}
		_, live, err := liveOp(ctx, tx, id)
		if err != nil {
			return err
		}
		if live {
			return refuse("busy", "a call of the reservation may still send")
		}
		if _, err := tx.Exec(ctx, `UPDATE reservations SET state = 'settled', charged = $2, settled_by = $3, closed_at = clock_timestamp() WHERE id = $1`, id, charged, by); err != nil {
			return err
		}
		c = Closed{State: "settled", Charged: charged, Was: "open"}
		return nil
	})
	return c, err
}

// Release gives the reservation back (by: pass, reconciler): only when no call of it sent anything billed or at risk
// (refused: has_charges) and none may still send (busy). Absent, it is written released (a tombstone), so a call that
// arrives late under it is refused.
func (s *Store) Release(ctx context.Context, id string, by string) (Closed, error) {
	var c Closed
	err := s.tx(ctx, func(tx pgx.Tx) error {
		tag, err := tx.Exec(ctx, `INSERT INTO reservations (id, pass_id, worst, state, charged, settled_by, closed_at) VALUES ($1, '', 0, 'released', 0, $2, clock_timestamp())
			ON CONFLICT (id) DO NOTHING`, id, by)
		if err != nil {
			return err
		}
		if tag.RowsAffected() == 1 {
			c = Closed{State: "released", Was: "absent"}
			return nil
		}
		var state string
		var was *int
		var confirmed, unknown int
		if err := tx.QueryRow(ctx, `SELECT state, charged, confirmed, unknown_liability FROM reservations WHERE id = $1 FOR UPDATE`, id).Scan(&state, &was, &confirmed, &unknown); err != nil {
			return err
		}
		if state != "open" {
			c = Closed{State: state, Charged: deref(was), Was: "closed"}
			return nil
		}
		_, live, err := liveOp(ctx, tx, id)
		if err != nil {
			return err
		}
		if live {
			return refuse("busy", "a call of the reservation may still send")
		}
		if confirmed > 0 || unknown > 0 {
			return refuse("has_charges", fmt.Sprintf("its call has %d confirmed credits and %d at risk: settle it", confirmed, unknown))
		}
		if _, err := tx.Exec(ctx, `UPDATE reservations SET state = 'released', charged = 0, settled_by = $2, closed_at = clock_timestamp() WHERE id = $1`, id, by); err != nil {
			return err
		}
		c = Closed{State: "released", Was: "open"}
		return nil
	})
	return c, err
}

// Claim closes the reservation of a pass whose process is gone (the reconciler, PHP's rules): absent, it is written
// released (no call of it was ever submitted, and none can be now); open with no call, released; open with a call that
// may still send, left open (busy); open with a finished call, settled at its confirmed credits plus the worst of each
// send whose outcome is unknown (as PHP books an unknown outcome). A closed one is answered as it is.
func (s *Store) Claim(ctx context.Context, id string) (Closed, error) {
	var c Closed
	err := s.tx(ctx, func(tx pgx.Tx) error {
		tag, err := tx.Exec(ctx, `INSERT INTO reservations (id, pass_id, worst, state, charged, settled_by, closed_at) VALUES ($1, '', 0, 'released', 0, 'tombstone', clock_timestamp())
			ON CONFLICT (id) DO NOTHING`, id)
		if err != nil {
			return err
		}
		if tag.RowsAffected() == 1 {
			c = Closed{State: "released", Was: "absent"}
			return nil
		}
		var state string
		var was *int
		var confirmed, unknown int
		if err := tx.QueryRow(ctx, `SELECT state, charged, confirmed, unknown_liability FROM reservations WHERE id = $1 FOR UPDATE`, id).Scan(&state, &was, &confirmed, &unknown); err != nil {
			return err
		}
		if state != "open" {
			c = Closed{State: state, Charged: deref(was), Was: "closed"}
			return nil
		}
		has, live, err := liveOp(ctx, tx, id)
		if err != nil {
			return err
		}
		switch {
		case live:
			c = Closed{State: "open", Was: "open"}
			return nil
		case !has || (confirmed == 0 && unknown == 0):
			_, err = tx.Exec(ctx, `UPDATE reservations SET state = 'released', charged = 0, settled_by = 'reconciler', closed_at = clock_timestamp() WHERE id = $1`, id)
			c = Closed{State: "released", Was: "open"}
		default:
			_, err = tx.Exec(ctx, `UPDATE reservations SET state = 'settled', charged = $2, settled_by = 'reconciler', closed_at = clock_timestamp() WHERE id = $1`, id, confirmed+unknown)
			c = Closed{State: "settled", Charged: confirmed + unknown, Was: "open"}
		}
		return err
	})
	return c, err
}

func deref(p *int) int {
	if p == nil {
		return 0
	}
	return *p
}

// OpenReservation is a reservation not closed yet, with the state of its call.
type OpenReservation struct {
	ID         string    `json:"id"`
	PassID     string    `json:"pass_id"`
	Account    string    `json:"account"`
	Worst      int       `json:"worst"`
	GuardFile  string    `json:"guard_file,omitempty"`
	Ticket     string    `json:"ticket,omitempty"`
	OwnerPID   int       `json:"owner_pid"`
	OwnerStart int64     `json:"owner_start"`
	OpState    string    `json:"op_state"`
	Confirmed  int       `json:"confirmed"`
	Unknown    int       `json:"unknown_liability"`
	CreatedAt  time.Time `json:"created_at"`
}

// Open is the reservations still open that were made more than olderThan ago.
func (s *Store) Open(ctx context.Context, olderThan time.Duration) ([]OpenReservation, error) {
	rows, err := s.pool.Query(ctx, `SELECT r.id, r.pass_id, r.account, r.worst, COALESCE(r.guard_file, ''), COALESCE(r.ticket, ''), r.owner_pid, r.owner_start,
		COALESCE(o.state, ''), r.confirmed, r.unknown_liability, r.created_at
		FROM reservations r LEFT JOIN ops o ON o.reservation_id = r.id
		WHERE r.state = 'open' AND r.created_at < clock_timestamp() - $1::interval ORDER BY r.created_at LIMIT 10000`, fmt.Sprintf("%f seconds", olderThan.Seconds()))
	if err != nil {
		return nil, err
	}
	defer rows.Close()
	var out []OpenReservation
	for rows.Next() {
		var r OpenReservation
		if err := rows.Scan(&r.ID, &r.PassID, &r.Account, &r.Worst, &r.GuardFile, &r.Ticket, &r.OwnerPID, &r.OwnerStart, &r.OpState, &r.Confirmed, &r.Unknown, &r.CreatedAt); err != nil {
			return nil, err
		}
		out = append(out, r)
	}
	return out, rows.Err()
}

// CancelPass commits the pass's cancel: from its commit no send of the pass is begun (BeginSend), no call submitted.
func (s *Store) CancelPass(ctx context.Context, pass, reason string) error {
	return s.tx(ctx, func(tx pgx.Tx) error {
		if err := passLock(ctx, tx, pass); err != nil {
			return err
		}
		// clock_timestamp, under the pass's lock: every send begun before it has an earlier start (BeginSend).
		_, err := tx.Exec(ctx, `INSERT INTO pass_cancels (pass_id, reason, cancelled_at) VALUES ($1, $2, clock_timestamp()) ON CONFLICT (pass_id) DO NOTHING`, pass, reason)
		return err
	})
}

// Cancelled says whether the pass's cancel is committed.
func (s *Store) Cancelled(ctx context.Context, pass string) (bool, error) {
	var c bool
	err := s.pool.QueryRow(ctx, `SELECT EXISTS (SELECT 1 FROM pass_cancels WHERE pass_id = $1)`, pass).Scan(&c)
	return c, err
}

// Recover runs at start: a send the transport left 'sending' (it stopped while the send was out) becomes 'unknown', and
// each op left queued or active ends (dropped when nothing was sent, else failed), its figures on its reservation. How
// many sends and ops it changed.
func (s *Store) Recover(ctx context.Context) (int, int, error) {
	tag, err := s.pool.Exec(ctx, `UPDATE sends SET state = 'unknown', error = 'interrupted: the transport stopped while it was out', answered_at = clock_timestamp() WHERE state = 'sending'`)
	if err != nil {
		return 0, 0, err
	}
	rows, err := s.pool.Query(ctx, `SELECT op_id, sends FROM ops WHERE state IN ('queued', 'active')`)
	if err != nil {
		return 0, 0, err
	}
	type live struct {
		id    string
		sends int
	}
	var ops []live
	for rows.Next() {
		var l live
		if err := rows.Scan(&l.id, &l.sends); err != nil {
			rows.Close()
			return 0, 0, err
		}
		ops = append(ops, l)
	}
	rows.Close()
	for _, o := range ops {
		state := "failed"
		if o.sends == 0 {
			state = "dropped"
		}
		if _, err := s.FinishOp(ctx, o.id, state, 0, "interrupted: the transport stopped"); err != nil {
			return 0, 0, err
		}
	}
	return int(tag.RowsAffected()), len(ops), nil
}

// Summary is the ledger's figures (one pass's, or every pass's).
type Summary struct {
	Reservations map[string]int `json:"reservations"` // by state
	OpenWorst    int            `json:"open_worst"`
	Confirmed    int            `json:"confirmed_credits"`
	Unknown      int            `json:"unknown_liability"`
	Charged      int            `json:"charged"`
	Ops          map[string]int `json:"ops"`   // by state
	Sends        map[string]int `json:"sends"` // by state
	SendCredits  int            `json:"send_credits"`
}

// Summarize is the figures of pass ("" for every pass).
func (s *Store) Summarize(ctx context.Context, pass string) (Summary, error) {
	sum := Summary{Reservations: map[string]int{}, Ops: map[string]int{}, Sends: map[string]int{}}
	cond := ""
	args := []any{}
	if pass != "" {
		cond = " WHERE pass_id = $1"
		args = append(args, pass)
	}
	count := func(q string, into map[string]int) error {
		rows, err := s.pool.Query(ctx, q, args...)
		if err != nil {
			return err
		}
		defer rows.Close()
		for rows.Next() {
			var k string
			var n int
			if err := rows.Scan(&k, &n); err != nil {
				return err
			}
			into[k] = n
		}
		return rows.Err()
	}
	if err := count(`SELECT state, COUNT(*) FROM reservations`+cond+` GROUP BY state`, sum.Reservations); err != nil {
		return sum, err
	}
	if err := count(`SELECT state, COUNT(*) FROM ops`+cond+` GROUP BY state`, sum.Ops); err != nil {
		return sum, err
	}
	if err := count(`SELECT state, COUNT(*) FROM sends`+cond+` GROUP BY state`, sum.Sends); err != nil {
		return sum, err
	}
	if err := s.pool.QueryRow(ctx, `SELECT COALESCE(SUM(worst) FILTER (WHERE state = 'open'), 0), COALESCE(SUM(confirmed), 0), COALESCE(SUM(unknown_liability), 0), COALESCE(SUM(charged), 0)
		FROM reservations`+cond, args...).Scan(&sum.OpenWorst, &sum.Confirmed, &sum.Unknown, &sum.Charged); err != nil {
		return sum, err
	}
	err := s.pool.QueryRow(ctx, `SELECT COALESCE(SUM(credits) FILTER (WHERE state = 'confirmed'), 0) FROM sends`+cond, args...).Scan(&sum.SendCredits)
	return sum, err
}

// Prune deletes what closed more than keep ago: sends and ops of finished calls, closed reservations without a call
// left, and old cancels. Open reservations and live calls are never pruned.
func (s *Store) Prune(ctx context.Context, keep time.Duration) error {
	cut := fmt.Sprintf("%f seconds", keep.Seconds())
	return s.tx(ctx, func(tx pgx.Tx) error {
		for _, q := range []string{
			`DELETE FROM sends WHERE op_id IN (SELECT op_id FROM ops WHERE finished_at < clock_timestamp() - $1::interval AND state NOT IN ('queued', 'active'))`,
			`DELETE FROM ops WHERE finished_at < clock_timestamp() - $1::interval AND state NOT IN ('queued', 'active')
				AND reservation_id IN (SELECT id FROM reservations WHERE state <> 'open')`,
			`DELETE FROM reservations r WHERE state <> 'open' AND closed_at < clock_timestamp() - $1::interval AND NOT EXISTS (SELECT 1 FROM ops o WHERE o.reservation_id = r.id)`,
			`DELETE FROM pass_cancels WHERE cancelled_at < clock_timestamp() - $1::interval`,
		} {
			if _, err := tx.Exec(ctx, q, cut); err != nil {
				return err
			}
		}
		return nil
	})
}
