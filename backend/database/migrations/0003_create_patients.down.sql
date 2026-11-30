-- Compensating rollback for Issue #60. This removes patient profiles only.
-- telemetry_records and alerts are deliberately untouched.
DROP TABLE patients;
