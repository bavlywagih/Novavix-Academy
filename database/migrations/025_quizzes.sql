-- ---------------------------------------------------------------
-- 025_quizzes — Phase 23 quizzes, questions, options and attempts
-- ---------------------------------------------------------------
--
-- Quizzes belong to a course. Questions are server-graded; options carry the
-- correct flag, which is never sent to a student before submission. Every
-- attempt stores the chosen option ids and the awarded points so history is
-- preserved and admin/instructor results can be reviewed without re-grading.
-- Additive only; safe on MariaDB 10.x and MySQL 8.x (InnoDB, utf8mb4).

CREATE TABLE IF NOT EXISTS nv_quizzes (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    course_id        INT UNSIGNED NOT NULL,
    title_ar         VARCHAR(160) NOT NULL,
    description      TEXT NULL,
    duration_minutes SMALLINT UNSIGNED NULL,
    max_attempts     TINYINT UNSIGNED NOT NULL DEFAULT 3,
    pass_percent     TINYINT UNSIGNED NOT NULL DEFAULT 50,
    show_answers     TINYINT(1) NOT NULL DEFAULT 1,
    is_published     TINYINT(1) NOT NULL DEFAULT 0,
    created_by       BIGINT UNSIGNED NULL,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_quizzes_course_published (course_id, is_published, id),
    KEY idx_quizzes_created_by (created_by),
    CONSTRAINT fk_quizzes_course
        FOREIGN KEY (course_id) REFERENCES nv_courses (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_quizzes_created_by
        FOREIGN KEY (created_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_quiz_questions (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    quiz_id    BIGINT UNSIGNED NOT NULL,
    prompt     TEXT NOT NULL,
    type       VARCHAR(20) NOT NULL DEFAULT 'single',
    points     SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    sort_order INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_quiz_questions_quiz (quiz_id, sort_order, id),
    CONSTRAINT fk_quiz_questions_quiz
        FOREIGN KEY (quiz_id) REFERENCES nv_quizzes (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_quiz_options (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    question_id BIGINT UNSIGNED NOT NULL,
    label       VARCHAR(500) NOT NULL,
    is_correct  TINYINT(1) NOT NULL DEFAULT 0,
    sort_order  INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_quiz_options_question (question_id, sort_order, id),
    CONSTRAINT fk_quiz_options_question
        FOREIGN KEY (question_id) REFERENCES nv_quiz_questions (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_quiz_attempts (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    quiz_id      BIGINT UNSIGNED NOT NULL,
    user_id      BIGINT UNSIGNED NOT NULL,
    attempt_no   SMALLINT UNSIGNED NOT NULL,
    status       VARCHAR(20) NOT NULL DEFAULT 'in_progress',
    started_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    submitted_at DATETIME NULL,
    score        INT UNSIGNED NOT NULL DEFAULT 0,
    max_score    INT UNSIGNED NOT NULL DEFAULT 0,
    percent      DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    passed       TINYINT(1) NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_quiz_attempts_number (quiz_id, user_id, attempt_no),
    KEY idx_quiz_attempts_user (user_id, submitted_at),
    KEY idx_quiz_attempts_quiz (quiz_id, status),
    CONSTRAINT fk_quiz_attempts_quiz
        FOREIGN KEY (quiz_id) REFERENCES nv_quizzes (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_quiz_attempts_user
        FOREIGN KEY (user_id) REFERENCES nv_users (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_quiz_attempt_answers (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    attempt_id      BIGINT UNSIGNED NOT NULL,
    question_id     BIGINT UNSIGNED NOT NULL,
    selected_json   TEXT NULL,
    is_correct      TINYINT(1) NOT NULL DEFAULT 0,
    points_awarded  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_quiz_answers_question (attempt_id, question_id),
    KEY idx_quiz_answers_question (question_id),
    CONSTRAINT fk_quiz_answers_attempt
        FOREIGN KEY (attempt_id) REFERENCES nv_quiz_attempts (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_quiz_answers_question
        FOREIGN KEY (question_id) REFERENCES nv_quiz_questions (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
