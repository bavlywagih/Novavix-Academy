-- ---------------------------------------------------------------
-- 028_assessment_policy — Phase 25 weighted grading & certificate rules
-- ---------------------------------------------------------------
--
-- Per-course assessment weights (lessons/assignments/quizzes, sum 100),
-- assignment average policy, and certificate eligibility conditions. When a
-- course has no row, the legacy rules (article 60% progress + every published
-- assignment >= 60%) stay in charge through CertificateService defaults.
-- Existing certificates are untouched; new certificates store an auditable
-- eligibility snapshot. Additive only; test DB first.

CREATE TABLE IF NOT EXISTS nv_course_assessment_policies (
    id                        INT UNSIGNED NOT NULL AUTO_INCREMENT,
    course_id                 INT UNSIGNED NOT NULL,
    lessons_weight            TINYINT UNSIGNED NOT NULL DEFAULT 40,
    assignments_weight        TINYINT UNSIGNED NOT NULL DEFAULT 30,
    quizzes_weight            TINYINT UNSIGNED NOT NULL DEFAULT 30,
    assignment_average_policy VARCHAR(30) NOT NULL DEFAULT 'graded_only',
    min_progress              TINYINT UNSIGNED NOT NULL DEFAULT 60,
    require_assignments       TINYINT(1) NOT NULL DEFAULT 1,
    min_assignment_avg        TINYINT UNSIGNED NOT NULL DEFAULT 60,
    require_quizzes           TINYINT(1) NOT NULL DEFAULT 0,
    min_quiz_avg              TINYINT UNSIGNED NOT NULL DEFAULT 60,
    min_final_grade           TINYINT UNSIGNED NOT NULL DEFAULT 0,
    updated_by                BIGINT UNSIGNED NULL,
    created_at                DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at                DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_assessment_policy_course (course_id),
    KEY idx_assessment_policy_updated_by (updated_by),
    CONSTRAINT fk_assessment_policy_course
        FOREIGN KEY (course_id) REFERENCES nv_courses (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_assessment_policy_user
        FOREIGN KEY (updated_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE nv_certificates
    ADD COLUMN eligibility_snapshot MEDIUMTEXT NULL AFTER issued_at;
