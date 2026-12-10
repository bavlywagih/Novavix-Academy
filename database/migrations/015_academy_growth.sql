-- ---------------------------------------------------------------
-- 015_academy_growth — Phase 14 learning, feedback and engagement
-- ---------------------------------------------------------------
--
-- Independent from 014_code_lab. Apply only after a verified backup.
-- Rollback: see database/rollback/015_academy_growth.sql (test only until a
-- reviewed production procedure exists).

CREATE TABLE IF NOT EXISTS nv_course_reviews (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    course_id   INT UNSIGNED NOT NULL,
    user_id     BIGINT UNSIGNED NOT NULL,
    rating      TINYINT UNSIGNED NOT NULL,
    body        VARCHAR(2000) NOT NULL DEFAULT '',
    status      VARCHAR(20) NOT NULL DEFAULT 'published',
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_reviews_course_user (course_id, user_id),
    KEY idx_reviews_course_status (course_id, status, created_at),
    KEY idx_reviews_user (user_id),
    CONSTRAINT fk_reviews_course
        FOREIGN KEY (course_id) REFERENCES nv_courses (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_reviews_user
        FOREIGN KEY (user_id) REFERENCES nv_users (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_review_reports (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    review_id  BIGINT UNSIGNED NOT NULL,
    user_id    BIGINT UNSIGNED NOT NULL,
    reason     VARCHAR(300) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_review_reports_review_user (review_id, user_id),
    KEY idx_review_reports_review (review_id),
    CONSTRAINT fk_review_reports_review
        FOREIGN KEY (review_id) REFERENCES nv_course_reviews (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_review_reports_user
        FOREIGN KEY (user_id) REFERENCES nv_users (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_student_goals (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id        BIGINT UNSIGNED NOT NULL,
    weekly_minutes INT UNSIGNED NOT NULL DEFAULT 0,
    weekly_lessons INT UNSIGNED NOT NULL DEFAULT 0,
    started_on     DATE NOT NULL,
    is_active      TINYINT(1) NOT NULL DEFAULT 1,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_goals_user_active (user_id, is_active, started_on),
    CONSTRAINT fk_goals_user
        FOREIGN KEY (user_id) REFERENCES nv_users (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_achievements (
    id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
    slug             VARCHAR(60) NOT NULL,
    icon             VARCHAR(40) NOT NULL DEFAULT 'award',
    title_ar         VARCHAR(120) NOT NULL,
    title_en         VARCHAR(120) NOT NULL DEFAULT '',
    description_ar   VARCHAR(300) NOT NULL DEFAULT '',
    description_en   VARCHAR(300) NOT NULL DEFAULT '',
    condition_key    VARCHAR(60) NOT NULL,
    threshold        INT UNSIGNED NOT NULL DEFAULT 1,
    sort_order       INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_achievements_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_user_achievements (
    user_id        BIGINT UNSIGNED NOT NULL,
    achievement_id INT UNSIGNED NOT NULL,
    awarded_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, achievement_id),
    KEY idx_user_achievements_awarded (user_id, awarded_at),
    CONSTRAINT fk_user_achievements_user
        FOREIGN KEY (user_id) REFERENCES nv_users (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_user_achievements_achievement
        FOREIGN KEY (achievement_id) REFERENCES nv_achievements (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_notifications (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id    BIGINT UNSIGNED NOT NULL,
    type       VARCHAR(40) NOT NULL DEFAULT 'general',
    title_ar   VARCHAR(191) NOT NULL DEFAULT '',
    title_en   VARCHAR(191) NOT NULL DEFAULT '',
    body_ar    VARCHAR(500) NOT NULL DEFAULT '',
    body_en    VARCHAR(500) NOT NULL DEFAULT '',
    url        VARCHAR(255) NOT NULL DEFAULT '',
    dedupe_key VARCHAR(120) NULL,
    read_at    DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_notifications_dedupe (user_id, dedupe_key),
    KEY idx_notifications_user_read (user_id, read_at, created_at),
    CONSTRAINT fk_notifications_user
        FOREIGN KEY (user_id) REFERENCES nv_users (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_course_announcements (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    course_id    INT UNSIGNED NOT NULL,
    author_id    BIGINT UNSIGNED NULL,
    title_ar     VARCHAR(160) NOT NULL,
    title_en     VARCHAR(160) NOT NULL DEFAULT '',
    body_ar      VARCHAR(2000) NOT NULL DEFAULT '',
    body_en      VARCHAR(2000) NOT NULL DEFAULT '',
    is_pinned    TINYINT(1) NOT NULL DEFAULT 0,
    published_at DATETIME NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_announcements_course (course_id, published_at, is_pinned),
    CONSTRAINT fk_announcements_course
        FOREIGN KEY (course_id) REFERENCES nv_courses (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_announcements_author
        FOREIGN KEY (author_id) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_course_questions (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    course_id   INT UNSIGNED NOT NULL,
    lesson_id   INT UNSIGNED NULL,
    user_id     BIGINT UNSIGNED NOT NULL,
    body        VARCHAR(2000) NOT NULL,
    status      VARCHAR(20) NOT NULL DEFAULT 'open',
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    answered_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_questions_course_status (course_id, status, created_at),
    KEY idx_questions_user (user_id, created_at),
    CONSTRAINT fk_questions_course
        FOREIGN KEY (course_id) REFERENCES nv_courses (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_questions_lesson
        FOREIGN KEY (lesson_id) REFERENCES nv_course_lessons (id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_questions_user
        FOREIGN KEY (user_id) REFERENCES nv_users (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_course_answers (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    question_id BIGINT UNSIGNED NOT NULL,
    user_id     BIGINT UNSIGNED NOT NULL,
    body        VARCHAR(2000) NOT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_answers_question (question_id, created_at),
    CONSTRAINT fk_answers_question
        FOREIGN KEY (question_id) REFERENCES nv_course_questions (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_answers_user
        FOREIGN KEY (user_id) REFERENCES nv_users (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_instructor_profiles (
    user_id        BIGINT UNSIGNED NOT NULL,
    headline_ar    VARCHAR(160) NOT NULL DEFAULT '',
    headline_en    VARCHAR(160) NOT NULL DEFAULT '',
    specialties_ar VARCHAR(300) NOT NULL DEFAULT '',
    specialties_en VARCHAR(300) NOT NULL DEFAULT '',
    experience_ar  VARCHAR(1000) NOT NULL DEFAULT '',
    experience_en  VARCHAR(1000) NOT NULL DEFAULT '',
    updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id),
    CONSTRAINT fk_instructor_profiles_user
        FOREIGN KEY (user_id) REFERENCES nv_users (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_lesson_notes (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id    BIGINT UNSIGNED NOT NULL,
    lesson_id  INT UNSIGNED NOT NULL,
    body       VARCHAR(2000) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_lesson_notes_user (user_id, updated_at),
    KEY idx_lesson_notes_lesson (lesson_id),
    CONSTRAINT fk_lesson_notes_user
        FOREIGN KEY (user_id) REFERENCES nv_users (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_lesson_notes_lesson
        FOREIGN KEY (lesson_id) REFERENCES nv_course_lessons (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_lesson_bookmarks (
    user_id    BIGINT UNSIGNED NOT NULL,
    lesson_id  INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, lesson_id),
    KEY idx_lesson_bookmarks_created (user_id, created_at),
    CONSTRAINT fk_lesson_bookmarks_user
        FOREIGN KEY (user_id) REFERENCES nv_users (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_lesson_bookmarks_lesson
        FOREIGN KEY (lesson_id) REFERENCES nv_course_lessons (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO nv_achievements (slug, icon, title_ar, title_en, description_ar, description_en, condition_key, threshold, sort_order)
VALUES
    ('first_course_started', 'route', 'أول خطوة', 'First step', 'بدأت أول كورس في الأكاديمية.', 'You started your first course.', 'courses_started', 1, 10),
    ('first_lesson_completed', 'check', 'أول درس مكتمل', 'First lesson', 'أكملت أول درس لك.', 'You completed your first lesson.', 'lessons_completed', 1, 20),
    ('lessons_5', 'layers', 'خمسة دروس', 'Five lessons', 'أكملت خمسة دروس.', 'You completed five lessons.', 'lessons_completed', 5, 30),
    ('lessons_10', 'layers', 'عشرة دروس', 'Ten lessons', 'أكملت عشرة دروس.', 'You completed ten lessons.', 'lessons_completed', 10, 40),
    ('first_course_completed', 'award', 'أول كورس مكتمل', 'First course', 'أكملت كورسًا كاملًا.', 'You completed a full course.', 'courses_completed', 1, 50),
    ('first_path_completed', 'route', 'مسار مكتمل', 'Path completed', 'أكملت كل كورسات مسار تعلم.', 'You completed every course in a learning path.', 'paths_completed', 1, 60),
    ('streak_7', 'flame', 'أسبوع متواصل', 'Seven-day streak', 'تعلمت سبعة أيام متتالية.', 'You learned on seven consecutive days.', 'learning_streak', 7, 70),
    ('first_lab_project', 'terminal', 'أول مشروع', 'First project', 'حفظت أول مشروع في Code Lab.', 'You saved your first Code Lab project.', 'lab_projects', 1, 80)
ON DUPLICATE KEY UPDATE
    icon = VALUES(icon),
    title_ar = VALUES(title_ar),
    title_en = VALUES(title_en),
    description_ar = VALUES(description_ar),
    description_en = VALUES(description_en),
    condition_key = VALUES(condition_key),
    threshold = VALUES(threshold),
    sort_order = VALUES(sort_order);
