-- ---------------------------------------------------------------
-- 029_assignment_optional_exempt — Phase 25 assessment policy inputs
-- ---------------------------------------------------------------
--
-- Adds the remaining inputs required by the Phase 25 assessment policy:
--   * nv_assignments.is_optional: optional assignments never block completion.
--   * nv_assignment_exemptions: per-student exemptions that remove an assignment
--     from completion and average calculations for that student only.
--   * nv_course_assessment_policies.resubmission_scoring: best (default, legacy
--     compatible) or latest graded attempt feeds the assignment average.
-- Additive only with safe defaults; existing assignments/certificates keep
-- their current behaviour. Test DB first; runtime requires separate approval.

ALTER TABLE nv_assignments
    ADD COLUMN is_optional TINYINT(1) NOT NULL DEFAULT 0 AFTER late_policy;

ALTER TABLE nv_course_assessment_policies
    ADD COLUMN resubmission_scoring VARCHAR(20) NOT NULL DEFAULT 'best' AFTER assignment_average_policy;

CREATE TABLE IF NOT EXISTS nv_assignment_exemptions (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    assignment_id BIGINT UNSIGNED NOT NULL,
    user_id       BIGINT UNSIGNED NOT NULL,
    reason        VARCHAR(255) NOT NULL,
    created_by    BIGINT UNSIGNED NULL,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_assignment_exemption (assignment_id, user_id),
    KEY idx_assignment_exemptions_user (user_id),
    CONSTRAINT fk_assignment_exemptions_assignment
        FOREIGN KEY (assignment_id) REFERENCES nv_assignments (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_assignment_exemptions_user
        FOREIGN KEY (user_id) REFERENCES nv_users (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_assignment_exemptions_creator
        FOREIGN KEY (created_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
