-- How many coupons of an offer one person can get: per_user of them each week, each month or for the
-- whole offer (per_period). Each coupon is still used once. Replaces the fixed "one per shop and month".
ALTER TABLE merchant_offers
    ADD COLUMN per_user TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER valid_days,
    ADD COLUMN per_period ENUM('week','month','offer') NOT NULL DEFAULT 'month' AFTER per_user;

ALTER TABLE user_coupons
    DROP INDEX uq_coupons_month,
    ADD KEY idx_coupons_user_offer (user_id, offer_id, issued_at);
