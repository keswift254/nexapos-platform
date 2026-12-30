-- Sign in on a new device with the shop's email and authenticator code (2026-12-30, app 2.1.28). The shop's primary
-- device turns it on once (Settings > Sync & Invites): it sends the email and the authenticator key its administrator
-- already uses, kept here encrypted (ShopSignin, AES-256-GCM, key in config/shop_signin.key). A new device that signs
-- in with that email and a current code joins the shop and gets a one-time grant to become the primary device.
-- No foreign keys, as for dashboard_link_codes.

CREATE TABLE IF NOT EXISTS shop_signins (
    shop_id INT NOT NULL PRIMARY KEY,
    email VARCHAR(190) NOT NULL,
    secret_sealed TEXT NOT NULL,
    last_step BIGINT NOT NULL DEFAULT 0,
    set_by_client_id INT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    INDEX idx_shop_signins_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Wrong tries only (a right one is never counted), by email, address and device.
CREATE TABLE IF NOT EXISTS shop_signin_attempts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(190) NOT NULL,
    ip_address VARCHAR(45) NOT NULL DEFAULT '',
    client_id INT NULL,
    attempted_at DATETIME NOT NULL,
    INDEX idx_shop_signin_attempts_email (email, attempted_at),
    INDEX idx_shop_signin_attempts_ip (ip_address, attempted_at),
    INDEX idx_shop_signin_attempts_client (client_id, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The one-time "make this the primary device" grant a signed-in device gets (only its hash is kept).
CREATE TABLE IF NOT EXISTS shop_signin_grants (
    id INT AUTO_INCREMENT PRIMARY KEY,
    shop_id INT NOT NULL,
    client_id INT NOT NULL,
    token_hash CHAR(64) NOT NULL,
    created_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    UNIQUE INDEX uq_shop_signin_grants_hash (token_hash),
    INDEX idx_shop_signin_grants_client (client_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
