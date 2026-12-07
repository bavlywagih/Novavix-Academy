-- Novavix Academy — Phase 5 public homepage, categories and popularity
--
-- Adds the editorial fields the homepage needs (featured flag and a view
-- counter) plus a manageable category vocabulary shared by every course.
-- Categories are many-to-many: a course can sit in more than one category.
-- The six starter categories are configuration data, editable from the admin
-- panel afterwards; nothing here references course rows.

ALTER TABLE nv_courses
    ADD COLUMN views_count INT UNSIGNED NOT NULL DEFAULT 0 AFTER sort_order,
    ADD COLUMN is_featured TINYINT(1) NOT NULL DEFAULT 0 AFTER views_count,
    ADD KEY idx_courses_views (status, views_count, id),
    ADD KEY idx_courses_featured (status, is_featured, sort_order, id);

CREATE TABLE IF NOT EXISTS nv_course_categories (
    id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    slug           VARCHAR(120) NOT NULL,
    title_ar       VARCHAR(160) NOT NULL,
    title_en       VARCHAR(160) NOT NULL DEFAULT '',
    description_ar VARCHAR(300) NOT NULL DEFAULT '',
    description_en VARCHAR(300) NOT NULL DEFAULT '',
    icon           VARCHAR(40) NOT NULL DEFAULT 'spark',
    sort_order     INT UNSIGNED NOT NULL DEFAULT 0,
    is_active      TINYINT(1) NOT NULL DEFAULT 1,
    created_by     BIGINT UNSIGNED NULL,
    updated_by     BIGINT UNSIGNED NULL,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_course_categories_slug (slug),
    KEY idx_course_categories_order (is_active, sort_order, id),
    CONSTRAINT fk_course_categories_created_by
        FOREIGN KEY (created_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_course_categories_updated_by
        FOREIGN KEY (updated_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_course_category (
    course_id   INT UNSIGNED NOT NULL,
    category_id INT UNSIGNED NOT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (course_id, category_id),
    KEY idx_course_category_category (category_id, course_id),
    CONSTRAINT fk_course_category_course
        FOREIGN KEY (course_id) REFERENCES nv_courses (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_course_category_category
        FOREIGN KEY (category_id) REFERENCES nv_course_categories (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO nv_course_categories
    (slug, title_ar, title_en, description_ar, description_en, icon, sort_order, is_active)
VALUES
    ('programming', 'البرمجة وتطوير الويب', 'Programming & Web Development',
     'HTML وCSS وJavaScript وPHP وقواعد البيانات وبناء المشاريع.',
     'HTML, CSS, JavaScript, PHP, databases and real projects.', 'code', 10, 1),
    ('design', 'التصميم والجرافيك', 'Design & Graphics',
     'تصميم واجهات المستخدم والهوية البصرية وصناعة المحتوى المرئي.',
     'User interfaces, visual identity and visual content creation.', 'pen', 20, 1),
    ('marketing', 'التسويق الإلكتروني', 'Digital Marketing',
     'إعلانات السوشيال ميديا والمحتوى وتحسين محركات البحث.',
     'Social ads, content planning and search engine optimization.', 'chart', 30, 1),
    ('ai', 'الذكاء الاصطناعي', 'Artificial Intelligence',
     'أساسيات الذكاء الاصطناعي وأدواته وتطبيقاته العملية.',
     'Artificial intelligence fundamentals, tools and practical use.', 'bot', 40, 1),
    ('business', 'الأعمال والإدارة', 'Business & Management',
     'إدارة المشروعات وريادة الأعمال والمهارات المكتبية.',
     'Project management, entrepreneurship and office skills.', 'briefcase', 50, 1),
    ('soft-skills', 'المهارات الشخصية', 'Soft Skills',
     'التواصل والعمل الجماعي وإدارة الوقت والمهارات المهنية.',
     'Communication, teamwork, time management and professional skills.', 'target', 60, 1);
