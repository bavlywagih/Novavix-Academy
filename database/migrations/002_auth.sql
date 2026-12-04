-- ---------------------------------------------------------------
-- 002_auth — accounts, roles, permissions and auth support tables
-- ---------------------------------------------------------------

CREATE TABLE IF NOT EXISTS nv_roles (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name        VARCHAR(50) NOT NULL,
    label_ar    VARCHAR(100) NOT NULL,
    label_en    VARCHAR(100) NOT NULL,
    is_system   TINYINT(1) NOT NULL DEFAULT 1,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_roles_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_permissions (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name        VARCHAR(100) NOT NULL,
    label_ar    VARCHAR(150) NOT NULL,
    label_en    VARCHAR(150) NOT NULL,
    group_name  VARCHAR(50) NOT NULL DEFAULT 'general',
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_permissions_name (name),
    KEY idx_permissions_group (group_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_role_permissions (
    role_id       INT UNSIGNED NOT NULL,
    permission_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (role_id, permission_id),
    KEY idx_role_permissions_permission (permission_id),
    CONSTRAINT fk_role_permissions_role
        FOREIGN KEY (role_id) REFERENCES nv_roles (id) ON DELETE CASCADE,
    CONSTRAINT fk_role_permissions_permission
        FOREIGN KEY (permission_id) REFERENCES nv_permissions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_users (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    role_id         INT UNSIGNED NOT NULL,
    first_name      VARCHAR(60) NOT NULL,
    last_name       VARCHAR(60) NOT NULL,
    email           VARCHAR(191) NOT NULL,
    password_hash   VARCHAR(255) NOT NULL,
    phone           VARCHAR(30) NULL,
    bio             VARCHAR(500) NULL,
    status          VARCHAR(20) NOT NULL DEFAULT 'active',
    session_version INT UNSIGNED NOT NULL DEFAULT 1,
    last_login_at   DATETIME NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_email (email),
    KEY idx_users_role (role_id),
    KEY idx_users_status (status),
    CONSTRAINT fk_users_role
        FOREIGN KEY (role_id) REFERENCES nv_roles (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_login_attempts (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    email        VARCHAR(191) NOT NULL,
    ip           VARCHAR(45) NOT NULL,
    user_agent   VARCHAR(255) NOT NULL DEFAULT '',
    success      TINYINT(1) NOT NULL DEFAULT 0,
    attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_login_attempts_email_time (email, attempted_at),
    KEY idx_login_attempts_ip_time (ip, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_password_resets (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id     BIGINT UNSIGNED NOT NULL,
    token_hash  CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    expires_at  DATETIME NOT NULL,
    used_at     DATETIME NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ip          VARCHAR(45) NOT NULL DEFAULT '',
    PRIMARY KEY (id),
    UNIQUE KEY uq_password_resets_token (token_hash),
    KEY idx_password_resets_user (user_id),
    KEY idx_password_resets_expiry (expires_at),
    CONSTRAINT fk_password_resets_user
        FOREIGN KEY (user_id) REFERENCES nv_users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- System roles (no user accounts are seeded here)
INSERT INTO nv_roles (name, label_ar, label_en, is_system) VALUES
    ('super_admin', 'مدير عام', 'Super Admin', 1),
    ('admin', 'مدير', 'Admin', 1),
    ('instructor', 'مدرّب', 'Instructor', 1),
    ('student', 'طالب', 'Student', 1)
ON DUPLICATE KEY UPDATE label_ar = VALUES(label_ar), label_en = VALUES(label_en);

-- Atomic permissions
INSERT INTO nv_permissions (name, label_ar, label_en, group_name) VALUES
    ('admin.access',    'الوصول إلى بوابة الإدارة', 'Access the admin gate', 'admin'),
    ('users.view',      'عرض المستخدمين', 'View users', 'users'),
    ('users.manage',    'إدارة المستخدمين', 'Manage users', 'users'),
    ('roles.manage',    'إدارة الأدوار والصلاحيات', 'Manage roles and permissions', 'users'),
    ('courses.view',    'عرض الكورسات', 'View courses', 'courses'),
    ('courses.manage',  'إدارة الكورسات', 'Manage courses', 'courses'),
    ('students.manage', 'إدارة الطلاب', 'Manage students', 'courses'),
    ('orders.review',   'مراجعة المدفوعات', 'Review payments', 'payments'),
    ('settings.manage', 'إدارة الإعدادات', 'Manage settings', 'settings'),
    ('reports.view',    'عرض التقارير', 'View reports', 'reports'),
    ('content.manage',  'إدارة المحتوى', 'Manage content', 'content')
ON DUPLICATE KEY UPDATE label_ar = VALUES(label_ar), label_en = VALUES(label_en), group_name = VALUES(group_name);

-- super_admin: every permission
INSERT IGNORE INTO nv_role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM nv_roles r
JOIN nv_permissions p
WHERE r.name = 'super_admin';

-- admin: everything except role management
INSERT IGNORE INTO nv_role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM nv_roles r
JOIN nv_permissions p
WHERE r.name = 'admin'
  AND p.name IN (
      'admin.access', 'users.view', 'users.manage',
      'courses.view', 'courses.manage', 'students.manage',
      'orders.review', 'settings.manage', 'reports.view', 'content.manage'
  );

-- instructor: course delivery
INSERT IGNORE INTO nv_role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM nv_roles r
JOIN nv_permissions p
WHERE r.name = 'instructor'
  AND p.name IN ('courses.view', 'courses.manage', 'students.manage', 'reports.view');

-- student: read-only course access
INSERT IGNORE INTO nv_role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM nv_roles r
JOIN nv_permissions p
WHERE r.name = 'student'
  AND p.name IN ('courses.view');
