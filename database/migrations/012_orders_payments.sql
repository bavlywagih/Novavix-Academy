-- Novavix Academy — Phase 9 course orders, manual payments and enrollment
--
-- This migration is applied to the isolated test database only until a
-- separate approval covers the local runtime database.
--
--   * nv_course_orders     one row per purchase attempt; prices are snapshotted
--                          when the order is created and never edited later.
--   * nv_order_payments    one row per payment attempt. Only the manual
--                          provider is implemented; future Fawry/card/wallet
--                          adapters must reuse this table and never fake a
--                          successful callback.
--   * nv_payment_proofs    private manual-payment receipts. Paths live outside
--                          the web root and are served only through PHP.
--   * nv_payment_methods   administrator-configurable manual methods. No
--                          account number or wallet data is seeded here.
--   * nv_order_events      append-only order timeline shown to students.
--
-- A generated open_key makes it impossible to hold two open orders for the
-- same student and course at the same time. Completed/terminal orders release
-- the key (NULL values do not collide in a unique index).
--
-- No rows are seeded and nothing references production data.

ALTER TABLE nv_courses
    ADD COLUMN IF NOT EXISTS discount_starts_at DATETIME NULL AFTER discount_price,
    ADD COLUMN IF NOT EXISTS discount_ends_at DATETIME NULL AFTER discount_starts_at;

CREATE TABLE IF NOT EXISTS nv_payment_methods (
    id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    slug              VARCHAR(40) NOT NULL,
    name_ar           VARCHAR(120) NOT NULL,
    name_en           VARCHAR(120) NOT NULL,
    instructions_ar   TEXT NULL,
    instructions_en   TEXT NULL,
    details_ar        TEXT NULL,
    details_en        TEXT NULL,
    provider          VARCHAR(20) NOT NULL DEFAULT 'manual',
    is_active         TINYINT(1) NOT NULL DEFAULT 1,
    sort_order        INT UNSIGNED NOT NULL DEFAULT 0,
    created_by        BIGINT UNSIGNED NULL,
    updated_by        BIGINT UNSIGNED NULL,
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_payment_methods_slug (slug),
    KEY idx_payment_methods_active (is_active, sort_order, id),
    CONSTRAINT fk_payment_methods_created_by
        FOREIGN KEY (created_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_payment_methods_updated_by
        FOREIGN KEY (updated_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_course_orders (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_number       VARCHAR(32) NOT NULL,
    user_id            BIGINT UNSIGNED NOT NULL,
    course_id          INT UNSIGNED NOT NULL,
    payment_method_id  BIGINT UNSIGNED NULL,
    price              DECIMAL(10,2) NOT NULL,
    discount_price     DECIMAL(10,2) NULL,
    amount             DECIMAL(10,2) NOT NULL,
    currency           CHAR(3) NOT NULL DEFAULT 'EGP',
    status             VARCHAR(20) NOT NULL DEFAULT 'pending_payment',
    open_key           VARCHAR(64) GENERATED ALWAYS AS (
                           CASE
                               WHEN status IN ('pending_payment', 'payment_submitted', 'under_review')
                               THEN CONCAT(user_id, '-', course_id)
                               ELSE NULL
                           END
                       ) STORED,
    paid_at            DATETIME NULL,
    reviewed_at        DATETIME NULL,
    reviewed_by        BIGINT UNSIGNED NULL,
    cancelled_at       DATETIME NULL,
    refunded_at        DATETIME NULL,
    created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_course_orders_number (order_number),
    UNIQUE KEY uq_course_orders_open (open_key),
    KEY idx_course_orders_user (user_id, created_at),
    KEY idx_course_orders_course (course_id, status),
    KEY idx_course_orders_status (status, created_at),
    KEY idx_course_orders_reviewed_by (reviewed_by),
    CONSTRAINT fk_course_orders_user
        FOREIGN KEY (user_id) REFERENCES nv_users (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_course_orders_course
        FOREIGN KEY (course_id) REFERENCES nv_courses (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_course_orders_method
        FOREIGN KEY (payment_method_id) REFERENCES nv_payment_methods (id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_course_orders_reviewed_by
        FOREIGN KEY (reviewed_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_order_payments (
    id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id          BIGINT UNSIGNED NOT NULL,
    payment_method_id BIGINT UNSIGNED NULL,
    provider          VARCHAR(20) NOT NULL DEFAULT 'manual',
    method_name_ar    VARCHAR(120) NOT NULL,
    method_name_en    VARCHAR(120) NOT NULL,
    instructions_ar   TEXT NULL,
    instructions_en   TEXT NULL,
    details_ar        TEXT NULL,
    details_en        TEXT NULL,
    amount            DECIMAL(10,2) NOT NULL,
    currency          CHAR(3) NOT NULL DEFAULT 'EGP',
    status            VARCHAR(20) NOT NULL DEFAULT 'pending',
    external_reference VARCHAR(100) NULL,
    provider_payload  TEXT NULL,
    submitted_at      DATETIME NULL,
    reviewed_at       DATETIME NULL,
    reviewed_by       BIGINT UNSIGNED NULL,
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_order_payments_order (order_id, created_at),
    KEY idx_order_payments_status (status, created_at),
    KEY idx_order_payments_method (payment_method_id),
    KEY idx_order_payments_reviewed_by (reviewed_by),
    CONSTRAINT fk_order_payments_order
        FOREIGN KEY (order_id) REFERENCES nv_course_orders (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_order_payments_method
        FOREIGN KEY (payment_method_id) REFERENCES nv_payment_methods (id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_order_payments_reviewed_by
        FOREIGN KEY (reviewed_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_payment_proofs (
    id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id          BIGINT UNSIGNED NOT NULL,
    payment_id        BIGINT UNSIGNED NOT NULL,
    file_path         VARCHAR(255) NOT NULL,
    original_name     VARCHAR(255) NOT NULL,
    mime              VARCHAR(100) NOT NULL,
    size_bytes        INT UNSIGNED NOT NULL DEFAULT 0,
    uploaded_by       BIGINT UNSIGNED NOT NULL,
    review_status     VARCHAR(20) NOT NULL DEFAULT 'pending',
    reviewed_by       BIGINT UNSIGNED NULL,
    reviewed_at       DATETIME NULL,
    rejection_reason  VARCHAR(500) NULL,
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_payment_proofs_order (order_id, created_at),
    KEY idx_payment_proofs_payment (payment_id),
    KEY idx_payment_proofs_status (review_status, created_at),
    CONSTRAINT fk_payment_proofs_order
        FOREIGN KEY (order_id) REFERENCES nv_course_orders (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_payment_proofs_payment
        FOREIGN KEY (payment_id) REFERENCES nv_order_payments (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_payment_proofs_uploaded_by
        FOREIGN KEY (uploaded_by) REFERENCES nv_users (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_payment_proofs_reviewed_by
        FOREIGN KEY (reviewed_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_order_events (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id      BIGINT UNSIGNED NOT NULL,
    actor_user_id BIGINT UNSIGNED NULL,
    event         VARCHAR(40) NOT NULL,
    from_status   VARCHAR(20) NULL,
    to_status     VARCHAR(20) NULL,
    note          VARCHAR(500) NULL,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_order_events_order (order_id, created_at),
    CONSTRAINT fk_order_events_order
        FOREIGN KEY (order_id) REFERENCES nv_course_orders (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_order_events_actor
        FOREIGN KEY (actor_user_id) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
