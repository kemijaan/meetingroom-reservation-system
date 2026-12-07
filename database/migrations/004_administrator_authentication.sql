ALTER TABLE admin_accounts
    ADD COLUMN session_version INT UNSIGNED NOT NULL DEFAULT 1,
    ADD COLUMN password_reset_digest BINARY(32),
    ADD COLUMN password_reset_expires_at DATETIME,
    ADD UNIQUE KEY ux_admin_accounts_password_reset_digest (password_reset_digest);

CREATE TABLE admin_login_limits (
    bucket_key BINARY(32) NOT NULL PRIMARY KEY,
    attempts INT UNSIGNED NOT NULL,
    expires_at DATETIME NOT NULL,
    KEY idx_admin_login_limits_expires_at (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
