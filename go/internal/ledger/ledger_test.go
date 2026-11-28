package ledger_test

import (
	"context"
	"fmt"
	"sync"
	"testing"
	"time"

	"scourjet/sjd/internal/ledger"
	"scourjet/sjd/internal/ledger/ledgertest"
)

var ctx = context.Background()

func res(id, pass string, worst int, guarded bool) ledger.Reservation {
	r := ledger.Reservation{ID: id, PassID: pass, Account: "acct", KeyID: "key1", Worst: worst, OwnerPID: 42, OwnerStart: 7}
	if guarded {
		r.GuardFile, r.Ticket = "/storage/guards/d/s.json", id
	}
	return r
}

func op(id, rid, pass string, maxSends int) ledger.Op {
	return ledger.Op{OpID: id, PayloadHash: "h-" + id, ReservationID: rid, PassID: pass, Account: "acct", KeyID: "key1", Kind: "pages",
		Endpoint: "/markdown", Method: "GET", TargetHost: "example.com", TargetHash: "th", Demand: true, MaxSends: maxSends}
}

func must(t *testing.T, err error) {
	t.Helper()
	if err != nil {
		t.Fatal(err)
	}
}

func refused(t *testing.T, err error, code string) {
	t.Helper()
	r, ok := ledger.IsRefusal(err)
	if !ok || r.Code != code {
		t.Fatalf("want refusal %s, got %v", code, err)
	}
}

func send(t *testing.T, s *ledger.Store, opID string, o ledger.SendOutcome) {
	t.Helper()
	id, _, err := s.BeginSend(ctx, opID)
	must(t, err)
	must(t, s.FinishSend(ctx, id, o))
}

func TestAnAnsweredCallIsSettledOnceByThePass(t *testing.T) {
	s := ledgertest.Store(t)
	_, err := s.Submit(ctx, res("t1", "p1", 10, true), op("p1/1", "t1", "p1", 4))
	must(t, err)
	send(t, s, "p1/1", ledger.SendOutcome{State: "confirmed", Status: 200, Credits: 5})
	tot, err := s.FinishOp(ctx, "p1/1", "answered", 200, "")
	must(t, err)
	if tot.Credits != 5 || tot.Unknown != 0 || tot.Sends != 1 {
		t.Fatalf("totals %+v", tot)
	}
	c, err := s.Settle(ctx, "t1", 5, "pass")
	must(t, err)
	if c.State != "settled" || c.Charged != 5 || c.Was != "open" {
		t.Fatalf("settle %+v", c)
	}
	c, err = s.Settle(ctx, "t1", 99, "reconciler")
	must(t, err)
	if c.Charged != 5 || c.Was != "closed" {
		t.Fatalf("a second settlement changed it: %+v", c)
	}
	sum, err := s.Summarize(ctx, "p1")
	must(t, err)
	if sum.Confirmed != 5 || sum.Charged != 5 || sum.SendCredits != 5 || sum.Unknown != 0 {
		t.Fatalf("summary %+v", sum)
	}
}

func TestASendWhoseOutcomeIsUnknownUsesTheReservation(t *testing.T) {
	s := ledgertest.Store(t)
	_, err := s.Submit(ctx, res("t1", "p1", 10, true), op("p1/1", "t1", "p1", 4))
	must(t, err)
	send(t, s, "p1/1", ledger.SendOutcome{State: "unknown", Error: "timed out"})
	_, _, err = s.BeginSend(ctx, "p1/1")
	refused(t, err, "reservation_spent")
	tot, err := s.FinishOp(ctx, "p1/1", "failed", 0, "timeout")
	must(t, err)
	if tot.Unknown != 10 || tot.Credits != 0 {
		t.Fatalf("an unknown send is liable at the worst: %+v", tot)
	}
}

func TestA429BillingNothingLeavesRoomForAnotherSendWithinTheBudget(t *testing.T) {
	s := ledgertest.Store(t)
	_, err := s.Submit(ctx, res("t1", "p1", 10, true), op("p1/1", "t1", "p1", 2))
	must(t, err)
	send(t, s, "p1/1", ledger.SendOutcome{State: "confirmed", Status: 429})
	send(t, s, "p1/1", ledger.SendOutcome{State: "confirmed", Status: 429})
	_, _, err = s.BeginSend(ctx, "p1/1")
	refused(t, err, "send_budget")

	_, err = s.Submit(ctx, res("t2", "p1", 10, true), op("p1/2", "t2", "p1", 4))
	must(t, err)
	send(t, s, "p1/2", ledger.SendOutcome{State: "confirmed", Status: 200, Credits: 1})
	_, _, err = s.BeginSend(ctx, "p1/2")
	refused(t, err, "reservation_spent")
}

