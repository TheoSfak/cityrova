-- Mission of the day and the city battle nudges.
-- from a pool measured from what a walk already records. One mission per person and local day, one re-draw.
-- The first validated walk that finishes after the draw, the same day, and meets it completes it.

CREATE TABLE user_missions (
    user_id BIGINT UNSIGNED NOT NULL,
    local_day DATE NOT NULL,
    code VARCHAR(20) NOT NULL,
    rerolls TINYINT UNSIGNED NOT NULL DEFAULT 0,
    drawn_at DATETIME NOT NULL,
    completed_at DATETIME NULL,
    session_id BIGINT UNSIGNED NULL,
    PRIMARY KEY (user_id, local_day),
    CONSTRAINT fk_user_missions_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The city battle's nudges ("Τα Χανιά είναι 3 χλμ μπροστά!") can be turned off in Settings (on by default).
ALTER TABLE user_privacy_settings
    ADD COLUMN city_battle_nudges TINYINT(1) NOT NULL DEFAULT 1 AFTER monthly_recap;
