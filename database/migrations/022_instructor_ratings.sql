-- ---------------------------------------------------------------
-- 022_instructor_ratings — Phase 21 independent instructor ratings
-- ---------------------------------------------------------------
--
-- TEST DATABASES ONLY during Phase 21. Applying this file to the runtime
-- database needs separate explicit approval.
--
-- Ratings are independent from course reviews: a student rates the instructor
-- once, only after enrolling in one of that instructor's courses. Public
-- display never exposes the reviewer's identity (first name initial only).
-- Hidden rows stay in the table for moderation history; nothing is deleted.

CREATE TABLE IF NOT EXISTS nv_instructor_ratings (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    instructor_id BIGINT UNSIGNED NOT NULL,
    user_id       BIGINT UNSIGNED NOT NULL,
    rating        TINYINT UNSIGNED NOT NULL,
    body          VARCHAR(1000) NOT NULL DEFAULT '',
    status        VARCHAR(20) NOT NULL DEFAULT 'published',
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_instructor_ratings_pair (instructor_id, user_id),
    KEY idx_instructor_ratings_status (instructor_id, status, created_at),
    KEY idx_instructor_ratings_user (user_id),
    CONSTRAINT fk_instructor_ratings_instructor
        FOREIGN KEY (instructor_id) REFERENCES nv_users (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_instructor_ratings_user
        FOREIGN KEY (user_id) REFERENCES nv_users (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
