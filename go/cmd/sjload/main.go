// Command sjload measures the Go transport for free: many passes sharing one Ujeebu key, sent through the real service
// (package transport, its unix socket, its Postgres ledger) to a fake Ujeebu on this machine that answers each call after
// the latency battery run 3 recorded for it (step 0's traces), with 429s at a set rate. Each pass is run as PHP runs one:
// its calls one after another, an AI call's time spent on the pass, every Ujeebu call submitted with a reservation and
// its outcome acknowledged as PHP books it (what was billed, the worst when unknown, given back when not sent). With
// -timeout-failed, a failed read recorded longer than S virtual seconds times out and the fake bills it anyway (the fault:
// a call billed although the caller stopped waiting for it).
//
//	sjload -trace <seq trace dir> -passes live-passes.json -sim sim.jsonl [-scale 0.01] [-rate429 0] [-accounts each|three|one]
//	       [-limits default|sim] [-timeout-failed S]
//
// Time runs -scale times faster (latencies, the key's start rate, spacings, back-offs, cooldowns and Retry-After all
// scaled), so 40 virtual minutes take 24 seconds; the figures are given back in virtual seconds. What it reports (one
// JSON object on stdout): when the searches ended (the last, the average) beside step 0's simulation of the same fleet;
// fairness (each pass's time against its time alone in step 0's simulation, their spread and Jain's index; the longest
// wait any call had for its turn; each account's share); the ledger against the fake (confirmed credits equal to what the
// fake billed and answered, the unknown liability covering what it billed after a caller gave up, no reservation left
// open, what was charged); and double sends (each call's sends at the fake equal to its sends in the ledger, none after a
// billed or unknown one). Free: nothing leaves the machine. The ledger is a fresh schema of the dev database, dropped.
package main

import (
	"bufio"
	"bytes"
	"context"
	"crypto/rand"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"flag"
	"fmt"
	"io"
	"math"
	"net"
	"net/http"
	"net/url"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"sync"
	"time"

	"github.com/jackc/pgx/v5"

	"scourjet/sjd/internal/fakeujeebu"
	"scourjet/sjd/internal/fetch"
	"scourjet/sjd/internal/ledger"
	"scourjet/sjd/internal/sim"
	"scourjet/sjd/internal/transport"
)

func main() {
	if err := run(os.Args[1:], os.Stdout, os.Stderr); err != nil {
		fmt.Fprintln(os.Stderr, "sjload:", err)
		os.Exit(2)
	}
}

type pass struct {
	search  string
	n       int
	account string
	calls   []sim.Call
}

type callStat struct {
	waitS   float64 // virtual seconds waited for its turn (first send and retries)
	sends   int
	r429    int
	state   string
	notSent string
}

type passStat struct {
	Search  string  `json:"search"`
	Pass    int     `json:"pass"`
	Account string  `json:"account"`
	Calls   int     `json:"ujeebu_calls"`
	Wall    float64 `json:"wall"`
	Alone   float64 `json:"alone"`
	Slow    float64 `json:"slowdown"`
	MaxWait float64 `json:"max_wait"`
	Wait    float64 `json:"wait"`
	start   float64
	end     float64
}

