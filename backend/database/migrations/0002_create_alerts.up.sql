-- SC-ALERTS v1.0 persistence. MariaDB 11.4 / InnoDB.
-- Do not edit migration 0001; alert evidence references the canonical telemetry table.
CREATE TABLE alerts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    schema_version VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '1.0',
    source VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'deterministic_rule_engine',
    patient_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    device_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    category VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    priority VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    status VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    summary VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
    rule_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    rule_version VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    rule_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    engine_version VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    rule_snapshot_json JSON NOT NULL,
    condition_json JSON NOT NULL,
    active_dedup_key BINARY(32) NULL,
    window_from_utc DATETIME(6) NOT NULL,
    window_to_utc DATETIME(6) NOT NULL,
    first_observed_at_utc DATETIME(6) NOT NULL,
    last_observed_at_utc DATETIME(6) NOT NULL,
    matched_occurrences INT UNSIGNED NOT NULL,
    created_at_utc DATETIME(6) NOT NULL,
    updated_at_utc DATETIME(6) NOT NULL,
    closed_at_utc DATETIME(6) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_alerts_active_dedup_key (active_dedup_key),
    KEY idx_alerts_patient_created (patient_id, created_at_utc, id),
    KEY idx_alerts_patient_status_created (patient_id, status, created_at_utc, id),
    KEY idx_alerts_rule_patient_status (rule_id, rule_version, patient_id, status),
    CONSTRAINT chk_alerts_source CHECK (source = 'deterministic_rule_engine'),
    CONSTRAINT chk_alerts_category CHECK (category IN ('measurement_condition', 'event_detected', 'temporal_condition')),
    CONSTRAINT chk_alerts_priority CHECK (priority IN ('informational', 'review', 'priority')),
    CONSTRAINT chk_alerts_status CHECK (status IN ('awaiting_human_review', 'acknowledged', 'under_review', 'confirmed', 'dismissed', 'resolved')),
    CONSTRAINT chk_alerts_matched_occurrences CHECK (matched_occurrences >= 1)
) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE alert_evidence (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    alert_id BIGINT UNSIGNED NOT NULL,
    telemetry_record_id BIGINT UNSIGNED NOT NULL,
    role VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'matched_measurement',
    value_path VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
    evaluated_value_json JSON NOT NULL,
    created_at_utc DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_alert_evidence_alert_telemetry (alert_id, telemetry_record_id),
    KEY idx_alert_evidence_telemetry (telemetry_record_id),
    CONSTRAINT fk_alert_evidence_alert FOREIGN KEY (alert_id) REFERENCES alerts(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_alert_evidence_telemetry FOREIGN KEY (telemetry_record_id) REFERENCES telemetry_records(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_alert_evidence_role CHECK (role = 'matched_measurement')
) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE alert_history (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    alert_id BIGINT UNSIGNED NOT NULL,
    event_type VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    previous_status VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    new_status VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    actor_type VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    actor_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
    justification TEXT NULL,
    notes TEXT NULL,
    created_at_utc DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    KEY idx_alert_history_alert_id (alert_id, id),
    CONSTRAINT fk_alert_history_alert FOREIGN KEY (alert_id) REFERENCES alerts(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_alert_history_actor_type CHECK (actor_type IN ('system', 'user'))
) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE alert_rule_cursors (
    rule_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    rule_version VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    rule_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    last_processed_record_id BIGINT UNSIGNED NOT NULL,
    created_at_utc DATETIME(6) NOT NULL,
    updated_at_utc DATETIME(6) NOT NULL,
    PRIMARY KEY (rule_id, rule_version)
) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
