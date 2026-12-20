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
    updated_by_client_id INT NULL,
    FOREIGN KEY (shop_id) REFERENCES shops(id) ON DELETE CASCADE,
    FOREIGN KEY (updated_by_client_id) REFERENCES clients(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One M-Pesa prompt sent on a shop's own Daraja keys, by the sale's reference (its number). state: sending (asked
-- Safaricom, no answer yet), waiting (on the customer's phone), paid, failed. Safaricom's callback finds the row by the
-- token in its address; a payment counts as paid only when Safaricom's own STK query says so.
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
    INDEX idx_daraja_payments_token (callback_token_hash),
    FOREIGN KEY (shop_id) REFERENCES shops(id) ON DELETE CASCADE,
    FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
