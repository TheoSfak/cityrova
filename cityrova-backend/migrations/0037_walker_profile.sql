-- Finding Walking Buddies among people you don't know yet. Each profile may say, all optional:
--   walk_pace     how hard they like to walk: relaxed, moderate or brisk;
--   walk_times    when they usually walk: mornings, midday, evenings, weekends (any of them);
--   open_to_walk  "I'm looking for Walking Buddies": lists them in Find walkers even with a private profile
--                 (only what everyone already sees there: name, photo, bio, and these answers).
-- Public profiles are listed too. Age is never asked again: it comes from date_of_birth, and only for people
-- who show their age range (age_visibility), so a filter or the matching never gives away a hidden age.
ALTER TABLE user_profiles
    ADD COLUMN walk_pace ENUM('relaxed','moderate','brisk') NULL AFTER age_visibility,
    ADD COLUMN walk_times SET('morning','midday','evening','weekend') NULL AFTER walk_pace,
    ADD COLUMN open_to_walk TINYINT(1) NOT NULL DEFAULT 0 AFTER walk_times,
    ADD KEY idx_profiles_discover (city_id, open_to_walk, profile_visibility);
