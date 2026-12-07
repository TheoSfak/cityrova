-- Phase 10 step 3: housekeeping deletes old notifications by age (read after 90 days, unread after 180).
ALTER TABLE notifications ADD KEY idx_notifications_created (created_at);
