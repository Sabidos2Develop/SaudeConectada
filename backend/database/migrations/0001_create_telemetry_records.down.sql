-- Compensating rollback for migration 0001.
-- DESTRUCTIVE: drops all rows in telemetry_records.
-- The runner requires --confirm and refuses rollback in APP_ENV=production.
-- Use only in a disposable test DB or an explicitly backed-up local DB.
DROP TABLE telemetry_records;
