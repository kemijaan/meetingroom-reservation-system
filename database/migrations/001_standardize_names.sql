ALTER TABLE tempahan DROP FOREIGN KEY tempahan_ibfk_1, DROP FOREIGN KEY tempahan_ibfk_2;
ALTER TABLE sesi_tempahan DROP FOREIGN KEY sesi_tempahan_ibfk_1;

RENAME TABLE pemohon TO applicants, bilik TO rooms, tempahan TO reservations,
    sesi_tempahan TO reservation_sessions, account TO admin_accounts;

ALTER TABLE applicants
    CHANGE nama_pemohon name VARCHAR(255) NOT NULL,
    CHANGE jawatan position VARCHAR(255) NULL,
    CHANGE no_tel phone_number VARCHAR(50) NULL,
    CHANGE jabatan department VARCHAR(255) NULL;

ALTER TABLE rooms
    CHANGE nama_bilik name VARCHAR(255) NOT NULL,
    CHANGE kapasiti capacity INT DEFAULT 0;

ALTER TABLE reservations
    CHANGE pemohon_id applicant_id INT NOT NULL,
    CHANGE bilik_id room_id INT NOT NULL,
    CHANGE tarikh_tempahan reservation_date DATE NOT NULL,
    CHANGE tujuan purpose VARCHAR(500) NULL,
    CHANGE bilangan_ahli attendee_count INT NULL,
    CHANGE pengerusi chairperson VARCHAR(255) NULL,
    CHANGE lampiran legacy_attachment_path VARCHAR(1000) NULL;

ALTER TABLE reservation_sessions
    CHANGE tempahan_id reservation_id INT NOT NULL,
    CHANGE masa_mula start_time TIME NOT NULL,
    CHANGE masa_tamat end_time TIME NOT NULL;

ALTER TABLE admin_accounts
    CHANGE accountID id INT NOT NULL AUTO_INCREMENT,
    CHANGE accountEmail email VARCHAR(255) NOT NULL,
    CHANGE accountPassword password_hash VARCHAR(255) NOT NULL,
    CHANGE userName display_name VARCHAR(255) NULL,
    CHANGE userRole legacy_role VARCHAR(50) NULL;
