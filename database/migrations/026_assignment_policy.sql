-- ---------------------------------------------------------------
-- 026_assignment_policy — Phase 24 per-assignment submission policy
-- ---------------------------------------------------------------
--
-- Instructors can restrict the file types and per-file size for an
-- assignment and choose whether students may resubmit after the first
-- attempt. Empty allowed_types means every supported type; NULL max_file_mb
-- falls back to the global uploads.max_submission_mb setting.
-- Additive only with defaults, so existing assignments keep their behaviour.
-- Safe on MariaDB 10.x and MySQL 8.x (InnoDB, utf8mb4).

ALTER TABLE nv_assignments
    ADD COLUMN allowed_types VARCHAR(255) NOT NULL DEFAULT '' AFTER instructions_ar,
    ADD COLUMN max_file_mb SMALLINT UNSIGNED NULL AFTER allowed_types,
    ADD COLUMN allow_resubmission TINYINT(1) NOT NULL DEFAULT 1 AFTER max_file_mb;
