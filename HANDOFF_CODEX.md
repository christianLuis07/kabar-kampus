# HANDOFF_CODEX.md — Kabar Kampus (UAS Keamanan Web dan Cloud)

Dokumen serah terima ini merangkum seluruh artefak kode, konfigurasi, hasil pengujian lokal/mock, keterbatasan, serta daftar pekerjaan AWS yang diserahkan kepada **Codex** untuk deployment pada lingkungan AWS Academy Learner Lab (`us-east-1`, VPC `10.0.0.0/16`).

> **Batas pengerjaan lokal:** Seluruh kode aplikasi, migrasi, CLI, skrip Lambda, konfigurasi Nginx/PHP-FPM/CloudWatch, dan pengujian lokal/mock telah diselesaikan pada `D:\kuliah\Semester 5\Keamanan Web dan Cloud\UAS\kabar-kampus`. **Belum ada resource AWS yang dibuat** dan **tidak ada `git commit` / `git push`** yang dijalankan.

---

## 0. Revisi Codex Setelah Review Pra-AWS — 28 Desember 2026

Temuan review sudah ditangani pada kode dan panduan; hasil lama pada bagian 3 tetap merupakan riwayat pengujian Antigravity sebelum revisi.

- **F1:** Target RDS diperbarui menjadi MySQL 8.4 dengan minor yang masih didukung dan tersedia di lab untuk menghindari pilihan MySQL 8.0 Extended Support. Uji aktual pada 8.4 masih menunggu; MySQL lokal yang tersedia tetap 8.0.30.
- **F2:** Processor memakai satu kanvas GD, melepas referensi gambar, dan memeriksa anggaran memori sebelum dekode. Pada 128 MB, JPEG/PNG 4000×4000 ditolak melalui validasi dan 3000×3000 berhasil diproses; transparansi PNG tetap terjaga. Pool FPM dibatasi dua worker untuk instance 1 GB.
- **F3:** Log aplikasi/PHP diberi owner `www-data` dan mode `0640` tanpa mengosongkan isinya. Log kesalahan worker PHP dipindah ke `/var/log/kabar-kampus/php-error.log` dan konfigurasi Agent diselaraskan. Permission dan FPM Linux belum diuji langsung.
- **F4:** S3Client produksi memakai provider instance profile IMDSv2 secara eksplisit tanpa default credential chain atau fallback IMDSv1. Injeksi client untuk mock tetap didukung.
- **F5:** Panduan membedakan role `LabRole` dari instance profile EC2, biasanya `LabInstanceProfile`; nama/izin aktual perlu diperiksa di lab.
- **F6:** Health check menyatakan konfigurasi/database OK dan storage I/O belum diuji. Pembuktian S3 tetap melalui unggah/tampil/hapus sesuai checklist, tanpa menambah fitur pemeriksaan AWS otomatis.
- **F7:** Langkah pemasangan/verifikasi Composer dan kepemilikan folder untuk user deploy ditambahkan.

**Hasil ulang aktual:** 18 pengujian PHP (termasuk tiga regresi), 23 pengujian Lambda mock, dan tujuh skenario HTTP E2E lulus dengan exit code 0. Stack HTTP memakai PHP-CGI Windows dengan `memory_limit=128M`. Lint 54 berkas PHP, 10 JSON, dua Python, dua skrip Bash, validasi Composer, serta persyaratan platform juga lulus. Admin uji sementara dihapus setelah E2E. Tidak ada perubahan tampilan atau penambahan layanan AWS.

**Belum diverifikasi:** RDS MySQL 8.4/TLS nyata, PHP 8.3-FPM Linux beserta permission log, instance profile dalam akun lab, routing/SG/NACL, dan integrasi AWS/SNS nyata. Belum ada resource AWS dibuat, commit, atau push.

---

## 1. Struktur & Berkas Penting

