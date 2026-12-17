-- Identical submissions from different devices can race before either sees the new rule.
CREATE UNIQUE INDEX rules_key ON rules ((document->>'ruleKey'));
