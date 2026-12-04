-- Every brand-new device registration (each one creates a shop), by network address: register_device needs no account,
-- so without a limit anyone could create devices and shops without end. Old rows are pruned by MaintenanceService.
CREATE TABLE IF NOT EXISTS registration_attempts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    ip_address VARCHAR(45) NOT NULL,
    attempted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX (ip_address, attempted_at),
    INDEX (attempted_at)
);
