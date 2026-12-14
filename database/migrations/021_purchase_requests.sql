-- ---------------------------------------------------------------
-- 021_purchase_requests — Phase 21 purchase enquiry (lead) flow
-- ---------------------------------------------------------------
--
-- TEST DATABASES ONLY during Phase 21. Applying this file to the runtime
-- database needs separate explicit approval.
--
-- When a course is paid but no payment method is active, the student can send
-- a purchase enquiry instead of hitting a dead end. The row stores only the
-- data the student submitted (phone + optional note); no card data exists.
-- Administrators move the enquiry through new -> contacted -> closed and can
-- keep a private note. Deleting a course or user cascades the enquiry, but the
-- flow never deletes course or order rows itself.

CREATE TABLE IF NOT EXISTS nv_purchase_requests (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id     BIGINT UNSIGNED NOT NULL,
    course_id   INT UNSIGNED NOT NULL,
    phone       VARCHAR(40) NOT NULL DEFAULT '',
    note        VARCHAR(1000) NOT NULL DEFAULT '',
    status      VARCHAR(20) NOT NULL DEFAULT 'new',
    admin_note  VARCHAR(1000) NOT NULL DEFAULT '',
    handled_by  BIGINT UNSIGNED NULL,
    handled_at  DATETIME NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_purchase_status (status, created_at),
    KEY idx_purchase_user (user_id, created_at),
    KEY idx_purchase_course (course_id, created_at),
    CONSTRAINT fk_purchase_user
        FOREIGN KEY (user_id) REFERENCES nv_users (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_purchase_course
        FOREIGN KEY (course_id) REFERENCES nv_courses (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_purchase_handler
        FOREIGN KEY (handled_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
