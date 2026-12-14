-- Novavix Academy — Phase 21 real watch progress
--
-- Stores server-side watch evidence per student/lesson. The client reports the
-- seconds it actually played since the previous heartbeat; the server clamps
-- each step against the real elapsed wall-clock time so a seek or a tampered
-- request cannot credit a whole video instantly.
--
-- Applying this migration to a production database requires separate approval.

CREATE TABLE IF NOT EXISTS nv_lesson_watch (
    user_id             BIGINT UNSIGNED NOT NULL,
    course_id           INT UNSIGNED NOT NULL,
    lesson_id           INT UNSIGNED NOT NULL,
    watched_seconds     INT UNSIGNED NOT NULL DEFAULT 0,
    duration_seconds    INT UNSIGNED NULL,
    last_position       INT UNSIGNED NOT NULL DEFAULT 0,
    last_heartbeat_at   DATETIME NULL,
    updated_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, lesson_id),
    KEY idx_lesson_watch_course (course_id),
    KEY idx_lesson_watch_lesson (lesson_id),
    CONSTRAINT fk_lesson_watch_user
        FOREIGN KEY (user_id) REFERENCES nv_users (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_lesson_watch_course
        FOREIGN KEY (course_id) REFERENCES nv_courses (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_lesson_watch_lesson
        FOREIGN KEY (lesson_id) REFERENCES nv_course_lessons (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
