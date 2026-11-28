package fetch

import (
	"context"
	"net/http"
	"net/http/httptest"
	"os"
	"sync"
	"sync/atomic"
	"testing"
	"time"
)

func TestTheWorkerNeverHasMoreOutThanTheCapAndAnswersEveryJob(t *testing.T) {
	var out, most atomic.Int32
	f := FetcherFunc(func(ctx context.Context, j *Job) Result {
		n := out.Add(1)
		for {
			m := most.Load()
			if n <= m || most.CompareAndSwap(m, n) {
				break
			}
		}
		time.Sleep(20 * time.Millisecond)
		out.Add(-1)
		return Result{Status: 200, Bytes: 1}
	})
	w := NewWorker(NewScheduler(Same(Limits{InFlight: 3})), f, 100)
	ctx, cancel := context.WithCancel(context.Background())
	go w.Run(ctx)
	for i := 0; i < 10; i++ {
		w.Submit(&Job{ID: string(rune('a' + i)), Key: "k"})
	}
	seen := map[string]bool{}
	for len(seen) < 10 {
		r := <-w.Results()
		seen[r.ID] = true
		if r.Status != 200 || r.Ms < r.WaitMs {
			t.Fatalf("result %+v", r)
		}
	}
	cancel()
	for range w.Results() {
	}
	if most.Load() > 3 {
		t.Fatalf("%d out at once, cap 3", most.Load())
	}
	if most.Load() < 2 {
		t.Fatalf("only %d out at once: nothing side by side", most.Load())
	}
}

func TestTheWorkerSpacesStartsByTheKeysRate(t *testing.T) {
	var mu sync.Mutex
	starts := []time.Time{}
	f := FetcherFunc(func(ctx context.Context, j *Job) Result {
		mu.Lock()
		starts = append(starts, time.Now())
		mu.Unlock()
		return Result{Status: 200}
	})
	w := NewWorker(NewScheduler(Same(Limits{RatePerSec: 20})), f, 10)
	ctx, cancel := context.WithCancel(context.Background())
	go w.Run(ctx)
	for i := 0; i < 4; i++ {
		w.Submit(&Job{ID: string(rune('a' + i)), Key: "k"})
	}
	for i := 0; i < 4; i++ {
		<-w.Results()
	}
	cancel()
	mu.Lock()
	defer mu.Unlock()
	if span := starts[3].Sub(starts[0]); span < 140*time.Millisecond {
		t.Fatalf("4 starts at 20 a second took %v, want at least 150 ms", span)
	}
}

func TestTheHTTPFetcherKeepsStatusSizeCreditsAndTheBodyNotTheKey(t *testing.T) {
	var gotKey string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		gotKey = r.Header.Get("ApiKey")
		w.Header().Set("Ujb-credits", "10")
		w.WriteHeader(200)
		_, _ = w.Write([]byte("<html>page</html>"))
	}))
	defer srv.Close()
	dir := t.TempDir()
	r := HTTPFetcher{BodyDir: dir}.Fetch(context.Background(), &Job{ID: "r/1", Payload: Request{URL: srv.URL + "/scrape?url=x", Headers: map[string]string{"ApiKey": "secret-key"}, Timeout: time.Second}})
	if r.Status != 200 || r.Bytes != 17 || r.Credits != "10" || r.Error != "" {
		t.Fatalf("result %+v", r)
	}
	if gotKey != "secret-key" {
		t.Fatal("the key header is sent")
	}
	b, err := os.ReadFile(r.BodyFile)
	if err != nil || string(b) != "<html>page</html>" {
		t.Fatalf("body file %q: %v", r.BodyFile, err)
	}
}

func TestTheHTTPFetcherSaysATimeout(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { time.Sleep(200 * time.Millisecond) }))
	defer srv.Close()
	r := HTTPFetcher{}.Fetch(context.Background(), &Job{ID: "t", Payload: Request{URL: srv.URL, Timeout: 30 * time.Millisecond}})
	if r.Error != "timed out" {
		t.Fatalf("result %+v", r)
	}
}
