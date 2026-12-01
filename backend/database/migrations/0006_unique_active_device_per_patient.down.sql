-- Rollback only the patient-side active-assignment constraint.
-- Historical assignments and the existing per-device constraint are preserved.
ALTER TABLE device_patient_assignments
    DROP INDEX uq_device_patient_assignments_active_patient,
    DROP COLUMN active_patient_id;
