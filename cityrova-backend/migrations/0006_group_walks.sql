-- CITYROVA Phase 3: Group Walks & MVP Event Chat
-- walk events with join/approval, the per-event group chat (smart polling + FCM),
-- the after-party photo album and push delivery bookkeeping.

CREATE TABLE walk_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    slug VARCHAR(120) NOT NULL,
    organizer_user_id BIGINT UNSIGNED NOT NULL,
    club_id BIGINT UNSIGNED NULL,
    title VARCHAR(100) NOT NULL,
    description VARCHAR(2000) NULL,
    city_id INT UNSIGNED NOT NULL,
    visibility ENUM('public','buddies','private','club') NOT NULL DEFAULT 'public',
    status ENUM('scheduled','cancelled','completed','removed') NOT NULL DEFAULT 'scheduled',
    -- A public place (café, square, landmark) – never a home. Coordinates go to approved participants only.
    meeting_point_label VARCHAR(120) NOT NULL,
    meeting_lat DECIMAL(9,6) NOT NULL,
    meeting_lng DECIMAL(9,6) NOT NULL,
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    expected_duration_minutes SMALLINT UNSIGNED NOT NULL,
    expected_distance_meters INT UNSIGNED NULL,
    pace ENUM('relaxed','moderate','brisk') NOT NULL DEFAULT 'moderate',
    max_participants SMALLINT UNSIGNED NULL,
    requires_approval TINYINT(1) NOT NULL DEFAULT 0,
    route_id BIGINT UNSIGNED NULL,
    participant_count INT UNSIGNED NOT NULL DEFAULT 0,
    chat_closes_at DATETIME NOT NULL,
    reminder_sent_at DATETIME NULL,
    cancelled_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_events_slug (slug),
    KEY idx_events_city_time (city_id, status, starts_at),
    KEY idx_events_organizer (organizer_user_id, starts_at),
    KEY idx_events_club (club_id, starts_at),
    KEY idx_events_status_time (status, starts_at),
    CONSTRAINT fk_events_organizer FOREIGN KEY (organizer_user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_events_club FOREIGN KEY (club_id) REFERENCES walking_clubs (id) ON DELETE SET NULL,
    CONSTRAINT fk_events_city FOREIGN KEY (city_id) REFERENCES cities (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The organizer is a participant too (role organizer, status going), which keeps chat/album rules uniform.
CREATE TABLE walk_event_participants (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    role ENUM('organizer','participant') NOT NULL DEFAULT 'participant',
    status ENUM('going','pending','invited','declined','left','removed') NOT NULL,
    thanked_organizer TINYINT(1) NOT NULL DEFAULT 0,
    safety_ack_at DATETIME NULL,
    last_read_message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    last_polled_at DATETIME NULL,
    requested_at DATETIME NOT NULL,
    decided_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_event_participant (event_id, user_id),
    KEY idx_event_participants_user (user_id, status),
    KEY idx_event_participants_status (event_id, status),
    CONSTRAINT fk_event_participants_event FOREIGN KEY (event_id) REFERENCES walk_events (id) ON DELETE CASCADE,
    CONSTRAINT fk_event_participants_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE walk_event_messages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_id BIGINT UNSIGNED NOT NULL,
    sender_user_id BIGINT UNSIGNED NOT NULL,
    body VARCHAR(1000) NULL,
    media_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    deleted_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_event_messages (event_id, id),
    KEY idx_event_messages_sender (sender_user_id),
    CONSTRAINT fk_event_messages_event FOREIGN KEY (event_id) REFERENCES walk_events (id) ON DELETE CASCADE,
    CONSTRAINT fk_event_messages_sender FOREIGN KEY (sender_user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_event_messages_media FOREIGN KEY (media_id) REFERENCES media_files (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE walk_event_album (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    media_id BIGINT UNSIGNED NOT NULL,
    caption VARCHAR(300) NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_event_album_media (media_id),
    KEY idx_event_album (event_id, id),
    KEY idx_event_album_user (user_id),
    CONSTRAINT fk_event_album_event FOREIGN KEY (event_id) REFERENCES walk_events (id) ON DELETE CASCADE,
    CONSTRAINT fk_event_album_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_event_album_media FOREIGN KEY (media_id) REFERENCES media_files (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE posts
    ADD KEY idx_posts_walk_event (walk_event_id),
    ADD CONSTRAINT fk_posts_walk_event FOREIGN KEY (walk_event_id) REFERENCES walk_events (id) ON DELETE SET NULL;

ALTER TABLE notifications
    ADD COLUMN pushed_at DATETIME NULL AFTER read_at;
