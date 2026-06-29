-- Meeting Room Reservation - sanitized DB schema (MySQL / MariaDB)
-- Run: mysql -u root -p your_database < schema.sql

CREATE DATABASE IF NOT EXISTS reservation_db CHARACTER SET = utf8mb4 COLLATE = utf8mb4_unicode_ci;
USE reservation_db;

-- Applicants
CREATE TABLE IF NOT EXISTS pemohon (
  id INT AUTO_INCREMENT PRIMARY KEY,
  nama_pemohon VARCHAR(255) NOT NULL,
  jawatan VARCHAR(255),
  no_tel VARCHAR(50),
  jabatan VARCHAR(255),
  email VARCHAR(255) NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY ux_pemohon_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Rooms
CREATE TABLE IF NOT EXISTS bilik (
  id INT AUTO_INCREMENT PRIMARY KEY,
  nama_bilik VARCHAR(255) NOT NULL,
  kapasiti INT DEFAULT 0,
  description TEXT,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY ux_bilik_nama (nama_bilik)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Bookings (header)
CREATE TABLE IF NOT EXISTS tempahan (
  id INT AUTO_INCREMENT PRIMARY KEY,
  pemohon_id INT NOT NULL,
  bilik_id INT NOT NULL,
  tarikh_tempahan DATE NOT NULL,
  tujuan VARCHAR(500),
  bilangan_ahli INT,
  pengerusi VARCHAR(255),
  status ENUM('Menunggu Pengesahan','Lulus','Gagal') NOT NULL DEFAULT 'Menunggu Pengesahan',
  lampiran VARCHAR(1000),
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (pemohon_id) REFERENCES pemohon(id) ON DELETE RESTRICT ON UPDATE CASCADE,
  FOREIGN KEY (bilik_id) REFERENCES bilik(id)     ON DELETE RESTRICT ON UPDATE CASCADE,
  INDEX idx_tempahan_tarikh (tarikh_tempahan),
  INDEX idx_tempahan_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Sessions (one row per time slot)
CREATE TABLE IF NOT EXISTS sesi_tempahan (
  id INT AUTO_INCREMENT PRIMARY KEY,
  tempahan_id INT NOT NULL,
  masa_mula TIME NOT NULL,
  masa_tamat TIME NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (tempahan_id) REFERENCES tempahan(id) ON DELETE CASCADE ON UPDATE CASCADE,
  INDEX idx_sesi_tempahan_tempahan (tempahan_id),
  INDEX idx_sesi_time (masa_mula, masa_tamat)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Admin accounts
CREATE TABLE IF NOT EXISTS account (
  accountID INT AUTO_INCREMENT PRIMARY KEY,
  accountEmail VARCHAR(255) NOT NULL,
  accountPassword VARCHAR(255) NOT NULL, -- store password_hash()
  userName VARCHAR(255),
  userRole VARCHAR(50) DEFAULT 'admin',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY ux_account_email (accountEmail)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Optional: example rooms (generic, non-identifying)
INSERT INTO bilik (nama_bilik, kapasiti, description) VALUES
  ('Main Hall', 100, 'Large hall suitable for large meetings'),
  ('Small Meeting Room', 10, 'Small room for up to 10 people')
ON DUPLICATE KEY UPDATE nama_bilik = VALUES(nama_bilik);