| Path | Peran |
|---|---|
| `public/index.php` | Front controller tunggal (**satu-satunya document root** Nginx App Server). |
| `public/assets/css/app.css`, `public/assets/js/app.js` | Aset lokal responsif (tanpa framework frontend, tanpa CDN eksternal, tanpa build Node). |
| `src/Config.php` | Validasi konfigurasi ketat; menolak kunci AWS dalam berkas konfigurasi & menolak fallback diam-diam dari mode `aws` ke `local`. S3Storage menegakkan penggunaan instance profile. |
| `src/Database.php` | Koneksi PDO MySQL dengan prepared statements native (`ATTR_EMULATE_PREPARES=false`) serta verifikasi sertifikat dan hostname TLS wajib pada mode `aws`. |
| `src/App.php` | Router, pembatasan IP admin opsional (`ADMIN_ALLOWED_CIDRS`), security headers (`CSP`, `X-Frame-Options`, `nosniff`), dan error boundary tanpa stack trace. |
| `src/Http/{Request,Response,Session,HttpException}.php` | Lapisan HTTP & sesi aman (`HttpOnly`, `SameSite=Lax`, `SESSION_COOKIE_SECURE` eksplisit, `session_regenerate_id(true)`, timeout idle & absolut, CSRF). |
| `src/Storage/{StorageInterface,LocalStorage,S3Storage,StorageFactory,MediaDelivery,StorageException}.php` | Abstraksi penyimpanan `local` (di luar `public/`) dan `aws` (Amazon S3 privat dengan `SSE=AES256`, tanpa ACL publik, presigned GET URL berumur singkat, kredensial sementara dari instance profile EC2). |
| `src/Service/{ImageProcessor,AuthService,CategoryService,ArticleService,MediaService}.php` | Validasi & re-encode gambar JPEG/PNG (batas ukuran, dimensi, total piksel, tolak SVG/executable, nama acak), autentikasi + rate-limit lintas request, CRUD transaksional + pembersihan media, serta kontrol akses media draft vs published. |
| `src/Repository/{Admin,Category,Article,LoginAttempt}Repository.php` | Kueri SQL berparameter (prepared statements). |
| `src/Controller/*` & `templates/**/*` | Halaman publik (daftar, pagination, pencarian, filter kategori, detail) & panel admin (login, dasbor, CRUD kategori, CRUD berita). |
| `database/migrations/001_init.sql` | Skema tabel `admins`, `categories`, `articles`, `login_attempts`, `schema_migrations`. |
| `database/setup_app_user.sql` | Template pembuatan user DB aplikasi berizin minimum (`SELECT, INSERT, UPDATE, DELETE`, `REQUIRE SSL`) agar runtime tidak memakai akun master RDS. |
| `bin/{migrate,create-admin,seed-demo,health-check}.php` | CLI migrasi, pembuatan admin aman tanpa password bawaan tetap, seed data demonstrasi (`[DATA DEMO]`), dan cek kesehatan runtime. |
| `.env.example` & `deploy/app.env.aws.example` | Contoh konfigurasi lokal dan AWS produksi (tanpa rahasia). |
| `deploy/nginx/{web-server,app-server}.conf` | Konfigurasi Nginx Web Server (port `80` reverse proxy, blokir `/admin` di HTTP publik) & App Server (port `8080` -> PHP-FPM Unix socket). |
| `deploy/php-fpm/kabar-kampus.conf` | Pool PHP-FPM 8.3 khusus untuk `t2.micro`/`t3.micro` dengan `env[KABAR_ENV_FILE]=/etc/kabar-kampus/app.env` dan hardening runtime. |
| `deploy/s3/bucket-policy-example.json` | Contoh S3 Bucket Policy (wajib TLS, tolak ACL publik, batasi `PutObject`/`DeleteObject` ke VPC Endpoint tanpa memblokir presigned `GetObject` browser maupun `HeadObject` Lambda). |
| `lambda/handler.py`, `lambda/s3-notification.json`, `lambda/events/*.json`, `lambda/tests/test_handler.py`, `lambda/README.md` | Fungsi Lambda Python 3.12/3.13 (di luar VPC, tidak ke RDS), template trigger S3, contoh event, dan 23 pengujian mock `botocore.stub.Stubber`. |
| `deploy/cloudwatch/{amazon-cloudwatch-agent,web-server-agent}.json`, `install-agent-ubuntu.sh`, `cpu-alarm.sh` | Konfigurasi CloudWatch Agent (retensi 7 hari), skrip instalasi Ubuntu 24.04, dan skrip pembuatan alarm CPU EC2 -> SNS. |
| `docs/{DEPLOYMENT_LINUX,LAMBDA_MONITORING,DEMO_CHECKLIST}.md` | Panduan deployment Linux/AWS, catatan arsitektur Lambda & monitoring, serta checklist live demo UAS. |
| `tests/{run_tests,run_http_e2e}.php` | Suite pengujian unit/mock/integrasi MySQL dan suite pengujian HTTP E2E melalui reverse proxy Nginx lokal. |

