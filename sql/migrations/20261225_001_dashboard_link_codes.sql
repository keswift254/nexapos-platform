-- The owner dashboard code (2026-12-25): the shop's primary device makes one (Settings > Sync & Invites > Owner
-- dashboard code) and the owner types it on nexapos.cc/dashboard/ to link the shop. Unlike an invite code it never
-- expires, but it links one dashboard, once. A shop has at most one unused code: making a new one deletes the unused one.
-- Only a hash of the code is kept (the app shows it once, when it is made). No foreign keys, as for dashboard_links.

CREATE TABLE IF NOT EXISTS dashboard_link_codes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    shop_id INT NOT NULL,
    code_hash CHAR(64) NOT NULL,
    made_by_client_id INT NULL,
    created_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    used_by_account_id INT NULL,
    UNIQUE INDEX uq_dashboard_link_codes_hash (code_hash),
    INDEX idx_dashboard_link_codes_shop (shop_id, used_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
