ALTER TABLE reservations
    ADD COLUMN status_v2 ENUM('pending','approved','rejected','cancelled'),
    ADD COLUMN applicant_name VARCHAR(255),
    ADD COLUMN applicant_email VARCHAR(255),
    ADD COLUMN applicant_phone_number VARCHAR(50),
    ADD COLUMN applicant_department VARCHAR(255),
    ADD COLUMN applicant_position VARCHAR(255),
    ADD COLUMN attachment_storage_key VARCHAR(100),
    ADD COLUMN attachment_original_name VARCHAR(255),
    ADD COLUMN attachment_media_type VARCHAR(255),
    ADD COLUMN attachment_size_bytes BIGINT UNSIGNED,
    ADD COLUMN rejection_reason VARCHAR(1000),
    ADD COLUMN cancellation_reason VARCHAR(1000),
    ADD COLUMN updated_at DATETIME,
    ADD COLUMN deleted_at DATETIME,
    ADD COLUMN version INT UNSIGNED NOT NULL DEFAULT 1;

ALTER TABLE admin_accounts
    ADD COLUMN is_active BOOLEAN NOT NULL DEFAULT FALSE,
    ADD COLUMN updated_at DATETIME;
