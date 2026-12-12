-- Merchant rewards: local shops give real discounts and gifts, found in the daily treasure chests on the map
-- or won with an achievement. The team enters the shops and their offers in the admin panel (payment is
-- agreed and invoiced outside the app). A coupon is redeemed once, at the counter, on the shop's own page.
-- A shop sees only counts: never who got or used a coupon, where they walk, or anything about them.

-- A shop. status 'lead' is an interest form from the website, not yet a partner.
-- free_until: the free start a new partner gets (3, 6 or 12 months, chosen when it is made active).
-- paid_until: paid up to; offers stop showing after both dates have passed.
-- redeem_token: the secret in the shop's redemption page link (/m/{token}).
CREATE TABLE merchants (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    status ENUM('lead','active','paused','ended') NOT NULL DEFAULT 'lead',
    name VARCHAR(120) NOT NULL,
    category VARCHAR(20) NOT NULL DEFAULT 'other',
    city_id INT UNSIGNED NULL,
    city_text VARCHAR(120) NULL,
    address VARCHAR(200) NULL,
    lat DECIMAL(9,6) NULL,
    lng DECIMAL(9,6) NULL,
    contact_name VARCHAR(120) NULL,
    contact_email VARCHAR(190) NULL,
    contact_phone VARCHAR(40) NULL,
    message TEXT NULL,
    notes TEXT NULL,
    paid_until DATE NULL,
    free_until DATE NULL,
    redeem_token CHAR(32) NOT NULL,
    link_sent_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_merchants_token (redeem_token),
    KEY idx_merchants_city (city_id, status),
    CONSTRAINT fk_merchants_city FOREIGN KEY (city_id) REFERENCES cities (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- An offer of a shop: what the coupon gives, how many there are, when, and where it is found:
-- in a chest near the shop, with an achievement (achievement_code), or both.
-- The shop makes its own offers on its page (created_by 'merchant'): they wait as 'pending' until the team
-- approves them. The team's own start 'active'.
CREATE TABLE merchant_offers (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    merchant_id INT UNSIGNED NOT NULL,
    status ENUM('pending','active','paused','ended','rejected') NOT NULL DEFAULT 'pending',
    created_by ENUM('team','merchant') NOT NULL DEFAULT 'team',
    title_el VARCHAR(120) NOT NULL,
    title_en VARCHAR(120) NULL,
    details_el VARCHAR(500) NULL,
    details_en VARCHAR(500) NULL,
    in_chests TINYINT(1) NOT NULL DEFAULT 1,
    achievement_code VARCHAR(40) NULL,
    stock INT UNSIGNED NOT NULL,
    issued INT UNSIGNED NOT NULL DEFAULT 0,
    valid_days TINYINT UNSIGNED NOT NULL DEFAULT 7,
    starts_on DATE NOT NULL,
    ends_on DATE NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_offers_merchant (merchant_id, status),
    KEY idx_offers_achievement (achievement_code, status),
    CONSTRAINT fk_offers_merchant FOREIGN KEY (merchant_id) REFERENCES merchants (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A coupon a person won. code: what the counter types or scans. One per shop and person and month.
CREATE TABLE user_coupons (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    offer_id INT UNSIGNED NOT NULL,
    merchant_id INT UNSIGNED NOT NULL,
    code CHAR(8) NOT NULL,
    source ENUM('chest','achievement') NOT NULL,
    source_ref VARCHAR(40) NULL,
    month CHAR(7) NOT NULL,
    issued_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    redeemed_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_coupons_code (code),
    UNIQUE KEY uq_coupons_month (user_id, merchant_id, month),
    KEY idx_coupons_user (user_id, issued_at),
    KEY idx_coupons_offer (offer_id, redeemed_at),
    CONSTRAINT fk_coupons_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_coupons_offer FOREIGN KEY (offer_id) REFERENCES merchant_offers (id) ON DELETE CASCADE,
    CONSTRAINT fk_coupons_merchant FOREIGN KEY (merchant_id) REFERENCES merchants (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The day's treasure chests of a person, drawn around where they start their first walk of the day, on
-- public landmarks (or at a partner shop, for a coupon chest). Private to the person; kept 30 days.
CREATE TABLE user_chests (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    local_day DATE NOT NULL,
    slot TINYINT UNSIGNED NOT NULL,
    lat DECIMAL(9,6) NOT NULL,
    lng DECIMAL(9,6) NOT NULL,
    place_id INT UNSIGNED NULL,
    offer_id INT UNSIGNED NULL,
    points SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    opened_at DATETIME NULL,
    session_id BIGINT UNSIGNED NULL,
    coupon_id BIGINT UNSIGNED NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_chests_slot (user_id, local_day, slot),
    KEY idx_chests_day (local_day),
    CONSTRAINT fk_chests_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_chests_offer FOREIGN KEY (offer_id) REFERENCES merchant_offers (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
