-- A run counts toward its rule's limit of 20 an hour once it passes the rule's first check (or
-- from its start when the rule has no check): a run a check stops at once never counts. The runs
-- kept so far count from their start, as before.
ALTER TABLE runs ADD COLUMN counted_at TIMESTAMPTZ;
UPDATE runs SET counted_at = started_at;
CREATE INDEX runs_counted ON runs (rule_id, counted_at) WHERE counted_at IS NOT NULL;
