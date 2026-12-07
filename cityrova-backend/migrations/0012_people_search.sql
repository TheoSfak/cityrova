-- Phase 10 step 1: people search the way people type.

-- One row per searchable word of a profile: each word of the display name and the username, in a
-- normalised form (lower case, no accents, final sigma as σ), and for Greek words also the Latin
-- spellings people type ("Νίκη": νικη, niki, nikh…). Built by PeopleSearch in PHP, which keeps it
-- current whenever a name or username changes; 0013 fills it for existing profiles.
-- A search matches the start of a word, so the primary key on (term, user_id) serves it.
CREATE TABLE user_search_terms (
    term VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (term, user_id),
    KEY idx_search_terms_user (user_id),
    CONSTRAINT fk_search_terms_profile FOREIGN KEY (user_id) REFERENCES user_profiles (user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
