CREATE DATABASE IF NOT EXISTS nexapos_platform CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE nexapos_platform;

-- Settlement (Paystack subaccount) lives here, not on clients - a shop
-- has exactly one bank account regardless of which device fills the
-- settlement form in, so every device sharing this shop sees the same
-- settled status immediately (see save_settlement_details/client_status
-- in public/index.php, and Auth::client()'s JOIN). A device that
-- creates its OWN settlement independently of its shop's would silently
-- split one shop's sales across two bank accounts.
CREATE TABLE IF NOT EXISTS shops (
    id INT AUTO_INCREMENT PRIMARY KEY,
    -- Server-issued shared secret for authenticated native-only LAN sync.
    -- Browsers are never returned this value; native clients keep it in
    -- OS secure storage and use it only as an AES-256-GCM key.
    lan_sync_secret BINARY(32) NULL,
    business_name VARCHAR(160) NULL,
    settlement_type ENUM('bank', 'mpesa') NULL,
    bank_code VARCHAR(20) NULL,
    account_number VARCHAR(40) NULL,
    account_name VARCHAR(160) NULL,
    subaccount_code VARCHAR(60) NULL UNIQUE,
    percentage_charge DECIMAL(5,2) NULL,
    is_verified TINYINT(1) NOT NULL DEFAULT 0,
    -- IntaSend WORKING wallet id for this shop's collected funds - unlike
    -- subaccount_code above, created lazily on first IntaSend collection
    -- attempt (see ensureIntaSendWallet in public/index.php), not gated
    -- behind a settlement form: collecting into a wallet needs no bank
    -- details, only disbursing OUT of it does, and that step doesn't
    -- exist yet.
    intasend_wallet_id VARCHAR(40) NULL,
    -- The state of the shop's NexaPOS license, as its main (owner) device last
    -- reported it (report_shop_license) - or 'revoked' when the license server
    -- revoked that device's license. NULL = never reported. Joined devices read it
    -- from client_status so they follow the main device's license even when they
    -- are not on its network. license_valid_until is UTC (NULL with 'active' =
    -- never expires); license_checked_at is the moment the license server last
    -- vouched for that state, in ms since 1970 - the newest one wins.
    license_state VARCHAR(16) NULL,
    license_valid_until DATETIME NULL,
    license_checked_at BIGINT NULL,
    -- The shop's license as the LICENSE SERVER knows it (LicenseCheck): the best license any active device of the
    -- shop holds, which device that is, what every device holds (JSON), when it was checked, since when it has not been
    -- active (the grace period counts from there), and why the last check could not be made.
    license_verified_state VARCHAR(16) NULL,
    license_verified_until DATETIME NULL,
    license_verified_device VARCHAR(64) NULL,
    license_verified_detail TEXT NULL,
    license_verified_at DATETIME NULL,
    license_problem_since DATETIME NULL,
    license_check_error VARCHAR(255) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- Switches the vendor sets from the dashboard (license_enforcement: off | payments | full; license_grace_days).
CREATE TABLE IF NOT EXISTS platform_settings (
    name VARCHAR(64) PRIMARY KEY,
    value VARCHAR(255) NOT NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS clients (
    id INT AUTO_INCREMENT PRIMARY KEY,
    device_id VARCHAR(64) NOT NULL UNIQUE,
    device_label VARCHAR(160) NOT NULL,
    api_key_hash CHAR(64) NOT NULL UNIQUE,
    -- Proof-of-possession for the 10-min re-registration grace window
    -- below: device_id alone used to be sufficient to rotate an
    -- existing device's api_key, which meant anyone who merely learned
    -- a freshly-created device's device_id (not otherwise secret - it's
    -- a plain client-generated UUID) could hijack it. The client now
    -- generates this alongside device_id, on first registration only,
    -- and must present the same value again to use the grace window -
    -- an attacker who only knows device_id can no longer complete a
    -- re-registration. Never needed again once the grace window closes.
    registration_secret_hash CHAR(64) NULL,
    -- TRUE only for the device that originally created this shop (see
    -- register_device: set on the brand-new-shop INSERT path, never
    -- touched on the re-registration UPDATE path). Every device joined
    -- later via join_shop's invite code is an equal peer for sync
    -- purposes but NOT for settlement - see save_settlement_details,
    -- which now requires this. Without it, any device that ever joined
    -- a shop (including via a leaked/shared invite code) could redirect
    -- where that shop's real money gets paid out, with zero owner
    -- notification - flagged in a security review, fixed here.
    -- Deliberately not a bigger "roles" system: this is the one
    -- specific action that needed gating, not a general permissions
    -- model the product doesn't otherwise have.
    is_owner TINYINT(1) NOT NULL DEFAULT 0,
    -- Stamped once at register_device time from what the client itself
    -- claims to be, never touched again (same immutable-after-creation
    -- pattern as is_owner above) - the browser build always sends
    -- 'browser', native always sends 'native' or omits this entirely
    -- (defaults to 'native'). Settlement/payout endpoints refuse a
    -- 'browser' channel outright regardless of is_owner or role - see
    -- save_settlement_details/client_status/list_banks in public/
    -- index.php. Defense-in-depth, not cryptographically unbeatable: a
    -- browser build's client-side code is inherently inspectable/
    -- patchable in a way a compiled native binary isn't, so this stops
    -- casual/accidental exposure, not a determined attacker willing to
    -- rebuild the web client - an accepted, deliberate trade-off, see
    -- the browser-POS plan.
    channel ENUM('native', 'browser', 'lite', 'dashboard') NOT NULL DEFAULT 'native',
    shop_id INT NOT NULL,
    -- Client-scoped, unlike settlement above: only means "still within
    -- its 10-min re-registration grace window" or "admin-disabled" - not
    -- "settled" (that's shops.subaccount_code being non-empty).
    status ENUM('pending_settlement', 'active', 'disabled') NOT NULL DEFAULT 'pending_settlement',
    -- Stamped by Auth::requireClient on every authenticated call this
    -- device makes - not a dedicated heartbeat, just piggybacking on
    -- calls that already happen (sync runs every 2 minutes while the
    -- app is open). Powers the admin device dashboard's online/offline
    -- column: "online" is a client-side threshold against this, not a
    -- stored boolean, so the definition of "recent" can change without
    -- a migration.
    last_seen_at TIMESTAMP NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX (shop_id),
    FOREIGN KEY (shop_id) REFERENCES shops(id)
);

CREATE TABLE IF NOT EXISTS transactions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    client_id INT NOT NULL,
    reference VARCHAR(60) NOT NULL UNIQUE,
    amount_minor INT NOT NULL,
    currency VARCHAR(10) NOT NULL,
    subaccount_code VARCHAR(60) NOT NULL,
    status ENUM('initialized', 'verified_success', 'verified_failed') NOT NULL DEFAULT 'initialized',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    verified_at TIMESTAMP NULL,
    INDEX (client_id),
    FOREIGN KEY (client_id) REFERENCES clients(id)
);

-- Idempotency ledger for Paystack callbacks. Only hashes and the small
-- amount of routing metadata needed for reconciliation are retained;
-- full webhook payloads can contain customer/payment details and are
-- deliberately not copied into this database.
CREATE TABLE IF NOT EXISTS paystack_webhook_events (
    event_key VARCHAR(190) NOT NULL PRIMARY KEY,
    event_type VARCHAR(80) NOT NULL,
    reference VARCHAR(60) NOT NULL,
    payload_sha256 CHAR(64) NOT NULL,
    status ENUM('received', 'processing', 'processed', 'ignored', 'failed') NOT NULL DEFAULT 'received',
    attempts INT NOT NULL DEFAULT 1,
    last_error VARCHAR(500) NULL,
    received_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    processed_at TIMESTAMP NULL,
    INDEX (reference),
    INDEX (status, updated_at)
);

-- IntaSend's sibling of transactions above - a separate table (not a
-- shared one keyed by provider) because subaccount_code is NOT NULL
-- there and has no IntaSend equivalent; wallet_id plays that role here.
CREATE TABLE IF NOT EXISTS intasend_transactions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    client_id INT NOT NULL,
    reference VARCHAR(60) NOT NULL UNIQUE,
    invoice_id VARCHAR(60) NOT NULL,
    amount_minor INT NOT NULL,
    currency VARCHAR(10) NOT NULL,
    wallet_id VARCHAR(40) NOT NULL,
    status ENUM('initialized', 'verified_success', 'verified_failed') NOT NULL DEFAULT 'initialized',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    verified_at TIMESTAMP NULL,
    INDEX (client_id),
    INDEX (invoice_id),
    FOREIGN KEY (client_id) REFERENCES clients(id)
);