func TestASubmitAgainJoinsTheOpAndADifferentOneIsRefused(t *testing.T) {
	s := ledgertest.Store(t)
	ex, err := s.Submit(ctx, res("t1", "p1", 10, true), op("p1/1", "t1", "p1", 4))
	must(t, err)
	if ex != nil {
		t.Fatal("a new op is no existing one")
	}
	ex, err = s.Submit(ctx, res("t1", "p1", 10, true), op("p1/1", "t1", "p1", 4))
	must(t, err)
	if ex == nil || ex.State != "queued" {
		t.Fatalf("the same op again is the one there: %+v", ex)
	}
	other := op("p1/1", "t1", "p1", 4)
	other.PayloadHash = "another"
	_, err = s.Submit(ctx, res("t1", "p1", 10, true), other)
	refused(t, err, "payload_mismatch")
	_, err = s.Submit(ctx, res("t1", "p1", 10, true), op("p1/2", "t1", "p1", 4))
	refused(t, err, "reservation_used")
	_, err = s.Submit(ctx, res("t1", "p2", 10, true), op("p2/1", "t1", "p2", 4))
	refused(t, err, "reservation_of_another_pass")
}

func TestNoSendIsBegunAfterACommittedCancel(t *testing.T) {
	s := ledgertest.Store(t)
	_, err := s.Submit(ctx, res("t1", "p1", 10, true), op("p1/1", "t1", "p1", 4))
	must(t, err)
	must(t, s.CancelPass(ctx, "p1", "the person stopped it"))
	_, _, err = s.BeginSend(ctx, "p1/1")
	refused(t, err, "cancelled")
	_, err = s.Submit(ctx, res("t2", "p1", 10, true), op("p1/2", "t2", "p1", 4))
	refused(t, err, "cancelled")
}

func TestACancelRacingSendsLetsNoSendBeginAfterIt(t *testing.T) {
	s := ledgertest.Store(t)
	const n = 40
	for i := 0; i < n; i++ {
		id := fmt.Sprintf("t%d", i)
		_, err := s.Submit(ctx, res(id, "p1", 10, true), op(fmt.Sprintf("p1/%d", i), id, "p1", 4))
		must(t, err)
	}
	var wg sync.WaitGroup
	for i := 0; i < n; i++ {
		wg.Add(1)
		go func(i int) {
			defer wg.Done()
			if i == n/2 {
				must(t, s.CancelPass(ctx, "p1", "stop"))
				return
			}
			s.BeginSend(ctx, fmt.Sprintf("p1/%d", i)) //nolint:errcheck // refused after the cancel, as it should
		}(i)
	}
	wg.Wait()
	var after int
	must(t, s.Pool().QueryRow(ctx, `SELECT COUNT(*) FROM sends s, pass_cancels c WHERE c.pass_id = 'p1' AND s.started_at >= c.cancelled_at`).Scan(&after))
	if after != 0 {
		t.Fatalf("%d sends began after the committed cancel", after)
	}
}

func TestTheReconcilerClaimsADeadPassesReservations(t *testing.T) {
	s := ledgertest.Store(t)
	// Reserved by PHP, never submitted (PHP died before): a tombstone, and a late call under it is refused.
	c, err := s.Claim(ctx, "never")
	must(t, err)
	if c.State != "released" || c.Was != "absent" {
		t.Fatalf("absent: %+v", c)
	}
	_, err = s.Submit(ctx, res("never", "p1", 10, true), op("p1/9", "never", "p1", 4))
	refused(t, err, "reservation_closed")

	// Submitted, still queued: busy, left open.
	_, err = s.Submit(ctx, res("t1", "p1", 10, true), op("p1/1", "t1", "p1", 4))
	must(t, err)
	c, err = s.Claim(ctx, "t1")
	must(t, err)
	if c.State != "open" {
		t.Fatalf("a live call's reservation is left: %+v", c)
	}

	// Finished: a confirmed send at its credits, an unknown one at the worst.
	send(t, s, "p1/1", ledger.SendOutcome{State: "confirmed", Status: 200, Credits: 7})
	_, err = s.FinishOp(ctx, "p1/1", "answered", 200, "")
	must(t, err)
	c, err = s.Claim(ctx, "t1")
	must(t, err)
	if c.State != "settled" || c.Charged != 7 {
		t.Fatalf("confirmed: %+v", c)
	}
	_, err = s.Submit(ctx, res("t2", "p1", 10, true), op("p1/2", "t2", "p1", 4))
	must(t, err)
	send(t, s, "p1/2", ledger.SendOutcome{State: "unknown"})
	_, err = s.FinishOp(ctx, "p1/2", "failed", 0, "timeout")
	must(t, err)
	c, err = s.Claim(ctx, "t2")
	must(t, err)
	if c.State != "settled" || c.Charged != 10 {
		t.Fatalf("unknown: %+v", c)
	}
	// Dropped before any send: released.
	_, err = s.Submit(ctx, res("t3", "p1", 10, true), op("p1/3", "t3", "p1", 4))
	must(t, err)
	_, err = s.FinishOp(ctx, "p1/3", "dropped", 0, "the caller went away")
	must(t, err)
	c, err = s.Claim(ctx, "t3")
	must(t, err)
	if c.State != "released" {
		t.Fatalf("dropped: %+v", c)
	}
	// Claimed twice: the same answer, nothing booked again.
	c, err = s.Claim(ctx, "t2")
	must(t, err)
	if c.State != "settled" || c.Charged != 10 || c.Was != "closed" {
		t.Fatalf("again: %+v", c)
	}
}

