// Command sjtransport is ScourJet's Go transport: a long-running local service that sends the Ujeebu calls a pass asks
// for (package transport), one admission controller per key shared by every pass and account on the server, every send
// in the send log and every call under PHP's credit reservation in the ledger (package ledger, Postgres).
//
//	sjtransport [-socket /run/scourjet-transport/sjt.sock] [-hosts api.ujeebu.com] [-rate 1] [-search 2] [-pages 4] ...
//	            [-refresh-cmd "php .../bin/scourjet-refresh.php --storage=DIR"] [-schedule-every 1m] [-schedule-jitter 10m] ...
//	sjtransport -migrate-only
//
// PHP talks to it over the unix socket (mode 0600: only the app user, which runs it, can). The database comes from the
// environment (ledger.Config: SCOURJET_V2_DB_HOST, _PORT, _USER, _PASSWORD and SJ_GO_DB_NAME, or SJ_GO_DB_URL); the
// password is never logged. At start it applies its migrations, replays its spool, and ends what a run that stopped
// left live (a send left out becomes unknown). Every -reconcile-every it runs -reconcile (PHP's reconciler, which
// settles the reservations of passes whose process died, by PHP's rules), and prunes what closed more than -keep ago.
// SIGTERM: no new call is taken, queued ones are dropped (free), sends out are waited for up to -drain.
//
// With -refresh-cmd (SJ_GO_REFRESH: bin/scourjet-refresh.php with its storage), the service also runs the scheduler of
// refreshes (package schedule, Go step 5): every -schedule-every it asks PHP for the schedules, records each slot that came
// due as an occurrence in Postgres, and asks PHP to start its refresh after the slot's jitter, once (a lease, PHP's memory
// of the occurrence id). While PHP says the parked refresh_core is off it starts nothing and the cron scheduler keeps the
// schedules.
package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"io"
	"log/slog"
	"net/http"
	"os"
	"os/exec"
	"os/signal"
	"strings"
	"syscall"
	"time"

	"scourjet/sjd/internal/fetch"
	"scourjet/sjd/internal/ledger"
	"scourjet/sjd/internal/schedule"
	"scourjet/sjd/internal/transport"
)

func main() {
	if err := run(os.Args[1:], os.LookupEnv, os.Stderr); err != nil {
		fmt.Fprintln(os.Stderr, "sjtransport:", err)
		os.Exit(1)
	}
}

func envOr(env func(string) (string, bool), k, def string) string {
	if v, ok := env(k); ok && v != "" {
		return v
	}
	return def
}

