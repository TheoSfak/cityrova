-- 0042: "People in my city" as a post's audience, named reactions, grouped notifications

-- The city is the one the author had declared when posting: a later move does not carry old posts along.
ALTER TABLE posts
    MODIFY visibility ENUM('public','followers','buddies','private','club','city') NOT NULL DEFAULT 'followers',
    ADD COLUMN city_id INT UNSIGNED NULL AFTER visibility,
    ADD KEY idx_posts_city (city_id, id),
    ADD CONSTRAINT fk_posts_city FOREIGN KEY (city_id) REFERENCES cities (id) ON DELETE SET NULL;

-- Until now only the author saw who reacted. Reactions made before this, or by an app that does not say so, stay unnamed.
ALTER TABLE post_reactions
    ADD COLUMN named TINYINT(1) NOT NULL DEFAULT 0 AFTER reaction_type;

-- What a notification is about ("post_reaction:12"), so many of the same are shown as one.
ALTER TABLE notifications
    ADD COLUMN group_key VARCHAR(60) NULL AFTER payload_json,
    ADD KEY idx_notifications_group (user_id, group_key, id);

UPDATE notifications SET group_key = CONCAT(event_type, ':', JSON_VALUE(payload_json, '$.post_id'))
WHERE event_type IN ('post_reaction', 'post_comment') AND JSON_VALUE(payload_json, '$.post_id') IS NOT NULL;

UPDATE notifications SET group_key = CONCAT(event_type, ':', JSON_VALUE(payload_json, '$.session_id'))
WHERE event_type = 'walk_cheer' AND JSON_VALUE(payload_json, '$.session_id') IS NOT NULL;

-- Threads are one level deep: a reply to a reply belongs to the comment the thread started from.
UPDATE comments c JOIN comments p ON p.id = c.parent_comment_id SET c.parent_comment_id = p.parent_comment_id
WHERE p.parent_comment_id IS NOT NULL;

UPDATE comments c JOIN comments p ON p.id = c.parent_comment_id SET c.parent_comment_id = p.parent_comment_id
WHERE p.parent_comment_id IS NOT NULL;
