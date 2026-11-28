package transport

import (
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"math"
	"net/http"
	"net/url"
	"regexp"
	"strconv"
	"strings"
	"time"
)

// What the transport derives from a call itself, never trusting the caller for it: the endpoint and its kind (from the
// URL's path, allowlisted with its methods), the target site (the url= parameter's host, else the request's host, as
// PHP's RetryingTransport reads it), the key's id (a hash: the key is never kept), the payload's hash (its identity),
// and bounded sizes.

// endpoint is one Ujeebu path the transport sends to, the methods it takes and its kind (for the per-kind caps).
type endpoint struct {
	kind    string
	methods []string
}

var endpoints = map[string]endpoint{
	"/serp":         {"search", []string{"GET"}},
	"/serp/resolve": {"search", []string{"POST"}},
	"/markdown":     {"pages", []string{"GET"}},
	"/scrape":       {"pages", []string{"GET", "POST"}},
	"/extract":      {"pages", []string{"GET"}},
	"/chatgpt":      {"pages", []string{"GET"}},
	"/gemini":       {"pages", []string{"GET"}},
	"/crawl":        {"crawl", []string{"GET", "POST"}},
	"/crawl/quote":  {"crawl", []string{"POST"}},
}

// crawlJob is a crawl job's own routes: /crawl/{id} (GET, DELETE) and /crawl/{id}/pages (GET).
var crawlJob = regexp.MustCompile(`^/crawl/[A-Za-z0-9_.:-]{1,128}(/pages)?$`)

// Headers a call may carry to Ujeebu (the key travels in ApiKey); any other is refused.
var allowedHeaders = map[string]bool{"apikey": true, "content-type": true, "idempotency-key": true, "accept": true}

var paramName = regexp.MustCompile(`^[A-Za-z0-9_\[\]]{1,64}$`)

const (
	maxURLBytes     = 64 << 10
	maxBodyBytes    = 8 << 20
	maxParams       = 64
	maxOpIDBytes    = 200
	maxIDBytes      = 200
	defaultMaxSends = 4 // one send and PHP's three 429 retries
	maxMaxSends     = 6
)

// derived is a validated call's facts.
type derived struct {
	host       string
	path       string // the endpoint's path as the ledger keeps it (a crawl job's id replaced by {id})
	kind       string
	site       string
	targetHash string
	keyID      string
	key        string
	payload    string
	timeout    time.Duration
	maxSends   int
	demand     bool
	latest     time.Time
}

// derive validates req against the hosts the transport sends to, and says what it derived.
func derive(req *CallRequest, hosts map[string]bool, maxTimeout time.Duration) (*derived, error) {
	if req.OpID == "" || len(req.OpID) > maxOpIDBytes {
		return nil, fmt.Errorf("op_id: 1 to %d bytes", maxOpIDBytes)
	}
	if req.PassID == "" || len(req.PassID) > maxIDBytes || len(req.Account) > maxIDBytes {
		return nil, fmt.Errorf("pass_id: 1 to %d bytes, account at most %d", maxIDBytes, maxIDBytes)
	}
	r := req.Reservation
	if r.ID == "" || len(r.ID) > maxIDBytes || r.Worst < 0 || r.Worst > 1_000_000 {
		return nil, fmt.Errorf("reservation: an id and a worst of 0 to 1000000 credits")
	}
	if len(req.URL) > maxURLBytes || len(req.Body) > maxBodyBytes {
		return nil, fmt.Errorf("the url or the body is too large")
	}
	u, err := url.Parse(req.URL)
	if err != nil || u.Scheme == "" || u.Host == "" || u.User != nil || u.Fragment != "" {
		return nil, fmt.Errorf("the url does not parse as an absolute address")
	}
	if u.Scheme != "https" && u.Scheme != "http" {
		return nil, fmt.Errorf("the url's scheme is neither https nor http")
	}
	host := strings.ToLower(u.Host)
	if !hosts[host] {
		return nil, fmt.Errorf("the transport does not send to %s", host)
	}
	method := strings.ToUpper(req.Method)
	if method == "" {
		method = http.MethodGet
	}
	req.Method = method
	d := &derived{host: host, path: u.Path}
	ep, ok := endpoints[u.Path]
	if !ok && crawlJob.MatchString(u.Path) {
		ep = endpoint{"crawl", []string{"GET", "DELETE"}}
		d.path = "/crawl/{id}"
		if strings.HasSuffix(u.Path, "/pages") {
			ep.methods = []string{"GET"}
			d.path = "/crawl/{id}/pages"
		}
		ok = true
	}
	if !ok {
		return nil, fmt.Errorf("the endpoint %s is not one the transport sends", u.Path)
	}
	if !contains(ep.methods, method) {
		return nil, fmt.Errorf("%s does not take %s", u.Path, method)
	}
	d.kind = ep.kind
	q := u.Query()
	if len(q) > maxParams {
		return nil, fmt.Errorf("more than %d parameters", maxParams)
	}
	for name := range q {
		if !paramName.MatchString(name) {
			return nil, fmt.Errorf("a parameter name is not one the API uses")
		}
	}
	keyName := ""
	for name, v := range req.Headers {
		ln := strings.ToLower(name)
		if !allowedHeaders[ln] || len(v) > 4096 || strings.ContainsAny(v, "\r\n") {
			return nil, fmt.Errorf("the header %q is not one a call carries", name)
		}
		if ln == "apikey" {
			keyName = name
		}
	}
	if keyName == "" || req.Headers[keyName] == "" {
		return nil, fmt.Errorf("no key: a call carries its key in the ApiKey header")
	}
	d.key = req.Headers[keyName]
	d.keyID = KeyID(d.key)
	d.site = host
	target := req.URL
	if t, err := url.Parse(q.Get("url")); err == nil && t.Host != "" {
		d.site = strings.ToLower(t.Hostname())
		target = q.Get("url")
	}
	d.targetHash = hash("target", target)
	d.payload = hash(method, req.URL, req.Body, d.keyID)
	d.timeout = 45 * time.Second
	if req.TimeoutS > 0 {
		d.timeout = time.Duration(math.Min(req.TimeoutS, maxTimeout.Seconds()) * float64(time.Second))
	}
	if d.timeout < 10*time.Millisecond {
		d.timeout = 10 * time.Millisecond
	}
	d.maxSends = req.MaxSends
	if d.maxSends <= 0 {
		d.maxSends = defaultMaxSends
	}
	if d.maxSends > maxMaxSends {
		d.maxSends = maxMaxSends
	}
	if req.Optional || d.kind == "crawl" {
		// An optional call (a free resolve) is answered at its first 429; a crawl 429 is the account's two jobs, not a rate.
		d.maxSends = 1
	}
	d.demand = req.Demand == nil || *req.Demand
	if req.LatestStart > 0 {
		sec, frac := math.Modf(req.LatestStart)
		d.latest = time.Unix(int64(sec), int64(frac*1e9))
	}
	return d, nil
}

