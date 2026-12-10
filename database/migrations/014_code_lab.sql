-- ---------------------------------------------------------------
-- 014_code_lab — Novavix Code Lab projects and virtual files
-- ---------------------------------------------------------------
--
-- Student code is stored as data only. Nothing in this migration creates a
-- public directory, an executable file or a per-student PHP entry point.
--
-- The SQL playground uses a separate training database (db.lab_name), never
-- the academy database. See App\Services\CodeLabSql for the isolation rules.

CREATE TABLE IF NOT EXISTS nv_lab_projects (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id     BIGINT UNSIGNED NOT NULL,
    name        VARCHAR(80) NOT NULL,
    language    VARCHAR(16) NOT NULL DEFAULT 'html',
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_lab_projects_user_name (user_id, name),
    KEY idx_lab_projects_user_updated (user_id, updated_at),
    CONSTRAINT fk_lab_projects_user
        FOREIGN KEY (user_id) REFERENCES nv_users (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_lab_files (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    project_id  INT UNSIGNED NOT NULL,
    path        VARCHAR(191) NOT NULL,
    language    VARCHAR(16) NOT NULL DEFAULT 'html',
    content     MEDIUMTEXT NOT NULL,
    size_bytes  INT UNSIGNED NOT NULL DEFAULT 0,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_lab_files_project_path (project_id, path),
    KEY idx_lab_files_project (project_id, id),
    CONSTRAINT fk_lab_files_project
        FOREIGN KEY (project_id) REFERENCES nv_lab_projects (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
