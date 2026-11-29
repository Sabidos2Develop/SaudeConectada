-- Compensating rollback for migration 0001.
-- DESTRUCTIVE: drops all rows in telemetry_records.
-- The runner requires --confirm and allows rollback only when SAUDE_CONECTADA_APP_ENV is development or test.
-- Use only in a disposable test DB or an explicitly backed-up local DB.
DROP TABLE telemetry_records;
