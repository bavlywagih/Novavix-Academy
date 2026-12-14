-- Novavix Academy — Phase 21 certificate eligibility
--
-- Manual eligibility exceptions are explicit, audited records. They never
-- bypass enrollment or the published-course rule; they only allow an
-- administrator to waive the progress/assignment thresholds with a reason.
-- Applying this migration to a production database requires separate approval.

CREATE TABLE IF NOT EXISTS nv_certificate_exceptions (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id     BIGINT UNSIGNED NOT NULL,
    course_id   INT UNSIGNED NOT NULL,
    granted_by  BIGINT UNSIGNED NULL,
    reason      VARCHAR(500) NOT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_certificate_exception (user_id, course_id),
    KEY idx_certificate_exception_granted_by (granted_by),
    KEY idx_certificate_exception_course (course_id),
    CONSTRAINT fk_certificate_exception_user
        FOREIGN KEY (user_id) REFERENCES nv_users (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_certificate_exception_course
        FOREIGN KEY (course_id) REFERENCES nv_courses (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_certificate_exception_granted_by
        FOREIGN KEY (granted_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
