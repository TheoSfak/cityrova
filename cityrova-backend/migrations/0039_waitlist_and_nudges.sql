-- 0039: group walk waitlists + automated partner reminder flags

ALTER TABLE walk_event_participants
    MODIFY COLUMN status ENUM('going','pending','invited','declined','left','removed','waitlist') NOT NULL;

ALTER TABLE merchants
    ADD COLUMN free_reminder_sent_at DATETIME NULL AFTER link_sent_at;

ALTER TABLE merchant_offers
    ADD COLUMN low_stock_notified_at DATETIME NULL AFTER updated_at;
