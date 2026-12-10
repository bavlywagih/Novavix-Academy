-- ---------------------------------------------------------------
-- 017_assignments — Phase 16C student submissions
-- ---------------------------------------------------------------
--
-- Multiple attempts per student; the best grade is derived with MAX(score),
-- never overwritten. Submission files remain original documents in private
-- storage. Test database first; production needs separate explicit approval.

CREATE TABLE IF NOT EXISTS nv_assignments (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    course_id       INT UNSIGNED NOT NULL,
    title_ar        VARCHAR(160) NOT NULL,
    title_en        VARCHAR(160) NOT NULL DEFAULT '',
    instructions_ar TEXT NULL,
    instructions_en TEXT NULL,
    max_score       DECIMAL(6,2) NOT NULL DEFAULT 100.00,
    due_at          DATETIME NULL,
    is_published    TINYINT(1) NOT NULL DEFAULT 1,
    created_by      BIGINT UNSIGNED NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_assignments_course_published (course_id, is_published, id),
    KEY idx_assignments_due (due_at),
    CONSTRAINT fk_assignments_course
        FOREIGN KEY (course_id) REFERENCES nv_courses (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_assignments_user
        FOREIGN KEY (created_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_assignment_submissions (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    assignment_id BIGINT UNSIGNED NOT NULL,
    user_id       BIGINT UNSIGNED NOT NULL,
    attempt_no    INT UNSIGNED NOT NULL,
    status        VARCHAR(20) NOT NULL DEFAULT 'submitted',
    score         DECIMAL(6,2) NULL,
    feedback      TEXT NULL,
    submitted_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    graded_by     BIGINT UNSIGNED NULL,
    graded_at     DATETIME NULL,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_submissions_attempt (assignment_id, user_id, attempt_no),
    KEY idx_submissions_assignment_user (assignment_id, user_id, score),
    KEY idx_submissions_user (user_id, submitted_at),
    CONSTRAINT fk_submissions_assignment
        FOREIGN KEY (assignment_id) REFERENCES nv_assignments (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_submissions_user
        FOREIGN KEY (user_id) REFERENCES nv_users (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_submissions_grader
        FOREIGN KEY (graded_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_assignment_files (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    submission_id BIGINT UNSIGNED NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    path          VARCHAR(255) NOT NULL,
    mime          VARCHAR(100) NOT NULL,
    size_bytes    BIGINT UNSIGNED NOT NULL DEFAULT 0,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_assignment_files_path (path),
    KEY idx_assignment_files_submission (submission_id),
    CONSTRAINT fk_assignment_files_submission
        FOREIGN KEY (submission_id) REFERENCES nv_assignment_submissions (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
