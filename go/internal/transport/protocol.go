package transport

// The local protocol between PHP and the transport: HTTP/1.1 over a unix socket (mode 0600, the app user's).
//
//	POST /v1/call                 a call: CallRequest in; the provider's body out, raw, with its meta (CallResult) in
//	                              the X-Sj-Result header (base64 JSON). Blocks until the call is answered or not sent.
//	POST /v1/passes/{id}/cancel   the pass's cancel, committed first; its queued calls are dropped, its sends out finish
//	POST /v1/ledger/settle        {reservation_id, charged}: what PHP booked for a call's reservation
//	POST /v1/ledger/release       {reservation_id}: PHP gave a reservation back (its call was never sent)
//	POST /v1/ledger/claim         {reservation_id}: the reconciler closes the reservation of a dead pass (ledger.Claim)
//	GET  /v1/ledger/open          ?older_than_s=N: reservations still open, with their call's state
//	GET  /v1/ledger/summary       ?pass=ID: the ledger's figures
//	GET  /v1/health               200 {ok, hosts, version} while the database answers, else 503
//	GET  /v1/metrics              counters and gauges (JSON)
//
// A call's identity is its op_id (the pass's call number): submitted again with the same payload it joins the call
// already made (its answer, kept a while, or its figures once that is gone: body_expired), never a second send; with
// another payload it is refused (409). Errors that are no call's answer are JSON {"error": "...", "code": "..."}.

// ReservationIn is PHP's reservation of the call's worst.
type ReservationIn struct {
	ID         string `json:"id"`
	Worst      int    `json:"worst"`
	GuardFile  string `json:"guard_file,omitempty"`
	Ticket     string `json:"ticket,omitempty"`
	OwnerPID   int    `json:"owner_pid"`
	OwnerStart int64  `json:"owner_start"`
}

// LimitsHint is the key's numbers as PHP knows them (hosted: the account's in-flight limits from Ujeebu's balance),
// applied within the transport's own ceilings.
type LimitsHint struct {
	Search     int     `json:"search,omitempty"`
	Pages      int     `json:"pages,omitempty"`
	RatePerSec float64 `json:"rate_per_sec,omitempty"`
}

// CallRequest is one call as PHP makes it today (its URL, headers and body unchanged), with who asks and its limits.
type CallRequest struct {
	OpID        string            `json:"op_id"`
	PassID      string            `json:"pass_id"`
	Account     string            `json:"account"`
	Demand      *bool             `json:"demand,omitempty"`
	Optional    bool              `json:"optional,omitempty"`
	Method      string            `json:"method"`
	URL         string            `json:"url"`
	Headers     map[string]string `json:"headers"`
	Body        string            `json:"body,omitempty"`
	MaxSends    int               `json:"max_sends,omitempty"`
	TimeoutS    float64           `json:"timeout_s,omitempty"`
	LatestStart float64           `json:"latest_start,omitempty"` // unix seconds: not started by then, not sent
	Reservation ReservationIn     `json:"reservation"`
	Limits      *LimitsHint       `json:"limits,omitempty"`
}

// TransportError is a send that got no HTTP answer, classified: timeout, dns, connect, tls, reset, body, other.
type TransportError struct {
	Class   string  `json:"class"`
	Message string  `json:"message"`
	AfterMs float64 `json:"after_ms"`
	Bytes   int     `json:"bytes"`
}

// SendInfo is one send of the call.
type SendInfo struct {
	N                 int     `json:"n"`
	State             string  `json:"state"`
	Status            int     `json:"status,omitempty"`
	Credits           int     `json:"credits"`
	Ms                float64 `json:"ms"`
	WaitMs            float64 `json:"wait_ms"`
	RetryAfterS       float64 `json:"retry_after_s,omitempty"`
	ProviderErrorCode int     `json:"provider_error_code,omitempty"`
	Error             string  `json:"error,omitempty"`
}

// CallResult is what the call came to.
//
// State: answered (the last send got an HTTP answer: Status, Headers and the body), failed (it got none: Error), or
// not_sent (nothing was sent, NotSent says why: cancelled, expired, dropped, queue_full, refused, key_capped,
// cooling_down, shutting_down). A key at its monthly cap and an optional call during a cooldown are answered with the
// 429 PHP's transport would have seen (Status and the body), not sent. Credits are the confirmed credits of every
// send (the Ujb-credits header of the answer says the same, cumulative), UnknownLiability the worst of each send whose
// outcome is unknown.
type CallResult struct {
	OpID             string            `json:"op_id"`
	State            string            `json:"state"`
	NotSent          string            `json:"not_sent,omitempty"`
	Status           int               `json:"status,omitempty"`
	Headers          map[string]string `json:"headers,omitempty"`
	Error            *TransportError   `json:"error,omitempty"`
	Credits          int               `json:"credits"`
	UnknownLiability int               `json:"unknown_liability"`
	Sends            []SendInfo        `json:"sends"`
	WaitMs           float64           `json:"wait_ms"`
	RetryWaitMs      float64           `json:"retry_wait_ms"`
	Ms               float64           `json:"ms"`
	Joined           bool              `json:"joined,omitempty"`
	BodyExpired      bool              `json:"body_expired,omitempty"`
	Notices          []string          `json:"notices,omitempty"`
	Reason           string            `json:"reason,omitempty"`
}

// ResultHeader carries a call's CallResult beside its raw body.
const ResultHeader = "X-Sj-Result"
