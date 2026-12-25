-- 0043: the recap of a group walk, "I'd come again", mentions, places and the week's photo theme on posts

ALTER TABLE posts
    MODIFY post_type ENUM('photo','text','route','co_walk','walk_invitation','club_announcement','achievement','walk_recap') NOT NULL DEFAULT 'text',
    ADD COLUMN place_id INT UNSIGNED NULL AFTER walk_event_id,
    ADD COLUMN theme_week CHAR(8) NULL AFTER place_id,
    ADD KEY idx_posts_place (place_id, id),
    ADD KEY idx_posts_theme (theme_week, id),
    ADD CONSTRAINT fk_posts_place FOREIGN KEY (place_id) REFERENCES city_places (id) ON DELETE SET NULL;

-- show_name: may the walk's recap name me? NULL = not answered, which counts as no.
ALTER TABLE walk_event_participants
    ADD COLUMN show_name TINYINT(1) NULL AFTER thanked_organizer,
    ADD COLUMN wants_again TINYINT(1) NOT NULL DEFAULT 0 AFTER show_name;

-- Only the person who added a photo may put it in the recap.
ALTER TABLE walk_event_album
    ADD COLUMN in_recap TINYINT(1) NOT NULL DEFAULT 0 AFTER caption;

CREATE TABLE mentions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    post_id BIGINT UNSIGNED NOT NULL,
    comment_id BIGINT UNSIGNED NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_mentions_post (post_id, comment_id),
    KEY idx_mentions_user (user_id),
    CONSTRAINT fk_mentions_post FOREIGN KEY (post_id) REFERENCES posts (id) ON DELETE CASCADE,
    CONSTRAINT fk_mentions_comment FOREIGN KEY (comment_id) REFERENCES comments (id) ON DELETE CASCADE,
    CONSTRAINT fk_mentions_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