-- IntaSend's sibling of paystack_webhook_events above - same idempotency
-- shape, keyed on invoice_id + state instead of Paystack's event id.
CREATE TABLE IF NOT EXISTS intasend_webhook_events (
    event_key VARCHAR(190) NOT NULL PRIMARY KEY,
    state VARCHAR(40) NOT NULL,
    reference VARCHAR(60) NOT NULL,
    payload_sha256 CHAR(64) NOT NULL,
    status ENUM('received', 'processing', 'processed', 'ignored', 'failed') NOT NULL DEFAULT 'received',
    attempts INT NOT NULL DEFAULT 1,
    last_error VARCHAR(500) NULL,
    received_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    processed_at TIMESTAMP NULL,
    INDEX (reference),
    INDEX (status, updated_at)
);

-- Phase 2 sync: a shop is the grouping that lets multiple devices (phones
-- + the counter PC) share one dataset. shop_invites is how a second
-- device joins an existing shop (a time-limited code, see join_shop in
-- public/index.php) rather than each device silently becoming its own
-- isolated shop of one.
CREATE TABLE IF NOT EXISTS shop_invites (
    id INT AUTO_INCREMENT PRIMARY KEY,
    shop_id INT NOT NULL,
    code VARCHAR(8) NOT NULL UNIQUE,
    expires_at TIMESTAMP NOT NULL,
    used_at TIMESTAMP NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX (shop_id),
    FOREIGN KEY (shop_id) REFERENCES shops(id)
);

