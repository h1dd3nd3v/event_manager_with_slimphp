ALTER TABLE orders
    ADD COLUMN customer_name VARCHAR(255) NULL AFTER currency;
    -- ADD COLUMN customer_email VARCHAR(255) NULL AFTER customer_name;
ALTER TABLE orders
    MODIFY COLUMN payment_status ENUM('pending', 'paid', 'failed', 'expired', 'cancelled') NOT NULL DEFAULT 'pending';

ALTER TABLE publishing_entries
    ADD COLUMN delivery_key VARCHAR(32) NULL AFTER name,
    ADD UNIQUE KEY uq_publishing_entries_delivery_key (delivery_key);

CREATE TABLE order_email_jobs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id CHAR(32) NOT NULL,
    email_type VARCHAR(64) NOT NULL,
    recipient_email VARCHAR(255) NULL,
    status ENUM('pending', 'sent', 'failed') NOT NULL DEFAULT 'pending',
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    sent_at DATETIME NULL,
    error_message TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_order_email_type (order_id, email_type),
    KEY idx_order_email_jobs_status (status),
    KEY idx_order_email_jobs_order (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE ebook_download_tokens (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id CHAR(32) NOT NULL,
    delivery_key VARCHAR(32) NOT NULL,
    download_token CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    download_count INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_ebook_download_token (download_token),
    UNIQUE KEY uq_ebook_download_order_key (order_id, delivery_key),
    KEY idx_ebook_download_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
