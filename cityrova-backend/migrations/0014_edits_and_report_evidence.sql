-- Phase 10 step 2: editable comments, and reports that keep what was reported.

-- When the author last edited the comment (the app shows "edited"); NULL if never.
ALTER TABLE comments ADD COLUMN edited_at DATETIME NULL AFTER created_at;

-- The reported text as it was when the report was filed, so editing or deleting it afterwards
-- does not hide it from moderators. Cleared when the reported person's account is deleted.
ALTER TABLE user_reports ADD COLUMN content_snapshot VARCHAR(2000) NULL AFTER details;
