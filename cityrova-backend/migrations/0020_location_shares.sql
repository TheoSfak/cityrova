-- Stage B: "Show where I am" outside a recorded walk. A person shares their position with chosen
-- Walking Buddies for a set time, or with the people of a walk invite until they meet.

-- One row per owner and viewer. ping_id is set when the share belongs to a walk invite's meet-up.
CREATE TABLE location_shares (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    owner_user_id BIGINT UNSIGNED NOT NULL,
    viewer_user_id BIGINT UNSIGNED NOT NULL,
    ping_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    ended_at DATETIME NULL,
    -- stopped | dismissed | expired | blocked | met | ping_closed
    ended_reason VARCHAR(16) NULL,
    last_viewed_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_loc_share_viewer (viewer_user_id, ended_at, expires_at),
    KEY idx_loc_share_owner (owner_user_id, ended_at, expires_at),
    KEY idx_loc_share_ping (ping_id),
    CONSTRAINT fk_loc_share_owner FOREIGN KEY (owner_user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_loc_share_viewer FOREIGN KEY (viewer_user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_loc_share_ping FOREIGN KEY (ping_id) REFERENCES walk_pings (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The latest position the phone sent while sharing: one row per person, overwritten each time,
-- and deleted as soon as that person shares with nobody. No history is kept.
CREATE TABLE user_positions (
    user_id BIGINT UNSIGNED NOT NULL,
    latitude DOUBLE NOT NULL,
    longitude DOUBLE NOT NULL,
    accuracy_m SMALLINT UNSIGNED NULL,
    recorded_at DATETIME NOT NULL,
    PRIMARY KEY (user_id),
    CONSTRAINT fk_user_positions_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
