-- Novavix Academy — Phase 10 lesson content blocks
--
-- Applied to the isolated test database only until a separate approval covers
-- the local runtime database.
--
-- A lesson keeps its legacy content columns for backwards compatibility. New
-- lessons may additionally contain any number of ordered blocks:
--
--   text    sanitized rich-text HTML (Arabic and/or English)
--   youtube a validated 11-character video id (never a raw iframe)
--   video   a private uploaded video file
--   image   one private uploaded image with optional captions
--   gallery one or more private images with optional captions
--
-- Files are reused from nv_course_lesson_files. Nothing here stores external
-- URLs except the YouTube id, and no block can reference a file from another
-- lesson at the application layer.

CREATE TABLE IF NOT EXISTS nv_course_content_blocks (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    course_id   INT UNSIGNED NOT NULL,
    lesson_id   INT UNSIGNED NOT NULL,
    type        VARCHAR(20) NOT NULL,
    sort_order  INT UNSIGNED NOT NULL DEFAULT 0,
    is_visible  TINYINT(1) NOT NULL DEFAULT 1,
    title_ar    VARCHAR(200) NOT NULL DEFAULT '',
    title_en    VARCHAR(200) NOT NULL DEFAULT '',
    body_ar     MEDIUMTEXT NULL,
    body_en     MEDIUMTEXT NULL,
    youtube_id  VARCHAR(20) NULL,
    file_id     INT UNSIGNED NULL,
    created_by  BIGINT UNSIGNED NULL,
    updated_by  BIGINT UNSIGNED NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_content_blocks_lesson (lesson_id, sort_order, id),
    KEY idx_content_blocks_course (course_id, id),
    KEY idx_content_blocks_file (file_id),
    CONSTRAINT fk_content_blocks_course
        FOREIGN KEY (course_id) REFERENCES nv_courses (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_content_blocks_lesson
        FOREIGN KEY (lesson_id) REFERENCES nv_course_lessons (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_content_blocks_file
        FOREIGN KEY (file_id) REFERENCES nv_course_lesson_files (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_content_blocks_created_by
        FOREIGN KEY (created_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_content_blocks_updated_by
        FOREIGN KEY (updated_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_course_block_images (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    block_id    INT UNSIGNED NOT NULL,
    file_id     INT UNSIGNED NOT NULL,
    caption_ar  VARCHAR(300) NOT NULL DEFAULT '',
    caption_en  VARCHAR(300) NOT NULL DEFAULT '',
    sort_order  INT UNSIGNED NOT NULL DEFAULT 0,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_block_images_block (block_id, sort_order, id),
    KEY idx_block_images_file (file_id),
    CONSTRAINT fk_block_images_block
        FOREIGN KEY (block_id) REFERENCES nv_course_content_blocks (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_block_images_file
        FOREIGN KEY (file_id) REFERENCES nv_course_lesson_files (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
