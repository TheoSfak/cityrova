-- 0046: «Πάμε βόλτα;» to some buddies: a ping with is_group is seen only by its author and the people in
-- walk_ping_invitees. The mark is on the ping itself, so it never opens to all buddies when its people are gone.

ALTER TABLE walk_pings
    ADD COLUMN is_group TINYINT(1) NOT NULL DEFAULT 0 AFTER invitee_user_id;

CREATE TABLE walk_ping_invitees (
    ping_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (ping_id, user_id),
    KEY idx_ping_invitees_user (user_id),
    CONSTRAINT fk_ping_invitees_ping FOREIGN KEY (ping_id) REFERENCES walk_pings (id) ON DELETE CASCADE,
    CONSTRAINT fk_ping_invitees_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
