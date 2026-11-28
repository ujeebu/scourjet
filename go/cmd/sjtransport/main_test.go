package main

import (
	"bytes"
	"context"
	"encoding/base64"
	"encoding/json"
	"fmt"
	"io"
	"net"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"syscall"
	"testing"
	"time"

	"scourjet/sjd/internal/fakeujeebu"
	"scourjet/sjd/internal/ledger/ledgertest"
	"scourjet/sjd/internal/transport"
)

// The command's own faults: the service killed with a send out, stopped with one out, its socket's mode. The service
// runs as a child process (this test binary again, SJT_CHILD=1), over a ledger schema of the test's own and a fake
// Ujeebu on this machine.

func TestMain(m *testing.M) {
	if os.Getenv("SJT_CHILD") == "1" {
		args := strings.Split(os.Getenv("SJT_ARGS"), "\x1f")
		env := func(k string) (string, bool) { return ledgertest.Env(k) }
		if err := run(args, env, os.Stderr); err != nil {
			fmt.Fprintln(os.Stderr, "sjtransport:", err)
			os.Exit(1)
		}
		os.Exit(0)
	}
	os.Exit(m.Run())
}

type child struct {
	t      *testing.T
	cmd    *exec.Cmd
	socket string
	args   []string
	logs   *bytes.Buffer
}

func start(t *testing.T, socket, schema, host, spool string) *child {
	t.Helper()
	c := &child{t: t, socket: socket, args: []string{"-socket", socket, "-schema", schema, "-hosts", host, "-spool", spool, "-drain", "5s", "-rate", "100"}}
	c.launch()
	return c
}

func (c *child) launch() {
	c.t.Helper()
	c.logs = &bytes.Buffer{}
	c.cmd = exec.Command(os.Args[0], "-test.run=^$")
	c.cmd.Env = append(os.Environ(), "SJT_CHILD=1", "SJT_ARGS="+strings.Join(c.args, "\x1f"))
	c.cmd.Stderr = c.logs
	if err := c.cmd.Start(); err != nil {
		c.t.Fatal(err)
	}
	deadline := time.Now().Add(10 * time.Second)
	for time.Now().Before(deadline) {
		if resp, err := client(c.socket).Get("http://sjt/v1/health"); err == nil {
			resp.Body.Close()
			if resp.StatusCode == 200 {
				return
			}
		}
		time.Sleep(50 * time.Millisecond)
	}
	c.cmd.Process.Kill() //nolint:errcheck
	c.t.Fatalf("the service did not answer: %s", c.logs.String())
}

func client(socket string) *http.Client {
	return &http.Client{Transport: &http.Transport{DialContext: func(ctx context.Context, _, _ string) (net.Conn, error) {
		return (&net.Dialer{}).DialContext(ctx, "unix", socket)
	}}}
}

func call(socket string, req transport.CallRequest) (*transport.CallResult, []byte, error) {
	b, _ := json.Marshal(req)
	resp, err := client(socket).Post("http://sjt/v1/call", "application/json", bytes.NewReader(b))
	if err != nil {
		return nil, nil, err
	}
	defer resp.Body.Close()
	body, err := io.ReadAll(resp.Body)
	if err != nil {
		return nil, nil, err
	}
	meta := resp.Header.Get(transport.ResultHeader)
	if meta == "" {
		return nil, body, fmt.Errorf("HTTP %d: %s", resp.StatusCode, body)
	}
	raw, _ := base64.StdEncoding.DecodeString(meta)
	var res transport.CallResult
	if err := json.Unmarshal(raw, &res); err != nil {
		return nil, nil, err
	}
	return &res, body, nil
}

func req(fake *fakeujeebu.Fake, op string) transport.CallRequest {
	return transport.CallRequest{OpID: op, PassID: "p1", Account: "a", Method: "GET", URL: fake.URL("/markdown") + "?url=https%3A%2F%2Fexample.com%2F",
		Headers: map[string]string{"ApiKey": "k"}, TimeoutS: 10,
		Reservation: transport.ReservationIn{ID: "t-" + op, Worst: 10, GuardFile: "/g.json", Ticket: "t-" + op, OwnerPID: 1, OwnerStart: 1}}
}

