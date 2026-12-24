-- The owner dashboard (2026-12-24): a web page where a shop owner signs in with their own dashboard account (not a till
-- user, not a nexapos.cc shop account) and sees the reports of every shop they linked. A shop is linked with the invite
-- code its primary device makes (Settings > Sync & Invites > Invite a device): that adds a 'dashboard' member to the shop, which only reads
-- reports - it has no key a till could use, never pushes or pulls changes - and shows in the shop's device list, where
-- the owner can revoke it. Only shops with a paid license can be linked or shown.
-- No foreign keys (on purpose, as for daraja_payments): the live database's older tables were made by hand and by
-- earlier migrations, and a type mismatch would make this migration - and with it every request - fail.

ALTER TABLE clients
    MODIFY COLUMN channel ENUM('native', 'browser', 'lite', 'dashboard') NOT NULL DEFAULT 'native';

-- One dashboard account: an email address (checked with an emailed code when the account is made) and a password.
-- failed_sign_ins / locked_until: too many wrong passwords lock the account for a while.
CREATE TABLE IF NOT EXISTS dashboard_accounts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(190) NOT NULL,
    name VARCHAR(120) NOT NULL DEFAULT '',
    password_hash VARCHAR(255) NOT NULL,
    failed_sign_ins INT NOT NULL DEFAULT 0,
    locked_until DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE INDEX uq_dashboard_accounts_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A signed-in browser. Only the sha256 of the token is kept (the token itself is 256 random bits).
CREATE TABLE IF NOT EXISTS dashboard_sessions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    account_id INT NOT NULL,
    token_hash CHAR(64) NOT NULL,
    created_at DATETIME NOT NULL,
    last_used_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    UNIQUE INDEX uq_dashboard_sessions_token (token_hash),
    INDEX idx_dashboard_sessions_account (account_id),
    INDEX idx_dashboard_sessions_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- An emailed 6-digit code: 'signup' (checks the address before the account is made; the name and password chosen wait
-- here, the password already hashed) or 'reset' (a forgotten password). Only the code's hash is kept; a few wrong tries
-- use it up.
CREATE TABLE IF NOT EXISTS dashboard_codes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(190) NOT NULL,
    purpose VARCHAR(10) NOT NULL,
    code_hash CHAR(64) NOT NULL,
    pending_name VARCHAR(120) NULL,
    pending_password_hash VARCHAR(255) NULL,
    attempts INT NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    INDEX idx_dashboard_codes_email (email, purpose, created_at),
    INDEX idx_dashboard_codes_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Rate limits: wrong passwords, codes sent and wrong codes, wrong invite codes - by network address and by email.
CREATE TABLE IF NOT EXISTS dashboard_attempts (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    kind VARCHAR(12) NOT NULL,
    ip_address VARCHAR(45) NOT NULL,
    email VARCHAR(190) NULL,
    attempted_at DATETIME NOT NULL,
    INDEX idx_dashboard_attempts_ip (kind, ip_address, attempted_at),
    INDEX idx_dashboard_attempts_email (kind, email, attempted_at),
    INDEX idx_dashboard_attempts_at (attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A shop linked to an account: client_id is the shop's 'dashboard' member made for this link. Revoking that member in
-- the app (or unlinking here, which revokes it) ends the link.
CREATE TABLE IF NOT EXISTS dashboard_links (
    id INT AUTO_INCREMENT PRIMARY KEY,
    account_id INT NOT NULL,
    shop_id INT NOT NULL,
    client_id INT NOT NULL,
    created_at DATETIME NOT NULL,
    UNIQUE INDEX uq_dashboard_links_shop (account_id, shop_id),
    UNIQUE INDEX uq_dashboard_links_client (client_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
