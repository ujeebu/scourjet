package transport

import (
	"context"
	"path/filepath"
	"testing"

	"scourjet/sjd/internal/ledger"
	"scourjet/sjd/internal/ledger/ledgertest"
)

// Postgres down while sends are out: their outcomes wait in the spool, in order, on disk; a restart reads them back,
// and they reach the ledger once it answers, before anything else (Recover).
func TestOutcomesTheLedgerCouldNotTakeWaitInTheSpoolAcrossARestart(t *testing.T) {
	ctx := context.Background()
	store := ledgertest.Store(t)
	if _, err := store.Submit(ctx, ledger.Reservation{ID: "t1", PassID: "p1", KeyID: "k", Worst: 10, GuardFile: "/g.json", Ticket: "t1"},
		ledger.Op{OpID: "p1/1", PayloadHash: "h", ReservationID: "t1", PassID: "p1", KeyID: "k", Kind: "pages", Endpoint: "/markdown", Method: "GET", MaxSends: 4}); err != nil {
		t.Fatal(err)
	}
	sendID, _, err := store.BeginSend(ctx, "p1/1")
	if err != nil {
		t.Fatal(err)
	}
	path := filepath.Join(t.TempDir(), "spool.jsonl")
	sp, err := newSpool(path, 10)
	if err != nil {
		t.Fatal(err)
	}
	// The ledger did not answer when the send was answered and the call ended.
	so := ledger.SendOutcome{State: "confirmed", Status: 200, Credits: 5}
	if err := sp.add(spoolEntry{Kind: "finish_send", SendID: sendID, Send: &so}); err != nil {
		t.Fatal(err)
	}
	if err := sp.add(spoolEntry{Kind: "finish_op", OpID: "p1/1", State: "answered", Status: 200}); err != nil {
		t.Fatal(err)
	}
	// The transport restarts: the spool is read back from its file.
	again, err := newSpool(path, 10)
	if err != nil || again.size() != 2 {
		t.Fatalf("read back %d entries, %v", again.size(), err)
	}
	svc, err := New(Config{Hosts: []string{"x"}, SpoolPath: path}, store)
	if err != nil {
		t.Fatal(err)
	}
	if err := svc.Recover(ctx); err != nil {
		t.Fatal(err)
	}
	sum, _ := store.Summarize(ctx, "p1")
	if sum.Sends["confirmed"] != 1 || sum.SendCredits != 5 || sum.Ops["answered"] != 1 || sum.Unknown != 0 {
		t.Fatalf("the spool's outcomes did not reach the ledger first: %+v", sum)
	}
	if svc.spool.busy() {
		t.Fatal("the spool is not empty")
	}
	full, _ := newSpool("", 1)
	full.add(spoolEntry{Kind: "finish_op", OpID: "x"}) //nolint:errcheck
	if err := full.add(spoolEntry{Kind: "finish_op", OpID: "y"}); err != errSpoolFull {
		t.Fatalf("a full spool: %v", err)
	}
}
