-- ---------------------------------------------------------------
-- 018_commerce_subscriptions — Phase 18 commerce, coupons and provider adapters
-- ---------------------------------------------------------------
--
-- TEST DATABASES ONLY during Phase 18. Applying this file to the local runtime
-- database needs separate explicit approval.
--
-- Design notes:
--   * Course sales availability is explicit: an administrator can pause sales
--     temporarily (sales_enabled = 0) or hide the price (price_visible = 0)
--     without unpublishing the course. Free enrollment gets its own switch.
--   * Coupon money is always recomputed on the server. The order stores a
--     frozen snapshot of the coupon code and the discount it produced; no
--     client-supplied discount is ever trusted.
--   * Provider payments reuse nv_order_payments. No card number or CVV column
--     exists, and no provider credential is stored here. Callback events are
--     recorded once (provider + event_id) so a repeated webhook cannot pay an
--     order twice.
--   * Fawry is present as an adapter boundary only. This migration does not
--     invent endpoints, signatures or merchant credentials.

ALTER TABLE nv_courses
    ADD COLUMN IF NOT EXISTS price_visible TINYINT(1) NOT NULL DEFAULT 1 AFTER discount_ends_at,
    ADD COLUMN IF NOT EXISTS sales_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER price_visible,
    ADD COLUMN IF NOT EXISTS enrollment_open TINYINT(1) NOT NULL DEFAULT 1 AFTER sales_enabled;

CREATE TABLE IF NOT EXISTS nv_coupons (
    id                     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code                   VARCHAR(40) NOT NULL,
    name_ar                VARCHAR(160) NOT NULL,
    name_en                VARCHAR(160) NOT NULL DEFAULT '',
    description_ar         VARCHAR(300) NOT NULL DEFAULT '',
    description_en         VARCHAR(300) NOT NULL DEFAULT '',
    discount_type          VARCHAR(10) NOT NULL DEFAULT 'percent',
    discount_value         DECIMAL(10,2) NOT NULL,
    starts_at              DATETIME NULL,
    ends_at                DATETIME NULL,
    max_uses               INT UNSIGNED NULL,
    max_uses_per_student   INT UNSIGNED NULL,
    min_order_amount       DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    scope                  VARCHAR(20) NOT NULL DEFAULT 'all',
    is_active              TINYINT(1) NOT NULL DEFAULT 1,
    created_by             BIGINT UNSIGNED NULL,
    updated_by             BIGINT UNSIGNED NULL,
    created_at             DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at             DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_coupons_code (code),
    KEY idx_coupons_active_window (is_active, starts_at, ends_at),
    CONSTRAINT fk_coupons_created_by
        FOREIGN KEY (created_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_coupons_updated_by
        FOREIGN KEY (updated_by) REFERENCES nv_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_coupon_courses (
    coupon_id  BIGINT UNSIGNED NOT NULL,
    course_id  INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (coupon_id, course_id),
    KEY idx_coupon_courses_course (course_id, coupon_id),
    CONSTRAINT fk_coupon_courses_coupon
        FOREIGN KEY (coupon_id) REFERENCES nv_coupons (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_coupon_courses_course
        FOREIGN KEY (course_id) REFERENCES nv_courses (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_coupon_categories (
    coupon_id   BIGINT UNSIGNED NOT NULL,
    category_id INT UNSIGNED NOT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (coupon_id, category_id),
    KEY idx_coupon_categories_category (category_id, coupon_id),
    CONSTRAINT fk_coupon_categories_coupon
        FOREIGN KEY (coupon_id) REFERENCES nv_coupons (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_coupon_categories_category
        FOREIGN KEY (category_id) REFERENCES nv_course_categories (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nv_coupon_redemptions (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    coupon_id       BIGINT UNSIGNED NOT NULL,
    order_id        BIGINT UNSIGNED NOT NULL,
    user_id         BIGINT UNSIGNED NOT NULL,
    code            VARCHAR(40) NOT NULL,
    discount_amount DECIMAL(10,2) NOT NULL,
    currency        CHAR(3) NOT NULL DEFAULT 'EGP',
    status          VARCHAR(16) NOT NULL DEFAULT 'reserved',
    released_at     DATETIME NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_coupon_redemptions_order (order_id),
    KEY idx_coupon_redemptions_coupon (coupon_id, status),
    KEY idx_coupon_redemptions_user (user_id, coupon_id, status),
    CONSTRAINT fk_coupon_redemptions_coupon
        FOREIGN KEY (coupon_id) REFERENCES nv_coupons (id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_coupon_redemptions_order
        FOREIGN KEY (order_id) REFERENCES nv_course_orders (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_coupon_redemptions_user
        FOREIGN KEY (user_id) REFERENCES nv_users (id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE nv_course_orders
    ADD COLUMN IF NOT EXISTS coupon_id BIGINT UNSIGNED NULL AFTER payment_method_id,
    ADD COLUMN IF NOT EXISTS coupon_code VARCHAR(40) NULL AFTER coupon_id,
    ADD COLUMN IF NOT EXISTS coupon_discount DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER discount_price,
    ADD COLUMN IF NOT EXISTS enrollment_id BIGINT UNSIGNED NULL AFTER status,
    ADD KEY IF NOT EXISTS idx_course_orders_coupon (coupon_id),
    ADD KEY IF NOT EXISTS idx_course_orders_enrollment (enrollment_id),
    ADD CONSTRAINT fk_course_orders_coupon
        FOREIGN KEY (coupon_id) REFERENCES nv_coupons (id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    ADD CONSTRAINT fk_course_orders_enrollment
        FOREIGN KEY (enrollment_id) REFERENCES nv_course_enrollments (id)
        ON DELETE SET NULL ON UPDATE CASCADE;

-- Provider-ready payment fields. The transaction id is unique so the same
-- provider confirmation can never be attached to two payments.
ALTER TABLE nv_order_payments
    ADD COLUMN IF NOT EXISTS provider_transaction_id VARCHAR(100) NULL AFTER external_reference,
    ADD COLUMN IF NOT EXISTS provider_status VARCHAR(40) NULL AFTER provider_transaction_id,
    ADD COLUMN IF NOT EXISTS initiated_at DATETIME NULL AFTER provider_payload,
    ADD COLUMN IF NOT EXISTS completed_at DATETIME NULL AFTER initiated_at,
    ADD COLUMN IF NOT EXISTS failure_reason VARCHAR(300) NULL AFTER completed_at,
    ADD UNIQUE KEY IF NOT EXISTS uq_order_payments_provider_txn (provider_transaction_id);

CREATE TABLE IF NOT EXISTS nv_payment_provider_events (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    provider        VARCHAR(30) NOT NULL,
    event_id        VARCHAR(191) NOT NULL,
    order_id        BIGINT UNSIGNED NULL,
    payment_id      BIGINT UNSIGNED NULL,
    event_type      VARCHAR(40) NOT NULL DEFAULT 'callback',
    payload         MEDIUMTEXT NULL,
    signature_valid TINYINT(1) NOT NULL DEFAULT 0,
    processed       TINYINT(1) NOT NULL DEFAULT 0,
    processed_at    DATETIME NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_provider_events_event (provider, event_id),
    KEY idx_provider_events_order (order_id, created_at),
    KEY idx_provider_events_processed (processed, created_at),
    CONSTRAINT fk_provider_events_order
        FOREIGN KEY (order_id) REFERENCES nv_course_orders (id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_provider_events_payment
        FOREIGN KEY (payment_id) REFERENCES nv_order_payments (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE nv_payment_methods
    MODIFY COLUMN provider VARCHAR(30) NOT NULL DEFAULT 'manual';
