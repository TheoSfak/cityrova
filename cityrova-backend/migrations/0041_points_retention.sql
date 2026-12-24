-- 0041: raw GPS points go 90 days after the walk; guide applications go with the account

ALTER TABLE walking_sessions
    ADD COLUMN points_purged_at DATETIME NULL AFTER processed_at,
    ADD KEY idx_sessions_points (points_purged_at, started_at);

-- Accounts deleted before AccountDeletionService::purgeContent() covered them.
DELETE ga FROM guide_applications ga JOIN users u ON u.id = ga.user_id WHERE u.status = 'deleted';