func run(args []string, out, logw io.Writer) error {
	fs := flag.NewFlagSet("sjload", flag.ContinueOnError)
	traceDir := fs.String("trace", "", "a sequential replay's trace dir (step 0)")
	passesFile := fs.String("passes", "", "case => passes to run (step 0's live-passes.json)")
	simFile := fs.String("sim", "", "step 0's sim.jsonl: each pass's wall alone")
	scale := fs.Float64("scale", 0.01, "real seconds per virtual second")
	rate429 := fs.Float64("rate429", 0, "share of Ujeebu calls answered 429 (Retry-After 1 virtual second)")
	accounts := fs.String("accounts", "each", "each (an account a search), three (6, 4 and 2 searches), one")
	limits := fs.String("limits", "default", "default (1/s; 2 searches, 4 page reads, 2 crawl calls in flight; a site 2) or sim (1/s, 4 in flight: step 0's fleet)")
	timeoutFailed := fs.Float64("timeout-failed", 1e9, "a failed read recorded longer than this times out (virtual s) and the fake bills it 5 anyway (default: none)")
	seed := fs.Int64("seed", 1, "")
	if err := fs.Parse(args); err != nil {
		return err
	}
	if *traceDir == "" || *passesFile == "" {
		return fmt.Errorf("-trace and -passes are needed")
	}
	keep := map[string]int{}
	if b, err := os.ReadFile(*passesFile); err != nil {
		return err
	} else if err := json.Unmarshal(b, &keep); err != nil {
		return err
	}
	alone, err := soloWalls(*simFile)
	if err != nil {
		return err
	}
	searches, err := load(*traceDir, keep, *accounts)
	if err != nil {
		return err
	}

	fake := fakeujeebu.New(*seed)
	defer fake.Close()
	fake.Scale, fake.Rate429 = *scale, *rate429
	fake.RetryAfter429 = fmt.Sprintf("%g", 1**scale)
	fake.CreditsFor = func(path string) int {
		switch {
		case path == "/serp", path == "/markdown", path == "/scrape":
			return 5
		}
		return 0
	}

	ctx := context.Background()
	store, drop, err := scratchLedger(ctx)
	if err != nil {
		return err
	}
	defer drop()

	sc := func(d time.Duration) time.Duration { return time.Duration(float64(d) * *scale) }
	l := fetch.Limits{RatePerSec: 1 / *scale, KindInFlight: map[string]int{"search": 2, "pages": 4, "crawl": 2}, SiteSpacing: sc(250 * time.Millisecond), SiteInFlight: 2}
	if *limits == "sim" {
		l = fetch.Limits{RatePerSec: 1 / *scale, InFlight: 4, SiteSpacing: sc(250 * time.Millisecond)}
	}
	svc, err := transport.New(transport.Config{Hosts: []string{fake.Host()}, Limits: l, Ceiling: transport.LimitsHint{RatePerSec: 1 / *scale},
		Cooldown: sc(60 * time.Second), MaxCooldown: sc(300 * time.Second), MaxWait: sc(60 * time.Second), SiteCooldown: sc(30 * time.Second),
		Backoff: func(a int) time.Duration { return sc(time.Duration(1<<a) * time.Second) }, MaxQueuedPerPass: 64, MaxQueued: 1 << 16}, store)
	if err != nil {
		return err
	}
	if err := svc.Recover(ctx); err != nil {
		return err
	}
	svc.Start()
	dir, err := os.MkdirTemp("", "sjload")
	if err != nil {
		return err
	}
	defer os.RemoveAll(dir)
	socket := filepath.Join(dir, "s.sock")
	ln, err := transport.Listen(socket)
	if err != nil {
		return err
	}
	srv := svc.Server()
	go srv.Serve(ln) //nolint:errcheck
	defer srv.Close()
	client := &http.Client{Transport: &http.Transport{MaxIdleConnsPerHost: 64, DialContext: func(ctx context.Context, _, _ string) (net.Conn, error) {
		return (&net.Dialer{}).DialContext(ctx, "unix", socket)
	}}}

	t0 := time.Now()
	virt := func() float64 { return time.Since(t0).Seconds() / *scale }
	var mu sync.Mutex
	var stats []*passStat
	var calls []callStat
	var wg sync.WaitGroup
	var errs []error
	for _, s := range searches {
		wg.Add(1)
		go func(s []pass) {
			defer wg.Done()
			for _, p := range s {
				// step 0's simulation numbers passes from 0, as the traces do
				ps := &passStat{Search: p.search, Pass: p.n + 1, Account: p.account, start: virt(), Alone: alone[fmt.Sprintf("%s/%d", p.search, p.n)]}
				for _, c := range p.calls {
					if !sim.Ujeebu(c.Kind) {
						time.Sleep(time.Duration(c.Latency * *scale * float64(time.Second)))
						continue
					}
					st, err := callOnce(client, fake, p, c, *scale, *timeoutFailed)
					mu.Lock()
					if err != nil {
						errs = append(errs, err)
					}
					calls = append(calls, st)
					mu.Unlock()
					ps.Calls++
					ps.Wait += st.waitS
					ps.MaxWait = math.Max(ps.MaxWait, st.waitS)
				}
				ps.end = virt()
				ps.Wall = ps.end - ps.start
				if ps.Alone > 0 {
					ps.Slow = ps.Wall / ps.Alone
				}
				mu.Lock()
				stats = append(stats, ps)
				mu.Unlock()
			}
		}(s)
	}
	wg.Wait()
	if len(errs) > 0 {
		return fmt.Errorf("%d calls failed on the socket, the first: %v", len(errs), errs[0])
	}
	sctx, cancel := context.WithTimeout(ctx, 10*time.Second)
	svc.Shutdown(sctx) //nolint:errcheck
	cancel()

	rep, err := report(ctx, store, fake, stats, calls, searches)
	if err != nil {
		return err
	}
	rep["config"] = map[string]any{"scale": *scale, "rate429": *rate429, "accounts": *accounts, "limits": *limits, "timeout_failed": *timeoutFailed,
		"passes": len(stats), "searches": len(searches), "real_seconds": round(time.Since(t0).Seconds())}
	b, _ := json.Marshal(rep)
	fmt.Fprintln(out, string(b))
	fmt.Fprintf(logw, "sjload: %s\n", summaryLine(rep))
	return nil
}