func dir(t *testing.T) string {
	// A short directory: a unix socket's path is at most 108 bytes.
	d, err := os.MkdirTemp("", "sjt")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { os.RemoveAll(d) })
	return d
}

func TestTheServiceKilledWithASendOutLeavesItUnknownAndNeverSendsItAgain(t *testing.T) {
	store, schema := ledgertest.StoreIn(t)
	fake := fakeujeebu.New(1)
	defer fake.Close()
	release := make(chan struct{})
	defer close(release)
	fake.Script = func(*http.Request, int) fakeujeebu.Reply {
		<-release
		return fakeujeebu.Reply{Status: 200, Body: "{}", Credits: 5}
	}
	d := dir(t)
	c := start(t, filepath.Join(d, "s.sock"), schema, fake.Host(), filepath.Join(d, "spool.jsonl"))
	go call(c.socket, req(fake, "p1/1")) //nolint:errcheck // cut by the kill
	for fake.Counts().Received == 0 {
		time.Sleep(10 * time.Millisecond)
	}
	c.cmd.Process.Kill() //nolint:errcheck // SIGKILL: no drain, no last write
	c.cmd.Wait()         //nolint:errcheck
	var state string
	store.Pool().QueryRow(context.Background(), `SELECT state FROM sends WHERE op_id = 'p1/1'`).Scan(&state) //nolint:errcheck
	if state != "sending" {
		t.Fatalf("the send's row before the restart: %q", state)
	}

	c.launch()                                                                                               // the restart: the send left out becomes unknown
	store.Pool().QueryRow(context.Background(), `SELECT state FROM sends WHERE op_id = 'p1/1'`).Scan(&state) //nolint:errcheck
	if state != "unknown" {
		t.Fatalf("after the restart: %q", state)
	}
	// PHP resubmits the call whose answer it lost: its figures, no second send.
	res, _, err := call(c.socket, req(fake, "p1/1"))
	if err != nil || !res.Joined || !res.BodyExpired || res.UnknownLiability != 10 || fake.Counts().Received != 1 {
		t.Fatalf("resubmit %+v %v, fake %d", res, err, fake.Counts().Received)
	}
	// PHP's process died too: the reconciler settles it at its worst.
	b, _ := json.Marshal(map[string]string{"reservation_id": "t-p1/1"})
	resp, err := client(c.socket).Post("http://sjt/v1/ledger/claim", "application/json", bytes.NewReader(b))
	if err != nil {
		t.Fatal(err)
	}
	var cl struct {
		State   string `json:"state"`
		Charged int    `json:"charged"`
	}
	json.NewDecoder(resp.Body).Decode(&cl) //nolint:errcheck
	resp.Body.Close()
	if cl.State != "settled" || cl.Charged != 10 {
		t.Fatalf("claim %+v", cl)
	}
	c.cmd.Process.Signal(syscall.SIGTERM) //nolint:errcheck
	c.cmd.Wait()                          //nolint:errcheck
}

