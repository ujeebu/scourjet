// Package ledgertest gives a test a ledger of its own: a fresh schema in the dev database, dropped when the test ends.
//
// The database is ScourJet's dev Postgres (SCOURJET_V2_DB_HOST, _PORT, _USER, _PASSWORD: storage/scourjet/settings/
// v2-db.env loaded into the environment) and the database SJ_GO_TEST_DB (default sj_go). Without those settings the
// test is skipped, saying why.
package ledgertest

import (
	"context"
	"crypto/rand"
	"encoding/hex"
	"os"
	"testing"

	"github.com/jackc/pgx/v5"

	"scourjet/sjd/internal/ledger"
)

// Env is the environment lookup the test ledger connects with: the test database instead of the service's.
func Env(k string) (string, bool) {
	if k == "SJ_GO_DB_NAME" {
		if v := os.Getenv("SJ_GO_TEST_DB"); v != "" {
			return v, true
		}
		return "sj_go", true
	}
	if k == "SJ_GO_DB_URL" {
		return "", false
	}
	return os.LookupEnv(k)
}

// Store is a migrated ledger in a schema of its own, dropped at the test's end.
func Store(t testing.TB) *ledger.Store {
	t.Helper()
	s, _ := StoreIn(t)
	return s
}

// StoreIn is Store, and the schema's name (for a process the test starts on the same ledger).
func StoreIn(t testing.TB) (*ledger.Store, string) {
	t.Helper()
	if os.Getenv("SCOURJET_V2_DB_HOST") == "" {
		t.Skip("no dev database: load storage/scourjet/settings/v2-db.env (SCOURJET_V2_DB_*) to run the ledger tests")
	}
	ctx := context.Background()
	b := make([]byte, 6)
	if _, err := rand.Read(b); err != nil {
		t.Fatal(err)
	}
	schema := "t_" + hex.EncodeToString(b)
	cfg, err := ledger.Config(Env)
	if err != nil {
		t.Fatal(err)
	}
	conn, err := pgx.ConnectConfig(ctx, cfg.ConnConfig.Copy())
	if err != nil {
		t.Fatalf("the test database does not answer: %v", err)
	}
	if _, err := conn.Exec(ctx, `CREATE SCHEMA `+schema); err != nil {
		conn.Close(ctx)
		t.Fatal(err)
	}
	conn.Close(ctx)
	s, err := ledger.Open(ctx, cfg, schema)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() {
		s.Close()
		c, err := pgx.ConnectConfig(context.Background(), cfg.ConnConfig.Copy())
		if err != nil {
			return
		}
		defer c.Close(context.Background())
		c.Exec(context.Background(), `DROP SCHEMA `+schema+` CASCADE`) //nolint:errcheck
	})
	if err := s.Migrate(ctx); err != nil {
		t.Fatal(err)
	}
	return s, schema
}
