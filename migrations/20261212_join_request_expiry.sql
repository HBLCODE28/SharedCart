-- Create storage for expired group join request user notices.
-- Safe to run multiple times in phpMyAdmin.
CREATE TABLE IF NOT EXISTS group_join_expiry_notices (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NOT NULL,
    group_id INT UNSIGNED NOT NULL,
    group_name VARCHAR(100) NOT NULL DEFAULT '',
    requested_at DATETIME NULL,
    expired_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    acknowledged_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_join_expiry_user_ack (user_id, acknowledged_at, expired_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
