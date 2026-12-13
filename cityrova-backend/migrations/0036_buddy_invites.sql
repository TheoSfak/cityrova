-- Walking Buddy invite links: each person has one link, cityrova.gr/b/{code}, to send to a friend. Whoever
-- opens it and taps "Become Walking Buddies" follows them and is followed back at once, both accepted, with
-- no request to approve on either side: sharing the link is the inviter's yes, the tap is the friend's.
-- A new link (POST /me/buddy-invite/reset) replaces the code, so an old link that went too far stops working.
CREATE TABLE buddy_invite_links (
    user_id BIGINT UNSIGNED NOT NULL,
    code CHAR(10) NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (user_id),
    UNIQUE KEY uq_buddy_invite_code (code),
    CONSTRAINT fk_buddy_invite_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
