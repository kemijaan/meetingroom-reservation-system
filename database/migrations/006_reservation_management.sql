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
