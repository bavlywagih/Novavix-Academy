-- ---------------------------------------------------------------
-- 003_security_hardening — throttling for registration and recovery
-- ---------------------------------------------------------------

CREATE TABLE IF NOT EXISTS nv_rate_limits (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    bucket     VARCHAR(40) NOT NULL,
    identifier VARCHAR(191) NOT NULL DEFAULT '',
    ip         VARCHAR(45) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_rate_limits_identifier (bucket, identifier, created_at),
    KEY idx_rate_limits_ip (bucket, ip, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
