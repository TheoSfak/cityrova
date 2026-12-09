-- «Πάμε βόλτα;» to one person: a ping with an invitee is seen only by its author and the invitee, and
-- the invitee may chat at once, without answering first.
ALTER TABLE walk_pings
    ADD COLUMN invitee_user_id BIGINT UNSIGNED NULL AFTER user_id,
    ADD KEY idx_pings_invitee (invitee_user_id, status, expires_at),
    ADD CONSTRAINT fk_pings_invitee FOREIGN KEY (invitee_user_id) REFERENCES users (id) ON DELETE CASCADE;

-- Who is looking at a ping's chat right now (polled in the last seconds) and what they have read, so a
-- push about a new message goes only to the people who are not on the chat screen.
CREATE TABLE walk_ping_reads (
    ping_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    last_read_message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    last_polled_at DATETIME NULL,
    PRIMARY KEY (ping_id, user_id),
    KEY idx_ping_reads_user (user_id),
    CONSTRAINT fk_ping_reads_ping FOREIGN KEY (ping_id) REFERENCES walk_pings (id) ON DELETE CASCADE,
    CONSTRAINT fk_ping_reads_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