-- Tracks FAILED join_shop guesses only (successes never insert here) -
-- rate limits brute-forcing InviteCode's ~40-bit codes (see join_shop's
-- own comment). Checked by both client_id and ip_address, since
-- register_device is free/unlimited so client_id alone resets on
-- request. Unbounded growth accepted at this project's real volume,
-- same tradeoff already made for sync_changes below.
-- Brand-new device registrations by network address, for register_device's limit (each one creates a shop).
CREATE TABLE IF NOT EXISTS registration_attempts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    ip_address VARCHAR(45) NOT NULL,
    attempted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX (ip_address, attempted_at),
    INDEX (attempted_at)
);

-- The number in the email Paystack is given for each payment (s<shop>-<number>@nexapos.cc, see PaystackClient::customerEmail):
-- handed out one at a time per shop, so no two payments ever share an address - also when two tills start one at the same
-- moment, or a prompt that failed is sent again (owner, 2026-12-05: never the customer's phone number, a unique number on
-- every transaction).
CREATE TABLE IF NOT EXISTS shop_payment_numbers (
    shop_id INT PRIMARY KEY,
    last_number INT NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS join_attempts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    client_id INT NOT NULL,
    ip_address VARCHAR(45) NOT NULL,
    attempted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX (client_id, attempted_at),
    INDEX (ip_address, attempted_at)
);

-- Generic append-only relay for every SyncedColumns table on the phone
-- (products, sales, expenses, ...) - deliberately NOT an upsert keyed on
-- (shop_id, table_name, row_id): MySQL's ON DUPLICATE KEY UPDATE would
-- not advance a row's existing auto-increment id when it changes again,
-- which would let a device that already pulled past that id silently
-- miss the update. Append-only keeps `id` a correct, ever-advancing
-- cursor for pull_changes at the cost of unbounded growth, acceptable
-- at a small shop's real volume.
CREATE TABLE IF NOT EXISTS sync_changes (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    shop_id INT NOT NULL,
    table_name VARCHAR(40) NOT NULL,
    row_id VARCHAR(40) NOT NULL,
    device_id VARCHAR(64) NOT NULL,
    local_rev INT NOT NULL,
    -- Opaque passthrough of Dart's ISO8601 string (6-digit microsecond
    -- precision) - never TIMESTAMP/DATETIME, which would silently
    -- truncate the precision the phone's last-write-wins compare relies on.
    updated_at VARCHAR(40) NOT NULL,
    payload MEDIUMTEXT NOT NULL,
    received_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX (shop_id, id),
    INDEX (shop_id, table_name, row_id),
    UNIQUE KEY uq_sync_source_revision (shop_id, device_id, local_rev),
    FOREIGN KEY (shop_id) REFERENCES shops(id)
);

