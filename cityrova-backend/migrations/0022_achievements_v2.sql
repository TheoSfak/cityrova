-- Achievements 2.0: tiers and secret ones live in the code's catalogue. Here: which unlocks the person has
-- seen (the app celebrates the others once), and up to three pinned to the front of the profile.
ALTER TABLE user_achievements
    ADD COLUMN seen_at DATETIME NULL AFTER unlocked_at,
    ADD COLUMN pinned_rank TINYINT UNSIGNED NULL AFTER post_id,
    ADD KEY idx_achievements_unseen (user_id, seen_at);

-- Everything unlocked before this counts as seen: no wave of celebrations after the update.
UPDATE user_achievements SET seen_at = unlocked_at;
