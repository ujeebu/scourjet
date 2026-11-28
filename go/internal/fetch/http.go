package fetch

import (
	"context"
	"errors"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"regexp"
	"time"
)

// Request is an HTTP job's payload: a GET of URL with Headers (the key PHP hands over for this job), within Timeout.
type Request struct {
	URL     string
	Headers map[string]string
	Timeout time.Duration
}

// HTTPFetcher sends Request payloads. A body is read up to MaxBody bytes and, with BodyDir, kept in a file of its own
// (the result names it); the key headers are never logged or kept.
type HTTPFetcher struct {
	Client  *http.Client
	MaxBody int64
	BodyDir string
}

var safeID = regexp.MustCompile(`[^A-Za-z0-9_.-]+`)

// Fetch sends j's Request once.
func (h HTTPFetcher) Fetch(ctx context.Context, j *Job) Result {
	req, ok := j.Payload.(Request)
	if !ok {
		return Result{Error: "no request"}
	}
	if req.Timeout > 0 {
		var cancel context.CancelFunc
		ctx, cancel = context.WithTimeout(ctx, req.Timeout)
		defer cancel()
	}
	hr, err := http.NewRequestWithContext(ctx, http.MethodGet, req.URL, nil)
	if err != nil {
		return Result{Error: "bad request: " + err.Error()}
	}
	for k, v := range req.Headers {
		hr.Header.Set(k, v)
	}
	c := h.Client
	if c == nil {
		c = &http.Client{CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}
	}
	resp, err := c.Do(hr)
	if err != nil {
		if errors.Is(err, context.DeadlineExceeded) {
			return Result{Error: "timed out"}
		}
		return Result{Error: "transport: " + redactURL(err.Error(), req.URL)}
	}
	defer resp.Body.Close()
	max := h.MaxBody
	if max <= 0 {
		max = 64 << 20
	}
	body, err := io.ReadAll(io.LimitReader(resp.Body, max))
	r := Result{Status: resp.StatusCode, Bytes: len(body), Credits: resp.Header.Get("Ujb-credits")}
	if err != nil {
		r.Error = "body: " + err.Error()
	}
	if h.BodyDir != "" {
		f := filepath.Join(h.BodyDir, safeID.ReplaceAllString(j.ID, "_")+".body")
		if werr := os.WriteFile(f, body, 0o600); werr == nil {
			r.BodyFile = f
		} else if r.Error == "" {
			r.Error = "body file: " + werr.Error()
		}
	}
	return r
}

// redactURL keeps an error's text without the request's address (its query can carry a page's own parameters).
func redactURL(msg, url string) string {
	return regexp.MustCompile(regexp.QuoteMeta(url)).ReplaceAllString(msg, "<url>")
}