CREATE TABLE IF NOT EXISTS sync_snapshots (
    id CHAR(32) PRIMARY KEY,
    client_id INT NOT NULL,
    shop_id INT NOT NULL,
    high_water BIGINT NOT NULL,
    row_count INT NOT NULL DEFAULT 0,
    -- NULL until SyncSnapshot::start()'s (possibly slow) row-population
    -- pass finishes - see this column's own migration comment. A
    -- snapshot row existing at all no longer means it's safe to page
    -- through; only a non-null ready_at does.
    ready_at DATETIME NULL,
    expires_at DATETIME NOT NULL,
    INDEX (client_id, expires_at),
    FOREIGN KEY (client_id) REFERENCES clients(id),
    FOREIGN KEY (shop_id) REFERENCES shops(id)
);

CREATE TABLE IF NOT EXISTS sync_snapshot_rows (
    snapshot_id CHAR(32) NOT NULL,
    change_id BIGINT NOT NULL,
    PRIMARY KEY (snapshot_id, change_id),
    FOREIGN KEY (snapshot_id) REFERENCES sync_snapshots(id) ON DELETE CASCADE,
    FOREIGN KEY (change_id) REFERENCES sync_changes(id)
);
-- Support tickets: a shop's device opens one from the in-app Support
-- screen, the vendor replies from outside this app. shop_id, not
-- client_id, is the boundary every route checks against (any device of
-- the shop may read/reply to a ticket another device of the same shop
-- opened) - see support_list/support_open/support_thread/support_reply
-- in public/index.php, and sql/migrations/20260930_001_support_tickets.sql,
-- which this definition must be kept in sync with (that migration exists
-- for databases that predate this table; a fresh bootstrap from this file
-- alone must already have it, or runMigrations() marks the migration
-- 'applied' without ever having run its SQL - see Database::bootstrapDatabase).
CREATE TABLE IF NOT EXISTS support_tickets (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    shop_id INT NULL,
    opened_by_client_id INT NULL,
    subject VARCHAR(160) NOT NULL,
    customer_email VARCHAR(254) NULL,
    status ENUM('open','pending','closed') NOT NULL DEFAULT 'open',
    channel ENUM('app','website') NOT NULL DEFAULT 'app',
    visitor_name VARCHAR(80) NULL,
    visitor_token_hash CHAR(64) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_support_tickets_shop_updated (shop_id, updated_at),
    UNIQUE INDEX uq_support_visitor_token (visitor_token_hash),
    FOREIGN KEY (shop_id) REFERENCES shops(id),
    FOREIGN KEY (opened_by_client_id) REFERENCES clients(id)
);

CREATE TABLE IF NOT EXISTS support_messages (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    ticket_id BIGINT NOT NULL,
    client_id INT NULL,
    sender ENUM('customer','support') NOT NULL,
    body TEXT NOT NULL,
    reply_to_id BIGINT NULL,
    read_at TIMESTAMP NULL DEFAULT NULL,
    source_ip_hash CHAR(64) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_support_messages_ticket (ticket_id, id),
    INDEX idx_support_messages_source (source_ip_hash, created_at),
    FOREIGN KEY (ticket_id) REFERENCES support_tickets(id) ON DELETE CASCADE,
    FOREIGN KEY (client_id) REFERENCES clients(id)
);
CREATE TABLE IF NOT EXISTS support_attachments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ticket_id BIGINT NOT NULL,
    message_id BIGINT NOT NULL,
    mime_type VARCHAR(32) NOT NULL,
    byte_size INT UNSIGNED NOT NULL,
    image_data MEDIUMBLOB NOT NULL,
    INDEX idx_support_attachment_ticket (ticket_id),
    INDEX idx_support_attachment_message (message_id),
    FOREIGN KEY (ticket_id) REFERENCES support_tickets(id) ON DELETE CASCADE,
    FOREIGN KEY (message_id) REFERENCES support_messages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One emoji reaction per side per message (like iMessage tapbacks); see
