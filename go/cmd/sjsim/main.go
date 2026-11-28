// Command sjsim feeds the PHP latency fake's recorded calls to the Go scheduler on a virtual clock (package sim) and
// prints each pass's wall time under each strategy and each Ujeebu limit, one JSON line each.
//
//	sjsim -seq <trace dir> [-par <trace dir>] [-rps 1,2,5,10] [-inflight 1,4,8,16] [-site-spacing 250ms]
//
// -seq is a sequential replay's traces (bin/battery.php --replay ... --latency=<book> --trace=<dir>: <case>.jsonl each);
// -par a replay of the same run with parallel_reads on, whose read-ahead batches php-par and go-seam send (same case,
// same pass). Free: nothing is sent.
package main

import (
	"bufio"
	"encoding/json"
	"flag"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"time"

	"scourjet/sjd/internal/fetch"
	"scourjet/sjd/internal/sim"
)

type line struct {
	Case       string  `json:"case"`
	Pass       int     `json:"pass"`
	Strategy   string  `json:"strategy"`
	RPS        float64 `json:"rps"`
	InFlight   int     `json:"in_flight"`
	Wall       float64 `json:"wall"`
	Prefetched int     `json:"prefetched"`
	Joined     int     `json:"joined"`
	JoinWait   float64 `json:"join_wait"`
	Waste      int     `json:"waste"`
}

func main() {
	if err := run(os.Args[1:], os.Stdout); err != nil {
		fmt.Fprintln(os.Stderr, "sjsim:", err)
		os.Exit(2)
	}
}

func run(args []string, out io.Writer) error {
	fs := flag.NewFlagSet("sjsim", flag.ContinueOnError)
	seq := fs.String("seq", "", "a sequential replay's trace dir")
	par := fs.String("par", "", "a parallel_reads replay's trace dir (its read-ahead batches)")
	rpsList := fs.String("rps", "1,2,5,10", "Ujeebu starts a second")
	inList := fs.String("inflight", "1,4,8,16", "Ujeebu requests in flight")
	spacing := fs.Duration("site-spacing", 250*time.Millisecond, "between two starts to one site")
	only := fs.String("strategies", strings.Join(sim.Strategies, ","), "strategies")
	fleet := fs.Bool("fleet", false, "every search at once on one key (one line per strategy and limit)")
	passesFile := fs.String("passes", "", "a JSON object case => the passes to run of it (default: all the trace holds)")
	if err := fs.Parse(args); err != nil {
		return err
	}
	keep := map[string]int{}
	if *passesFile != "" {
		b, err := os.ReadFile(*passesFile)
		if err != nil {
			return err
		}
		if err := json.Unmarshal(b, &keep); err != nil {
			return fmt.Errorf("%s: %w", *passesFile, err)
		}
	}
	if *seq == "" {
		return fmt.Errorf("-seq names a trace dir")
	}
	rpss, err := floats(*rpsList)
	if err != nil {
		return err
	}
	ins, err := floats(*inList)
	if err != nil {
		return err
	}
	files, _ := filepath.Glob(filepath.Join(*seq, "*.jsonl"))
	sort.Strings(files)
	if len(files) == 0 {
		return fmt.Errorf("no trace in %s", *seq)
	}
	enc := json.NewEncoder(out)
	var names []string
	var searches []sim.Search
	for _, f := range files {
		name := strings.TrimSuffix(filepath.Base(f), ".jsonl")
		calls, err := read(f)
		if err != nil {
			return err
		}
		var batches map[int][]sim.Batch
		if *par != "" {
			pc, err := read(filepath.Join(*par, name+".jsonl"))
			if err != nil {
				return err
			}
			batches = batchesOf(pc)
		}
		passes := byPass(calls)
		if n, ok := keep[name]; ok && n < len(passes) {
			passes = passes[:n]
		}
		s := sim.Search{Passes: passes}
		for p := range passes {
			s.Batches = append(s.Batches, batches[p])
		}
		names = append(names, name)
		searches = append(searches, s)
		if *fleet {
			continue
		}
		for _, rps := range rpss {
			for _, in := range ins {
				l := fetch.Limits{RatePerSec: rps, InFlight: int(in), SiteSpacing: *spacing}
				for _, s := range strings.Split(*only, ",") {
					for p, pc := range passes {
						o := sim.Run(pc, s, l, batches[p])
						if err := enc.Encode(line{name, p, s, rps, int(in), round(o.Wall), o.Prefetched, o.Joined, round(o.JoinWait), o.Waste}); err != nil {
							return err
						}
					}
				}
			}
		}
	}
	if !*fleet {
		return nil
	}
	for _, rps := range rpss {
		for _, in := range ins {
			l := fetch.Limits{RatePerSec: rps, InFlight: int(in), SiteSpacing: *spacing}
			for _, s := range strings.Split(*only, ",") {
				res := sim.RunFleet(searches, s, l)
				fl := fleetLine{Strategy: s, RPS: rps, InFlight: int(in), Ends: map[string]float64{}}
				for i, r := range res {
					fl.Ends[names[i]] = round(r.End)
					fl.Sum += r.End
					if r.End > fl.Makespan {
						fl.Makespan = r.End
					}
				}
				fl.Sum, fl.Makespan = round(fl.Sum), round(fl.Makespan)
				if err := enc.Encode(fl); err != nil {
					return err
				}
			}
		}
	}
	return nil
}

// fleetLine is every search at once on one key: when each ended, their sum and the last end.
type fleetLine struct {
	Strategy string             `json:"strategy"`
	RPS      float64            `json:"rps"`
	InFlight int                `json:"in_flight"`
	Makespan float64            `json:"makespan"`
	Sum      float64            `json:"sum"`
	Ends     map[string]float64 `json:"ends"`
}

func round(x float64) float64 { return float64(int64(x*1000+0.5)) / 1000 }

func floats(s string) ([]float64, error) {
	var out []float64
	for _, x := range strings.Split(s, ",") {
		v, err := strconv.ParseFloat(strings.TrimSpace(x), 64)
		if err != nil {
			return nil, fmt.Errorf("not a number: %q", x)
		}
		out = append(out, v)
	}
	return out, nil
}

func read(f string) ([]sim.Call, error) {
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
			return nil, fmt.Errorf("%s: %w", f, err)
		}
		out = append(out, c)
	}
	return out, sc.Err()
}

// byPass is a trace's calls by pass, in order (passes numbered from 0, as the trace numbers them).
func byPass(calls []sim.Call) [][]sim.Call {
	var out [][]sim.Call
	for _, c := range calls {
		for len(out) <= c.Pass {
			out = append(out, nil)
		}
		out[c.Pass] = append(out[c.Pass], c)
	}
	return out
}

// batchesOf is a parallel replay's read-ahead batches by pass: the pages each read side by side, with their latency.
func batchesOf(calls []sim.Call) map[int][]sim.Batch {
	type key struct{ pass, batch int }
	idx := map[key]int{}
	out := map[int][]sim.Batch{}
	for _, c := range calls {
		if c.Batch == nil || (c.Kind != "read" && c.Kind != "read_failed") {
			continue
		}
		k := key{c.Pass, *c.Batch}
		i, ok := idx[k]
		if !ok {
			i = len(out[c.Pass])
			idx[k] = i
			out[c.Pass] = append(out[c.Pass], sim.Batch{})
		}
		out[c.Pass][i].URLs = append(out[c.Pass][i].URLs, c.URL)
		out[c.Pass][i].Latencies = append(out[c.Pass][i].Latencies, c.Latency)
	}
	return out
}