---

## 2. Perintah Penting (Lokal & Deployment)

```bash
# Cek sintaks PHP (PowerShell / Bash)
php -l public/index.php

# Instal dependensi dari composer.lock (produksi Linux)
composer install --no-dev --optimize-autoloader --no-interaction

# Migrasi tabel (gunakan kredensial DDL/master, bukan user kabar_app)
MIGRATION_DB_USER=<master> MIGRATION_DB_PASSWORD='<pass>' php bin/migrate.php

# Buat akun admin (interaktif tanpa gema password, atau lewat --password-stdin)
php bin/create-admin.php --username=admin --name="Redaksi Kabar Kampus"

# Isi data demonstrasi (berlabel [DATA DEMO]) & cek kesehatan sistem
php bin/seed-demo.php
php bin/health-check.php

# Jalankan pengujian unit + mock AWS SDK + integrasi MySQL lokal
php tests/run_tests.php

# Jalankan pengujian Lambda dengan mock botocore Stubber
python -m unittest discover -s lambda/tests -v
```

---

## 3. Riwayat Pengujian Antigravity Sebelum Revisi Codex

Seluruh hasil di bawah ini dijalankan langsung pada `2026-12-28` (Windows 11, PHP `8.2.28`, Composer `2.9.5`, MySQL `8.0.30`, Nginx `1.22.0`, Python `3.12.4`, `boto3` `1.43.108`).

