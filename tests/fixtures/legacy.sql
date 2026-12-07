-- Fictional records for the checked-in V1 schema. All IDs and contact details are test-only.
INSERT INTO pemohon (id, nama_pemohon, jawatan, no_tel, jabatan, email, created_at) VALUES
    (11, 'Nur Aisyah Rekaan', 'Kerani', '000-0000000', 'Unit Contoh', 'aisyah@example.test', '2023-01-02 03:04:05'),
    (24, 'Jonathan Rékaan', NULL, '', NULL, 'jonathan@example.test', '2023-02-03 04:05:06');

INSERT INTO bilik (id, nama_bilik, kapasiti, description, created_at) VALUES
    (15, 'Bilik Contoh A', 3, 'Ruang demonstrasi', '2023-01-03 10:00:00'),
    (32, 'Bilik Contoh B', 0, NULL, '2023-01-04 11:00:00');

INSERT INTO tempahan (id, pemohon_id, bilik_id, tarikh_tempahan, tujuan, bilangan_ahli, pengerusi, status, lampiran, created_at) VALUES
    (41, 11, 15, '2024-06-14', 'Mesyuarat contoh', 10, 'Pengerusi Rekaan', 'Lulus', 'uploads/1700000000_fictional-agenda.pdf', '2024-05-01 03:00:00'),
    (42, 11, 15, '2024-06-14', 'Permohonan contoh A', NULL, NULL, 'Menunggu Pengesahan', NULL, '2024-05-02 04:00:00'),
    (43, 24, 15, '2024-06-14', 'Permohonan contoh B', 0, '', 'Menunggu Pengesahan', '', '2024-05-02 05:00:00'),
    (47, 24, 32, '2024-06-14', NULL, NULL, NULL, 'Gagal', NULL, '2024-05-05 06:00:00'),
    (50, 11, 32, '2024-06-14', 'Sesi petang', 2, NULL, 'Lulus', NULL, '2024-05-06 07:00:00');

INSERT INTO sesi_tempahan (id, tempahan_id, masa_mula, masa_tamat, created_at) VALUES
    (61, 41, '08:00:00', '09:00:00', '2024-05-01 03:00:01'),
    (62, 41, '09:00:00', '10:00:00', '2024-05-01 03:00:02'),
    (67, 42, '10:00:00', '11:00:00', '2024-05-02 04:00:01'),
    (69, 43, '10:30:00', '11:30:00', '2024-05-02 05:00:01'),
    (73, 47, '09:00:00', '09:30:00', '2024-05-05 06:00:01'),
    (75, 50, '09:00:00', '10:00:00', '2024-05-06 07:00:01');

-- Both hashes are for the fictional password FixtureOnly-Reservation-V2!.
INSERT INTO account (accountID, accountEmail, accountPassword, userName, userRole, created_at) VALUES
    (7, 'admin@example.test', '$2y$10$xuK0Ekiq9avkA7plyrFbWOIw4Bh2CecWh3ys1qqFYKUZfv.ntnjni', 'Pentadbir Rekaan', 'ADMIN', '2023-01-05 12:00:00'),
    (9, 'observer@example.test', '$2y$10$xuK0Ekiq9avkA7plyrFbWOIw4Bh2CecWh3ys1qqFYKUZfv.ntnjni', NULL, 'observer', '2023-01-06 13:00:00');

ALTER TABLE tempahan AUTO_INCREMENT = 120;
ALTER TABLE sesi_tempahan AUTO_INCREMENT = 150;
ALTER TABLE account AUTO_INCREMENT = 45;
