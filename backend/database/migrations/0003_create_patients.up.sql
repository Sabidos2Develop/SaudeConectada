-- Issue #60: minimal patient registry. Historical telemetry/alerts stay independent.
-- MariaDB 11.4 / InnoDB. Do not add FKs from existing history tables.
CREATE TABLE patients (
    patient_id VARCHAR(128)
        CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    display_name VARCHAR(255)
        CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
    status VARCHAR(8)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'active',
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,

    PRIMARY KEY (patient_id),
    KEY idx_patients_status_name_id (status, display_name, patient_id),

    CONSTRAINT chk_patients_status
        CHECK (status IN ('active', 'inactive')),
    CONSTRAINT chk_patients_id_length
        CHECK (CHAR_LENGTH(patient_id) BETWEEN 1 AND 128),
    CONSTRAINT chk_patients_display_name
        CHECK (CHAR_LENGTH(TRIM(display_name)) BETWEEN 1 AND 255)
) ENGINE=InnoDB
  DEFAULT CHARACTER SET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;