### A. Pengujian Lokal Nyata (Tanpa AWS)
| Pengujian | Perintah / Target | Hasil Aktual |
|---|---|---|
| Sintaks seluruh berkas PHP | `php -l` pada 53 berkas `.php` (di luar `vendor/`, `.cache/`, `.local/`) | **LULUS** (`53` berkas, `0` galat sintaks) |
| Sintaks Python Lambda & tes | `python -m py_compile lambda/handler.py lambda/tests/test_handler.py` | **LULUS** (`exit code 0`) |
| Validasi JSON konfigurasi & event | `python -m json.tool` pada 7 berkas JSON (`lambda/` & `deploy/cloudwatch/`) | **LULUS** (7/7 `exit code 0`) |
| Sintaks skrip shell Linux (LF) | `bash -n deploy/cloudwatch/{install-agent-ubuntu,cpu-alarm}.sh` | **LULUS** (`exit code 0`, `has_CRLF=False`) |
| Validasi konfigurasi Nginx | `nginx -t` pada template produksi (`web-server.conf` & `app-server.conf` diadaptasi path/socket Windows) dan konfigurasi reverse proxy lokal | **LULUS** (`syntax is ok`, `test is successful`, `exit code 0`) |
| Migrasi, CLI admin, seed demo, health check | `bin/migrate.php`, `bin/create-admin.php --password-stdin`, `bin/seed-demo.php`, `bin/health-check.php` pada MySQL 8.0.30 lokal (`127.0.0.1:3307`) | **LULUS** (`1` migrasi, `1` admin, `5` kategori, `12` berita demo: `10` published + `2` draft, `Status: OK`) |
| Integrasi MySQL lokal (`tests/run_tests.php` bagian `LOCAL-DB`) | Izin minimum `kabar_app` (DDL `CREATE TABLE` ditolak), CRUD kategori, CRUD berita + upload/ganti/hapus gambar lokal, isolasi draft, rollback transaksi saat storage gagal | **LULUS** (`4/4` kasus `LOCAL-DB`) |
| Pengujian HTTP E2E melalui Reverse Proxy Nginx lokal (`tests/run_http_e2e.php`) | Stack nyata `Web Nginx :8088 -> App Nginx :8089 -> PHP-CGI :9123 -> MySQL :3307`: beranda + header keamanan, blokir `/.env` (`404`), `/index.php` (`404`), `/admin` di Web HTTP (`403`), pagination/search/kategori/detail/media, isolasi draft (`404`), wajib login (`303`/`403`), cookie `HttpOnly` & `SameSite=Lax`, CSRF (`403`), rate limit lintas request (`429`), regenerasi session ID pasca-login, `GET /admin/logout` (`405`), unggah multipart JPEG valid (`303`) & penolakan SVG (`422`), hapus berita+media, logout | **LULUS** (`7/7` skenario HTTP E2E, `exit code 0`) |
| Audit log terstruktur (`storage/logs/app.log`) | Cek kebocoran password, signature presigned URL, atau stack trace pada log | **LULUS** (`0` kecocokan rahasia/stack trace) |
| Verifikasi visual & responsif (Browser QA) | Kunjungan host-terverifikasi ke `http://127.0.0.1:8088` dan `http://127.0.0.1:8089` pada desktop (`1440×900`) dan mobile (`390×844`): portal beranda, detail berita, login admin, dasbor metrik riil, dan tabel admin berita (mobile). Inspeksi tangkapan layar akhir menemukan padding horizontal header di mobile sempat tertimpa shorthand CSS dan langsung diperbaiki di `public/assets/css/app.css`. | **LULUS** (0 error konsol/CSP, gambar tampil normal, tanpa horizontal overflow) |

### B. Pengujian Dengan Mock AWS (Tanpa Akun AWS)
| Pengujian | Perintah / Target | Hasil Aktual |
|---|---|---|
| Unit & Mock AWS SDK for PHP (`tests/run_tests.php` bagian `UNIT` & `MOCK-AWS`) | Penolakan konfigurasi `aws` tidak lengkap / static credentials / `DB_HOST=localhost` tanpa fallback lokal; sanitasi log presigned URL; validasi & re-encode `ImageProcessor` (JPEG/PNG lolos + hapus trailing payload; SVG/PHP/ELF/EXE/ukuran/dimensi/piksel ditolak); mock `Aws\MockHandler` pada `S3Storage` (`PutObject` SSE `AES256` tanpa `ACL`, presigned GET URL berumur singkat, `StorageException` tegas saat `AccessDenied`) | **LULUS** (`11/11` kasus `UNIT` & `MOCK-AWS`; total `tests/run_tests.php` = `15/15` lulus) |
| Pengujian AWS Lambda (`lambda/tests/test_handler.py`) | 23 pengujian `unittest` + `botocore.stub.Stubber`: validasi metadata valid/peringatan/tidak valid, decode URL-encoded key, multi-record + skip non-`ObjectCreated`, objek 404, error transien memicu retry setelah seluruh record diproses, `SNS_TOPIC_ARN` kosong -> `ValueError`, `NOTIFY_ON_VALID=false`, dan opsi `CHECK_MAGIC_BYTES=true` | **LULUS** (`23/23` lulus dalam `0.592s`, `exit code 0`) |

