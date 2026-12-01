-- Compensating rollback for Incremento 4 device/analytics foundations.
ALTER TABLE telemetry_records
    DROP INDEX idx_telemetry_device_patient_received;

ALTER TABLE device_patient_assignments
    DROP INDEX uq_device_patient_assignments_active_patient,
    DROP COLUMN active_patient_id;

ALTER TABLE devices
    DROP CONSTRAINT chk_devices_communication_interval,
    DROP COLUMN communication_interval_seconds;