func callOnce(client *http.Client, fake *fakeujeebu.Fake, p pass, c sim.Call, scale, timeoutFailed float64) (callStat, error) {
	op := fmt.Sprintf("%s/%d/%04d", p.search, p.n+1, c.I)
	q := url.Values{"_lat": {fmt.Sprintf("%g", c.Latency)}, "_op": {op}}
	method, body, worst, optional := "GET", "", 0, false
	timeout := 120.0
	switch c.Kind {
	case "serp":
		q.Set("search", "q"+op)
		worst = 5
	case "resolve":
		method, body, optional = "POST", `{"organic_results":[]}`, true
	case "read", "read_failed":
		q.Set("url", c.URL)
		worst = 10
		if c.Path == "/scrape" {
			worst = 25
		}
		if c.Kind == "read_failed" {
			q.Set("_st", "400")
			if c.Latency > timeoutFailed {
				// It times out here; the fake bills it anyway (the fault: a call billed although the caller stopped waiting).
				timeout = timeoutFailed
				q.Set("_chg", "5")
			}
		}
	case "crawl":
		if c.Path == "/crawl" || c.Path == "/crawl/quote" {
			method, body = "POST", `{"start_urls":["https://example.com/"]}`
		}
	}
	path := c.Path
	if path == "" {
		path = "/serp"
	}
	headers := map[string]string{"ApiKey": "the-shared-key"}
	if method == "POST" {
		headers["Content-Type"] = "application/json"
	}
	rid := "t-" + op
	req := transport.CallRequest{OpID: op, PassID: fmt.Sprintf("%s/%d", p.search, p.n+1), Account: p.account, Method: method, URL: fake.URL(path) + "?" + q.Encode(),
		Headers: headers, Body: body, Optional: optional, TimeoutS: timeout * scale,
		Reservation: transport.ReservationIn{ID: rid, Worst: worst, GuardFile: "/load/guards/guard.json", Ticket: rid, OwnerPID: os.Getpid(), OwnerStart: 1}}
	b, _ := json.Marshal(req)
	resp, err := client.Post("http://sjt/v1/call", "application/json", bytes.NewReader(b))
	if err != nil {
		return callStat{}, err
	}
	io.Copy(io.Discard, resp.Body) //nolint:errcheck
	resp.Body.Close()
	raw, _ := base64.StdEncoding.DecodeString(resp.Header.Get(transport.ResultHeader))
	var res transport.CallResult
	if err := json.Unmarshal(raw, &res); err != nil {
		return callStat{}, fmt.Errorf("%s: HTTP %d, no result", op, resp.StatusCode)
	}
	st := callStat{waitS: (res.WaitMs + res.RetryWaitMs) / 1000 / scale, sends: len(res.Sends), state: res.State, notSent: res.NotSent}
	for _, s := range res.Sends {
		if s.Status == 429 {
			st.r429++
		}
	}
	// What PHP books, then tells the ledger (ActiveSpendGuard::after, afterUnknown, release; GoLedgerLink).
	ack, charged := "/v1/ledger/settle", res.Credits
	switch {
	case res.State == "answered" || (res.State == "not_sent" && res.Status > 0):
	case res.State == "failed" && res.UnknownLiability > 0:
		charged = worst
	default:
		ack = "/v1/ledger/release"
	}
	ab, _ := json.Marshal(map[string]any{"reservation_id": rid, "charged": charged})
	if r, err := client.Post("http://sjt"+ack, "application/json", bytes.NewReader(ab)); err == nil {
		io.Copy(io.Discard, r.Body) //nolint:errcheck
		r.Body.Close()
	}
	return st, nil
}

