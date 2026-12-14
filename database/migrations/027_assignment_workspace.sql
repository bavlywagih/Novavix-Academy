-- ---------------------------------------------------------------
-- 027_assignment_workspace — Phase 25 assignment upgrade
-- ---------------------------------------------------------------
--
-- Extends assignments with: optional linked lesson, long description,
-- attempts limit, late policy, submission content flags (text/files/links),
-- submission text/link/late columns and instructor resource attachments.
-- Purely additive with safe defaults so existing assignments/submissions keep
-- their current behaviour. Test DB first; runtime separately approved.
-- Safe on MariaDB 10.x and MySQL 8.x (InnoDB, utf8mb4).

ALTER TABLE nv_assignments
    ADD COLUMN lesson_id INT UNSIGNED NULL AFTER course_id,
    ADD COLUMN description_ar TEXT NULL AFTER instructions_ar,
    ADD COLUMN max_attempts TINYINT UNSIGNED NOT NULL DEFAULT 10 AFTER max_file_mb,
    ADD COLUMN late_policy VARCHAR(20) NOT NULL DEFAULT 'block' AFTER allow_resubmission,
    ADD COLUMN allow_text TINYINT(1) NOT NULL DEFAULT 1 AFTER late_policy,
    ADD COLUMN allow_files TINYINT(1) NOT NULL DEFAULT 1 AFTER allow_text,
    ADD COLUMN allow_links TINYINT(1) NOT NULL DEFAULT 0 AFTER allow_files,
    ADD KEY idx_assignments_lesson (lesson_id),
    ADD KEY idx_assignments_course_due (course_id, is_published, due_at);

ALTER TABLE nv_assignment_submissions
    MODIFY COLUMN status VARCHAR(30) NOT NULL DEFAULT 'submitted',
    ADD COLUMN text_answer MEDIUMTEXT NULL AFTER attempt_no,
    ADD COLUMN link_url VARCHAR(500) NULL AFTER text_answer,
    ADD COLUMN is_late TINYINT(1) NOT NULL DEFAULT 0 AFTER status,
    ADD KEY idx_submissions_status (assignment_id, status);

CREATE TABLE IF NOT EXISTS nv_assignment_resources (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    assignment_id BIGINT UNSIGNED NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    path          VARCHAR(255) NOT NULL,
    mime          VARCHAR(100) NOT NULL,
    size_bytes    BIGINT UNSIGNED NOT NULL DEFAULT 0,
    created_by    BIGINT UNSIGNED NULL,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_assignment_resources_path (path),
    KEY idx_assignment_resources_assignment (assignment_id),
    CONSTRAINT fk_assignment_resources_assignment
        FOREIGN KEY (assignment_id) REFERENCES nv_assignments (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_assignment_resources_user
        FOREIGN KEY (created_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
