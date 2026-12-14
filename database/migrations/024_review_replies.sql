-- ---------------------------------------------------------------
-- 024_review_replies — Phase 21 official replies to course reviews
-- ---------------------------------------------------------------
--
-- TEST DATABASES ONLY during Phase 21. Applying this file to the runtime
-- database needs separate explicit approval.
--
-- The course owner (instructor) or an administrator answers a student review
-- once. The reply is a single official answer per review, not a discussion
-- thread: UNIQUE(review_id) keeps it that way, and editing replaces the text.
-- Deleting the review removes the reply with it (ON DELETE CASCADE); deleting a
-- course cascades through nv_course_reviews, so no orphan reply can survive.
-- Nothing here changes the review itself: hiding a review keeps its reply
-- hidden with it because the reply is only rendered for published reviews.
--
-- author_role records who answered at the time (instructor | admin) so a later
-- role change does not rewrite the label shown under an old answer.

CREATE TABLE IF NOT EXISTS nv_review_replies (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    review_id   BIGINT UNSIGNED NOT NULL,
    user_id     BIGINT UNSIGNED NOT NULL,
    author_role VARCHAR(20) NOT NULL DEFAULT 'instructor',
    body        VARCHAR(1000) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_review_reply (review_id),
    KEY idx_review_reply_user (user_id),
    CONSTRAINT fk_review_reply_review
        FOREIGN KEY (review_id) REFERENCES nv_course_reviews (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_review_reply_user
        FOREIGN KEY (user_id) REFERENCES nv_users (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