func report(ctx context.Context, store *ledger.Store, fake *fakeujeebu.Fake, stats []*passStat, calls []callStat, searches [][]pass) (map[string]any, error) {
	sum, err := store.Summarize(ctx, "")
	if err != nil {
		return nil, err
	}
	fc := fake.Counts()
	// Each call's sends at the fake against the ledger's, and no send after one billed or unknown.
	ledgerSends := map[string]int{}
	rows, err := store.Pool().Query(ctx, `SELECT op_id, COUNT(*) FROM sends WHERE state <> 'not_sent' GROUP BY op_id`)
	if err != nil {
		return nil, err
	}
	for rows.Next() {
		var op string
		var n int
		if err := rows.Scan(&op, &n); err != nil {
			rows.Close()
			return nil, err
		}
		ledgerSends[op] = n
	}
	rows.Close()
	mismatch := 0
	for op, n := range fake.ByOp() {
		if ledgerSends[op] != n {
			mismatch++
		}
	}
	for op := range ledgerSends {
		if _, ok := fake.ByOp()[op]; !ok {
			mismatch++
		}
	}
	var afterBilled, overBudget int
	if err := store.Pool().QueryRow(ctx, `SELECT COUNT(*) FROM sends a JOIN sends b ON a.op_id = b.op_id AND b.n > a.n
		WHERE a.state = 'unknown' OR (a.state = 'confirmed' AND a.credits > 0)`).Scan(&afterBilled); err != nil {
		return nil, err
	}
	if err := store.Pool().QueryRow(ctx, `SELECT COUNT(*) FROM ops WHERE sends > max_sends`).Scan(&overBudget); err != nil {
		return nil, err
	}

	// When the searches ended: each search's last pass's end, the last of them and their average (virtual seconds).
	ends := map[string]float64{}
	for _, s := range stats {
		ends[s.Search] = math.Max(ends[s.Search], s.end)
	}
	var last, total float64
	for _, e := range ends {
		last = math.Max(last, e)
		total += e
	}
	// Fairness: each pass's time against its time alone (step 0's simulation of the same calls, the same limits).
	var slows, waits []float64
	maxWait, maxWaitPass := 0.0, ""
	byAccount := map[string][]float64{}
	for _, s := range stats {
		if s.Slow > 0 {
			slows = append(slows, s.Slow)
			byAccount[s.Account] = append(byAccount[s.Account], s.Slow)
		}
		if s.MaxWait > maxWait {
			maxWait, maxWaitPass = s.MaxWait, fmt.Sprintf("%s/%d", s.Search, s.Pass)
		}
	}
	for _, c := range calls {
		waits = append(waits, c.waitS)
	}
	// Each pass's mean wait for a call's turn (passes of 10 calls or more): they share one queue, so a fair queue gives
	// them alike, whatever their own mix of calls and AI.
	var perCall []float64
	for _, s := range stats {
		if s.Calls >= 10 {
			perCall = append(perCall, s.Wait/float64(s.Calls))
		}
	}
	sort.Float64s(perCall)
	sort.Float64s(slows)
	sort.Float64s(waits)
	acct := map[string]any{}
	for a, xs := range byAccount {
		acct[a] = map[string]any{"passes": len(xs), "mean_slowdown": round(mean(xs))}
	}
	notSent := map[string]int{}
	r429, sends := 0, 0
	for _, c := range calls {
		if c.notSent != "" {
			notSent[c.notSent]++
		}
		r429 += c.r429
		sends += c.sends
	}
	sort.Slice(stats, func(i, j int) bool {
		return stats[i].Search+fmt.Sprint(stats[i].Pass) < stats[j].Search+fmt.Sprint(stats[j].Pass)
	})
	for _, s := range stats {
		s.Wall, s.Alone, s.Slow, s.MaxWait, s.Wait = round(s.Wall), round(s.Alone), round(s.Slow), round(s.MaxWait), round(s.Wait)
	}
	return map[string]any{
		"ended": map[string]any{"last_min": round(last / 60), "average_min": round(total / float64(len(ends)) / 60)},
		"fairness": map[string]any{
			"slowdown_min": round(pick(slows, 0)), "slowdown_median": round(pick(slows, 0.5)), "slowdown_max": round(pick(slows, 1)),
			"jain_index": round(jain(slows)), "wait_p50_s": round(pick(waits, 0.5)), "wait_p99_s": round(pick(waits, 0.99)),
			"mean_wait_per_call_min_s": round(pick(perCall, 0)), "mean_wait_per_call_median_s": round(pick(perCall, 0.5)), "mean_wait_per_call_max_s": round(pick(perCall, 1)),
			"mean_wait_per_call_jain": round(jain(perCall)),
			"wait_max_s":              round(maxWait), "wait_max_pass": maxWaitPass, "by_account": acct,
		},
		"ledger": map[string]any{
			"reservations": sum.Reservations, "open_worst": sum.OpenWorst, "confirmed": sum.Confirmed, "send_credits": sum.SendCredits,
			"unknown_liability": sum.Unknown, "charged": sum.Charged, "ops": sum.Ops, "sends": sum.Sends,
			"fake_billed": fc.Billed, "fake_billed_answered": fc.Billed - fc.BilledGone, "fake_billed_after_giving_up": fc.BilledGone,
			"balances": sum.SendCredits == fc.Billed-fc.BilledGone && sum.Unknown >= fc.BilledGone && sum.Reservations["open"] == 0 && sum.Charged == sum.Confirmed+sum.Unknown,
		},
		"double_sends": map[string]any{"fake_received": fc.Received, "ledger_sends_out": sum.Sends["confirmed"] + sum.Sends["unknown"],
			"calls_whose_sends_differ": mismatch, "sends_after_a_billed_or_unknown_one": afterBilled, "calls_over_their_send_budget": overBudget},
		"calls":  map[string]any{"ujeebu_calls": len(calls), "sends": sends, "r429_answers": r429, "fake_429s": fc.R429, "not_sent": notSent, "fake_max_in_flight": fc.MaxInFlight},
		"passes": stats,
	}, nil
}

