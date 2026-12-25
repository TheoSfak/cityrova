-- 0045: "I saw it, I am waiting for you": when the one who invited to a walk answered someone's answer

ALTER TABLE walk_ping_responses
    ADD COLUMN seen_at DATETIME NULL;
