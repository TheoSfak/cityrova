-- City leaderboard: monthly top 20 per city on its public page, only for walkers who opted in,
-- shown under a pseudonym (never the name or username), with the month's kilometres and points.

ALTER TABLE user_privacy_settings
    ADD COLUMN leaderboard_opt_in TINYINT(1) NOT NULL DEFAULT 0 AFTER show_achievements,
    ADD COLUMN leaderboard_name VARCHAR(20) NULL AFTER leaderboard_opt_in,
    ADD UNIQUE KEY uq_privacy_leaderboard_name (leaderboard_name);

-- The top 3 of each city for each finished month, written once at the start of the next month
-- (only for cities that had enough walkers in the ranking). Feeds the "City ambassador" achievement.
CREATE TABLE city_leaderboard_winners (
    city_id INT UNSIGNED NOT NULL,
    month CHAR(7) NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    `rank` TINYINT UNSIGNED NOT NULL,
    distance_meters INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (city_id, month, `rank`),
    KEY idx_winners_user (user_id),
    CONSTRAINT fk_winners_city FOREIGN KEY (city_id) REFERENCES cities (id) ON DELETE CASCADE,
    CONSTRAINT fk_winners_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
