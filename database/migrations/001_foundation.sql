-- ---------------------------------------------------------------
-- 001_foundation — settings storage for the Phase 0 skeleton
-- ---------------------------------------------------------------

CREATE TABLE IF NOT EXISTS nv_settings (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    setting_key   VARCHAR(191) NOT NULL,
    setting_value LONGTEXT NULL,
    setting_type  VARCHAR(20) NOT NULL DEFAULT 'string',
    setting_group VARCHAR(50) NOT NULL DEFAULT 'general',
    label         VARCHAR(191) NOT NULL DEFAULT '',
    updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_settings_key (setting_key),
    KEY idx_settings_group (setting_group)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
