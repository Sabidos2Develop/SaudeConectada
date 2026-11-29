-- Compensating rollback for migration 0002. Drops all alert records and audit history.
DROP TABLE alert_rule_cursors;
DROP TABLE alert_history;
DROP TABLE alert_evidence;
DROP TABLE alerts;
