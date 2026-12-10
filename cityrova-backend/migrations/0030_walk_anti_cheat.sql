-- Anti-cheat: metres cut from a walk because they went faster than walking (a car, a bike, a motorbike),
-- and the steps the phone counted during the walk (NULL when it could not count them).

ALTER TABLE walking_sessions
    ADD COLUMN vehicle_meters INT UNSIGNED NOT NULL DEFAULT 0 AFTER distance_meters,
    ADD COLUMN step_count INT UNSIGNED NULL AFTER vehicle_meters;
