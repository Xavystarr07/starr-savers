-- Import in phpMyAdmin. Safe to run more than once.
CREATE TABLE IF NOT EXISTS ip_rate_limits (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    bucket VARCHAR(40) NOT NULL,
    ip VARCHAR(45) NOT NULL,
    hit_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_iprl (bucket, ip, hit_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO site_settings (setting_key, setting_value, setting_group, label) VALUES
('cron_key', MD5(CONCAT(RAND(), NOW(), UUID())), 'general', 'Cleanup page secret key (keep private)'),
('admin_2fa', '1', 'general', 'Admin email login code (1 = on, 0 = off)');
