-- CITYROVA Phase 6: Heatmaps & Curated Routes
-- H3 cells (BIGINT UNSIGNED, computed by the PHP worker) for the private personal heatmap, the
-- k-anonymous city heatmap derived from it, and curated community routes for the cold-start map.

-- One row per walk and resolution-10 cell its accepted path passed through. Private to the owner.
-- city_cell_id is the resolution-9 parent used by the city heatmap; is_shareable says whether the
-- privacy-masked (shareable) path touches the cell: only those cells ever feed the city heatmap.
CREATE TABLE user_heatmap_visits (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    session_id BIGINT UNSIGNED NOT NULL,
    h3_cell_id BIGINT UNSIGNED NOT NULL,
    city_cell_id BIGINT UNSIGNED NOT NULL,
    visit_date DATE NOT NULL,
    visit_count SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    is_shareable TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_heatmap_session_cell (session_id, h3_cell_id),
    KEY idx_heatmap_user_date (user_id, visit_date),
    KEY idx_heatmap_city_cell (city_cell_id),
    CONSTRAINT fk_heatmap_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_heatmap_session FOREIGN KEY (session_id) REFERENCES walking_sessions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The public, derived dataset. Rebuilt from user_heatmap_visits by the 'heatmap.city' job; a cell is
-- publishable only with at least k distinct walkers, and only walks finished 24h+ before the run count.
-- period_type 'all' uses period_start 1970-01-01.
CREATE TABLE city_heatmap_aggregates (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    city_id INT UNSIGNED NOT NULL,
    h3_cell_id BIGINT UNSIGNED NOT NULL,
    period_type ENUM('month','all') NOT NULL,
    period_start DATE NOT NULL,
    distinct_user_count INT UNSIGNED NOT NULL,
    session_count INT UNSIGNED NOT NULL,
    activity_score DECIMAL(6,4) NOT NULL DEFAULT 0,
    is_publishable TINYINT(1) NOT NULL DEFAULT 0,
    published_at DATETIME NULL,
    computed_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_city_heatmap (city_id, period_type, period_start, h3_cell_id),
    KEY idx_city_heatmap_public (city_id, period_type, period_start, is_publishable),
    CONSTRAINT fk_city_heatmap_city FOREIGN KEY (city_id) REFERENCES cities (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Curated community routes. 'team' routes are drawn by admins from a GPX file (walking_routes row with
-- no session and no user); 'community' routes feature a walker's own published route as it stands.
CREATE TABLE curated_routes (
    route_id BIGINT UNSIGNED NOT NULL,
    source ENUM('team','community') NOT NULL,
    difficulty ENUM('easy','moderate','hard') NOT NULL DEFAULT 'easy',
    estimated_minutes SMALLINT UNSIGNED NULL,
    cover_media_id BIGINT UNSIGNED NULL,
    status ENUM('draft','published') NOT NULL DEFAULT 'draft',
    sort_order SMALLINT NOT NULL DEFAULT 0,
    created_by BIGINT UNSIGNED NULL,
    published_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (route_id),
    KEY idx_curated_status (status, sort_order),
    CONSTRAINT fk_curated_route FOREIGN KEY (route_id) REFERENCES walking_routes (id) ON DELETE CASCADE,
    CONSTRAINT fk_curated_cover FOREIGN KEY (cover_media_id) REFERENCES media_files (id) ON DELETE SET NULL,
    CONSTRAINT fk_curated_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE curated_route_photos (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    route_id BIGINT UNSIGNED NOT NULL,
    media_id BIGINT UNSIGNED NOT NULL,
    caption VARCHAR(200) NULL,
    sort_order SMALLINT NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_curated_photo (route_id, media_id),
    CONSTRAINT fk_curated_photo_route FOREIGN KEY (route_id) REFERENCES curated_routes (route_id) ON DELETE CASCADE,
    CONSTRAINT fk_curated_photo_media FOREIGN KEY (media_id) REFERENCES media_files (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Walkers can keep their walks out of the (anonymous, aggregated) city heatmap.
ALTER TABLE user_privacy_settings
    ADD COLUMN contribute_city_heatmap TINYINT(1) NOT NULL DEFAULT 1 AFTER allow_live_cheers;

ALTER TABLE media_files
    MODIFY purpose ENUM('post','avatar','cover','club','moment','event','chat','curated') NOT NULL DEFAULT 'post';

-- Small key/value store for scheduled work (e.g. when the city heatmap was last rebuilt).
CREATE TABLE system_state (
    state_key VARCHAR(64) NOT NULL,
    state_value VARCHAR(255) NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (state_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
