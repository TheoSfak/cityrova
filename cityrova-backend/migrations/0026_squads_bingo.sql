-- Squads ("Παρέες"): 2 to 5 Walking Buddies with one shared weekly goal. Every member's validated walks
-- of the week add up; the week is met when the pooled distance reaches the goal and everyone who was in
-- the squad when the week began walked at least once. Weeks met in a row are the squad's streak; one
-- rest week a month keeps a streak alive through a bad week. Members see each other's weekly kilometres
-- and whether they walked, never routes, places or times.

CREATE TABLE squads (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    owner_user_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(40) NOT NULL,
    emoji VARCHAR(16) NOT NULL,
    weekly_goal_meters INT UNSIGNED NOT NULL,
    -- Weeks run Monday 00:00 to Monday 00:00 in this zone (the creator's city's, fixed at creation).
    timezone VARCHAR(40) NOT NULL,
    best_streak_weeks SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    status ENUM('active','archived') NOT NULL DEFAULT 'active',
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_squads_owner (owner_user_id),
    KEY idx_squads_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE squad_members (
    squad_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    status ENUM('invited','active') NOT NULL,
    invited_by_user_id BIGINT UNSIGNED NULL,
    joined_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (squad_id, user_id),
    KEY idx_squad_members_user (user_id, status),
    CONSTRAINT fk_squad_members_squad FOREIGN KEY (squad_id) REFERENCES squads (id) ON DELETE CASCADE,
    CONSTRAINT fk_squad_members_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per squad and week once anything happened in it (or it was closed). goal_meters is the goal
-- that week started with: a new goal applies from the next week.
CREATE TABLE squad_weeks (
    squad_id BIGINT UNSIGNED NOT NULL,
    week_start DATE NOT NULL,
    goal_meters INT UNSIGNED NOT NULL,
    meters INT UNSIGNED NOT NULL DEFAULT 0,
    result ENUM('open','met','rested','missed') NOT NULL DEFAULT 'open',
    met_at DATETIME NULL,
    closed_at DATETIME NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (squad_id, week_start),
    KEY idx_squad_weeks_open (result, week_start),
    CONSTRAINT fk_squad_weeks_squad FOREIGN KEY (squad_id) REFERENCES squads (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Who walked in a week the squad met: the person's own squad record (achievements count these).
CREATE TABLE squad_week_credits (
    squad_id BIGINT UNSIGNED NOT NULL,
    week_start DATE NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (squad_id, week_start, user_id),
    KEY idx_squad_credits_user (user_id, week_start),
    CONSTRAINT fk_squad_credits_squad FOREIGN KEY (squad_id) REFERENCES squads (id) ON DELETE CASCADE,
    CONSTRAINT fk_squad_credits_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- "👋 Πάμε;": one nudge a day from one member to another who has not walked this week.
CREATE TABLE squad_nudges (
    squad_id BIGINT UNSIGNED NOT NULL,
    from_user_id BIGINT UNSIGNED NOT NULL,
    to_user_id BIGINT UNSIGNED NOT NULL,
    local_day DATE NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (squad_id, from_user_id, to_user_id, local_day),
    KEY idx_squad_nudges_to (to_user_id),
    CONSTRAINT fk_squad_nudges_squad FOREIGN KEY (squad_id) REFERENCES squads (id) ON DELETE CASCADE,
    CONSTRAINT fk_squad_nudges_from FOREIGN KEY (from_user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_squad_nudges_to FOREIGN KEY (to_user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Weekly bingo: everyone gets the same 3×3 card each week (Monday to Sunday in their city's time zone),
-- nine small tasks the app can already measure. One row per person and week once they have a card:
-- which squares are done, which lines, the full card, and what the app has celebrated already.
CREATE TABLE bingo_cards (
    user_id BIGINT UNSIGNED NOT NULL,
    week_start DATE NOT NULL,
    done_mask SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    lines_mask TINYINT UNSIGNED NOT NULL DEFAULT 0,
    full_at DATETIME NULL,
    seen_lines_mask TINYINT UNSIGNED NOT NULL DEFAULT 0,
    seen_full TINYINT(1) NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (user_id, week_start),
    KEY idx_bingo_week (week_start),
    CONSTRAINT fk_bingo_cards_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Walking Buddies see how many squares and lines someone has this week (never which ones), unless
-- the person turns it off.
ALTER TABLE user_privacy_settings
    ADD COLUMN bingo_buddies TINYINT(1) NOT NULL DEFAULT 1 AFTER monthly_recap;
