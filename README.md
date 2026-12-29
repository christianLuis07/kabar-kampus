# Kabar Kampus — Portal Berita & Pengumuman Kampus (UAS KWC)

Aplikasi web **Kabar Kampus** adalah portal berita dan pengumuman kampus berbasis **PHP native**, **MySQL**, dan **Nginx** yang dirancang sesuai topologi arsitektur 3-tier custom VPC pada `Laporan_Kemajuan_Tahap1_UAS_KWC.docx` (Gambar 2.1, Region `us-east-1`, VPC `10.0.0.0/16`).

## Ringkasan Arsitektur

- **Web Tier (`Public Subnet 1` `10.0.1.0/24`, AZ-a):** EC2 Web Server / Bastion menjalankan Nginx reverse proxy (HTTP port `80`) menuju App Server port `8080`, bersama NAT Gateway. (`Public Subnet 2` `10.0.2.0/24` dicadangkan / *reserved*).
- **App Tier (`Private Subnet 1` `10.0.3.0/24`, AZ-a):** EC2 App Server menjalankan Nginx port `8080` + PHP-FPM melalui Unix socket. Aplikasi mengakses RDS MySQL pada port `3306` dengan TLS terverifikasi dan mengunggah media ke Amazon S3 privat melalui **S3 Gateway Endpoint**.
- **Database Tier (`Private Subnet 1` `10.0.3.0/24` + DB Subnet Group `Private Subnet 2` `10.0.4.0/24`):** Amazon RDS MySQL Single-AZ, hanya menerima koneksi dari `SG-AppServer` dengan akun aplikasi berizin minimum (`SELECT, INSERT, UPDATE, DELETE`).
- **Regional / Serverless Services (`us-east-1`):**
  - **Amazon S3 (privat, Block Public Access ON):** Menyimpan gambar utama berita di bawah prefix `articles/YYYY/MM/<acak>.{jpg,png}`. Objek diakses browser lewat endpoint aplikasi `/media/berita/{id}` yang memverifikasi status publikasi sebelum menerbitkan *presigned GET URL* berumur singkat.
  - **AWS Lambda (di luar VPC, tidak terhubung ke RDS):** Dipicu oleh `s3:ObjectCreated:*` pada prefix `articles/`, memeriksa metadata objek, menulis log JSON terstruktur ke CloudWatch Logs, dan mengirim notifikasi ke Amazon SNS.
  - **Amazon CloudWatch & SNS:** CloudWatch Agent mengirim log aplikasi, Nginx, dan PHP-FPM (retensi 7 hari), sedangkan CloudWatch Alarm utilisasi CPU EC2 mengirim peringatan ke topik SNS menuju email admin.

> Tidak menggunakan CloudFront, ALB, Auto Scaling, DynamoDB, Redis, Kubernetes, atau layanan berbayar tambahan lainnya.

## Fitur Utama

- **Publik:** Daftar berita terpublikasi, pagination, pencarian kata kunci, filter kategori, halaman detail berita, dan tampilan responsif Bahasa Indonesia (CSS lokal & JS ringan tanpa framework frontend maupun proses build Node). Berita `draft` tidak tampil di halaman depan, pencarian, filter, URL langsung `/berita/{slug}`, maupun endpoint media `/media/berita/{id}`.
- **Admin (`/admin`):** Login/logout dengan regenerasi session ID dan rate-limit berbasis MySQL lintas request, dasbor ringkas dari data asli basis data, CRUD kategori, CRUD berita (teks biasa ter-escape, status `draft`/`published`), unggah/ganti/hapus gambar utama (validasi konten + re-encode GD JPEG/PNG, tolak SVG/executable), serta penghapusan objek media saat berita dihapus atau gambar diganti.

Pemrosesan gambar memeriksa anggaran memori sebelum dekode. Pada batas produksi 128 MB, gambar 4000×4000 ditolak melalui pesan validasi, sedangkan JPEG/PNG 3000×3000 lulus uji regresi. `health-check.php` memeriksa konfigurasi dan database; I/O S3 dibuktikan lewat alur unggah/tampil/hapus pada demo.

## Versi Dependensi Tercatat

