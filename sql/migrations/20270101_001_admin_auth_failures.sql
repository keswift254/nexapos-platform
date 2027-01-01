-- Wrong admin secrets, by network address (security check 2026-12-30): requireAdmin refuses an address for 15 minutes
-- after admin_failures_per_ip of them (default 10). Old rows are pruned by MaintenanceService.
CREATE TABLE IF NOT EXISTS admin_auth_failures (
    id INT AUTO_INCREMENT PRIMARY KEY,
    ip_address VARCHAR(45) NOT NULL,
    failed_at DATETIME NOT NULL,
    INDEX idx_admin_auth_failures_ip (ip_address, failed_at),
    INDEX idx_admin_auth_failures_at (failed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
