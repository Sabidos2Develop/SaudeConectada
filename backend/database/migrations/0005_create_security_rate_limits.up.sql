CREATE TABLE security_rate_limits (
    bucket_key_hash BINARY(32) NOT NULL,
    window_started_at_utc DATETIME(6) NOT NULL,
    attempt_count INT UNSIGNED NOT NULL DEFAULT 0,
    blocked_until_utc DATETIME(6) NULL,
    updated_at_utc DATETIME(6) NOT NULL,
    PRIMARY KEY (bucket_key_hash),
    KEY idx_security_rate_limits_updated (updated_at_utc),
    CONSTRAINT chk_security_rate_limits_attempt_count CHECK (attempt_count >= 0)
) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
