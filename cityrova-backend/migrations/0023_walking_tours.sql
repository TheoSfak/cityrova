-- Walking tours: a drawn route with stops whose stories open only when the walker reaches them.

-- Guides, verified by the CITYROVA team (Admin → Users), write tours. The badge shows on their profile.
ALTER TABLE user_profiles
    ADD COLUMN guide_since DATETIME NULL AFTER display_name;

-- A tour: one of the guide's drawn routes, a title, an introduction and a cover photo.
-- A draft is the guide's own; a published tour shows in its city's list and on the route's link.
CREATE TABLE tours (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    route_id BIGINT UNSIGNED NOT NULL,
    title VARCHAR(120) NOT NULL,
    intro TEXT NULL,
    cover_media_id BIGINT UNSIGNED NULL,
    city_id INT UNSIGNED NULL,
    status ENUM('draft','published') NOT NULL DEFAULT 'draft',
    -- Reports: a moderator can remove a tour (and restore it).
    moderation_status ENUM('visible','removed') NOT NULL DEFAULT 'visible',
    published_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_tour_route (route_id),
    KEY idx_tour_list (status, moderation_status, city_id),
    KEY idx_tour_user (user_id),
    CONSTRAINT fk_tour_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_tour_route FOREIGN KEY (route_id) REFERENCES planned_routes (id) ON DELETE CASCADE,
    CONSTRAINT fk_tour_city FOREIGN KEY (city_id) REFERENCES cities (id) ON DELETE SET NULL,
    CONSTRAINT fk_tour_cover FOREIGN KEY (cover_media_id) REFERENCES media_files (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A stop on the tour: a place near the route, a story, an optional photo and an optional question.
CREATE TABLE tour_stops (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tour_id BIGINT UNSIGNED NOT NULL,
    position TINYINT UNSIGNED NOT NULL,
    latitude DECIMAL(9,6) NOT NULL,
    longitude DECIMAL(9,6) NOT NULL,
    title VARCHAR(120) NOT NULL,
    story TEXT NOT NULL,
    media_id BIGINT UNSIGNED NULL,
    quiz_question VARCHAR(200) NULL,
    -- ["option", ...], 2 to 4 options; quiz_answer is the index of the right one.
    quiz_options_json TEXT NULL,
    quiz_answer TINYINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_stop_tour (tour_id, position),
    CONSTRAINT fk_stop_tour FOREIGN KEY (tour_id) REFERENCES tours (id) ON DELETE CASCADE,
    CONSTRAINT fk_stop_media FOREIGN KEY (media_id) REFERENCES media_files (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A walker's tour: when they reached its first stop, when they reached them all, and their rating.
CREATE TABLE tour_progress (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tour_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    started_at DATETIME NOT NULL,
    completed_at DATETIME NULL,
    rating TINYINT UNSIGNED NULL,
    rated_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_progress (tour_id, user_id),
    KEY idx_progress_user (user_id),
    CONSTRAINT fk_progress_tour FOREIGN KEY (tour_id) REFERENCES tours (id) ON DELETE CASCADE,
    CONSTRAINT fk_progress_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A stop a walker reached (during a walk they were recording), and their answer to its question.
CREATE TABLE tour_stop_unlocks (
    stop_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    session_id BIGINT UNSIGNED NULL,
    unlocked_at DATETIME NOT NULL,
    quiz_choice TINYINT UNSIGNED NULL,
    quiz_correct TINYINT(1) NULL,
    answered_at DATETIME NULL,
    PRIMARY KEY (stop_id, user_id),
    KEY idx_unlock_user (user_id),
    CONSTRAINT fk_unlock_stop FOREIGN KEY (stop_id) REFERENCES tour_stops (id) ON DELETE CASCADE,
    CONSTRAINT fk_unlock_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_unlock_session FOREIGN KEY (session_id) REFERENCES walking_sessions (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tours can be reported.
ALTER TABLE user_reports
    MODIFY target_type ENUM('user','post','comment','club','ping','ping_message','route','event','event_message','dm_message','challenge','tour') NOT NULL;
