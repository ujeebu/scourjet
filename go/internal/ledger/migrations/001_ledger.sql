-- ScourJet's Go transport: the credit ledger and the send log (go/internal/ledger).
--
-- A reservation is PHP's: the worst a call may cost, reserved by PHP's spend rules before the call is submitted (its
-- spend guard ticket, or a ledger-only reservation when the pass has no guard). An op is one logical call (op_id: the
-- pass's call number), at most one per reservation. A send is one HTTP request of an op to Ujeebu, written before it
-- leaves ('sending') and after it is answered ('confirmed', with the credits Ujeebu's header billed) or not ('unknown':
-- it may have been billed; 'not_sent': it never left, e.g. the connection could not be made).

CREATE TABLE reservations (
    id                text PRIMARY KEY,
    pass_id           text NOT NULL,
    account           text NOT NULL DEFAULT '',
    key_id            text NOT NULL DEFAULT '',
    worst             integer NOT NULL CHECK (worst >= 0),
    guard_file        text,
    ticket            text,
    owner_pid         integer NOT NULL DEFAULT 0,
    owner_start       bigint NOT NULL DEFAULT 0,
    state             text NOT NULL CHECK (state IN ('open', 'settled', 'released')),
    confirmed         integer NOT NULL DEFAULT 0,
    unknown_liability integer NOT NULL DEFAULT 0,
    charged           integer,
    settled_by        text,
    created_at        timestamptz NOT NULL DEFAULT now(),
    closed_at         timestamptz
);
CREATE INDEX reservations_open ON reservations (created_at) WHERE state = 'open';
CREATE INDEX reservations_pass ON reservations (pass_id);

CREATE TABLE ops (
    op_id             text PRIMARY KEY,
    payload_hash      text NOT NULL,
    reservation_id    text NOT NULL UNIQUE REFERENCES reservations (id),
    pass_id           text NOT NULL,
    account           text NOT NULL DEFAULT '',
    key_id            text NOT NULL,
    kind              text NOT NULL,
    endpoint          text NOT NULL,
    method            text NOT NULL,
    target_host       text NOT NULL DEFAULT '',
    target_hash       text NOT NULL DEFAULT '',
    demand            boolean NOT NULL DEFAULT true,
    state             text NOT NULL CHECK (state IN ('queued', 'active', 'answered', 'failed', 'dropped', 'expired', 'cancelled', 'refused')),
    outcome           text,
    max_sends         integer NOT NULL CHECK (max_sends >= 1),
    sends             integer NOT NULL DEFAULT 0,
    status            integer,
    credits           integer NOT NULL DEFAULT 0,
    unknown_liability integer NOT NULL DEFAULT 0,
    created_at        timestamptz NOT NULL DEFAULT now(),
    started_at        timestamptz,
    finished_at       timestamptz
);
CREATE INDEX ops_pass ON ops (pass_id);
CREATE INDEX ops_live ON ops (state) WHERE state IN ('queued', 'active');

CREATE TABLE sends (
    id                  bigserial PRIMARY KEY,
    op_id               text NOT NULL REFERENCES ops (op_id),
    n                   integer NOT NULL,
    pass_id             text NOT NULL,
    account             text NOT NULL DEFAULT '',
    key_id              text NOT NULL,
    endpoint            text NOT NULL,
    target_host         text NOT NULL DEFAULT '',
    target_hash         text NOT NULL DEFAULT '',
    state               text NOT NULL CHECK (state IN ('sending', 'confirmed', 'unknown', 'not_sent')),
    started_at          timestamptz NOT NULL,
    answered_at         timestamptz,
    ms                  double precision,
    status              integer,
    provider_error_code integer,
    retry_after_s       double precision,
    credits             integer NOT NULL DEFAULT 0,
    bytes               integer,
    error               text,
    UNIQUE (op_id, n)
);
CREATE INDEX sends_sending ON sends (state) WHERE state = 'sending';
CREATE INDEX sends_started ON sends (started_at);

CREATE TABLE pass_cancels (
    pass_id      text PRIMARY KEY,
    reason       text NOT NULL DEFAULT '',
    cancelled_at timestamptz NOT NULL DEFAULT now()
);
