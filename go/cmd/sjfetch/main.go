// Command sjfetch is the step-0 prototype of the Go fetch worker: jobs in, results out, over a simple local interface
// (one JSON object a line on stdin, one a line on stdout), every job admitted by one controller per key (package fetch:
// starts a second, requests in flight, a site's spacing, demand before prefetch, the passes in turn).
//
//	sjfetch [-rps 1] [-inflight 4] [-site-spacing 250ms] [-site-inflight 0] [-timeout 45s] [-bodies DIR] < jobs > results
//
// A job: {"id": "...", "url": "https://api.ujeebu.com/scrape?url=...", "headers": {"ApiKey": "..."}, "pass": "...",
// "class": "demand" | "prefetch"}. The key travels in its headers, handed over by PHP for this job; the limiter is keyed by
// a hash of those headers (or "limit_key"), and no key is ever written out. A result: {"id", "status", "bytes",
// "credits", "error", "body_file", "wait_ms", "ms", "class"}; with -bodies each body is kept in DIR/<id>.body. A job is
// sent once: no retry (a retry is PHP's to ask for). Ends when stdin closes and every job is answered.
package main

import (
	"bufio"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"flag"
	"fmt"
	"io"
	"net/url"
	"os"
	"sort"
	"strings"
	"sync"
	"time"

	"scourjet/sjd/internal/fetch"
)

type job struct {
	ID       string            `json:"id"`
	URL      string            `json:"url"`
	Headers  map[string]string `json:"headers"`
	Pass     string            `json:"pass"`
	Class    string            `json:"class"`
	LimitKey string            `json:"limit_key"`
}

func main() {
	if err := run(os.Args[1:], os.Stdin, os.Stdout); err != nil {
		fmt.Fprintln(os.Stderr, "sjfetch:", err)
		os.Exit(2)
	}
}

func run(args []string, in io.Reader, out io.Writer) error {
	fs := flag.NewFlagSet("sjfetch", flag.ContinueOnError)
	rps := fs.Float64("rps", 1, "starts a second per key")
	inFlight := fs.Int("inflight", 4, "requests in flight per key")
	spacing := fs.Duration("site-spacing", 250*time.Millisecond, "between two starts to one site")
	siteIn := fs.Int("site-inflight", 0, "requests in flight to one site (0: no cap)")
	timeout := fs.Duration("timeout", 45*time.Second, "a request's timeout")
	bodies := fs.String("bodies", "", "keep each body in DIR/<id>.body")
	if err := fs.Parse(args); err != nil {
		return err
	}
	sched := fetch.NewScheduler(fetch.Same(fetch.Limits{RatePerSec: *rps, InFlight: *inFlight, SiteSpacing: *spacing, SiteInFlight: *siteIn}))
	w := fetch.NewWorker(sched, fetch.HTTPFetcher{BodyDir: *bodies}, 1024)
	ctx, stop := context.WithCancel(context.Background())
	defer stop()
	go w.Run(ctx)

	var mu sync.Mutex
	pending := 0
	inputDone := false
	allDone := make(chan struct{})
	enc := json.NewEncoder(out)
	encErr := make(chan error, 1)
	go func() {
		for r := range w.Results() {
			if err := enc.Encode(r); err != nil {
				select {
				case encErr <- err:
				default:
				}
			}
			mu.Lock()
			pending--
			finished := inputDone && pending == 0
			mu.Unlock()
			if finished {
				close(allDone)
				return
			}
		}
	}()
	sc := bufio.NewScanner(in)
	sc.Buffer(make([]byte, 1<<20), 8<<20)
	n := 0
	for sc.Scan() {
		if strings.TrimSpace(sc.Text()) == "" {
			continue
		}
		var j job
		if err := json.Unmarshal(sc.Bytes(), &j); err != nil || j.ID == "" || j.URL == "" {
			return fmt.Errorf("line %d: a job needs an id and a url", n+1)
		}
		n++
		class := fetch.Demand
		if j.Class == "prefetch" {
			class = fetch.Prefetch
		}
		mu.Lock()
		pending++
		mu.Unlock()
		w.Submit(&fetch.Job{ID: j.ID, Key: limitKey(j), Site: site(j.URL), Pass: j.Pass, Class: class,
			Payload: fetch.Request{URL: j.URL, Headers: j.Headers, Timeout: *timeout}})
	}
	if err := sc.Err(); err != nil {
		return err
	}
	mu.Lock()
	inputDone = true
	none := pending == 0
	mu.Unlock()
	if !none {
		<-allDone
	}
	select {
	case err := <-encErr:
		return err
	default:
	}
	return nil
}

// limitKey is the job's limiter: its limit_key, else a hash of its headers (the key it is sent with, never kept).
func limitKey(j job) string {
	if j.LimitKey != "" {
		return j.LimitKey
	}
	names := make([]string, 0, len(j.Headers))
	for k := range j.Headers {
		names = append(names, k)
	}
	sort.Strings(names)
	h := sha256.New()
	for _, k := range names {
		h.Write([]byte(strings.ToLower(k) + "\x00" + j.Headers[k] + "\x00"))
	}
	return hex.EncodeToString(h.Sum(nil))[:16]
}

// site is the page a provider request reads (its url= parameter's host), else the request's own host.
func site(raw string) string {
	u, err := url.Parse(raw)
	if err != nil {
		return ""
	}
	if t, err := url.Parse(u.Query().Get("url")); err == nil && t.Host != "" {
		return strings.TrimPrefix(strings.ToLower(t.Hostname()), "www.")
	}
	return strings.ToLower(u.Hostname())
}
