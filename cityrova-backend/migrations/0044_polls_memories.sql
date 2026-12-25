-- 0044: polls, hearts on comments, memories

CREATE TABLE polls (
    post_id BIGINT UNSIGNED NOT NULL,
    ends_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (post_id),
    CONSTRAINT fk_polls_post FOREIGN KEY (post_id) REFERENCES posts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE poll_options (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    post_id BIGINT UNSIGNED NOT NULL,
    label VARCHAR(80) NOT NULL,
    sort_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_poll_options_post (post_id, sort_order),
    CONSTRAINT fk_poll_options_poll FOREIGN KEY (post_id) REFERENCES polls (post_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One vote per person. Who voted for what is never shown to anyone.
CREATE TABLE poll_votes (
    post_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    option_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (post_id, user_id),
    KEY idx_poll_votes_option (option_id),
    KEY idx_poll_votes_user (user_id),
    CONSTRAINT fk_poll_votes_poll FOREIGN KEY (post_id) REFERENCES polls (post_id) ON DELETE CASCADE,
    CONSTRAINT fk_poll_votes_option FOREIGN KEY (option_id) REFERENCES poll_options (id) ON DELETE CASCADE,
    CONSTRAINT fk_poll_votes_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE comment_reactions (
    comment_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (comment_id, user_id),
    KEY idx_comment_reactions_user (user_id),
    CONSTRAINT fk_comment_reactions_comment FOREIGN KEY (comment_id) REFERENCES comments (id) ON DELETE CASCADE,
    CONSTRAINT fk_comment_reactions_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE comments
    ADD COLUMN reaction_count INT UNSIGNED NOT NULL DEFAULT 0 AFTER moderation_status;

ALTER TABLE user_privacy_settings
    ADD COLUMN show_memories TINYINT(1) NOT NULL DEFAULT 1;
