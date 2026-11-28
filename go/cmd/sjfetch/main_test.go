package main

import (
	"bufio"
	"bytes"
	"encoding/json"
	"fmt"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync/atomic"
	"testing"
	"time"
)

func TestJobsInResultsOutUnderTheKeysLimitsAndNoKeyWrittenOut(t *testing.T) {
	var out, most atomic.Int32
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		n := out.Add(1)
		for {
			m := most.Load()
			if n <= m || most.CompareAndSwap(m, n) {
				break
			}
		}
		time.Sleep(30 * time.Millisecond)
		out.Add(-1)
		w.Header().Set("Ujb-credits", "5")
		fmt.Fprint(w, "page "+r.URL.Query().Get("url"))
	}))
	defer srv.Close()
	var in strings.Builder
	for i := 0; i < 6; i++ {
		fmt.Fprintf(&in, `{"id":"r%d","url":"%s/scrape?url=https%%3A%%2F%%2Fsite%d.test%%2F","headers":{"ApiKey":"very-secret"},"pass":"p","class":"prefetch"}`+"\n", i, srv.URL, i)
	}
	var buf bytes.Buffer
	if err := run([]string{"-rps", "100", "-inflight", "2", "-timeout", "2s"}, strings.NewReader(in.String()), &buf); err != nil {
		t.Fatal(err)
	}
	if strings.Contains(buf.String(), "very-secret") {
		t.Fatal("a key was written out")
	}
	seen := 0
	sc := bufio.NewScanner(&buf)
	for sc.Scan() {
		var r struct {
			ID      string `json:"id"`
			Status  int    `json:"status"`
			Credits string `json:"credits"`
			Class   string `json:"class"`
		}
		if err := json.Unmarshal(sc.Bytes(), &r); err != nil {
			t.Fatal(err)
		}
		if r.Status != 200 || r.Credits != "5" || r.Class != "prefetch" {
			t.Fatalf("result %s", sc.Text())
		}
		seen++
	}
	if seen != 6 {
		t.Fatalf("%d results, want 6", seen)
	}
	if most.Load() != 2 {
		t.Fatalf("%d in flight at most, want the cap: 2", most.Load())
	}
}

func TestTheSiteIsThePageReadNotTheProvider(t *testing.T) {
	if s := site("https://api.ujeebu.com/scrape?url=https%3A%2F%2Fwww.Shop.test%2Fa"); s != "shop.test" {
		t.Fatal(s)
	}
	if s := site("https://api.ujeebu.com/serp?search=x"); s != "api.ujeebu.com" {
		t.Fatal(s)
	}
}

func TestABadJobIsRefused(t *testing.T) {
	if err := run(nil, strings.NewReader(`{"url":"x"}`+"\n"), &bytes.Buffer{}); err == nil {
		t.Fatal("a job without an id is refused")
	}
}