-- sql/migrations/20261021_001_support_replies_reactions.sql.
CREATE TABLE IF NOT EXISTS support_reactions (
    message_id BIGINT NOT NULL,
    sender ENUM('customer','support') NOT NULL,
    emoji VARCHAR(16) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (message_id, sender),
    FOREIGN KEY (message_id) REFERENCES support_messages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- "Manual Till/Paybill": the shop's payment inbox - the phone that gets Safaricom's "payment received" SMS passes it
-- on here so any till of the shop can check an M-Pesa code against it. Kept in sync with
-- sql/migrations/20261117_001_payment_inbox.sql (see the note on support_tickets above). Every DATETIME is UTC.

-- A phone allowed to pass SMS on. It holds a long random key; only the key's hash is stored.
CREATE TABLE IF NOT EXISTS payment_inbox_sources (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    shop_id INT NOT NULL,
    token_hash CHAR(64) NOT NULL,
    label VARCHAR(60) NOT NULL,
    created_by_client_id INT NULL,
    created_by_user VARCHAR(80) NULL,
    created_at DATETIME NOT NULL,
    last_used_at DATETIME NULL,
    revoked_at DATETIME NULL,
    window_started_at DATETIME NULL,
    window_count INT NOT NULL DEFAULT 0,
    sender_seen_at DATETIME NULL,
    UNIQUE INDEX uq_payment_inbox_source_token (token_hash),
    INDEX idx_payment_inbox_sources_shop (shop_id),
    FOREIGN KEY (shop_id) REFERENCES shops(id) ON DELETE CASCADE,
    FOREIGN KEY (created_by_client_id) REFERENCES clients(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per M-Pesa code a shop has seen: from the SMS (received_at set), from a till that used the code on a sale
-- (claimed_* set), or both. A code can be used on ONE sale only. A row with a claim and no SMS is a code a cashier
-- typed that has not been confirmed by a message (yet).
CREATE TABLE IF NOT EXISTS payment_inbox (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    shop_id INT NOT NULL,
    mpesa_code VARCHAR(16) NOT NULL,
    source_id BIGINT NULL,
    amount_cents BIGINT NULL,
    payer_name VARCHAR(120) NULL,
    payer_phone VARCHAR(20) NULL,
    account_ref VARCHAR(60) NULL,
    paid_at_text VARCHAR(40) NULL,
    message TEXT NULL,
    received_at DATETIME NULL,
    claimed_sale_id CHAR(36) NULL,
    claimed_sale_number VARCHAR(60) NULL,
    claimed_amount_cents BIGINT NULL,
    claimed_by_client_id INT NULL,
    claimed_at DATETIME NULL,
    -- see sql/migrations/20261118_001_payment_inbox_archive.sql
    archived_at DATETIME NULL,
    archived_by_client_id INT NULL,
    UNIQUE INDEX uq_payment_inbox_code (shop_id, mpesa_code),
    INDEX idx_payment_inbox_received (shop_id, received_at),
    INDEX idx_payment_inbox_claimed (shop_id, claimed_at),
    FOREIGN KEY (shop_id) REFERENCES shops(id) ON DELETE CASCADE,
    FOREIGN KEY (source_id) REFERENCES payment_inbox_sources(id) ON DELETE SET NULL,
    FOREIGN KEY (claimed_by_client_id) REFERENCES clients(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Wrong passwords given when adding or removing a phone, to stop guessing (5 in 10 minutes locks the shop out for a while).
CREATE TABLE IF NOT EXISTS payment_inbox_auth_failures (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    shop_id INT NOT NULL,
    failed_at DATETIME NOT NULL,
    INDEX idx_payment_inbox_auth_failures (shop_id, failed_at),
    FOREIGN KEY (shop_id) REFERENCES shops(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- see sql/migrations/20261220_001_daraja.sql
-- Settings > Payment Settings (app 2.1.16): how a shop takes M-Pesa prompts - through Paystack, through its OWN Safaricom
-- Daraja keys, or both with one chosen for the prompts (prompt_via). No row: Paystack only, exactly as before.
-- daraja_secrets holds the consumer key, consumer secret and passkey, encrypted (see DarajaVault); they are never sent back
-- to any device. daraja_key_hint is the last 4 characters of the consumer key, so the owner can tell which keys are saved.
CREATE TABLE IF NOT EXISTS shop_payment_options (
    shop_id INT PRIMARY KEY,
    paystack_enabled TINYINT(1) NOT NULL DEFAULT 1,
    daraja_enabled TINYINT(1) NOT NULL DEFAULT 0,
    prompt_via VARCHAR(10) NOT NULL DEFAULT 'paystack',
    daraja_environment VARCHAR(10) NULL,
    daraja_type VARCHAR(10) NULL,
    daraja_shortcode VARCHAR(12) NULL,
    daraja_party VARCHAR(12) NULL,
    daraja_account VARCHAR(12) NULL,
    daraja_secrets TEXT NULL,
    daraja_key_hint VARCHAR(8) NULL,
    daraja_checked_at DATETIME NULL,
    updated_at DATETIME NOT NULL,
    updated_by_client_id INT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One M-Pesa prompt sent on a shop's own Daraja keys, by the sale's reference (its number). state: sending (asked
-- Safaricom, no answer yet), waiting (on the customer's phone), paid, failed. Safaricom's callback finds the row by the
-- token in its address; a payment counts as paid only when Safaricom's own STK query says so.
-- No foreign keys on these two tables (on purpose): the live database's older tables were made by hand and by earlier
-- migrations, and a type mismatch there would make this migration - and with it every request - fail.
CREATE TABLE IF NOT EXISTS daraja_payments (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    shop_id INT NOT NULL,
    client_id INT NULL,
    reference VARCHAR(60) NOT NULL,
    amount_minor INT NOT NULL,
    phone VARCHAR(16) NOT NULL,
    checkout_request_id VARCHAR(80) NULL,
    callback_token_hash CHAR(64) NOT NULL,
    state VARCHAR(10) NOT NULL DEFAULT 'sending',
    result_code VARCHAR(12) NULL,
    result_desc VARCHAR(255) NULL,
    receipt VARCHAR(30) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    last_query_at DATETIME NULL,
    UNIQUE INDEX uq_daraja_payments_reference (shop_id, reference),
    INDEX idx_daraja_payments_client (client_id, created_at),
    INDEX idx_daraja_payments_token (callback_token_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The owner dashboard (see sql/migrations/20261224_001_owner_dashboard.sql).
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

-- The owner dashboard code the shop's primary device makes: never expires, links one dashboard once; only its hash kept.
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

-- Sign in on a new device with the shop's email (see migrations 20261230_001 and 20270102_001): an emailed code, plus
-- the administrator's authenticator code when secret_sealed is set. email_proof: 'code' | 'paid' | NULL (not confirmed).
CREATE TABLE IF NOT EXISTS shop_signins (
    shop_id INT NOT NULL PRIMARY KEY,
    email VARCHAR(190) NOT NULL,
    email_proof VARCHAR(10) NULL,
    email_verified_at DATETIME NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    secret_sealed TEXT NULL,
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

-- Emailed sign-in codes ('confirm': the main device proves the shop's email; 'signin': a new device signs in), hashed.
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

-- When the license server was last asked for a shop's paid email, and the email it named when none proved it yet.
CREATE TABLE IF NOT EXISTS shop_signin_checks (
    shop_id INT NOT NULL PRIMARY KEY,
    checked_at DATETIME NOT NULL,
    paid_email VARCHAR(190) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Wrong admin secrets, by network address (security check 2026-12-30): requireAdmin refuses an address for 15 minutes
-- after admin_failures_per_ip of them (default 10). Old rows are pruned by MaintenanceService.
CREATE TABLE IF NOT EXISTS admin_auth_failures (
    id INT AUTO_INCREMENT PRIMARY KEY,
    ip_address VARCHAR(45) NOT NULL,
    failed_at DATETIME NOT NULL,
    INDEX idx_admin_auth_failures_ip (ip_address, failed_at),
    INDEX idx_admin_auth_failures_at (failed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