func summaryLine(rep map[string]any) string {
	e := rep["ended"].(map[string]any)
	f := rep["fairness"].(map[string]any)
	l := rep["ledger"].(map[string]any)
	d := rep["double_sends"].(map[string]any)
	c := rep["config"].(map[string]any)
	return fmt.Sprintf("429s %v, accounts %v, limits %v: last %v min, average %v min; slowdown %v..%v (Jain %v), mean wait a call %v..%vs (Jain %v), max wait %vs; ledger balances %v (sends %v credits, fake %v); calls whose sends differ %v, sends after a billed one %v",
		c["rate429"], c["accounts"], c["limits"], e["last_min"], e["average_min"], f["slowdown_min"], f["slowdown_max"], f["jain_index"],
		f["mean_wait_per_call_min_s"], f["mean_wait_per_call_max_s"], f["mean_wait_per_call_jain"], f["wait_max_s"],
		l["balances"], l["send_credits"], l["fake_billed_answered"], d["calls_whose_sends_differ"], d["sends_after_a_billed_or_unknown_one"])
}

func load(dir string, keep map[string]int, accounts string) ([][]pass, error) {
	files, err := filepath.Glob(filepath.Join(dir, "*.jsonl"))
	if err != nil {
		return nil, err
	}
	sort.Strings(files)
	var out [][]pass
	for i, f := range files {
		name := strings.TrimSuffix(filepath.Base(f), ".jsonl")
		n, ok := keep[name]
		if !ok {
			continue
		}
		calls, err := readTrace(f)
		if err != nil {
			return nil, err
		}
		acct := name
		switch accounts {
		case "one":
			acct = "shared"
		case "three":
			acct = []string{"A", "A", "B", "A", "B", "A", "C", "A", "B", "A", "B", "C"}[i%12]
		}
		var ps []pass
		for _, c := range calls {
			for len(ps) <= c.Pass {
				ps = append(ps, pass{search: name, n: len(ps), account: acct})
			}
			ps[c.Pass].calls = append(ps[c.Pass].calls, c)
		}
		if len(ps) > n {
			ps = ps[:n]
		}
		out = append(out, ps)
	}
	return out, nil
}

