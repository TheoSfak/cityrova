-- "My month": the monthly recap notification can be turned off in Settings (on by default).
ALTER TABLE user_privacy_settings
    ADD COLUMN monthly_recap TINYINT(1) NOT NULL DEFAULT 1 AFTER leaderboard_name;
