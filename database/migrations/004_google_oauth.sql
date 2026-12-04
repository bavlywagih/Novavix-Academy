-- ---------------------------------------------------------------
-- 004_google_oauth.sql — external identity links (Google OpenID Connect)
--
-- One row per external identity attached to a local account. No access
-- tokens, refresh tokens or ID tokens are stored here: only the stable
-- provider subject is kept so repeat sign-ins can find the same user.
--
-- Constraints:
--   * (provider, provider_subject) is globally unique — one Google account
--     maps to exactly one local user.
--   * (user_id, provider) is unique — one local user links each provider
--     at most once.
-- ---------------------------------------------------------------

CREATE TABLE IF NOT EXISTS nv_oauth_identities (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    provider VARCHAR(30) NOT NULL,
    provider_subject VARCHAR(191) NOT NULL,
    email VARCHAR(191) NULL,
    email_verified TINYINT(1) NOT NULL DEFAULT 0,
    linked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_login_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_oauth_provider_subject (provider, provider_subject),
    UNIQUE KEY uq_oauth_user_provider (user_id, provider),
    KEY idx_oauth_user (user_id),
    CONSTRAINT fk_oauth_user
        FOREIGN KEY (user_id) REFERENCES nv_users (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
