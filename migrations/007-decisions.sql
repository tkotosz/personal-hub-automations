-- What waits for the owner's decision, and what was decided: a question from a rule or an agent, its
-- choices with their steps, what was known when it was asked, and the answer (state, JSON). The columns
-- beside it are what it is found by; times in seconds. An asker asks once for each key.
CREATE TABLE decisions (
    id text PRIMARY KEY, source text NOT NULL, source_key text NOT NULL, status text NOT NULL,
    asked_at bigint NOT NULL, ended_at bigint, state json NOT NULL, UNIQUE(source, source_key)
);
CREATE INDEX decisions_status ON decisions(status, asked_at);
