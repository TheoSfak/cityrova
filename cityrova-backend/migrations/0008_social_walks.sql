-- Phase 5: Co-Walking, Walk Moments, Live Cheers (CR-004, CR-005, CR-011).

-- «Tag your crew»: buddies the owner walked with. Accepting creates one shared co-walk post.
CREATE TABLE walk_session_companions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    session_id BIGINT UNSIGNED NOT NULL,
    companion_user_id BIGINT UNSIGNED NOT NULL,
    status ENUM('invited','accepted','declined') NOT NULL DEFAULT 'invited',
    created_at DATETIME NOT NULL,
    responded_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_companions (session_id, companion_user_id),
    KEY idx_companions_user (companion_user_id, status),
    CONSTRAINT fk_companions_session FOREIGN KEY (session_id) REFERENCES walking_sessions (id) ON DELETE CASCADE,
    CONSTRAINT fk_companions_user FOREIGN KEY (companion_user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Geo-Stories on a walk. approx_lat/approx_lng are the phone's position rounded to ~11 m and are
-- returned to the owner only; everyone else gets a pin snapped onto the shareable polyline, or none.
CREATE TABLE walk_moments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    session_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    media_id BIGINT UNSIGNED NULL,
    vibe_tag ENUM('coffee_walk','sunset','dog_walk','photo_hunt','deep_talk','sea_breeze','city_lights','nature') NULL,
    caption VARCHAR(280) NULL,
    approx_lat DECIMAL(8,4) NULL,
    approx_lng DECIMAL(8,4) NULL,
    taken_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_moments_media (media_id),
    KEY idx_moments_session (session_id, taken_at),
    KEY idx_moments_user (user_id),
    CONSTRAINT fk_moments_session FOREIGN KEY (session_id) REFERENCES walking_sessions (id) ON DELETE CASCADE,
    CONSTRAINT fk_moments_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_moments_media FOREIGN KEY (media_id) REFERENCES media_files (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Live Cheers: buddies cheer a walk in progress. No location is involved at any point.
CREATE TABLE walk_cheers (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    session_id BIGINT UNSIGNED NOT NULL,
    sender_user_id BIGINT UNSIGNED NOT NULL,
    cheer_type ENUM('bravo','clap','fire','heart') NOT NULL DEFAULT 'bravo',
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_cheers_session (session_id, id),
    KEY idx_cheers_sender (sender_user_id, session_id, created_at),
    CONSTRAINT fk_cheers_session FOREIGN KEY (session_id) REFERENCES walking_sessions (id) ON DELETE CASCADE,
    CONSTRAINT fk_cheers_sender FOREIGN KEY (sender_user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The live distance the phone reports while recording (shown on buddies' cheer banners).
ALTER TABLE walking_sessions
    ADD COLUMN live_distance_meters INT UNSIGNED NOT NULL DEFAULT 0 AFTER distance_meters,
    ADD COLUMN live_updated_at DATETIME NULL AFTER live_distance_meters,
    ADD COLUMN cheer_count INT UNSIGNED NOT NULL DEFAULT 0 AFTER live_cheers_enabled,
    ADD KEY idx_sessions_live (status, live_cheers_enabled, last_activity_at);

-- One feed post per walk (route or co-walk), and who added each photo to a shared co-walk album.
ALTER TABLE posts
    ADD COLUMN session_id BIGINT UNSIGNED NULL AFTER route_id,
    ADD UNIQUE KEY uq_posts_session (session_id),
    ADD CONSTRAINT fk_posts_session FOREIGN KEY (session_id) REFERENCES walking_sessions (id) ON DELETE SET NULL;

ALTER TABLE post_media
    ADD COLUMN added_by_user_id BIGINT UNSIGNED NULL AFTER media_id,
    ADD KEY idx_post_media_adder (post_id, added_by_user_id);
