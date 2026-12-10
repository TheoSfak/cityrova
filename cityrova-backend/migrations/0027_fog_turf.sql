-- CITYROVA: fog of war and neighbourhood turf.
-- The fog is the person's own resolution-10 cells (user_heatmap_visits), private to them. A city is split
-- into neighbourhoods: the resolution-7 H3 cells (about 5 km², 343 resolution-10 cells each) around its
-- centre. Each month the walker who walked a neighbourhood most holds it, among those in the city ranking
-- (leaderboard_opt_in, shown only under its pseudonym), counting only the privacy-masked path.

-- The neighbourhood (resolution-7 parent) of each visited cell, filled in for older rows by 0028.
ALTER TABLE user_heatmap_visits
    ADD COLUMN area_cell_id BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER city_cell_id,
    ADD KEY idx_heatmap_user_area (user_id, area_cell_id),
    ADD KEY idx_heatmap_user_cell (user_id, h3_cell_id, visit_date),
    ADD KEY idx_heatmap_area_date (area_cell_id, visit_date);

-- A city's neighbourhoods, made the first time they are needed. label is the fallback name
-- (c = centre, n, ne, e, se, s, sw, w, nw, with ":2" and so on for a second one in that direction);
-- name, name_el and name_en come from OpenStreetMap's place labels when it has one inside.
CREATE TABLE city_districts (
    city_id INT UNSIGNED NOT NULL,
    area_cell_id BIGINT UNSIGNED NOT NULL,
    label VARCHAR(12) NOT NULL,
    name VARCHAR(120) NULL,
    name_el VARCHAR(120) NULL,
    name_en VARCHAR(120) NULL,
    center_lat DOUBLE NOT NULL,
    center_lng DOUBLE NOT NULL,
    distance_m INT UNSIGNED NOT NULL,
    PRIMARY KEY (city_id, area_cell_id),
    KEY idx_districts_area (area_cell_id),
    CONSTRAINT fk_districts_city FOREIGN KEY (city_id) REFERENCES cities (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- When a city's neighbourhoods were made and named.
CREATE TABLE explore_cities (
    city_id INT UNSIGNED NOT NULL,
    radius_m INT UNSIGNED NOT NULL,
    built_at DATETIME NOT NULL,
    names_at DATETIME NULL,
    PRIMARY KEY (city_id),
    CONSTRAINT fk_explore_city FOREIGN KEY (city_id) REFERENCES cities (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Who holds each neighbourhood in a month (local month of the walks), with their score: the cells they
-- walked there that month, counted once per walk. closed_at: the month ended and its points were paid.
CREATE TABLE turf_holds (
    area_cell_id BIGINT UNSIGNED NOT NULL,
    month CHAR(7) NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    score INT UNSIGNED NOT NULL,
    taken_at DATETIME NOT NULL,
    closed_at DATETIME NULL,
    PRIMARY KEY (area_cell_id, month),
    KEY idx_turf_user (user_id, month),
    CONSTRAINT fk_turf_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
