-- V2 fresh installation. Load into an explicitly selected empty database.
CREATE TABLE applicants (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    position VARCHAR(255),
    phone_number VARCHAR(50),
    department VARCHAR(255),
    email VARCHAR(255) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY ux_applicants_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE rooms (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    capacity INT DEFAULT 0,
    description TEXT,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY ux_rooms_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE reservations (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    applicant_id INT NOT NULL,
    room_id INT NOT NULL,
    reservation_date DATE NOT NULL,
    purpose VARCHAR(500),
    attendee_count INT,
    chairperson VARCHAR(255),
    legacy_attachment_path VARCHAR(1000),
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    status ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
    applicant_name VARCHAR(255) NOT NULL,
    applicant_email VARCHAR(255) NOT NULL,
    applicant_phone_number VARCHAR(50),
    applicant_department VARCHAR(255),
    applicant_position VARCHAR(255),
    attachment_storage_key VARCHAR(100),
    attachment_original_name VARCHAR(255),
    attachment_media_type VARCHAR(255),
    attachment_size_bytes BIGINT UNSIGNED,
    rejection_reason VARCHAR(1000),
    cancellation_reason VARCHAR(1000),
    updated_at DATETIME,
    deleted_at DATETIME,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    submission_key_hash BINARY(32),
    submission_payload_hash BINARY(32),
    UNIQUE KEY ux_reservations_submission_key (submission_key_hash),
    KEY idx_reservations_applicant_id (applicant_id),
    KEY idx_reservations_room_date_status_deleted (room_id, reservation_date, status, deleted_at),
    KEY idx_reservations_status_deleted_date (status, deleted_at, reservation_date),
    KEY idx_reservations_date_id (reservation_date, id),
    CONSTRAINT fk_reservations_applicant FOREIGN KEY (applicant_id) REFERENCES applicants (id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_reservations_room FOREIGN KEY (room_id) REFERENCES rooms (id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE reservation_sessions (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    reservation_id INT NOT NULL,
    start_time TIME NOT NULL,
    end_time TIME NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_reservation_sessions_reservation_time (reservation_id, start_time, end_time),
    CONSTRAINT fk_reservation_sessions_reservation FOREIGN KEY (reservation_id) REFERENCES reservations (id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT chk_reservation_sessions_time_range CHECK (start_time >= '00:00:00' AND start_time < end_time AND end_time < '24:00:00')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE admin_accounts (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(255) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    display_name VARCHAR(255),
    legacy_role VARCHAR(50),
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    updated_at DATETIME,
    session_version INT UNSIGNED NOT NULL DEFAULT 1,
    password_reset_digest BINARY(32),
    password_reset_expires_at DATETIME,
    UNIQUE KEY ux_admin_accounts_email (email),
    UNIQUE KEY ux_admin_accounts_password_reset_digest (password_reset_digest),
    CONSTRAINT chk_admin_accounts_is_active CHECK (is_active IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE admin_login_limits (
    bucket_key BINARY(32) NOT NULL PRIMARY KEY,
    attempts INT UNSIGNED NOT NULL,
    expires_at DATETIME NOT NULL,
    KEY idx_admin_login_limits_expires_at (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE audit_logs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    admin_account_id INT NOT NULL,
    action VARCHAR(64) NOT NULL,
    entity_type VARCHAR(50) NOT NULL,
    entity_id INT NOT NULL,
    previous_values JSON,
    new_values JSON,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_audit_logs_admin_created (admin_account_id, created_at),
    KEY idx_audit_logs_entity_created (entity_type, entity_id, created_at),
    CONSTRAINT fk_audit_logs_admin FOREIGN KEY (admin_account_id) REFERENCES admin_accounts (id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE schema_migrations (
    version VARCHAR(64) NOT NULL PRIMARY KEY,
    started_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    applied_at TIMESTAMP NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Keep the Phase 4 inspection definitions aligned with migration 006.
CREATE TABLE reservation_attachment_history (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    reservation_id INT NOT NULL,
    storage_key VARCHAR(100) NOT NULL,
    original_name VARCHAR(255),
    media_type VARCHAR(255),
    size_bytes BIGINT UNSIGNED,
    archived_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_reservation_attachment_history_reservation (reservation_id, id),
    CONSTRAINT fk_reservation_attachment_history_reservation FOREIGN KEY (reservation_id)
        REFERENCES reservations (id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE ALGORITHM=TEMPTABLE SQL SECURITY DEFINER VIEW v_all_reservations AS
SELECT r.id AS reservation_id, r.applicant_name, r.applicant_department, b.name AS room_name,
    r.reservation_date, COUNT(s.id) AS session_count,
    GROUP_CONCAT(CONCAT(s.start_time, '-', s.end_time) ORDER BY s.start_time, s.end_time, s.id SEPARATOR ' | ') AS session_intervals,
    r.purpose AS meeting_purpose, r.status AS reservation_status, r.created_at, r.updated_at, r.deleted_at
FROM reservations r
JOIN rooms b ON b.id = r.room_id
LEFT JOIN reservation_sessions s ON s.reservation_id = r.id
GROUP BY r.id, r.applicant_name, r.applicant_department, b.name, r.reservation_date,
    r.purpose, r.status, r.created_at, r.updated_at, r.deleted_at;

CREATE ALGORITHM=TEMPTABLE SQL SECURITY DEFINER VIEW v_pending_reservations AS
SELECT * FROM v_all_reservations WHERE reservation_status = 'pending' AND deleted_at IS NULL;

CREATE ALGORITHM=TEMPTABLE SQL SECURITY DEFINER VIEW v_approved_reservations AS
SELECT * FROM v_all_reservations WHERE reservation_status = 'approved' AND deleted_at IS NULL;

CREATE ALGORITHM=TEMPTABLE SQL SECURITY DEFINER VIEW v_rejected_reservations AS
SELECT * FROM v_all_reservations WHERE reservation_status = 'rejected' AND deleted_at IS NULL;

CREATE ALGORITHM=TEMPTABLE SQL SECURITY DEFINER VIEW v_cancelled_reservations AS
SELECT * FROM v_all_reservations WHERE reservation_status = 'cancelled' AND deleted_at IS NULL;

CREATE ALGORITHM=TEMPTABLE SQL SECURITY DEFINER VIEW v_deleted_reservations AS
SELECT * FROM v_all_reservations WHERE deleted_at IS NOT NULL;

INSERT INTO schema_migrations (version, applied_at) VALUES
    ('001_standardize_names', CURRENT_TIMESTAMP),
    ('002_backfill_reservations', CURRENT_TIMESTAMP),
    ('003_enforce_integrity', CURRENT_TIMESTAMP),
    ('004_administrator_authentication', CURRENT_TIMESTAMP),
    ('005_reservation_submissions', CURRENT_TIMESTAMP),
    ('006_reservation_management', CURRENT_TIMESTAMP);
