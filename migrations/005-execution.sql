ALTER TABLE rules ADD COLUMN revision integer NOT NULL DEFAULT 1;
ALTER TABLE runs ADD COLUMN sequence_no bigint GENERATED ALWAYS AS IDENTITY,
    ADD COLUMN snapshot json, ADD COLUMN cursor_id bigint NOT NULL DEFAULT 0,
    ADD COLUMN dispatch text, ADD COLUMN unsafe boolean NOT NULL DEFAULT false,
    ADD COLUMN lifetime integer NOT NULL DEFAULT 7;
CREATE TABLE work (
    id text PRIMARY KEY, kind text NOT NULL, due bigint, warning text
);
CREATE INDEX work_due ON work (due, id) WHERE due IS NOT NULL;
CREATE TABLE receipts (
    seq bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    source text NOT NULL, event_id text NOT NULL, kind text NOT NULL,
    received bigint NOT NULL, payload json, UNIQUE (source, event_id)
);
CREATE INDEX receipts_kind ON receipts(kind, seq);
CREATE TABLE starts (rule_id text, start_key text, run_id text, PRIMARY KEY(rule_id,start_key));
CREATE TABLE reminders (
    id text PRIMARY KEY, source text NOT NULL, source_key text NOT NULL,
    state json NOT NULL, UNIQUE(source,source_key)
);
CREATE TABLE alerts (alert_key text PRIMARY KEY);
INSERT INTO work(id,kind) VALUES ('worker','heartbeat');

-- Run transitions also feed the due index, in the same commit as their step record.
CREATE FUNCTION plan_run() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    wake timestamptz;
BEGIN
    IF NEW.status NOT IN ('RUNNING','WAITING') THEN
        DELETE FROM work WHERE id=NEW.id::text;
        RETURN NEW;
    END IF;
    wake := CASE WHEN NEW.status='RUNNING' THEN NEW.started_at
        ELSE least(NEW.resume_at, NEW.started_at + NEW.lifetime * interval '24 hours') END;
    INSERT INTO work(id,kind,due) VALUES(NEW.id::text,'run',floor(extract(epoch FROM wake)))
        ON CONFLICT(id) DO UPDATE SET due=excluded.due;
    RETURN NEW;
END;
$$;
CREATE TRIGGER run_due AFTER INSERT OR UPDATE ON runs FOR EACH ROW EXECUTE FUNCTION plan_run();
