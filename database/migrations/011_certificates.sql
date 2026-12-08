-- Novavix Academy — Phase 8 course completion certificates
--
-- One certificate per student per course (unique key). The public
-- verification link is keyed by a random code, never by the sequential id.
-- Revocation keeps the row and records who revoked it and why; issued
-- certificates are never deleted automatically when a course curriculum
-- changes.
--
-- No rows are seeded here and nothing references production data.

CREATE TABLE IF NOT EXISTS nv_certificates (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id            BIGINT UNSIGNED NOT NULL,
    course_id          INT UNSIGNED NOT NULL,
    certificate_number VARCHAR(32) NOT NULL,
    verification_code  CHAR(48) NOT NULL,
    status             VARCHAR(20) NOT NULL DEFAULT 'valid',
    issued_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    revoked_at         DATETIME NULL,
    revoked_by         BIGINT UNSIGNED NULL,
    revocation_reason  VARCHAR(500) NULL,
    created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_certificates_user_course (user_id, course_id),
    UNIQUE KEY uq_certificates_number (certificate_number),
    UNIQUE KEY uq_certificates_code (verification_code),
    KEY idx_certificates_status_issued (status, issued_at),
    KEY idx_certificates_course (course_id, status),
    KEY idx_certificates_revoked_by (revoked_by),
    CONSTRAINT fk_certificates_user
        FOREIGN KEY (user_id) REFERENCES nv_users (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_certificates_course
        FOREIGN KEY (course_id) REFERENCES nv_courses (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_certificates_revoked_by
        FOREIGN KEY (revoked_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
