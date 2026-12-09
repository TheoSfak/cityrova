-- Stage C: routes people draw on the map before walking them, and the times of those who walked them.

-- A route drawn by tapping points on the map. Private to its author until they share it; a shared
-- route opens for anyone with its link (/r/{slug}, the same namespace as walked routes).
CREATE TABLE planned_routes (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    slug VARCHAR(40) NOT NULL,
    title VARCHAR(120) NOT NULL,
    -- The points the author tapped, [[lat, lng], ...], 5 decimals.
    waypoints_json TEXT NOT NULL,
    -- The line to walk: one encoded polyline (along streets when routing is on, else straight lines).
    polyline MEDIUMTEXT NOT NULL,
    distance_meters INT UNSIGNED NOT NULL,
    ascent_meters SMALLINT UNSIGNED NULL,
    descent_meters SMALLINT UNSIGNED NULL,
    estimated_seconds INT UNSIGNED NOT NULL,
    follows_streets TINYINT(1) NOT NULL DEFAULT 0,
    min_lat DOUBLE NOT NULL,
    max_lat DOUBLE NOT NULL,
    min_lng DOUBLE NOT NULL,
    max_lng DOUBLE NOT NULL,
    city_id INT UNSIGNED NULL,
    shared_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_planned_slug (slug),
    KEY idx_planned_user (user_id, updated_at),
    CONSTRAINT fk_planned_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_planned_city FOREIGN KEY (city_id) REFERENCES cities (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A walk started with "Walk it" that covered the route: the time from its start to its finish.
CREATE TABLE planned_route_attempts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    route_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    session_id BIGINT UNSIGNED NOT NULL,
    seconds INT UNSIGNED NOT NULL,
    walked_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_attempt_session (session_id),
    KEY idx_attempt_route (route_id, seconds),
    KEY idx_attempt_user (user_id),
    CONSTRAINT fk_attempt_route FOREIGN KEY (route_id) REFERENCES planned_routes (id) ON DELETE CASCADE,
    CONSTRAINT fk_attempt_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_attempt_session FOREIGN KEY (session_id) REFERENCES walking_sessions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The route a walk follows ("Walk it"); checked when the walk is processed.
ALTER TABLE walking_sessions
    ADD COLUMN planned_route_id BIGINT UNSIGNED NULL AFTER visibility,
    ADD CONSTRAINT fk_sessions_planned FOREIGN KEY (planned_route_id) REFERENCES planned_routes (id) ON DELETE SET NULL;
