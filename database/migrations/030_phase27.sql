-- ---------------------------------------------------------------
-- 030_phase27 — Phase 27 advanced learning features
-- ---------------------------------------------------------------
-- Additive only. No existing rows are modified or deleted.
-- Covers: assignment tasks, Code Lab assignment projects, immutable
-- submission snapshots, per-task review, correction feedback + history,
-- manual lesson attendance, learning path stages, theme manager.
-- Test DB only until separate production approval.

-- Assignments: publish scheduling, ZIP method, Code Lab method.
ALTER TABLE nv_assignments
    ADD COLUMN publish_at DATETIME NULL AFTER is_published,
    ADD COLUMN allow_zip TINYINT(1) NOT NULL DEFAULT 1 AFTER is_optional,
    ADD COLUMN allow_code_lab TINYINT(1) NOT NULL DEFAULT 1 AFTER allow_zip,
    ADD KEY idx_assignments_publish (is_published, publish_at);

CREATE TABLE IF NOT EXISTS nv_assignment_tasks (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    assignment_id  BIGINT UNSIGNED NOT NULL,
    title_ar       VARCHAR(160) NOT NULL,
    description_ar MEDIUMTEXT NULL,
    required_files VARCHAR(500) NOT NULL DEFAULT '',
    notes_ar       TEXT NULL,
    max_score      DECIMAL(6,2) NULL,
    sort_order     INT UNSIGNED NOT NULL DEFAULT 0,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_assignment_tasks_assignment (assignment_id, sort_order, id),
    CONSTRAINT fk_assignment_tasks_assignment
        FOREIGN KEY (assignment_id) REFERENCES nv_assignments (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_assignment_snapshots (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    assignment_id BIGINT UNSIGNED NOT NULL,
    user_id       BIGINT UNSIGNED NOT NULL,
    project_id    INT UNSIGNED NULL,
    files_json    LONGTEXT NOT NULL,
    files_count   INT UNSIGNED NOT NULL DEFAULT 0,
    total_bytes   INT UNSIGNED NOT NULL DEFAULT 0,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_assignment_snapshots_owner (assignment_id, user_id, created_at),
    KEY idx_assignment_snapshots_project (project_id),
    CONSTRAINT fk_assignment_snapshots_assignment
        FOREIGN KEY (assignment_id) REFERENCES nv_assignments (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_assignment_snapshots_user
        FOREIGN KEY (user_id) REFERENCES nv_users (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_assignment_snapshots_project
        FOREIGN KEY (project_id) REFERENCES nv_lab_projects (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE nv_assignment_submissions
    ADD COLUMN snapshot_id BIGINT UNSIGNED NULL AFTER link_url,
    ADD COLUMN source VARCHAR(16) NOT NULL DEFAULT 'upload' AFTER snapshot_id,
    ADD COLUMN zip_entries_json MEDIUMTEXT NULL AFTER source,
    ADD KEY idx_submissions_snapshot (snapshot_id);

CREATE TABLE IF NOT EXISTS nv_assignment_submission_tasks (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    submission_id  BIGINT UNSIGNED NOT NULL,
    task_id        BIGINT UNSIGNED NULL,
    task_title     VARCHAR(160) NOT NULL,
    max_score      DECIMAL(6,2) NULL,
    score          DECIMAL(6,2) NULL,
    feedback       TEXT NULL,
    files_json     LONGTEXT NULL,
    status         VARCHAR(20) NOT NULL DEFAULT 'pending',
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_submission_tasks_submission (submission_id),
    KEY idx_submission_tasks_task (task_id),
    CONSTRAINT fk_submission_tasks_submission
        FOREIGN KEY (submission_id) REFERENCES nv_assignment_submissions (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_submission_tasks_task
        FOREIGN KEY (task_id) REFERENCES nv_assignment_tasks (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_assignment_feedback (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    submission_id BIGINT UNSIGNED NOT NULL,
    assignment_id BIGINT UNSIGNED NOT NULL,
    user_id       BIGINT UNSIGNED NOT NULL,
    author_id     BIGINT UNSIGNED NULL,
    kind          VARCHAR(20) NOT NULL DEFAULT 'note',
    task_id       BIGINT UNSIGNED NULL,
    body          TEXT NOT NULL,
    is_visible    TINYINT(1) NOT NULL DEFAULT 0,
    sent_at       DATETIME NULL,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_assignment_feedback_submission (submission_id, is_visible),
    KEY idx_assignment_feedback_assignment_user (assignment_id, user_id),
    KEY idx_assignment_feedback_author (author_id),
    KEY idx_assignment_feedback_task (task_id),
    CONSTRAINT fk_assignment_feedback_submission
        FOREIGN KEY (submission_id) REFERENCES nv_assignment_submissions (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_assignment_feedback_assignment
        FOREIGN KEY (assignment_id) REFERENCES nv_assignments (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_assignment_feedback_user
        FOREIGN KEY (user_id) REFERENCES nv_users (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_assignment_feedback_author
        FOREIGN KEY (author_id) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_assignment_feedback_task
        FOREIGN KEY (task_id) REFERENCES nv_assignment_tasks (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_assignment_grade_history (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    submission_id    BIGINT UNSIGNED NOT NULL,
    actor_id         BIGINT UNSIGNED NULL,
    action           VARCHAR(24) NOT NULL DEFAULT 'grade',
    score            DECIMAL(6,2) NULL,
    task_scores_json LONGTEXT NULL,
    feedback         MEDIUMTEXT NULL,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_grade_history_submission (submission_id, created_at),
    CONSTRAINT fk_grade_history_submission
        FOREIGN KEY (submission_id) REFERENCES nv_assignment_submissions (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_grade_history_actor
        FOREIGN KEY (actor_id) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Code Lab: link a project to an assignment (NULL = free project).
ALTER TABLE nv_lab_projects
    ADD COLUMN assignment_id BIGINT UNSIGNED NULL AFTER user_id,
    ADD UNIQUE KEY uq_lab_projects_assignment (user_id, assignment_id),
    ADD CONSTRAINT fk_lab_projects_assignment
        FOREIGN KEY (assignment_id) REFERENCES nv_assignments (id)
        ON DELETE SET NULL ON UPDATE CASCADE;

-- Manual lesson attendance.
ALTER TABLE nv_course_lessons
    ADD COLUMN attendance_mode VARCHAR(16) NOT NULL DEFAULT 'none' AFTER is_visible;

CREATE TABLE IF NOT EXISTS nv_attendance_records (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    student_id      BIGINT UNSIGNED NOT NULL,
    course_id       INT UNSIGNED NOT NULL,
    lesson_id       INT UNSIGNED NOT NULL,
    instructor_id   BIGINT UNSIGNED NULL,
    attendance_date DATE NOT NULL,
    status          VARCHAR(16) NOT NULL DEFAULT 'present',
    notes           VARCHAR(255) NOT NULL DEFAULT '',
    recorded_by     BIGINT UNSIGNED NULL,
    recorded_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_by      BIGINT UNSIGNED NULL,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_attendance_student_lesson_date (student_id, lesson_id, attendance_date),
    KEY idx_attendance_lesson_date (lesson_id, attendance_date, status),
    KEY idx_attendance_course_student (course_id, student_id),
    KEY idx_attendance_student_date (student_id, attendance_date),
    CONSTRAINT fk_attendance_student
        FOREIGN KEY (student_id) REFERENCES nv_users (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_attendance_course
        FOREIGN KEY (course_id) REFERENCES nv_courses (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_attendance_lesson
        FOREIGN KEY (lesson_id) REFERENCES nv_course_lessons (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_attendance_instructor
        FOREIGN KEY (instructor_id) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_attendance_recorder
        FOREIGN KEY (recorded_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_attendance_editor
        FOREIGN KEY (updated_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Learning path stages (stations inside a path).
CREATE TABLE IF NOT EXISTS nv_learning_path_stages (
    id                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
    path_id             INT UNSIGNED NOT NULL,
    title_ar            VARCHAR(160) NOT NULL,
    description_ar      TEXT NULL,
    target_skills       TEXT NULL,
    prerequisites_ar    TEXT NULL,
    sort_order          INT UNSIGNED NOT NULL DEFAULT 0,
    is_published        TINYINT(1) NOT NULL DEFAULT 1,
    created_by          BIGINT UNSIGNED NULL,
    updated_by          BIGINT UNSIGNED NULL,
    created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_path_stages_path (path_id, sort_order, id),
    CONSTRAINT fk_path_stages_path
        FOREIGN KEY (path_id) REFERENCES nv_learning_paths (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_path_stages_created_by
        FOREIGN KEY (created_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_path_stages_updated_by
        FOREIGN KEY (updated_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_learning_path_stage_courses (
    stage_id   INT UNSIGNED NOT NULL,
    course_id  INT UNSIGNED NOT NULL,
    sort_order INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (stage_id, course_id),
    KEY idx_path_stage_courses_order (stage_id, sort_order, course_id),
    KEY idx_path_stage_courses_course (course_id, stage_id),
    CONSTRAINT fk_path_stage_courses_stage
        FOREIGN KEY (stage_id) REFERENCES nv_learning_path_stages (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_path_stage_courses_course
        FOREIGN KEY (course_id) REFERENCES nv_courses (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Admin theme manager + schedule (Africa/Cairo server-side evaluation).
CREATE TABLE IF NOT EXISTS nv_themes (
    id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    theme_key      VARCHAR(50) NOT NULL,
    title_ar       VARCHAR(120) NOT NULL,
    description_ar VARCHAR(300) NOT NULL DEFAULT '',
    is_base        TINYINT(1) NOT NULL DEFAULT 0,
    is_enabled     TINYINT(1) NOT NULL DEFAULT 1,
    starts_at      DATETIME NULL,
    ends_at        DATETIME NULL,
    sort_order     INT UNSIGNED NOT NULL DEFAULT 0,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_themes_key (theme_key),
    KEY idx_themes_schedule (is_enabled, starts_at, ends_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO nv_themes
    (theme_key, title_ar, description_ar, is_base, is_enabled, starts_at, ends_at, sort_order)
VALUES
    ('base', 'المظهر الأساسي', 'مظهر نوفافيكس الحالي (الوضع الليلي والنهاري).', 1, 1, NULL, NULL, 0),
    ('newyear2027', 'انطلاقة 2027', 'مظهر احتفالي خفيف بمناسبة بداية عام 2027.', 0, 1, '2026-12-20 00:00:00', '2027-01-07 23:59:59', 10);

-- Default settings rows (no secrets; the runner token stays only in config.local.php).
INSERT IGNORE INTO nv_settings (setting_key, setting_value, setting_type, setting_group, label) VALUES
    ('php_runner.enabled', '0', 'bool', 'code_lab', 'تفعيل مشغّل PHP الخارجي'),
    ('php_runner.endpoint', '', 'string', 'code_lab', 'عنوان مشغّل PHP الخارجي'),
    ('php_runner.timeout_seconds', '8', 'int', 'code_lab', 'مهلة تشغيل PHP بالثواني'),
    ('php_runner.memory_mb', '64', 'int', 'code_lab', 'حد ذاكرة PHP بالميجابايت'),
    ('php_runner.output_bytes', '20000', 'int', 'code_lab', 'حد مخرجات PHP بالبايت'),
    ('php_runner.php_version', '8.0', 'string', 'code_lab', 'إصدار PHP المسموح'),
    ('theme.active_key', '', 'string', 'theme', 'المظهر المفعّل'),
    ('theme.default_key', 'base', 'string', 'theme', 'المظهر الافتراضي');
