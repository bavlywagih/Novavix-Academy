-- Novavix Academy — Phase 3 administration
--
-- Append-only audit trail for sensitive administrative actions. The matching
-- AdminAudit service writes here inside the same transaction as the action it
-- describes, so a failed audit insert rolls the action back.

CREATE TABLE IF NOT EXISTS nv_activity_log (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    actor_user_id BIGINT UNSIGNED NULL,
    action        VARCHAR(80) NOT NULL,
    target_type   VARCHAR(40) NOT NULL DEFAULT '',
    target_id     BIGINT UNSIGNED NULL,
    metadata      JSON NULL,
    ip            VARCHAR(45) NOT NULL DEFAULT '',
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_activity_created (created_at),
    KEY idx_activity_actor (actor_user_id, created_at),
    KEY idx_activity_target (target_type, target_id, created_at),
    KEY idx_activity_action (action, created_at),
    CONSTRAINT fk_activity_actor
        FOREIGN KEY (actor_user_id) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
