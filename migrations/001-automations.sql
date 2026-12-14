-- The owner's rules and their runs (JSON, not JSONB: a document keeps the order it was written
-- in), and the tables of the event outbox (tkotosz/cloudevents-outbox,
-- Pdo\): events waiting to be sent, and the events the consumer handled (for deduplication).
CREATE TABLE rules (
    id uuid PRIMARY KEY,
    name TEXT NOT NULL,
    -- the document as written (trigger and steps), JSON
    document JSON NOT NULL,
    enabled BOOLEAN NOT NULL,
    paused_reason TEXT,
    notify_on_failure BOOLEAN NOT NULL,
    -- the trigger's kind (event, schedule, manual), for finding the rules an event or a minute starts
    trigger_kind TEXT NOT NULL,
    created_at TIMESTAMPTZ NOT NULL,
    updated_at TIMESTAMPTZ NOT NULL
);

CREATE TABLE runs (
    id uuid PRIMARY KEY,
    rule_id uuid NOT NULL,
    rule_name TEXT NOT NULL,
    -- what started it once (an event's id, a schedule's slot); null for a run by hand
    start_key TEXT,
    trigger JSON NOT NULL,
    status TEXT NOT NULL,
    -- every step's record, in order
    steps JSON NOT NULL,
    next_step INT NOT NULL,
    -- the events it waits for ({ event, match }), and their types for finding it
    waiting_for JSON NOT NULL,
    wait_types TEXT[] NOT NULL,
    -- when the wait ends: a delay over, a retry due, a wait timed out
    resume_at TIMESTAMPTZ,
    started_at TIMESTAMPTZ NOT NULL,
    finished_at TIMESTAMPTZ,
    error TEXT
);

-- a rule starts at most once for each event and each schedule slot
CREATE UNIQUE INDEX runs_start_key ON runs (rule_id, start_key) WHERE start_key IS NOT NULL;
CREATE INDEX runs_rule_started ON runs (rule_id, started_at);
CREATE INDEX runs_status ON runs (status, resume_at);

CREATE TABLE outbox (
    id VARCHAR(36) PRIMARY KEY,
    type VARCHAR(255) NOT NULL,
    event TEXT NOT NULL,
    recorded_at VARCHAR(32) NOT NULL
);

CREATE TABLE processed_events (
    consumer VARCHAR(255) NOT NULL,
    event_id VARCHAR(255) NOT NULL,
    processed_at VARCHAR(32) NOT NULL,
    PRIMARY KEY (consumer, event_id)
);
