-- Issue #25: persistent identity, scopes, device credentials and ingestion idempotency.
-- Additive migration. Historical telemetry/alerts remain independent of user/device records.
CREATE TABLE users (
    user_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    login_identifier VARCHAR(190) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
    display_name VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
    password_hash VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    role VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'active',
    created_at_utc DATETIME(6) NOT NULL,
    updated_at_utc DATETIME(6) NOT NULL,
    last_login_at_utc DATETIME(6) NULL,
    PRIMARY KEY (user_id),
    UNIQUE KEY uq_users_login_identifier (login_identifier),
    KEY idx_users_status_role (status, role),
    CONSTRAINT chk_users_role CHECK (role IN ('administrator', 'health_professional', 'viewer')),
    CONSTRAINT chk_users_status CHECK (status IN ('active', 'inactive')),
    CONSTRAINT chk_users_login_not_empty CHECK (CHAR_LENGTH(TRIM(login_identifier)) BETWEEN 1 AND 190),
    CONSTRAINT chk_users_display_name_not_empty CHECK (CHAR_LENGTH(TRIM(display_name)) BETWEEN 1 AND 255),
    CONSTRAINT chk_users_password_hash_not_empty CHECK (CHAR_LENGTH(password_hash) BETWEEN 1 AND 255)
) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The raw cookie token is never persisted; only SHA-256(token) as 32 binary bytes is stored.
CREATE TABLE user_sessions (
    session_token_hash BINARY(32) NOT NULL,
    user_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    created_at_utc DATETIME(6) NOT NULL,
    last_activity_at_utc DATETIME(6) NOT NULL,
    idle_expires_at_utc DATETIME(6) NOT NULL,
    absolute_expires_at_utc DATETIME(6) NOT NULL,
    revoked_at_utc DATETIME(6) NULL,
    revoked_reason VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    PRIMARY KEY (session_token_hash),
    KEY idx_user_sessions_user_expiry (user_id, absolute_expires_at_utc),
    KEY idx_user_sessions_expiry (idle_expires_at_utc, absolute_expires_at_utc),
    CONSTRAINT fk_user_sessions_user FOREIGN KEY (user_id)
        REFERENCES users(user_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_user_sessions_idle_expiry CHECK (idle_expires_at_utc >= created_at_utc),
    CONSTRAINT chk_user_sessions_absolute_expiry CHECK (absolute_expires_at_utc >= idle_expires_at_utc),
    CONSTRAINT chk_user_sessions_revocation CHECK (
        (revoked_at_utc IS NULL AND revoked_reason IS NULL)
        OR (revoked_at_utc IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Grants are keyed by opaque patient_id. No FK to patients: historical patient IDs may
-- legitimately exist in telemetry/alerts before a profile is created.
CREATE TABLE user_patient_access (
    grant_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    patient_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    can_read TINYINT(1) NOT NULL DEFAULT 0,
    can_review_alerts TINYINT(1) NOT NULL DEFAULT 0,
    can_manage_patient TINYINT(1) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    granted_by_user_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    created_at_utc DATETIME(6) NOT NULL,
    updated_at_utc DATETIME(6) NOT NULL,
    revoked_at_utc DATETIME(6) NULL,
    PRIMARY KEY (grant_id),
    UNIQUE KEY uq_user_patient_access (user_id, patient_id),
    KEY idx_user_patient_access_active (user_id, is_active, patient_id),
    KEY idx_user_patient_access_patient (patient_id, is_active),
    CONSTRAINT fk_user_patient_access_user FOREIGN KEY (user_id)
        REFERENCES users(user_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_user_patient_access_grantor FOREIGN KEY (granted_by_user_id)
        REFERENCES users(user_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_user_patient_access_flags CHECK (
        can_read IN (0, 1)
        AND can_review_alerts IN (0, 1)
        AND can_manage_patient IN (0, 1)
        AND is_active IN (0, 1)
    ),
    CONSTRAINT chk_user_patient_access_review_requires_read CHECK (
        can_review_alerts = 0 OR can_read = 1
    ),
    CONSTRAINT chk_user_patient_access_revocation CHECK (
        (is_active = 1 AND revoked_at_utc IS NULL)
        OR (is_active = 0 AND revoked_at_utc IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE devices (
    device_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    display_name VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
    status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'active',
    created_at_utc DATETIME(6) NOT NULL,
    updated_at_utc DATETIME(6) NOT NULL,
    last_seen_at_utc DATETIME(6) NULL,
    PRIMARY KEY (device_id),
    KEY idx_devices_status (status),
    CONSTRAINT chk_devices_status CHECK (status IN ('active', 'inactive')),
    CONSTRAINT chk_devices_display_name CHECK (CHAR_LENGTH(TRIM(display_name)) BETWEEN 1 AND 255)
) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tokens are generated with CSPRNG, returned once, and persisted only as SHA-256(token).
CREATE TABLE device_credentials (
    credential_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    device_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    token_hash BINARY(32) NOT NULL,
    label VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
    created_by_user_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
    created_at_utc DATETIME(6) NOT NULL,
    expires_at_utc DATETIME(6) NULL,
    revoked_at_utc DATETIME(6) NULL,
    last_used_at_utc DATETIME(6) NULL,
    PRIMARY KEY (credential_id),
    UNIQUE KEY uq_device_credentials_token_hash (token_hash),
    KEY idx_device_credentials_device (device_id, revoked_at_utc, expires_at_utc),
    CONSTRAINT fk_device_credentials_device FOREIGN KEY (device_id)
        REFERENCES devices(device_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_device_credentials_creator FOREIGN KEY (created_by_user_id)
        REFERENCES users(user_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_device_credentials_label CHECK (CHAR_LENGTH(TRIM(label)) BETWEEN 1 AND 100),
    CONSTRAINT chk_device_credentials_expiry CHECK (
        expires_at_utc IS NULL OR expires_at_utc > created_at_utc
    )
) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A device has at most one active patient assignment. Ended assignments are retained as history.
-- New assignments require a patient profile; existing telemetry/alerts are not backfilled or changed.
CREATE TABLE device_patient_assignments (
    assignment_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    device_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    patient_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    assigned_by_user_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    started_at_utc DATETIME(6) NOT NULL,
    ended_at_utc DATETIME(6) NULL,
    active_device_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin
        GENERATED ALWAYS AS (
            CASE WHEN ended_at_utc IS NULL THEN device_id ELSE NULL END
        ) PERSISTENT,
    PRIMARY KEY (assignment_id),
    UNIQUE KEY uq_device_patient_assignments_active_device (active_device_id),
    KEY idx_device_patient_assignments_patient (patient_id, started_at_utc),
    KEY idx_device_patient_assignments_device_history (device_id, started_at_utc),
    CONSTRAINT fk_device_patient_assignments_device FOREIGN KEY (device_id)
        REFERENCES devices(device_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_device_patient_assignments_patient FOREIGN KEY (patient_id)
        REFERENCES patients(patient_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_device_patient_assignments_assignor FOREIGN KEY (assigned_by_user_id)
        REFERENCES users(user_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_device_patient_assignments_dates CHECK (
        ended_at_utc IS NULL OR ended_at_utc >= started_at_utc
    )
) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Stores the result of a committed ingestion for safe retries. The JSON telemetry contract is unchanged.
CREATE TABLE telemetry_idempotency_keys (
    idempotency_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    device_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    idempotency_key_hash BINARY(32) NOT NULL,
    request_hash BINARY(32) NOT NULL,
    telemetry_record_id BIGINT UNSIGNED NULL,
    response_status_code SMALLINT UNSIGNED NULL,
    received_at_utc DATETIME(6) NULL,
    created_at_utc DATETIME(6) NOT NULL,
    expires_at_utc DATETIME(6) NOT NULL,
    PRIMARY KEY (idempotency_id),
    UNIQUE KEY uq_telemetry_idempotency_device_key (device_id, idempotency_key_hash),
    KEY idx_telemetry_idempotency_expiry (expires_at_utc),
    CONSTRAINT fk_telemetry_idempotency_device FOREIGN KEY (device_id)
        REFERENCES devices(device_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_telemetry_idempotency_record FOREIGN KEY (telemetry_record_id)
        REFERENCES telemetry_records(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_telemetry_idempotency_expiry CHECK (expires_at_utc > created_at_utc),
    CONSTRAINT chk_telemetry_idempotency_result CHECK (
        (telemetry_record_id IS NULL AND response_status_code IS NULL AND received_at_utc IS NULL)
        OR (telemetry_record_id IS NOT NULL AND response_status_code BETWEEN 200 AND 299 AND received_at_utc IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Actor IDs deliberately have no FK: revocation/deactivation must not erase audit history.
CREATE TABLE security_audit_events (
    event_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    actor_type VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    actor_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
    action VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    target_type VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    target_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
    outcome VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    request_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    remote_address VARCHAR(45) CHARACTER SET ascii COLLATE ascii_bin NULL,
    metadata_json JSON NULL,
    created_at_utc DATETIME(6) NOT NULL,
    PRIMARY KEY (event_id),
    KEY idx_security_audit_actor_time (actor_type, actor_id, created_at_utc),
    KEY idx_security_audit_target_time (target_type, target_id, created_at_utc),
    KEY idx_security_audit_action_time (action, created_at_utc),
    CONSTRAINT chk_security_audit_actor_type CHECK (actor_type IN ('user', 'device', 'system', 'anonymous')),
    CONSTRAINT chk_security_audit_outcome CHECK (outcome IN ('success', 'denied', 'failure')),
    CONSTRAINT chk_security_audit_action_not_empty CHECK (CHAR_LENGTH(TRIM(action)) BETWEEN 1 AND 64),
    CONSTRAINT chk_security_audit_target_not_empty CHECK (CHAR_LENGTH(TRIM(target_type)) BETWEEN 1 AND 32)
) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