func TestAStopDrainsTheSendsOutAndTakesNoNewCall(t *testing.T) {
	_, schema := ledgertest.StoreIn(t)
	fake := fakeujeebu.New(1)
	defer fake.Close()
	fake.Script = func(*http.Request, int) fakeujeebu.Reply {
		return fakeujeebu.Reply{Status: 200, Body: `{"markdown":"x"}`, Credits: 5, Delay: 500 * time.Millisecond}
	}
	d := dir(t)
	c := start(t, filepath.Join(d, "s.sock"), schema, fake.Host(), filepath.Join(d, "spool.jsonl"))
	fi, err := os.Stat(c.socket)
	if err != nil || fi.Mode().Perm() != 0o600 {
		t.Fatalf("the socket's mode: %v %v", fi.Mode(), err)
	}
	type out struct {
		res *transport.CallResult
		err error
	}
	first := make(chan out, 1)
	go func() { r, _, err := call(c.socket, req(fake, "p1/1")); first <- out{r, err} }()
	for fake.Counts().Received == 0 {
		time.Sleep(10 * time.Millisecond)
	}
	c.cmd.Process.Signal(syscall.SIGTERM) //nolint:errcheck
	time.Sleep(50 * time.Millisecond)
	late, _, lerr := call(c.socket, req(fake, "p1/2"))
	o := <-first
	if o.err != nil || o.res.State != "answered" || o.res.Credits != 5 {
		t.Fatalf("the send out: %+v %v", o.res, o.err)
	}
	if lerr == nil && late.NotSent != "shutting_down" {
		t.Fatalf("a call during the drain: %+v", late)
	}
	if err := c.cmd.Wait(); err != nil {
		t.Fatalf("the stop: %v: %s", err, c.logs.String())
	}
	if fake.Counts().Received != 1 {
		t.Fatalf("sent %d", fake.Counts().Received)
	}
}

func TestTheServiceRunsTheSchedulerOfRefreshesWhichStartsAnOccurrenceOnce(t *testing.T) {
	store, schema := ledgertest.StoreIn(t)
	fake := fakeujeebu.New(1)
	defer fake.Close()
	d := dir(t)
	// PHP's side (bin/scourjet-refresh.php), as a script: a daily 00:00 UTC schedule, due now; each start it is asked is noted.
	asked := filepath.Join(d, "asked.txt")
	script := filepath.Join(d, "refresh.sh")
	if err := os.WriteFile(script, []byte(`#!/bin/sh
case "$1" in
  schedules) echo '{"on":true,"schedules":[{"dataset":"ds1","workspace":"w","frequency":"daily","time":"00:00","timezone":"UTC","last_run_at":null,"active":false}]}' ;;
  start) echo "$2 $3" >> `+asked+`; echo '{"result":"started","search":"s1"}' ;;
esac
`), 0o755); err != nil {
		t.Fatal(err)
	}
	c := &child{t: t, socket: filepath.Join(d, "s.sock"), args: []string{"-socket", filepath.Join(d, "s.sock"), "-schema", schema, "-hosts", fake.Host(),
		"-spool", filepath.Join(d, "spool.jsonl"), "-drain", "2s", "-refresh-cmd", script, "-schedule-every", "100ms", "-schedule-jitter", "-1ns"}}
	c.launch()
	deadline := time.Now().Add(10 * time.Second)
	for time.Now().Before(deadline) {
		if b, _ := os.ReadFile(asked); len(b) > 0 {
			break
		}
		time.Sleep(50 * time.Millisecond)
	}
	time.Sleep(500 * time.Millisecond)    // a few more ticks
	c.cmd.Process.Signal(syscall.SIGTERM) //nolint:errcheck
	if err := c.cmd.Wait(); err != nil {
		t.Fatalf("the stop: %v: %s", err, c.logs.String())
	}
	b, _ := os.ReadFile(asked)
	slot := time.Now().UTC().Format("2006-01-02") + "T00:00:00Z"
	if got := strings.TrimSpace(string(b)); got != "--dataset=ds1 --occurrence=ds1:"+slot {
		t.Fatalf("PHP was asked %q: %s", got, c.logs.String())
	}
	var state, search string
	if err := store.Pool().QueryRow(context.Background(), `SELECT state, search_id FROM schedule_occurrences WHERE id = $1`, "ds1:"+slot).Scan(&state, &search); err != nil {
		t.Fatal(err)
	}
	if state != "started" || search != "s1" {
		t.Fatalf("the occurrence: %s %s", state, search)
	}
	if !strings.Contains(c.logs.String(), `"msg":"schedule: refresh started"`) {
		t.Fatalf("no log line of the start: %s", c.logs.String())
	}
}
