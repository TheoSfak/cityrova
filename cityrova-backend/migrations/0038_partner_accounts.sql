-- Partner accounts: a shop may also sign in with its contact email and a password of its own (set on its
-- page, opened once from the emailed link), on any phone, without the link. The link keeps working.
-- free_extended: the free start is 3 months from activation; the team may extend it once, by 3 months more.
ALTER TABLE merchants
    ADD COLUMN password_hash VARCHAR(255) NULL AFTER redeem_token,
    ADD COLUMN password_set_at DATETIME NULL AFTER password_hash,
    ADD COLUMN last_login_at DATETIME NULL AFTER password_set_at,
    ADD COLUMN free_extended TINYINT(1) NOT NULL DEFAULT 0 AFTER free_until,
    ADD KEY idx_merchants_email (contact_email);

-- The shop's redemption history and its stats by day read coupons of one shop by when they were used.
ALTER TABLE user_coupons
    ADD KEY idx_coupons_merchant_redeemed (merchant_id, redeemed_at),
    ADD KEY idx_coupons_merchant_issued (merchant_id, issued_at);
