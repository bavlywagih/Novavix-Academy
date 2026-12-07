-- Novavix Academy — Phase 4 course content builder
--
-- Adds the remaining catalogue fields and the private content structure:
-- course sections, sections' lessons and the media attached to a lesson.
-- Media paths are relative to storage/private/uploads; nothing in this
-- migration makes lesson content reachable through the public web root.

ALTER TABLE nv_courses
    ADD COLUMN instructor_id BIGINT UNSIGNED NULL AFTER description_en,
    ADD COLUMN is_free TINYINT(1) NOT NULL DEFAULT 0 AFTER discount_price,
    ADD COLUMN sort_order INT UNSIGNED NOT NULL DEFAULT 0 AFTER status,
    ADD KEY idx_courses_sort (sort_order, id),
    ADD KEY idx_courses_instructor (instructor_id),
    ADD CONSTRAINT fk_courses_instructor
        FOREIGN KEY (instructor_id) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE;

CREATE TABLE IF NOT EXISTS nv_course_sections (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    course_id   INT UNSIGNED NOT NULL,
    title_ar    VARCHAR(160) NOT NULL,
    title_en    VARCHAR(160) NOT NULL DEFAULT '',
    summary_ar  VARCHAR(300) NOT NULL DEFAULT '',
    summary_en  VARCHAR(300) NOT NULL DEFAULT '',
    sort_order  INT UNSIGNED NOT NULL DEFAULT 0,
    created_by  BIGINT UNSIGNED NULL,
    updated_by  BIGINT UNSIGNED NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_course_sections_course (course_id, sort_order, id),
    CONSTRAINT fk_course_sections_course
        FOREIGN KEY (course_id) REFERENCES nv_courses (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_course_sections_created_by
        FOREIGN KEY (created_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_course_sections_updated_by
        FOREIGN KEY (updated_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_course_lessons (
    id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
    course_id         INT UNSIGNED NOT NULL,
    section_id        INT UNSIGNED NOT NULL,
    title_ar          VARCHAR(160) NOT NULL,
    title_en          VARCHAR(160) NOT NULL DEFAULT '',
    description_ar    VARCHAR(1000) NOT NULL DEFAULT '',
    description_en    VARCHAR(1000) NOT NULL DEFAULT '',
    content           MEDIUMTEXT NULL,
    content_type      VARCHAR(20) NOT NULL DEFAULT 'text',
    duration_seconds  INT UNSIGNED NULL,
    sort_order        INT UNSIGNED NOT NULL DEFAULT 0,
    is_free           TINYINT(1) NOT NULL DEFAULT 0,
    is_visible        TINYINT(1) NOT NULL DEFAULT 1,
    created_by        BIGINT UNSIGNED NULL,
    updated_by        BIGINT UNSIGNED NULL,
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_course_lessons_section (section_id, sort_order, id),
    KEY idx_course_lessons_course (course_id, is_visible, id),
    CONSTRAINT fk_course_lessons_course
        FOREIGN KEY (course_id) REFERENCES nv_courses (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_course_lessons_section
        FOREIGN KEY (section_id) REFERENCES nv_course_sections (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_course_lessons_created_by
        FOREIGN KEY (created_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_course_lessons_updated_by
        FOREIGN KEY (updated_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_course_lesson_files (
    id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
    course_id        INT UNSIGNED NOT NULL,
    lesson_id        INT UNSIGNED NOT NULL,
    kind             VARCHAR(10) NOT NULL,
    original_name    VARCHAR(255) NOT NULL,
    path             VARCHAR(255) NOT NULL,
    thumb_path       VARCHAR(255) NULL,
    mime             VARCHAR(100) NOT NULL,
    size_bytes       BIGINT UNSIGNED NOT NULL DEFAULT 0,
    width            INT UNSIGNED NULL,
    height           INT UNSIGNED NULL,
    duration_seconds INT UNSIGNED NULL,
    state            VARCHAR(20) NOT NULL DEFAULT 'ready',
    error_message    VARCHAR(255) NULL,
    sort_order       INT UNSIGNED NOT NULL DEFAULT 0,
    created_by       BIGINT UNSIGNED NULL,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_course_files_lesson (lesson_id, sort_order, id),
    KEY idx_course_files_course (course_id, id),
    CONSTRAINT fk_course_files_course
        FOREIGN KEY (course_id) REFERENCES nv_courses (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_course_files_lesson
        FOREIGN KEY (lesson_id) REFERENCES nv_course_lessons (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_course_files_created_by
        FOREIGN KEY (created_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
