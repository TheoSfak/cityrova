-- Place cards: landmarks from OpenStreetMap inside a city's neighbourhoods that a walk unlocks into the
-- person's private album. Rare cards are the ones with a Wikipedia article, whose summary is their story.

CREATE TABLE city_places (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    city_id INT UNSIGNED NOT NULL,
    osm_type CHAR(1) NOT NULL,
    osm_id BIGINT UNSIGNED NOT NULL,
    kind VARCHAR(16) NOT NULL,
    name VARCHAR(120) NOT NULL,
    name_el VARCHAR(120) NULL,
    name_en VARCHAR(120) NULL,
    lat DECIMAL(9,6) NOT NULL,
    lng DECIMAL(9,6) NOT NULL,
    area_cell_id BIGINT UNSIGNED NOT NULL,
    rare TINYINT(1) NOT NULL DEFAULT 0,
    wikipedia VARCHAR(200) NULL,
    story_el TEXT NULL,
    story_en TEXT NULL,
    source_el VARCHAR(300) NULL,
    source_en VARCHAR(300) NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_city_places_osm (city_id, osm_type, osm_id),
    KEY idx_city_places_lat (lat, lng),
    KEY idx_city_places_area (area_cell_id),
    CONSTRAINT fk_city_places_city FOREIGN KEY (city_id) REFERENCES cities (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_place_cards (
    user_id BIGINT UNSIGNED NOT NULL,
    place_id INT UNSIGNED NOT NULL,
    session_id BIGINT UNSIGNED NULL,
    unlocked_at DATETIME NOT NULL,
    PRIMARY KEY (user_id, place_id),
    KEY idx_place_cards_place (place_id),
    KEY idx_place_cards_user_date (user_id, unlocked_at),
    CONSTRAINT fk_place_cards_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_place_cards_place FOREIGN KEY (place_id) REFERENCES city_places (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE explore_cities
    ADD COLUMN places_at DATETIME NULL AFTER names_at,
    ADD COLUMN stories_at DATETIME NULL AFTER places_at;
