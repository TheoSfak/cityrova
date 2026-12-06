-- CITYROVA Phase 4: GPS Engine
-- Walking sessions recorded by the Android foreground service, synced in idempotent batches,
-- processed by the worker into a route (private polyline + privacy-masked shareable polyline).

CREATE TABLE walking_sessions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    client_session_id VARCHAR(64) NOT NULL,
    -- Server states. READY, FINISHING and SYNC_PENDING exist only on the phone.
    status ENUM('recording','paused','processing','completed','cancelled','failed') NOT NULL DEFAULT 'recording',
    finish_reason ENUM('user','interrupted') NULL,
    started_at DATETIME NOT NULL,
    finished_at DATETIME NULL,
    last_activity_at DATETIME NOT NULL,
    active_duration_seconds INT UNSIGNED NOT NULL DEFAULT 0,
    distance_meters INT UNSIGNED NOT NULL DEFAULT 0,
    average_pace_sec_per_km INT UNSIGNED NULL,
    point_count INT UNSIGNED NOT NULL DEFAULT 0,
    accepted_point_count INT UNSIGNED NOT NULL DEFAULT 0,
    live_cheers_enabled TINYINT(1) NOT NULL DEFAULT 0,
    visibility ENUM('private','buddies','followers','public') NOT NULL DEFAULT 'private',
    validation_status ENUM('pending','valid','too_short','suspicious') NOT NULL DEFAULT 'pending',
    city_id INT UNSIGNED NULL,
    processed_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sessions_client (user_id, client_session_id),
    KEY idx_sessions_user_time (user_id, started_at),
    KEY idx_sessions_status_activity (status, last_activity_at),
    CONSTRAINT fk_sessions_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_sessions_city FOREIGN KEY (city_id) REFERENCES cities (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A segment is the stretch between start/resume and pause/finish. Distance never spans a pause.
CREATE TABLE walking_session_segments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    session_id BIGINT UNSIGNED NOT NULL,
    segment_number SMALLINT UNSIGNED NOT NULL,
    started_at DATETIME NOT NULL,
    finished_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_segments (session_id, segment_number),
    CONSTRAINT fk_segments_session FOREIGN KEY (session_id) REFERENCES walking_sessions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Raw GPS points, partitioned by month (spec 6.1). InnoDB partitioned tables cannot have foreign
-- keys, so points are deleted in code together with their session. The partition key must be part
-- of every unique key, hence (session_id, client_point_id, recorded_at) for idempotent uploads.
-- Housekeeping keeps monthly partitions ahead of time by splitting p_future.
CREATE TABLE walking_points (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    session_id BIGINT UNSIGNED NOT NULL,
    segment_number SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    sequence_number INT UNSIGNED NOT NULL,
    client_point_id VARCHAR(64) NOT NULL,
    latitude DOUBLE NOT NULL,
    longitude DOUBLE NOT NULL,
    recorded_at DATETIME(3) NOT NULL,
    horizontal_accuracy_m FLOAT NULL,
    speed_mps FLOAT NULL,
    is_accepted TINYINT(1) NULL,
    filter_reason VARCHAR(20) NULL,
    PRIMARY KEY (id, recorded_at),
    UNIQUE KEY uq_points_client (session_id, client_point_id, recorded_at),
    KEY idx_points_session_seq (session_id, sequence_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
PARTITION BY RANGE (TO_DAYS(recorded_at)) (
    PARTITION p_before VALUES LESS THAN (TO_DAYS('2026-12-01')),
    PARTITION p202612 VALUES LESS THAN (TO_DAYS('2027-01-01')),
    PARTITION p202701 VALUES LESS THAN (TO_DAYS('2027-02-01')),
    PARTITION p202702 VALUES LESS THAN (TO_DAYS('2027-03-01')),
    PARTITION p_future VALUES LESS THAN MAXVALUE
);

-- The worker's output. polyline_private is the owner's full accepted path; polyline_shareable has
-- the first/last stretch and privacy zones cut out, and the bounding box is computed from it only.
-- Both hold a JSON array of Google Encoded Polylines (one per continuous piece).
CREATE TABLE walking_routes (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    session_id BIGINT UNSIGNED NULL,
    user_id BIGINT UNSIGNED NULL,
    slug VARCHAR(40) NOT NULL,
    title VARCHAR(120) NULL,
    description VARCHAR(2000) NULL,
    polyline_private MEDIUMTEXT NULL,
    polyline_shareable MEDIUMTEXT NULL,
    min_lat DOUBLE NULL,
    max_lat DOUBLE NULL,
    min_lng DOUBLE NULL,
    max_lng DOUBLE NULL,
    distance_meters INT UNSIGNED NOT NULL DEFAULT 0,
    shareable_distance_meters INT UNSIGNED NOT NULL DEFAULT 0,
    duration_seconds INT UNSIGNED NOT NULL DEFAULT 0,
    city_id INT UNSIGNED NULL,
    is_curated TINYINT(1) NOT NULL DEFAULT 0,
    visibility ENUM('private','buddies','followers','public') NOT NULL DEFAULT 'private',
    moderation_status ENUM('visible','flagged','removed') NOT NULL DEFAULT 'visible',
    published_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_routes_slug (slug),
    UNIQUE KEY uq_routes_session (session_id),
    KEY idx_routes_user (user_id, created_at),
    KEY idx_routes_city (city_id, visibility, moderation_status),
    KEY idx_routes_bbox_lat (min_lat, max_lat),
    KEY idx_routes_bbox_lng (min_lng, max_lng),
    CONSTRAINT fk_routes_session FOREIGN KEY (session_id) REFERENCES walking_sessions (id) ON DELETE CASCADE,
    CONSTRAINT fk_routes_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_routes_city FOREIGN KEY (city_id) REFERENCES cities (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Home / work circles. Never exposed outside the owner's own API calls.
CREATE TABLE user_privacy_zones (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    zone_type ENUM('home','work','other') NOT NULL,
    label VARCHAR(60) NULL,
    center_lat DOUBLE NOT NULL,
    center_lng DOUBLE NOT NULL,
    radius_meters SMALLINT UNSIGNED NOT NULL DEFAULT 200,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_privacy_zones_user (user_id, is_active),
    CONSTRAINT fk_privacy_zones_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE posts
    ADD KEY idx_posts_route (route_id),
    ADD CONSTRAINT fk_posts_route FOREIGN KEY (route_id) REFERENCES walking_routes (id) ON DELETE SET NULL;
