-- Walk together, earn more: two Walking Buddies whose tracks stayed within ~50 m of each other for at
-- least 10 minutes while both were walking. Detected automatically after each walk is processed, from
-- the two sessions' own accepted GPS points — nobody tags anyone. One row per pair of sessions; user_a_id
-- is always the smaller id, so a pair is never recorded twice however the detection runs on each side.
CREATE TABLE walk_together_bonuses (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_a_id BIGINT UNSIGNED NOT NULL,
    user_b_id BIGINT UNSIGNED NOT NULL,
    session_a_id BIGINT UNSIGNED NOT NULL,
    session_b_id BIGINT UNSIGNED NOT NULL,
    together_meters INT UNSIGNED NOT NULL,
    together_seconds INT UNSIGNED NOT NULL,
    window_start DATETIME NOT NULL,
    window_end DATETIME NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_together_sessions (session_a_id, session_b_id),
    KEY idx_together_user_a (user_a_id, created_at),
    KEY idx_together_user_b (user_b_id, created_at),
    CONSTRAINT fk_together_session_a FOREIGN KEY (session_a_id) REFERENCES walking_sessions (id) ON DELETE CASCADE,
    CONSTRAINT fk_together_session_b FOREIGN KEY (session_b_id) REFERENCES walking_sessions (id) ON DELETE CASCADE,
    CONSTRAINT fk_together_user_a FOREIGN KEY (user_a_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_together_user_b FOREIGN KEY (user_b_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
