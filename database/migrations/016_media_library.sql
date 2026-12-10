-- ---------------------------------------------------------------
-- 016_media_library — Phase 16B reusable course media
-- ---------------------------------------------------------------
--
-- Independent table only. Existing lesson files are untouched; attaching a
-- library item copies the stored bytes into the lesson's private directory so
-- the current lesson-file deletion rules can never remove another lesson's
-- media. Apply to the isolated test database first. Production application
-- needs separate explicit approval.

CREATE TABLE IF NOT EXISTS nv_media_library (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    kind             VARCHAR(16) NOT NULL,
    original_name    VARCHAR(255) NOT NULL,
    path             VARCHAR(255) NOT NULL,
    thumb_path       VARCHAR(255) NULL,
    mime             VARCHAR(100) NOT NULL,
    size_bytes       BIGINT UNSIGNED NOT NULL DEFAULT 0,
    width            INT UNSIGNED NULL,
    height           INT UNSIGNED NULL,
    duration_seconds INT UNSIGNED NULL,
    state            VARCHAR(20) NOT NULL DEFAULT 'ready',
    error_message    VARCHAR(64) NULL,
    created_by       BIGINT UNSIGNED NULL,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_media_library_path (path),
    KEY idx_media_library_kind_created (kind, created_at),
    KEY idx_media_library_created (created_at),
    CONSTRAINT fk_media_library_user
        FOREIGN KEY (created_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
