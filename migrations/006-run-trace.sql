-- The trace of what started the run (a W3C traceparent): its later steps go on in it, so what a run
-- announces is found in one chain with the event that started it. Runs from before have none.
ALTER TABLE runs ADD COLUMN trace text;
