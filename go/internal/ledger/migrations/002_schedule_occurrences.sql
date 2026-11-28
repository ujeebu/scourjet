-- ScourJet's Go scheduler (go/internal/schedule, Go step 5): one row per dataset schedule slot that came due, its
-- occurrence. Its id is the dataset and the slot ("<dataset>:<slot, RFC 3339 UTC>"), so two schedulers on one database
-- make one row of a slot, and PHP, told the id, starts one refresh for it however often it is asked
-- (bin/scourjet-refresh.php start). A scheduler takes a due occurrence with a lease (owner, lease_until, a generation that
-- grows with each take): its answer is written only under the generation it took, and a lease that ran out is taken again.
--
-- States: due (waiting for due_at, or for run_after after a failed try), leased (being started), started (PHP started
-- its refresh: search_id), skipped (PHP did not start it: a search was active or busy, the AI budget was spent, the
-- schedule was off: result), failed (tried max_attempts times), superseded (its schedule changed or was turned off before
-- it started).

CREATE TABLE schedule_occurrences (
    id          text PRIMARY KEY,
    dataset_id  text NOT NULL,
    workspace   text NOT NULL DEFAULT '',
    slot        timestamptz NOT NULL,
    due_at      timestamptz NOT NULL,
    run_after   timestamptz NOT NULL,
    state       text NOT NULL CHECK (state IN ('due', 'leased', 'started', 'skipped', 'failed', 'superseded')),
    owner       text,
    lease_until timestamptz,
    generation  integer NOT NULL DEFAULT 0,
    attempts    integer NOT NULL DEFAULT 0,
    result      text,
    search_id   text,
    error       text,
    created_at  timestamptz NOT NULL,
    updated_at  timestamptz NOT NULL,
    UNIQUE (dataset_id, slot)
);
CREATE INDEX schedule_occurrences_open ON schedule_occurrences (run_after) WHERE state IN ('due', 'leased');
CREATE INDEX schedule_occurrences_dataset ON schedule_occurrences (dataset_id, slot DESC);
