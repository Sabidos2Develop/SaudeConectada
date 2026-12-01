-- Issue #25 rollback: remove only the additive security foundation tables.
DROP TABLE IF EXISTS security_audit_events;
DROP TABLE IF EXISTS telemetry_idempotency_keys;
DROP TABLE IF EXISTS device_patient_assignments;
DROP TABLE IF EXISTS device_credentials;
DROP TABLE IF EXISTS devices;
DROP TABLE IF EXISTS user_patient_access;
DROP TABLE IF EXISTS user_sessions;
DROP TABLE IF EXISTS users;