| Komponen | Pengujian Lokal (Windows) | Target Deployment Linux (EC2) |
|---|---|---|
| PHP | 8.2.28 (NTS x64) | 8.3 (Ubuntu 24.04 LTS) — kompatibel `>=8.2` |
| Composer | 2.9.5 (`composer.lock` disertakan) | 2.x |
| AWS SDK for PHP | `aws/aws-sdk-php` `3.415.6` (`aws/aws-crt-php` `1.2.7`, `guzzlehttp/guzzle` `8.9.1`) | Sama via `composer install --no-dev` |
| MySQL | 8.0.30 (uji lokal yang sudah tersedia) | Amazon RDS MySQL 8.4, minor yang masih didukung dan tersedia di lab; belum diuji |
| Nginx | 1.22.0 (uji reverse proxy lokal) | Nginx 1.24 (Ubuntu 24.04 LTS) |
| Python (Lambda) | 3.12.4 (`boto3` `1.43.108` untuk uji mock) | AWS Lambda `python3.12` / `python3.13` |

Ekstensi PHP wajib: `pdo`, `pdo_mysql`, `gd`, `fileinfo`, `mbstring`, `json`, `openssl`, `curl`.

## Menjalankan Secara Lokal (Mode `local`, Tanpa Akun AWS)

1. Pastikan MySQL 8.0 berjalan secara lokal dan buat basis data serta user aplikasi berizin minimum (`SELECT, INSERT, UPDATE, DELETE`):
   ```sql
   CREATE DATABASE IF NOT EXISTS kabar_kampus CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER IF NOT EXISTS 'kabar_app'@'127.0.0.1' IDENTIFIED BY '<password_lokal>';
   GRANT SELECT, INSERT, UPDATE, DELETE ON kabar_kampus.* TO 'kabar_app'@'127.0.0.1';
   FLUSH PRIVILEGES;
   ```
2. Salin `.env.example` menjadi `.env` (di root proyek, **di luar `public/`**) lalu sesuaikan `DB_HOST`, `DB_PORT`, `DB_USER`, dan `DB_PASSWORD`.
3. Pasang dependensi Composer (jika `vendor/` belum ada):
   ```bash
   composer install --no-interaction
   ```
4. Jalankan migrasi (memakai kredensial DDL/root), buat akun admin tanpa password bawaan, lalu isi data demonstrasi:
   ```bash
   php bin/migrate.php --db-user=root --db-password=
   php bin/create-admin.php --username=admin --name="Redaksi Demo"
   php bin/seed-demo.php
   php bin/health-check.php
   ```
5. Jalankan server pengembangan PHP (atau Nginx reverse proxy lokal seperti pada pengujian E2E):
   ```bash
   php -S 127.0.0.1:8080 -t public
   ```
   Akses portal publik di `http://127.0.0.1:8080/` dan panel admin di `http://127.0.0.1:8080/admin/login`.

## Menjalankan Pengujian Otomatis

```bash
# 1. Unit test, mock AWS SDK (S3Storage), validasi gambar, dan integrasi MySQL lokal
php tests/run_tests.php

# 2. Pengujian HTTP E2E melalui reverse proxy Nginx lokal (Web :8088 -> App :8089 -> PHP-CGI)
#    (pastikan stack lokal berjalan dan set TEST_ADMIN_PASS sesuai password akun admin uji)
php tests/run_http_e2e.php --web=http://127.0.0.1:8088 --app=http://127.0.0.1:8089 --admin-user=admin --admin-pass-env=TEST_ADMIN_PASS

# 3. Pengujian AWS Lambda dengan mock botocore.stub.Stubber
python -m unittest discover -s lambda/tests -v
```

## Dokumen Terkait

- [HANDOFF_CODEX.md](HANDOFF_CODEX.md) — Ringkasan handoff lengkap untuk deployment AWS oleh Codex.
- [docs/DEPLOYMENT_LINUX.md](docs/DEPLOYMENT_LINUX.md) — Panduan deployment Linux, Nginx, PHP-FPM, RDS TLS, S3 Bucket Policy, dan SSH tunnel admin.
- [docs/LAMBDA_MONITORING.md](docs/LAMBDA_MONITORING.md) — Desain Lambda, CloudWatch Agent, CloudWatch Alarm, SNS, retensi log, dan dampak NAT Gateway.
- [docs/DEMO_CHECKLIST.md](docs/DEMO_CHECKLIST.md) — Daftar periksa live demo UAS end-to-end.
- [lambda/README.md](lambda/README.md) — Panduan pengemasan dan deployment fungsi Lambda.
