-- CITYROVA Phase 1: cities, users, profiles, privacy settings, roles (RBAC), consents, auth tokens

CREATE TABLE cities (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    slug VARCHAR(80) NOT NULL,
    name VARCHAR(120) NOT NULL,
    name_en VARCHAR(120) NULL,
    country_code CHAR(2) NOT NULL DEFAULT 'GR',
    timezone VARCHAR(64) NOT NULL DEFAULT 'Europe/Athens',
    center_lat DOUBLE NULL,
    center_lng DOUBLE NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_cities_slug (slug),
    KEY idx_cities_active (is_active, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    email VARCHAR(255) NULL,
    password_hash VARCHAR(255) NULL,
    google_sub VARCHAR(64) NULL,
    email_verified_at DATETIME NULL,
    status ENUM('active','suspended','pending_deletion','deleted') NOT NULL DEFAULT 'active',
    token_version INT UNSIGNED NOT NULL DEFAULT 1,
    last_login_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    deleted_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_email (email),
    UNIQUE KEY uq_users_google_sub (google_sub),
    KEY idx_users_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_profiles (
    user_id BIGINT UNSIGNED NOT NULL,
    username VARCHAR(30) NOT NULL,
    display_name VARCHAR(60) NOT NULL,
    bio VARCHAR(300) NULL,
    date_of_birth DATE NULL,
    age_visibility ENUM('hidden','age_range') NOT NULL DEFAULT 'hidden',
    city_id INT UNSIGNED NULL,
    avatar_media_id BIGINT UNSIGNED NULL,
    cover_media_id BIGINT UNSIGNED NULL,
    profile_visibility ENUM('public','private') NOT NULL DEFAULT 'private',
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (user_id),
    UNIQUE KEY uq_profiles_username (username),
    KEY idx_profiles_city (city_id),
    CONSTRAINT fk_profiles_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_profiles_city FOREIGN KEY (city_id) REFERENCES cities (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_privacy_settings (
    user_id BIGINT UNSIGNED NOT NULL,
    default_route_visibility ENUM('private','buddies','followers','public') NOT NULL DEFAULT 'private',
    default_post_visibility ENUM('private','buddies','followers','public') NOT NULL DEFAULT 'followers',
    allow_walk_pings TINYINT(1) NOT NULL DEFAULT 1,
    allow_live_cheers TINYINT(1) NOT NULL DEFAULT 1,
    allow_messages_from ENUM('buddies','nobody') NOT NULL DEFAULT 'buddies',
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (user_id),
    CONSTRAINT fk_privacy_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_roles (
    user_id BIGINT UNSIGNED NOT NULL,
    role ENUM('super_admin','admin','moderator') NOT NULL,
    granted_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (user_id, role),
    CONSTRAINT fk_roles_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE privacy_consents (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    consent_type ENUM('terms','privacy','age_18') NOT NULL,
    version VARCHAR(20) NOT NULL,
    source ENUM('app','web','google') NOT NULL DEFAULT 'app',
    ip_address VARCHAR(45) NULL,
    accepted_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_consents_user (user_id, consent_type),
    CONSTRAINT fk_consents_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Refresh tokens are stored only as SHA-256 hashes. A "family" is one device login;
-- rotation revokes the used token, and reuse of a revoked token revokes the whole family.
CREATE TABLE refresh_tokens (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    family_id CHAR(32) NOT NULL,
    token_hash CHAR(64) NOT NULL,
    device_name VARCHAR(100) NULL,
    ip_address VARCHAR(45) NULL,
    created_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    last_used_at DATETIME NULL,
    revoked_at DATETIME NULL,
    revoked_reason VARCHAR(30) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_refresh_hash (token_hash),
    KEY idx_refresh_user (user_id, revoked_at),
    KEY idx_refresh_family (family_id),
    CONSTRAINT fk_refresh_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_tokens (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    purpose ENUM('email_verification','password_reset','account_deletion') NOT NULL,
    token_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_user_tokens_hash (token_hash),
    KEY idx_user_tokens_user (user_id, purpose),
    CONSTRAINT fk_user_tokens_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE account_deletion_requests (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    source ENUM('app','web','admin') NOT NULL,
    status ENUM('scheduled','cancelled','completed') NOT NULL DEFAULT 'scheduled',
    requested_at DATETIME NOT NULL,
    scheduled_for DATETIME NOT NULL,
    cancelled_at DATETIME NULL,
    completed_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_deletion_user (user_id, status),
    KEY idx_deletion_due (status, scheduled_for)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
