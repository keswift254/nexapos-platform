-- Sign in on new devices ON BY DEFAULT, with a confirmed email (owner 2027-01-02): "I wanted this feature to be on by
-- default ... and also we can pick the email used to register ... other users that don't already have setup an email
-- will be notified to enter the email on their dashboard after running the update and a code is sent to the email to
-- confirm it works". Owner's choices: a new device signs in with a code EMAILED to the shop's email, plus the
-- authenticator code when the shop has one; a shop that paid starts with the email it paid with (when a code once
-- proved it), the others confirm an email from the main device's dashboard.
--
--  - shop_signins.secret_sealed may be empty now: a shop with no authenticator signs in with the emailed code alone.
--  - email_proof: 'code' (confirmed with a code from the main device) or 'paid' (the license's purchase email, proven
--    on the license server); NULL = set in 2.1.28/2.1.29 and never confirmed (the dashboard asks to confirm it).
--  - enabled: turning it off keeps the row (enabled = 0), so it is not switched on again by itself.
ALTER TABLE shop_signins
    MODIFY secret_sealed TEXT NULL,
    ADD COLUMN email_proof VARCHAR(10) NULL AFTER email,
    ADD COLUMN email_verified_at DATETIME NULL AFTER email_proof,
    ADD COLUMN enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER email_verified_at;

-- Emailed codes: 'confirm' (the main device proves the shop's email) and 'signin' (a new device signs in). Only a hash
-- of each code is kept; a code works once, for CODE_MINUTES, for the device that asked for it.
CREATE TABLE IF NOT EXISTS shop_signin_codes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    purpose VARCHAR(10) NOT NULL,
    shop_id INT NOT NULL,
    email VARCHAR(190) NOT NULL,
    client_id INT NOT NULL,
    ip_address VARCHAR(45) NOT NULL DEFAULT '',
    code_hash CHAR(64) NOT NULL,
    attempts INT NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    INDEX idx_shop_signin_codes_client (client_id, purpose, created_at),
    INDEX idx_shop_signin_codes_email (email, purpose, created_at),
    INDEX idx_shop_signin_codes_shop (shop_id, purpose, created_at),
    INDEX idx_shop_signin_codes_ip (ip_address, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- When the license server was last asked for a shop's paid email (so the main device does not ask it on every screen),
-- and the email it named when no code has proved it yet (offered to the owner to confirm).
CREATE TABLE IF NOT EXISTS shop_signin_checks (
    shop_id INT NOT NULL PRIMARY KEY,
    checked_at DATETIME NOT NULL,
    paid_email VARCHAR(190) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
