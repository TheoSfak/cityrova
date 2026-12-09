-- Settings changed from the admin panel (Admin → Settings), stored as name/value pairs.
-- A value here takes precedence over .env. Secrets (the SMTP password) are stored encrypted.
CREATE TABLE app_settings (
    name VARCHAR(64) NOT NULL,
    value TEXT NOT NULL,
    updated_by BIGINT UNSIGNED NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
