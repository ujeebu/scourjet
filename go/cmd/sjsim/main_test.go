package main

import (
	"bufio"
	"bytes"
	"encoding/json"
	"os"
	"path/filepath"
	"testing"
)

func TestEachPassStrategyAndLimitGetsALineAndTheBatchesComeFromTheParallelTrace(t *testing.T) {
	seq, par := t.TempDir(), t.TempDir()
	write := func(dir, body string) {
		if err := os.WriteFile(filepath.Join(dir, "case-a.jsonl"), []byte(body), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	write(seq, `{"i":0,"pass":0,"kind":"serp","latency":1,"batch":null,"known_after":null}
{"i":1,"pass":0,"kind":"read","host":"a.test","url":"https://a.test/1","latency":2,"batch":null,"known_after":0}
{"i":2,"pass":0,"kind":"ai","latency":1,"batch":null,"known_after":null}
{"i":3,"pass":0,"kind":"read","host":"b.test","url":"https://b.test/2","latency":2,"batch":null,"known_after":0}
{"i":4,"pass":1,"kind":"ai","latency":3,"batch":null,"known_after":null}
`)
	write(par, `{"i":0,"pass":0,"kind":"serp","latency":1,"batch":null,"known_after":null}
{"i":1,"pass":0,"kind":"read","host":"a.test","url":"https://a.test/1","latency":2,"batch":1,"known_after":0}
{"i":2,"pass":0,"kind":"read","host":"b.test","url":"https://b.test/2","latency":2,"batch":1,"known_after":0}
`)
	var buf bytes.Buffer
	if err := run([]string{"-seq", seq, "-par", par, "-rps", "10", "-inflight", "1,4", "-strategies", "seq,go-seam"}, &buf); err != nil {
		t.Fatal(err)
	}
	walls := map[string]float64{}
	n := 0
	sc := bufio.NewScanner(&buf)
	for sc.Scan() {
		var l line
		if err := json.Unmarshal(sc.Bytes(), &l); err != nil {
			t.Fatal(err)
		}
		n++
		if l.Pass == 0 && l.InFlight == 4 {
			walls[l.Strategy] = l.Wall
		}
	}
	if n != 2*2*2 {
		t.Fatalf("%d lines, want 2 passes x 2 strategies x 2 limits", n)
	}
	if walls["seq"] != 6 || walls["go-seam"] != 4 {
		t.Fatalf("walls %v: one at a time 6 s; the batch sent ahead at 1 s, both in by 3.1, the AI call to 4", walls)
	}
}
