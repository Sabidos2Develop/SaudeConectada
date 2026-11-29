-- SC-TELEMETRY v1.0 initial schema.
-- MariaDB 11.4.x / InnoDB. Apply only through backend/bin/migrate.php.
CREATE TABLE telemetry_records (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    schema_version VARCHAR(16)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    device_id VARCHAR(128)
        CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    patient_id VARCHAR(128)
        CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    metric VARCHAR(32)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    value_json JSON NOT NULL,
    unit VARCHAR(16)
        CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
    measured_at_utc DATETIME(6) NOT NULL,
    received_at_utc DATETIME(6) NOT NULL,

    PRIMARY KEY (id),

    KEY idx_telemetry_patient_time_id
        (patient_id, measured_at_utc, id),

    KEY idx_telemetry_patient_metric_time_id
        (patient_id, metric, measured_at_utc, id),

    KEY idx_telemetry_device_time_id
        (device_id, measured_at_utc, id),

    CONSTRAINT chk_telemetry_schema_version
        CHECK (schema_version = '1.0'),

    CONSTRAINT chk_telemetry_metric
        CHECK (metric IN (
            'spo2',
            'heart_rate',
            'temperature',
            'blood_pressure',
            'fall_sensor',
            'panic_button'
        )),

    CONSTRAINT chk_telemetry_unit
        CHECK (
            (metric = 'spo2' AND unit IS NOT NULL AND unit = '%')
            OR (metric = 'heart_rate' AND unit IS NOT NULL AND unit = 'bpm')
            OR (metric = 'temperature' AND unit IS NOT NULL AND unit = '°C')
            OR (metric = 'blood_pressure' AND unit IS NOT NULL AND unit = 'mmHg')
            OR (metric IN ('fall_sensor', 'panic_button') AND unit IS NULL)
        ),

    CONSTRAINT chk_telemetry_value_shape
        CHECK (
            (
                metric IN ('spo2', 'heart_rate', 'temperature')
                AND COALESCE(JSON_TYPE(value_json), '') IN ('INTEGER', 'DOUBLE')
            )
            OR (
                metric = 'blood_pressure'
                AND COALESCE(JSON_TYPE(value_json), '') = 'OBJECT'
                AND JSON_CONTAINS_PATH(
                    value_json,
                    'all',
                    '$.systolic',
                    '$.diastolic'
                ) = 1
                AND JSON_LENGTH(value_json) = 2
                AND COALESCE(
                    JSON_TYPE(JSON_EXTRACT(value_json, '$.systolic')),
                    ''
                ) IN ('INTEGER', 'DOUBLE')
                AND COALESCE(
                    JSON_TYPE(JSON_EXTRACT(value_json, '$.diastolic')),
                    ''
                ) IN ('INTEGER', 'DOUBLE')
            )
            OR (
                metric IN ('fall_sensor', 'panic_button')
                AND COALESCE(JSON_TYPE(value_json), '') = 'BOOLEAN'
            )
        )
) ENGINE=InnoDB
  DEFAULT CHARACTER SET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;