func readTrace(f string) ([]sim.Call, error) {
	h, err := os.Open(f)
	if err != nil {
		return nil, err
	}
	defer h.Close()
	var out []sim.Call
	sc := bufio.NewScanner(h)
	sc.Buffer(make([]byte, 1<<20), 16<<20)
	for sc.Scan() {
		var c sim.Call
		if err := json.Unmarshal(sc.Bytes(), &c); err != nil {
			return nil, err
		}
		out = append(out, c)
	}
	return out, sc.Err()
}

// soloWalls is each pass's wall alone, one call at a time at 1 start a second and 4 in flight (step 0's simulation).
func soloWalls(f string) (map[string]float64, error) {
	out := map[string]float64{}
	if f == "" {
		return out, nil
	}
	b, err := os.ReadFile(f)
	if err != nil {
		return nil, err
	}
	for _, line := range strings.Split(string(b), "\n") {
		var x struct {
			Case     string  `json:"case"`
			Pass     int     `json:"pass"`
			Strategy string  `json:"strategy"`
			RPS      float64 `json:"rps"`
			InFlight int     `json:"in_flight"`
			Wall     float64 `json:"wall"`
		}
		if json.Unmarshal([]byte(line), &x) != nil || x.Strategy != "seq" || x.RPS != 1 || x.InFlight != 4 {
			continue
		}
		out[fmt.Sprintf("%s/%d", x.Case, x.Pass)] = x.Wall
	}
	return out, nil
}

// scratchLedger is a migrated ledger in a fresh schema of the dev database (SJ_GO_DB_NAME, default sj_go), and its drop.
func scratchLedger(ctx context.Context) (*ledger.Store, func(), error) {
	env := func(k string) (string, bool) {
		if k == "SJ_GO_DB_NAME" {
			if v := os.Getenv(k); v != "" {
				return v, true
			}
			return "sj_go", true
		}
		return os.LookupEnv(k)
	}
	cfg, err := ledger.Config(env)
	if err != nil {
		return nil, nil, err
	}
	b := make([]byte, 6)
	rand.Read(b) //nolint:errcheck
	schema := "load_" + hex.EncodeToString(b)
	conn, err := pgx.ConnectConfig(ctx, cfg.ConnConfig.Copy())
	if err != nil {
		return nil, nil, fmt.Errorf("the dev database does not answer")
	}
	if _, err := conn.Exec(ctx, `CREATE SCHEMA `+schema); err != nil {
		conn.Close(ctx)
		return nil, nil, err
	}
	conn.Close(ctx)
	store, err := ledger.Open(ctx, cfg, schema)
	if err != nil {
		return nil, nil, err
	}
	if err := store.Migrate(ctx); err != nil {
		return nil, nil, err
	}
	drop := func() {
		store.Close()
		if c, err := pgx.ConnectConfig(context.Background(), cfg.ConnConfig.Copy()); err == nil {
			c.Exec(context.Background(), `DROP SCHEMA `+schema+` CASCADE`) //nolint:errcheck
			c.Close(context.Background())
		}
	}
	return store, drop, nil
}

func mean(xs []float64) float64 {
	if len(xs) == 0 {
		return 0
	}
	s := 0.0
	for _, x := range xs {
		s += x
	}
	return s / float64(len(xs))
}

// jain is Jain's fairness index of xs: 1 when all are equal, 1/n when one has everything.
func jain(xs []float64) float64 {
	if len(xs) == 0 {
		return 0
	}
	var s, s2 float64
	for _, x := range xs {
		s += x
		s2 += x * x
	}
	return s * s / (float64(len(xs)) * s2)
}

func pick(sorted []float64, q float64) float64 {
	if len(sorted) == 0 {
		return 0
	}
	i := int(math.Round(q * float64(len(sorted)-1)))
	return sorted[i]
}

func round(x float64) float64 { return math.Round(x*1000) / 1000 }
