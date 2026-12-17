CREATE TABLE notification_claims (
    rule_id uuid REFERENCES rules(id) ON DELETE CASCADE,
    claim_key text NOT NULL,
    PRIMARY KEY (rule_id, claim_key)
);