func run(args []string, env func(string) (string, bool), logOut io.Writer) error {
	fs := flag.NewFlagSet("sjtransport", flag.ContinueOnError)
	socket := fs.String("socket", envOr(env, "SCOURJET_GO_SOCKET", "/run/scourjet-transport/sjt.sock"), "the unix socket PHP calls (PHP reads SCOURJET_GO_SOCKET too)")
	hosts := fs.String("hosts", envOr(env, "SJ_GO_HOSTS", "api.ujeebu.com"), "the hosts calls may go to, comma-separated")
	rate := fs.Float64("rate", 1, "starts a second per key")
	search := fs.Int("search", 2, "searches in flight per key")
	pages := fs.Int("pages", 4, "page reads in flight per key")
	crawl := fs.Int("crawl", 2, "crawl calls in flight per key")
	siteSpacing := fs.Duration("site-spacing", 250*time.Millisecond, "between two starts to one target site")
	siteIn := fs.Int("site-inflight", 2, "calls in flight to one target site per key (0: no cap)")
	cooldown := fs.Duration("cooldown", 60*time.Second, "a key's pause after 429s its back-off did not clear")
	siteCooldown := fs.Duration("site-cooldown", 30*time.Second, "a target site's hold after it rate-limited the key")
	keyCapPause := fs.Duration("key-cap-pause", 15*time.Minute, "how long a key at its monthly cap is not sent on")
	spool := fs.String("spool", envOr(env, "SJ_GO_SPOOL", "/var/lib/scourjet-transport/spool.jsonl"), "where outcomes wait while the ledger does not answer")
	reconcile := fs.String("reconcile", envOr(env, "SJ_GO_RECONCILE", ""), "PHP's reconciler, run every -reconcile-every (no shell: words split on spaces)")
	reconcileEvery := fs.Duration("reconcile-every", time.Minute, "")
	drain := fs.Duration("drain", 130*time.Second, "how long a stop waits for the sends out")
	keep := fs.Duration("keep", 30*24*time.Hour, "the send log's and ledger's closed rows are pruned after this")
	refreshCmd := fs.String("refresh-cmd", envOr(env, "SJ_GO_REFRESH", ""), "PHP's side of the scheduler of refreshes (bin/scourjet-refresh.php --storage=DIR; no shell: words split on spaces); empty: no scheduler")
	scheduleEvery := fs.Duration("schedule-every", time.Minute, "how often the scheduler reads the schedules")
	scheduleJitter := fs.Duration("schedule-jitter", 10*time.Minute, "a slot starts up to this much after it (the same delay for a slot every time)")
	scheduleLease := fs.Duration("schedule-lease", 5*time.Minute, "how long a scheduler holds an occurrence it is starting")
	scheduleStarts := fs.Int("schedule-starts", 4, "refreshes started a tick at most, the workspaces taking turns")
	schema := fs.String("schema", "", "the schema the tables live in (tests)")
	migrateOnly := fs.Bool("migrate-only", false, "apply the migrations and exit")
	if err := fs.Parse(args); err != nil {
		return err
	}
	log := slog.New(slog.NewJSONHandler(logOut, nil))

	cfg, err := ledger.Config(env)
	if err != nil {
		return err
	}
	ctx, cancel := context.WithTimeout(context.Background(), 15*time.Second)
	store, err := ledger.Open(ctx, cfg, *schema)
	if err == nil {
		err = store.Ping(ctx)
	}
	if err != nil {
		cancel()
		return fmt.Errorf("the database (%s on %s) does not answer", cfg.ConnConfig.Database, cfg.ConnConfig.Host)
	}
	defer store.Close()
	if err := store.Migrate(ctx); err != nil {
		cancel()
		return fmt.Errorf("migrations: %w", err)
	}
	cancel()
	if *migrateOnly {
		log.Info("migrations applied", "database", cfg.ConnConfig.Database)
		return nil
	}

	svc, err := transport.New(transport.Config{
		Hosts: strings.Split(*hosts, ","),
		Limits: fetch.Limits{RatePerSec: *rate, KindInFlight: map[string]int{"search": *search, "pages": *pages, "crawl": *crawl},
			SiteSpacing: *siteSpacing, SiteInFlight: *siteIn},
		Cooldown: *cooldown, SiteCooldown: *siteCooldown, KeyCapPause: *keyCapPause, SpoolPath: *spool, Logger: log,
	}, store)
	if err != nil {
		return err
	}
	rctx, rcancel := context.WithTimeout(context.Background(), 60*time.Second)
	err = svc.Recover(rctx)
	rcancel()
	if err != nil {
		return fmt.Errorf("recovery: %w", err)
	}
	svc.Start()
	l, err := transport.Listen(*socket)
	if err != nil {
		return err
	}
	srv := svc.Server()
	served := make(chan error, 1)
	go func() { served <- srv.Serve(l) }()
	log.Info("listening", "socket", *socket, "hosts", *hosts, "rate", *rate, "search", *search, "pages", *pages)

	stop := make(chan os.Signal, 1)
	signal.Notify(stop, syscall.SIGTERM, syscall.SIGINT)
	bg, bgStop := context.WithCancel(context.Background())
	defer bgStop()
	if *reconcile != "" {
		go every(bg, *reconcileEvery, func() { runReconciler(bg, log, *reconcile, *socket) })
	}
	occurrences := schedule.NewStore(store.Pool())
	if *refreshCmd != "" {
		host, _ := os.Hostname()
		sched := schedule.New(occurrences, schedule.NewCommand(*refreshCmd), schedule.RealClock{}, schedule.Config{
			Owner: fmt.Sprintf("%s:%d", host, os.Getpid()), Jitter: *scheduleJitter, Lease: *scheduleLease, StartsPerTick: *scheduleStarts,
			Logger: log.With("part", "schedule"),
		})
		go sched.Run(bg, *scheduleEvery)
		log.Info("the scheduler of refreshes runs", "every", scheduleEvery.String(), "jitter", scheduleJitter.String())
	}
	go every(bg, 6*time.Hour, func() {
		pctx, c := context.WithTimeout(bg, 5*time.Minute)
		defer c()
		if err := store.Prune(pctx, *keep); err != nil {
			log.Warn("pruning failed", "err", err.Error())
		}
		if _, err := occurrences.Prune(pctx, *keep, time.Now()); err != nil {
			log.Warn("pruning the schedule occurrences failed", "err", err.Error())
		}
	})

	select {
	case sig := <-stop:
		log.Info("stopping: draining the sends out", "signal", sig.String(), "drain", drain.String())
	case err := <-served:
		if err != nil && !errors.Is(err, http.ErrServerClosed) {
			return err
		}
	}
	bgStop()
	dctx, dcancel := context.WithTimeout(context.Background(), *drain)
	derr := svc.Shutdown(dctx)
	dcancel()
	sctx, scancel := context.WithTimeout(context.Background(), 5*time.Second)
	srv.Shutdown(sctx) //nolint:errcheck
	scancel()
	os.Remove(*socket) //nolint:errcheck
	if derr != nil {
		log.Warn("stopped before every send out was answered: they are unknown until the next start", "err", derr.Error())
	}
	log.Info("stopped")
	return nil
}

func every(ctx context.Context, d time.Duration, fn func()) {
	t := time.NewTicker(d)
	defer t.Stop()
	for {
		select {
		case <-ctx.Done():
			return
		case <-t.C:
			fn()
		}
	}
}

// runReconciler runs PHP's reconciler once (its words, no shell), with the socket in its environment; its output is
// logged in short (it prints counts, never a key).
func runReconciler(ctx context.Context, log *slog.Logger, cmdline, socket string) {
	words := strings.Fields(cmdline)
	if len(words) == 0 {
		return
	}
	c, cancel := context.WithTimeout(ctx, 50*time.Second)
	defer cancel()
	cmd := exec.CommandContext(c, words[0], words[1:]...)
	cmd.Env = append(os.Environ(), "SCOURJET_GO_SOCKET="+socket)
	out, err := cmd.CombinedOutput()
	line := strings.TrimSpace(string(out))
	if len(line) > 500 {
		line = line[:500]
	}
	if err != nil {
		log.Warn("the reconciler failed", "err", err.Error(), "output", line)
		return
	}
	if line != "" {
		log.Info("reconciled", "output", line)
	}
}
