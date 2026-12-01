-- Issue #61: enforce at most one active SmartBand assignment per patient.
-- Keep the existing per-device unique constraint and all ended assignments as history.
ALTER TABLE device_patient_assignments
    ADD COLUMN active_patient_id VARCHAR(128)
        CHARACTER SET utf8mb4 COLLATE utf8mb4_bin
        GENERATED ALWAYS AS (
            CASE WHEN ended_at_utc IS NULL THEN patient_id ELSE NULL END
        ) PERSISTENT,
    ADD UNIQUE KEY uq_device_patient_assignments_active_patient (active_patient_id);
