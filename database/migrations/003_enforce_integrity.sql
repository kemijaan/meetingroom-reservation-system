ALTER TABLE applicants DROP INDEX ux_pemohon_email, ADD UNIQUE KEY ux_applicants_email (email);
ALTER TABLE rooms DROP INDEX ux_bilik_nama, ADD UNIQUE KEY ux_rooms_name (name);

ALTER TABLE reservations
    DROP INDEX idx_tempahan_tarikh,
    DROP INDEX idx_tempahan_status,
    DROP INDEX pemohon_id,
    DROP INDEX bilik_id,
    DROP COLUMN status,
    CHANGE status_v2 status ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
    MODIFY applicant_name VARCHAR(255) NOT NULL,
    MODIFY applicant_email VARCHAR(255) NOT NULL,
    ADD KEY idx_reservations_applicant_id (applicant_id),
    ADD KEY idx_reservations_room_date_status_deleted (room_id, reservation_date, status, deleted_at),
    ADD KEY idx_reservations_status_deleted_date (status, deleted_at, reservation_date),
    ADD KEY idx_reservations_date_id (reservation_date, id),
    ADD CONSTRAINT fk_reservations_applicant FOREIGN KEY (applicant_id) REFERENCES applicants (id) ON DELETE RESTRICT ON UPDATE CASCADE,
    ADD CONSTRAINT fk_reservations_room FOREIGN KEY (room_id) REFERENCES rooms (id) ON DELETE RESTRICT ON UPDATE CASCADE;

ALTER TABLE reservation_sessions
    DROP INDEX idx_sesi_tempahan_tempahan,
    DROP INDEX idx_sesi_time,
    ADD KEY idx_reservation_sessions_reservation_time (reservation_id, start_time, end_time),
    ADD CONSTRAINT fk_reservation_sessions_reservation FOREIGN KEY (reservation_id) REFERENCES reservations (id) ON DELETE RESTRICT ON UPDATE CASCADE,
    ADD CONSTRAINT chk_reservation_sessions_time_range CHECK (start_time >= '00:00:00' AND start_time < end_time AND end_time < '24:00:00');

ALTER TABLE admin_accounts
    DROP INDEX ux_account_email,
    ADD UNIQUE KEY ux_admin_accounts_email (email),
    MODIFY is_active BOOLEAN NOT NULL DEFAULT TRUE,
    ADD CONSTRAINT chk_admin_accounts_is_active CHECK (is_active IN (0, 1));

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
