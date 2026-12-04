-- The shop's license as the license server knows it (LicenseCheck), next to what the shop's main device reports
-- (license_state, ...). license_problem_since: when a check first found the shop without an active license - the
-- grace period counts from there. license_verified_detail: what every device of the shop holds (JSON).
ALTER TABLE shops
    ADD COLUMN license_verified_state VARCHAR(16) NULL,
    ADD COLUMN license_verified_until DATETIME NULL,
    ADD COLUMN license_verified_device VARCHAR(64) NULL,
    ADD COLUMN license_verified_detail TEXT NULL,
    ADD COLUMN license_verified_at DATETIME NULL,
    ADD COLUMN license_problem_since DATETIME NULL,
    ADD COLUMN license_check_error VARCHAR(255) NULL;

-- Switches the vendor sets from the dashboard (license_enforcement: off | payments | full; license_grace_days).
CREATE TABLE IF NOT EXISTS platform_settings (
    name VARCHAR(64) PRIMARY KEY,
    value VARCHAR(255) NOT NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);