### C. Pengujian Integrasi AWS Nyata (Belum Dijalankan — Diserahkan ke Codex)
- [ ] Koneksi TLS `VERIFY_IDENTITY` dari EC2 App Server (`Private Subnet 1`) ke Amazon RDS MySQL (`us-east-1-bundle.pem`).
- [ ] Unggah dan hapus objek S3 nyata dari App Server melalui **S3 Gateway Endpoint** menggunakan kredensial sementara `LabRole` (IMDSv2).
- [ ] Pembacaan gambar oleh browser publik melalui `/media/berita/{id}` -> redirect `302` ke presigned GET URL S3 privat (verifikasi tidak terblokir Bucket Policy).
- [ ] Pemicuan nyata `S3 ObjectCreated -> AWS Lambda (luar VPC) -> CloudWatch Logs -> Amazon SNS -> Email Admin`.
- [ ] Pengiriman log aktual oleh CloudWatch Agent ke `/kabar-kampus/*` (retensi 7 hari) dan pemicuan alarm CPU `kabar-kampus-app-cpu-high` -> SNS -> Email Admin.
- [ ] Uji `php-fpm8.3 -t` dan `nginx -t` langsung pada Ubuntu 24.04 EC2 (di Windows tidak tersedia `php-fpm` Linux maupun Unix domain socket `/run/php/...`).
- [ ] Verifikasi isolasi jaringan nyata dari internet publik ke port `3306` (RDS) dan port `8080` (App Server).

---

## 4. Keterbatasan & Catatan Teknis Penting untuk Codex

1. **HTTP Publik vs Akses Admin:** Rancangan Tahap 1 membuka HTTP port `80` pada Web Server (tanpa ALB/CloudFront/TLS). Untuk menghindari pengiriman kata sandi admin melalui HTTP publik, `deploy/nginx/web-server.conf` menutup `/admin` dengan `403` dan `deploy/app.env.aws.example` menyetel `ADMIN_ALLOWED_CIDRS=127.0.0.1/32`. Admin masuk aman lewat SSH tunnel (`ssh -J ubuntu@<WEB_IP> ubuntu@<APP_IP> -L 8080:127.0.0.1:8080 -N`). Aktifkan `SESSION_COOKIE_SECURE=true` bila nanti menambahkan HTTPS.
2. **NACL-Public & Trafik NAT Gateway:** Pada Laporan Kemajuan Tabel 4.4, `NACL-Public` belum mencantumkan izin Inbound TCP `443` dari `10.0.3.0/24`. Tambahkan aturan Inbound TCP `443` (dan pastikan TCP `80`) dari `10.0.3.0/24` pada `NACL-Public` agar trafik App Server -> NAT Gateway (untuk `apt-get`, `composer`, dan CloudWatch Agent) tidak dijatuhkan oleh NACL stateless.
3. **Dampak Penghapusan NAT Gateway (SOP Hemat Kredit):** Menghapus NAT Gateway menghentikan pengiriman log dan metrik dari **CloudWatch Agent** di App Server karena S3 Gateway Endpoint **hanya** menjaga trafik Amazon S3 (bukan CloudWatch). Metrik hypervisor `AWS/EC2` `CPUUtilization` (alarm CPU) dan eksekusi/log Lambda (di luar VPC) tetap bekerja tanpa NAT Gateway.
4. **S3 Bucket Policy & Presigned URL:** Jangan memasang `Deny s3:*` dengan kondisi `StringNotEquals aws:SourceVpce`, karena akan memblokir browser pengguna (`s3:GetObject` lewat presigned URL) dan Lambda di luar VPC (`HeadObject`). Gunakan `deploy/s3/bucket-policy-example.json` yang membatasi `aws:SourceVpce` hanya pada `s3:PutObject` dan `s3:DeleteObject`.
5. **Validasi Metadata Lambda & Semantik Retry:** Lambda memeriksa metadata S3 (bukan pemindai malware/isi penuh; validasi konten penuh + re-encode terjadi di App Server). Pengiriman event S3 bersifat *at-least-once* dan Lambda dapat melakukan retry asinkron — duplikasi log/email bisa terjadi (tidak diklaim *exactly-once*; gunakan `dedupe_id` untuk identifikasi).
6. **Validasi `nginx -t` & `php-fpm` Linux:** Di lingkungan lokal Windows, `nginx -t` telah lulus dengan mengganti path log/root/Unix-socket ke ekuivalen Windows, sedangkan `php-fpm8.3 -t` belum dapat dijalankan di Windows dan wajib dijalankan saat deployment di Ubuntu 24.04.

