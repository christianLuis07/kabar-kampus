-- Kabar Kampus — Pembuatan Database dan Pengguna Aplikasi Berizin Minimum
-- Ganti <GANTI_PASSWORD_KUAT> sebelum dijalankan.
--
-- Untuk Amazon RDS (Private Subnet 1: 10.0.3.0/24):
--   Gunakan host '10.0.3.%' dan REQUIRE SSL agar hanya koneksi TLS dari
--   Private Subnet 1 yang diterima, serta TIDAK memakai akun master RDS untuk runtime.
--
-- Untuk pengujian lokal Windows/Linux:
--   Ganti '10.0.3.%' menjadi '127.0.0.1' (dan hapus REQUIRE SSL bila MySQL lokal tanpa TLS).

CREATE DATABASE IF NOT EXISTS kabar_kampus
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

-- === OPSI A: PRODUKSI AWS RDS (Direkomendasikan untuk Codex) ===
CREATE USER IF NOT EXISTS 'kabar_app'@'10.0.3.%'
    IDENTIFIED BY '<GANTI_PASSWORD_KUAT>'
    REQUIRE SSL;

GRANT SELECT, INSERT, UPDATE, DELETE
    ON kabar_kampus.*
    TO 'kabar_app'@'10.0.3.%';

-- Pastikan tidak ada izin DDL (CREATE/DROP/ALTER) atau SUPER/FILE.
REVOKE ALL PRIVILEGES ON *.* FROM 'kabar_app'@'10.0.3.%';
GRANT SELECT, INSERT, UPDATE, DELETE
    ON kabar_kampus.*
    TO 'kabar_app'@'10.0.3.%';

FLUSH PRIVILEGES;