func contains(xs []string, x string) bool {
	for _, y := range xs {
		if y == x {
			return true
		}
	}
	return false
}

func hash(parts ...string) string {
	h := sha256.New()
	for _, p := range parts {
		h.Write([]byte(p))
		h.Write([]byte{0})
	}
	return hex.EncodeToString(h.Sum(nil))
}

// KeyID is the stand-in a key is known by (its limiter, the ledger, the logs): never the key.
func KeyID(key string) string { return hash("sj-key", key)[:16] }

// isKeyCap is the gateway's answer for a key at its monthly cap: 429 {"message": "This key reached its cap"}.
func isKeyCap(status int, body []byte) bool {
	if status != http.StatusTooManyRequests {
		return false
	}
	var m struct {
		Message string `json:"message"`
	}
	if json.Unmarshal(body, &m) != nil {
		return false
	}
	return strings.Contains(strings.ToLower(m.Message), "key reached its cap")
}

// providerErrorCode is a JSON answer's error_code (Ujeebu's 400 with error_code 429: the target site rate-limited it).
func providerErrorCode(body []byte) int {
	if len(body) == 0 || body[0] != '{' {
		return 0
	}
	var m struct {
		Code json.RawMessage `json:"error_code"`
	}
	if json.Unmarshal(body, &m) != nil || len(m.Code) == 0 {
		return 0
	}
	n, err := strconv.ParseFloat(strings.Trim(string(m.Code), `"`), 64)
	if err != nil {
		return 0
	}
	return int(n)
}

// retryAfter is a Retry-After header in seconds (delta-seconds, a fraction allowed, or an HTTP date); -1 when absent.
func retryAfter(h http.Header, now time.Time) float64 {
	v := strings.TrimSpace(h.Get("Retry-After"))
	if v == "" {
		return -1
	}
	if s, err := strconv.ParseFloat(v, 64); err == nil {
		if math.IsNaN(s) || math.IsInf(s, 0) {
			return -1
		}
		return math.Min(math.Max(0, s), 86400)
	}
	if t, err := http.ParseTime(v); err == nil {
		return math.Max(0, t.Sub(now).Seconds())
	}
	return -1
}

// credits is what Ujeebu billed a send (its Ujb-credits header), a fraction rounded up, as PHP books it.
func credits(h http.Header) int {
	v := strings.TrimSpace(h.Get("Ujb-credits"))
	if v == "" {
		return 0
	}
	f, err := strconv.ParseFloat(v, 64)
	if err != nil || f <= 0 || math.IsNaN(f) || math.IsInf(f, 0) {
		return 0
	}
	return int(math.Ceil(math.Min(f, 1e9)))
}
