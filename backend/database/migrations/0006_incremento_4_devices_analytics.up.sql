-- Incremento 4: enforce active patient/device 1:1 and persist the simulator's expected cadence.
-- Additive: migrations 0001-0005 are immutable; historical telemetry and assignments remain intact.

ALTER TABLE devices
    ADD COLUMN communication_interval_seconds SMALLINT UNSIGNED NOT NULL DEFAULT 10
        AFTER status,
    ADD CONSTRAINT chk_devices_communication_interval
        CHECK (communication_interval_seconds IN (5, 10, 30));

-- Generated NULL for ended assignments allows an unbounded assignment history,
-- while the unique key guarantees no patient has two active SmartBands.
ALTER TABLE device_patient_assignments
    ADD COLUMN active_patient_id VARCHAR(128)
        CHARACTER SET utf8mb4 COLLATE utf8mb4_bin
        GENERATED ALWAYS AS (
            CASE WHEN ended_at_utc IS NULL THEN patient_id ELSE NULL END
        ) PERSISTENT,
    ADD UNIQUE KEY uq_device_patient_assignments_active_patient (active_patient_id);

-- Supports latest-receipt lookup within the current assignment's device/patient pair.
ALTER TABLE telemetry_records
    ADD KEY idx_telemetry_device_patient_received
        (device_id, patient_id, received_at_utc);
