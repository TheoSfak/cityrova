-- Phase 9 step 9: points and achievements (spec §4.8, §6.6).

-- Append-only: the code only ever inserts. A row is written once per event (idempotency_key is
-- unique) and carries the points actually credited after the daily cap, possibly 0, so the event
-- still counts for achievements. local_day is the Athens calendar day the cap applies to.
-- Rows are deleted only with the person's account (GDPR erasure).
CREATE TABLE points_ledger (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    source_type VARCHAR(30) NOT NULL,
    source_id BIGINT UNSIGNED NULL,
    points_delta INT NOT NULL,
    reason_code VARCHAR(40) NOT NULL,
    idempotency_key VARCHAR(120) NOT NULL,
    local_day DATE NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_points_idempotency (idempotency_key),
    KEY idx_points_user (user_id, id),
    KEY idx_points_cap (user_id, reason_code, local_day),
    CONSTRAINT fk_points_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Unlocked once, never taken back. post_id: the Achievement post, when the person shared one.
CREATE TABLE user_achievements (
    user_id BIGINT UNSIGNED NOT NULL,
    code VARCHAR(30) NOT NULL,
    unlocked_at DATETIME NOT NULL,
    post_id BIGINT UNSIGNED NULL,
    PRIMARY KEY (user_id, code),
    CONSTRAINT fk_achievements_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_achievements_post FOREIGN KEY (post_id) REFERENCES posts (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Achievements on the profile for others: off by default (privacy by default). Points are never shown to others.
ALTER TABLE user_privacy_settings
    ADD COLUMN show_achievements TINYINT(1) NOT NULL DEFAULT 0 AFTER contribute_city_heatmap;

ALTER TABLE posts
    ADD COLUMN achievement_code VARCHAR(30) NULL AFTER walk_event_id;