---

## 5. Urutan Pekerjaan AWS untuk Codex

1. **Infrastruktur Jaringan (`us-east-1`):** Buat Custom VPC `10.0.0.0/16`, 4 subnet (`10.0.1.0/24`, `10.0.2.0/24`, `10.0.3.0/24`, `10.0.4.0/24`), IGW, NAT Gateway + EIP (`Public Subnet 1`), S3 Gateway Endpoint (`RT-Private`), `RT-Public`, `RT-Private`, `NACL-Public` (sertakan inbound TCP 443 dari `10.0.3.0/24`), `NACL-Private`, serta `SG-WebServer`, `SG-AppServer`, `SG-Database`.
2. **Amazon RDS MySQL 8.4 Single-AZ (`db.t3.micro`):** Periksa minor yang masih didukung dan tersedia di lab. Tempatkan pada `Private Subnet 1` (DB Subnet Group `Private Subnet 1 & 2`, `PubliclyAccessible=No`, `SG-Database`). Jalankan `database/setup_app_user.sql` dengan password kuat dan verifikasi migrasi/CRUD pada 8.4.
3. **Amazon S3 Privat:** Buat bucket dengan Block Public Access ON, Bucket Owner Enforced, SSE-S3, lalu terapkan `deploy/s3/bucket-policy-example.json` (ganti `<NAMA_BUCKET>` dan `<VPCE_ID_S3_GATEWAY>`).
4. **Amazon SNS:** Buat topik `kabar-kampus-alerts`, daftarkan email admin, dan pastikan status langganan **Confirmed**.
5. **AWS Lambda (di luar VPC, `LabRole`, `python3.12`/`python3.13`):** Deploy `lambda/handler.py` sesuai `lambda/README.md`, set `SNS_TOPIC_ARN`, `MaximumRetryAttempts=1`, retensi log 7 hari, izin invoke S3, dan pasang trigger `lambda/s3-notification.json` pada bucket S3.
6. **EC2 App Server (`Private Subnet 1`) & EC2 Web Server (`Public Subnet 1`):** Pilih instance profile yang berisi `LabRole`, biasanya `LabInstanceProfile`, setelah memeriksa nama/izin aktual. Ikuti `docs/DEPLOYMENT_LINUX.md` (pasang Ubuntu 24.04 paket PHP 8.3-FPM, Nginx, Composer, `rds-us-east-1-bundle.pem`, `/etc/kabar-kampus/app.env`, `composer install --no-dev`, `bin/migrate.php`, `bin/create-admin.php`, `bin/seed-demo.php`, `bin/health-check.php`, `php-fpm8.3 -t`, `nginx -t`).
7. **Monitoring & Alarm:** Jalankan `deploy/cloudwatch/install-agent-ubuntu.sh` pada App Server dan `deploy/cloudwatch/cpu-alarm.sh` untuk membuat alarm `kabar-kampus-app-cpu-high`.
8. **Eksekusi Demo & Pengambilan Bukti:** Jalankan seluruh langkah pada [`docs/DEMO_CHECKLIST.md`](docs/DEMO_CHECKLIST.md), lalu ikuti SOP penghematan kredit setelah pengambilan screenshot selesai.
