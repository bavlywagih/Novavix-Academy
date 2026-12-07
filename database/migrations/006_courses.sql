-- Novavix Academy — Phase 4 course catalogue
--
-- The platform had no courses table before this migration. Course records are
-- managed exclusively through the administrative service (AdminCourses), which
-- performs validation, authorization and auditing inside one transaction.
-- Images are stored as WebP files under uploads/images/courses and referenced
-- here by relative path only.

CREATE TABLE IF NOT EXISTS nv_courses (
    id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    title_ar       VARCHAR(160) NOT NULL,
    title_en       VARCHAR(160) NOT NULL DEFAULT '',
    slug           VARCHAR(120) NOT NULL,
    summary_ar     VARCHAR(300) NOT NULL DEFAULT '',
    summary_en     VARCHAR(300) NOT NULL DEFAULT '',
    description_ar TEXT NULL,
    description_en TEXT NULL,
    level          VARCHAR(20) NOT NULL DEFAULT 'beginner',
    duration       VARCHAR(60) NOT NULL DEFAULT '',
    price          DECIMAL(10,2) NULL,
    discount_price DECIMAL(10,2) NULL,
    image_path     VARCHAR(255) NULL,
    status         VARCHAR(20) NOT NULL DEFAULT 'draft',
    created_by     BIGINT UNSIGNED NULL,
    updated_by     BIGINT UNSIGNED NULL,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_courses_slug (slug),
    KEY idx_courses_status (status, id),
    KEY idx_courses_level (level),
    CONSTRAINT fk_courses_created_by
        FOREIGN KEY (created_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_courses_updated_by
        FOREIGN KEY (updated_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
