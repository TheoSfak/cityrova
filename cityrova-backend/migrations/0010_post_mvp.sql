-- Phase 8: English localization, Direct Messages, Live Location Sharing, Challenges.

-- The language emails and pushes are written in: the app's language at its last API call,
-- or the site's at sign-up.
ALTER TABLE users
    ADD COLUMN locale ENUM('el','en') NOT NULL DEFAULT 'el' AFTER status;

-- Who may start or continue a direct conversation with me. "following" = people I follow.
ALTER TABLE user_privacy_settings
    MODIFY allow_messages_from ENUM('buddies','following','nobody') NOT NULL DEFAULT 'buddies';

ALTER TABLE media_files
    MODIFY purpose ENUM('post','avatar','cover','club','moment','event','chat','curated','dm') NOT NULL DEFAULT 'post';

ALTER TABLE user_reports
    MODIFY target_type ENUM('user','post','comment','club','ping','ping_message','route','event','event_message','dm_message','challenge') NOT NULL;

-- ------------------------------------------------------------------ Direct Messages
-- One conversation per pair of people (user_low_id < user_high_id).
CREATE TABLE dm_conversations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_low_id BIGINT UNSIGNED NOT NULL,
    user_high_id BIGINT UNSIGNED NOT NULL,
    last_message_id BIGINT UNSIGNED NULL,
    last_message_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_dm_pair (user_low_id, user_high_id),
    KEY idx_dm_high (user_high_id),
    CONSTRAINT fk_dm_low FOREIGN KEY (user_low_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_dm_high FOREIGN KEY (user_high_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Each side's own state: what they have read, whether they are looking at it (for push),
-- whether they muted it, and up to which message they cleared it from their inbox.
CREATE TABLE dm_members (
    conversation_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    last_read_message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    cleared_through_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    muted TINYINT(1) NOT NULL DEFAULT 0,
    last_polled_at DATETIME NULL,
    PRIMARY KEY (conversation_id, user_id),
    KEY idx_dm_members_user (user_id),
    CONSTRAINT fk_dm_members_conv FOREIGN KEY (conversation_id) REFERENCES dm_conversations (id) ON DELETE CASCADE,
    CONSTRAINT fk_dm_members_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE dm_messages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    conversation_id BIGINT UNSIGNED NOT NULL,
    sender_user_id BIGINT UNSIGNED NOT NULL,
    body VARCHAR(2000) NULL,
    media_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    deleted_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_dm_messages_conv (conversation_id, id),
    KEY idx_dm_messages_sender (sender_user_id),
    CONSTRAINT fk_dm_messages_conv FOREIGN KEY (conversation_id) REFERENCES dm_conversations (id) ON DELETE CASCADE,
    CONSTRAINT fk_dm_messages_sender FOREIGN KEY (sender_user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_dm_messages_media FOREIGN KEY (media_id) REFERENCES media_files (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------ Live Location Sharing
-- Opt-in per walk and per buddy. The position itself is never stored here: viewers get the
-- walk's latest uploaded point, rounded, and nothing while the walker is inside a privacy zone.
CREATE TABLE live_location_shares (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    session_id BIGINT UNSIGNED NOT NULL,
    owner_user_id BIGINT UNSIGNED NOT NULL,
    viewer_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    ended_at DATETIME NULL,
    last_viewed_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_live_share (session_id, viewer_user_id),
    KEY idx_live_share_viewer (viewer_user_id, ended_at),
    KEY idx_live_share_owner (owner_user_id, ended_at),
    CONSTRAINT fk_live_share_session FOREIGN KEY (session_id) REFERENCES walking_sessions (id) ON DELETE CASCADE,
    CONSTRAINT fk_live_share_owner FOREIGN KEY (owner_user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_live_share_viewer FOREIGN KEY (viewer_user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------ Challenges
-- official: set by the CITYROVA team, open to everyone (optionally one city's walks only).
-- club: set by a club's admins, for its members. buddies: set by anyone, for the buddies they invite.
-- Progress counts only completed walks that passed validation, inside the challenge's dates.
CREATE TABLE challenges (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    kind ENUM('official','club','buddies') NOT NULL,
    creator_user_id BIGINT UNSIGNED NULL,
    club_id BIGINT UNSIGNED NULL,
    city_id INT UNSIGNED NULL,
    title VARCHAR(120) NOT NULL,
    description VARCHAR(1000) NULL,
    metric ENUM('distance','walks','active_minutes','active_days','streak_days') NOT NULL,
    goal_value INT UNSIGNED NOT NULL,
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    status ENUM('active','cancelled','removed') NOT NULL DEFAULT 'active',
    participant_count INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_challenges_kind (kind, status, ends_at),
    KEY idx_challenges_club (club_id, status),
    KEY idx_challenges_creator (creator_user_id),
    CONSTRAINT fk_challenges_creator FOREIGN KEY (creator_user_id) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_challenges_club FOREIGN KEY (club_id) REFERENCES walking_clubs (id) ON DELETE CASCADE,
    CONSTRAINT fk_challenges_city FOREIGN KEY (city_id) REFERENCES cities (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE challenge_participants (
    challenge_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    status ENUM('invited','joined') NOT NULL,
    invited_by_user_id BIGINT UNSIGNED NULL,
    show_on_leaderboard TINYINT(1) NOT NULL DEFAULT 1,
    progress_value INT UNSIGNED NOT NULL DEFAULT 0,
    completed_at DATETIME NULL,
    joined_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (challenge_id, user_id),
    KEY idx_challenge_part_user (user_id, status),
    KEY idx_challenge_board (challenge_id, status, progress_value),
    CONSTRAINT fk_challenge_part_challenge FOREIGN KEY (challenge_id) REFERENCES challenges (id) ON DELETE CASCADE,
    CONSTRAINT fk_challenge_part_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_challenge_part_inviter FOREIGN KEY (invited_by_user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
