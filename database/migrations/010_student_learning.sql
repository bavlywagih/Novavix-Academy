-- Novavix Academy — Phase 7 student dashboard, enrollment and progress
--
-- Two tables only:
--   * nv_course_enrollments — one row per student per course. A unique key
--     makes duplicate enrollment impossible. status/completed_at are derived
--     from lesson progress but stored for cheap dashboards.
--   * nv_lesson_progress — one row per student per lesson (unique). The row
--     exists as soon as a position or a completion is recorded, so opening a
--     lesson alone never marks it complete.
--
-- Positions are stored in whole seconds and validated again in the service.
-- Nothing here references production rows or seeds data.

CREATE TABLE IF NOT EXISTS nv_course_enrollments (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id          BIGINT UNSIGNED NOT NULL,
    course_id        INT UNSIGNED NOT NULL,
    status           VARCHAR(20) NOT NULL DEFAULT 'active',
    source           VARCHAR(20) NOT NULL DEFAULT 'self',
    last_lesson_id   INT UNSIGNED NULL,
    last_activity_at DATETIME NULL,
    completed_at     DATETIME NULL,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_enrollments_user_course (user_id, course_id),
    KEY idx_enrollments_user_activity (user_id, last_activity_at),
    KEY idx_enrollments_course (course_id, status),
    CONSTRAINT fk_enrollments_user
        FOREIGN KEY (user_id) REFERENCES nv_users (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_enrollments_course
        FOREIGN KEY (course_id) REFERENCES nv_courses (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_enrollments_last_lesson
        FOREIGN KEY (last_lesson_id) REFERENCES nv_course_lessons (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_lesson_progress (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id          BIGINT UNSIGNED NOT NULL,
    course_id        INT UNSIGNED NOT NULL,
    lesson_id        INT UNSIGNED NOT NULL,
    position_seconds INT UNSIGNED NULL,
    completed_at     DATETIME NULL,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_lesson_progress_user_lesson (user_id, lesson_id),
    KEY idx_lesson_progress_user_course (user_id, course_id, completed_at),
    KEY idx_lesson_progress_user_updated (user_id, updated_at),
    CONSTRAINT fk_lesson_progress_user
        FOREIGN KEY (user_id) REFERENCES nv_users (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_lesson_progress_course
        FOREIGN KEY (course_id) REFERENCES nv_courses (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_lesson_progress_lesson
        FOREIGN KEY (lesson_id) REFERENCES nv_course_lessons (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
