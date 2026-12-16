-- 0040: creator eligibility override + verified guide self-application workflow

ALTER TABLE user_profiles
    ADD COLUMN creator_trusted_at DATETIME NULL AFTER guide_since;

CREATE TABLE guide_applications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    status ENUM('pending','approved','declined') NOT NULL DEFAULT 'pending',
    city_id INT UNSIGNED NULL,
    pitch TEXT NOT NULL,
    sample_topics VARCHAR(300) NULL,
    reviewed_by_user_id BIGINT UNSIGNED NULL,
    review_note VARCHAR(500) NULL,
    reviewed_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_guide_app_user (user_id, status),
    KEY idx_guide_app_status (status, created_at),
    CONSTRAINT fk_guide_app_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_guide_app_city FOREIGN KEY (city_id) REFERENCES cities (id) ON DELETE SET NULL,
    CONSTRAINT fk_guide_app_reviewer FOREIGN KEY (reviewed_by_user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