func TestRecoveryMarksASendLeftOutUnknown(t *testing.T) {
	s := ledgertest.Store(t)
	_, err := s.Submit(ctx, res("t1", "p1", 10, true), op("p1/1", "t1", "p1", 4))
	must(t, err)
	if _, _, err := s.BeginSend(ctx, "p1/1"); err != nil {
		t.Fatal(err)
	}
	// The transport stops here: the send is out, its answer never recorded.
	_, err = s.Submit(ctx, res("t2", "p1", 10, true), op("p1/2", "t2", "p1", 4))
	must(t, err)
	sends, ops, err := s.Recover(ctx)
	must(t, err)
	if sends != 1 || ops != 2 {
		t.Fatalf("recovered %d sends, %d ops", sends, ops)
	}
	c, err := s.Claim(ctx, "t1")
	must(t, err)
	if c.State != "settled" || c.Charged != 10 {
		t.Fatalf("the interrupted send is liable at the worst: %+v", c)
	}
	c, err = s.Claim(ctx, "t2")
	must(t, err)
	if c.State != "released" {
		t.Fatalf("the queued call never sent: %+v", c)
	}
}

func TestALedgerOnlyReservationClosesWithItsCall(t *testing.T) {
	s := ledgertest.Store(t)
	_, err := s.Submit(ctx, res("l1", "p1", 10, false), op("p1/1", "l1", "p1", 4))
	must(t, err)
	send(t, s, "p1/1", ledger.SendOutcome{State: "confirmed", Status: 200, Credits: 3})
	_, err = s.FinishOp(ctx, "p1/1", "answered", 200, "")
	must(t, err)
	_, err = s.Submit(ctx, res("l2", "p1", 10, false), op("p1/2", "l2", "p1", 4))
	must(t, err)
	_, err = s.FinishOp(ctx, "p1/2", "expired", 0, "")
	must(t, err)
	sum, err := s.Summarize(ctx, "p1")
	must(t, err)
	if sum.Reservations["settled"] != 1 || sum.Reservations["released"] != 1 || sum.Charged != 3 {
		t.Fatalf("summary %+v", sum)
	}
}

func TestAReleaseOfACallThatBilledIsRefused(t *testing.T) {
	s := ledgertest.Store(t)
	_, err := s.Submit(ctx, res("t1", "p1", 10, true), op("p1/1", "t1", "p1", 4))
	must(t, err)
	send(t, s, "p1/1", ledger.SendOutcome{State: "confirmed", Status: 200, Credits: 2})
	_, err = s.Release(ctx, "t1", "pass")
	refused(t, err, "busy")
	_, err = s.FinishOp(ctx, "p1/1", "answered", 200, "")
	must(t, err)
	_, err = s.Release(ctx, "t1", "pass")
	refused(t, err, "has_charges")
	c, err := s.Release(ctx, "t-new", "pass")
	must(t, err)
	if c.State != "released" || c.Was != "absent" {
		t.Fatalf("an absent one is a tombstone: %+v", c)
	}
}

func TestOpenListsReservationsOlderThanAsked(t *testing.T) {
	s := ledgertest.Store(t)
	_, err := s.Submit(ctx, res("t1", "p1", 10, true), op("p1/1", "t1", "p1", 4))
	must(t, err)
	open, err := s.Open(ctx, time.Hour)
	must(t, err)
	if len(open) != 0 {
		t.Fatalf("none is an hour old: %v", open)
	}
	open, err = s.Open(ctx, 0)
	must(t, err)
	if len(open) != 1 || open[0].GuardFile == "" || open[0].OwnerPID != 42 || open[0].OpState != "queued" {
		t.Fatalf("open %+v", open)
	}
}

func TestMigrateTwiceChangesNothing(t *testing.T) {
	s := ledgertest.Store(t)
	must(t, s.Migrate(ctx))
}
