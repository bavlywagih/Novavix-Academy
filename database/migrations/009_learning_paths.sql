-- Novavix Academy — Phase 6 learning paths
--
-- A learning path is an ordered journey through existing courses. Paths are
-- editorial records; the visible course count and total duration are always
-- derived from published courses and their visible lessons, never stored.
-- The pivot table enforces one row per (path, course), so the same course can
-- never appear twice in one path. Deleting a path or a course cascades only
-- the link, never the other side of the relation.

CREATE TABLE IF NOT EXISTS nv_learning_paths (
    id                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
    title_ar           VARCHAR(160) NOT NULL,
    title_en           VARCHAR(160) NOT NULL DEFAULT '',
    slug               VARCHAR(120) NOT NULL,
    summary_ar         VARCHAR(300) NOT NULL DEFAULT '',
    summary_en         VARCHAR(300) NOT NULL DEFAULT '',
    description_ar     TEXT NULL,
    description_en     TEXT NULL,
    image_path         VARCHAR(255) NULL,
    level              VARCHAR(20) NOT NULL DEFAULT 'beginner',
    estimated_duration VARCHAR(60) NOT NULL DEFAULT '',
    category_id        INT UNSIGNED NULL,
    status             VARCHAR(20) NOT NULL DEFAULT 'draft',
    sort_order         INT UNSIGNED NOT NULL DEFAULT 0,
    created_by         BIGINT UNSIGNED NULL,
    updated_by         BIGINT UNSIGNED NULL,
    created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_learning_paths_slug (slug),
    KEY idx_learning_paths_order (status, sort_order, id),
    KEY idx_learning_paths_category (category_id, status, sort_order),
    CONSTRAINT fk_learning_paths_category
        FOREIGN KEY (category_id) REFERENCES nv_course_categories (id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_learning_paths_created_by
        FOREIGN KEY (created_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_learning_paths_updated_by
        FOREIGN KEY (updated_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_learning_path_courses (
    path_id    INT UNSIGNED NOT NULL,
    course_id  INT UNSIGNED NOT NULL,
    sort_order INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (path_id, course_id),
    KEY idx_learning_path_courses_order (path_id, sort_order, course_id),
    KEY idx_learning_path_courses_course (course_id, path_id),
    CONSTRAINT fk_learning_path_courses_path
        FOREIGN KEY (path_id) REFERENCES nv_learning_paths (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_learning_path_courses_course
        FOREIGN KEY (course_id) REFERENCES nv_courses (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
