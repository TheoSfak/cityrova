-- CITYROVA Phase 2: Social Core
-- media, social graph (follow / block / mute), posts + reactions + comments, walking clubs,
-- spontaneous walk pings, reports + moderation, notifications, push devices, data exports.

CREATE TABLE media_files (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    owner_user_id BIGINT UNSIGNED NOT NULL,
    storage_key CHAR(32) NOT NULL,
    purpose ENUM('post','avatar','cover','club','moment','event','chat') NOT NULL DEFAULT 'post',
    status ENUM('processing','ready','failed') NOT NULL DEFAULT 'processing',
    mime_type VARCHAR(50) NOT NULL,
    original_mime VARCHAR(50) NOT NULL,
    file_size_bytes INT UNSIGNED NOT NULL DEFAULT 0,
    width SMALLINT UNSIGNED NULL,
    height SMALLINT UNSIGNED NULL,
    exif_stripped TINYINT(1) NOT NULL DEFAULT 0,
    visibility ENUM('public','restricted') NOT NULL DEFAULT 'restricted',
    created_at DATETIME NOT NULL,
    deleted_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_media_key (storage_key),
    KEY idx_media_owner (owner_user_id, created_at),
    CONSTRAINT fk_media_owner FOREIGN KEY (owner_user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE user_profiles
    ADD CONSTRAINT fk_profiles_avatar FOREIGN KEY (avatar_media_id) REFERENCES media_files (id) ON DELETE SET NULL,
    ADD CONSTRAINT fk_profiles_cover FOREIGN KEY (cover_media_id) REFERENCES media_files (id) ON DELETE SET NULL;

-- Mutual accepted follows = Walking Buddies
CREATE TABLE user_follows (
    follower_user_id BIGINT UNSIGNED NOT NULL,
    followed_user_id BIGINT UNSIGNED NOT NULL,
    status ENUM('pending','accepted') NOT NULL,
    created_at DATETIME NOT NULL,
    accepted_at DATETIME NULL,
    PRIMARY KEY (follower_user_id, followed_user_id),
    KEY idx_follows_followed (followed_user_id, status),
    CONSTRAINT fk_follows_follower FOREIGN KEY (follower_user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_follows_followed FOREIGN KEY (followed_user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_blocks (
    blocker_user_id BIGINT UNSIGNED NOT NULL,
    blocked_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (blocker_user_id, blocked_user_id),
    KEY idx_blocks_blocked (blocked_user_id),
    CONSTRAINT fk_blocks_blocker FOREIGN KEY (blocker_user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_blocks_blocked FOREIGN KEY (blocked_user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_mutes (
    muter_user_id BIGINT UNSIGNED NOT NULL,
    muted_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (muter_user_id, muted_user_id),
    CONSTRAINT fk_mutes_muter FOREIGN KEY (muter_user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_mutes_muted FOREIGN KEY (muted_user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE walking_clubs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    slug VARCHAR(90) NOT NULL,
    name VARCHAR(80) NOT NULL,
    description VARCHAR(1000) NULL,
    city_id INT UNSIGNED NOT NULL,
    creator_user_id BIGINT UNSIGNED NULL,
    avatar_media_id BIGINT UNSIGNED NULL,
    visibility ENUM('public','private') NOT NULL DEFAULT 'public',
    status ENUM('active','archived','removed') NOT NULL DEFAULT 'active',
    member_count INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_clubs_slug (slug),
    KEY idx_clubs_city (city_id, status, member_count),
    CONSTRAINT fk_clubs_city FOREIGN KEY (city_id) REFERENCES cities (id),
    CONSTRAINT fk_clubs_creator FOREIGN KEY (creator_user_id) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_clubs_avatar FOREIGN KEY (avatar_media_id) REFERENCES media_files (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE walking_club_members (
    club_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    role ENUM('admin','moderator','member') NOT NULL DEFAULT 'member',
    status ENUM('active','pending','banned') NOT NULL DEFAULT 'active',
    requested_at DATETIME NOT NULL,
    joined_at DATETIME NULL,
    PRIMARY KEY (club_id, user_id),
    KEY idx_club_members_user (user_id, status),
    KEY idx_club_members_status (club_id, status, role),
    CONSTRAINT fk_club_members_club FOREIGN KEY (club_id) REFERENCES walking_clubs (id) ON DELETE CASCADE,
    CONSTRAINT fk_club_members_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE posts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    club_id BIGINT UNSIGNED NULL,
    post_type ENUM('photo','text','route','co_walk','walk_invitation','club_announcement','achievement') NOT NULL DEFAULT 'text',
    text_content TEXT NULL,
    route_id BIGINT UNSIGNED NULL,
    walk_event_id BIGINT UNSIGNED NULL,
    visibility ENUM('public','followers','buddies','private','club') NOT NULL DEFAULT 'followers',
    moderation_status ENUM('visible','flagged','removed') NOT NULL DEFAULT 'visible',
    comment_count INT UNSIGNED NOT NULL DEFAULT 0,
    reaction_count INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    deleted_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_posts_user (user_id, id),
    KEY idx_posts_club (club_id, id),
    KEY idx_posts_visibility (visibility, id),
    CONSTRAINT fk_posts_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_posts_club FOREIGN KEY (club_id) REFERENCES walking_clubs (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE post_media (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    post_id BIGINT UNSIGNED NOT NULL,
    media_id BIGINT UNSIGNED NOT NULL,
    sort_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_post_media (post_id, media_id),
    CONSTRAINT fk_post_media_post FOREIGN KEY (post_id) REFERENCES posts (id) ON DELETE CASCADE,
    CONSTRAINT fk_post_media_media FOREIGN KEY (media_id) REFERENCES media_files (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE post_reactions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    post_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    reaction_type ENUM('like','kudos','fire','heart') NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_reaction (post_id, user_id),
    KEY idx_reactions_user (user_id),
    CONSTRAINT fk_reactions_post FOREIGN KEY (post_id) REFERENCES posts (id) ON DELETE CASCADE,
    CONSTRAINT fk_reactions_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE comments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    post_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    parent_comment_id BIGINT UNSIGNED NULL,
    body VARCHAR(1000) NOT NULL,
    moderation_status ENUM('visible','flagged','removed') NOT NULL DEFAULT 'visible',
    created_at DATETIME NOT NULL,
    deleted_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_comments_post (post_id, id),
    KEY idx_comments_user (user_id),
    CONSTRAINT fk_comments_post FOREIGN KEY (post_id) REFERENCES posts (id) ON DELETE CASCADE,
    CONSTRAINT fk_comments_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_comments_parent FOREIGN KEY (parent_comment_id) REFERENCES comments (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE saved_posts (
    user_id BIGINT UNSIGNED NOT NULL,
    post_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (user_id, post_id),
    CONSTRAINT fk_saved_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_saved_post FOREIGN KEY (post_id) REFERENCES posts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- «Πάμε μια βόλτα;» – visible to Walking Buddies only, area label instead of an exact address.
CREATE TABLE walk_pings (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    city_id INT UNSIGNED NULL,
    area_label VARCHAR(80) NULL,
    message VARCHAR(200) NOT NULL,
    starts_at DATETIME NULL,
    expires_at DATETIME NOT NULL,
    status ENUM('active','cancelled','expired','removed') NOT NULL DEFAULT 'active',
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_pings_user (user_id, status),
    KEY idx_pings_active (status, expires_at),
    CONSTRAINT fk_pings_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_pings_city FOREIGN KEY (city_id) REFERENCES cities (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE walk_ping_responses (
    ping_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    status ENUM('in','maybe') NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (ping_id, user_id),
    KEY idx_ping_responses_user (user_id),
    CONSTRAINT fk_ping_responses_ping FOREIGN KEY (ping_id) REFERENCES walk_pings (id) ON DELETE CASCADE,
    CONSTRAINT fk_ping_responses_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE walk_ping_messages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    ping_id BIGINT UNSIGNED NOT NULL,
    sender_user_id BIGINT UNSIGNED NOT NULL,
    body VARCHAR(500) NOT NULL,
    created_at DATETIME NOT NULL,
    deleted_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_ping_messages (ping_id, id),
    CONSTRAINT fk_ping_messages_ping FOREIGN KEY (ping_id) REFERENCES walk_pings (id) ON DELETE CASCADE,
    CONSTRAINT fk_ping_messages_user FOREIGN KEY (sender_user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_reports (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    reporter_user_id BIGINT UNSIGNED NULL,
    target_type ENUM('user','post','comment','club','ping','ping_message','route','event','event_message') NOT NULL,
    target_id BIGINT UNSIGNED NOT NULL,
    target_user_id BIGINT UNSIGNED NULL,
    reason ENUM('spam','harassment','hate','violence','nudity','unsafe_location','impersonation','underage','other') NOT NULL,
    details VARCHAR(1000) NULL,
    status ENUM('open','actioned','dismissed') NOT NULL DEFAULT 'open',
    created_at DATETIME NOT NULL,
    resolved_at DATETIME NULL,
    resolved_by BIGINT UNSIGNED NULL,
    PRIMARY KEY (id),
    KEY idx_reports_status (status, id),
    KEY idx_reports_target (target_type, target_id, status),
    KEY idx_reports_reporter (reporter_user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE moderation_actions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    report_id BIGINT UNSIGNED NULL,
    moderator_user_id BIGINT UNSIGNED NOT NULL,
    action ENUM('dismiss','remove_content','restore_content','suspend_user') NOT NULL,
    target_type VARCHAR(30) NOT NULL,
    target_id BIGINT UNSIGNED NOT NULL,
    note VARCHAR(500) NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_moderation_target (target_type, target_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE notifications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    event_type VARCHAR(40) NOT NULL,
    actor_user_id BIGINT UNSIGNED NULL,
    payload_json TEXT NULL,
    read_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_notifications_user (user_id, id),
    KEY idx_notifications_unread (user_id, read_at),
    CONSTRAINT fk_notifications_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE notification_devices (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    platform ENUM('android','ios','web') NOT NULL DEFAULT 'android',
    push_token VARCHAR(255) NOT NULL,
    created_at DATETIME NOT NULL,
    last_seen_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_device_token (push_token),
    KEY idx_devices_user (user_id),
    CONSTRAINT fk_devices_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE data_exports (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    status ENUM('pending','ready','failed','expired') NOT NULL DEFAULT 'pending',
    token_hash CHAR(64) NULL,
    file_key CHAR(32) NULL,
    requested_at DATETIME NOT NULL,
    ready_at DATETIME NULL,
    expires_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_exports_token (token_hash),
    KEY idx_exports_user (user_id, requested_at),
    CONSTRAINT fk_exports_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
