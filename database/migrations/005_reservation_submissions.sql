ALTER TABLE reservations
    ADD COLUMN submission_key_hash BINARY(32),
    ADD COLUMN submission_payload_hash BINARY(32),
    ADD UNIQUE KEY ux_reservations_submission_key (submission_key_hash);
