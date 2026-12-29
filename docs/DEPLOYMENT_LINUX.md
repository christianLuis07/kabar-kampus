# Panduan Deployment Linux (Ubuntu 24.04 LTS) & Integrasi AWS

Dokumen ini menjadi panduan teknis deployment **Kabar Kampus** pada arsitektur AWS 3-tier (`us-east-1`, VPC `10.0.0.0/16`) sesuai `Laporan_Kemajuan_Tahap1_UAS_KWC.docx`.

## 1. Spesifikasi OS & Dependensi

- **OS EC2 Web Server & App Server:** Ubuntu Server 24.04 LTS (64-bit x86, `t2.micro` / `t3.micro`). EC2 memakai instance profile yang berisi `LabRole`, biasanya `LabInstanceProfile`; periksa nama dan izin aktual di Learner Lab. Lambda memakai ARN `LabRole` langsung.
- **Paket Web Server (`10.0.1.0/24`):** `nginx` (1.24).
- **Paket App Server (`10.0.3.0/24`):** `nginx`, `php8.3-fpm`, `php8.3-cli`, `php8.3-mysql`, `php8.3-gd`, `php8.3-mbstring`, `php8.3-xml`, `php8.3-curl`, `php8.3-zip`, `mysql-client`, `unzip`, `curl`, `composer` (atau `composer.phar` resmi), serta `stress-ng` (khusus uji CloudWatch Alarm).
- **Dependensi Composer (`composer.lock`):**
  - `aws/aws-sdk-php` `3.415.6`
  - `aws/aws-crt-php` `1.2.7`
  - `guzzlehttp/guzzle` `8.9.1`, `guzzlehttp/psr7` `3.8.0`, `guzzlehttp/promises` `3.3.0`
  - `mtdowling/jmespath.php` `2.11.0`
- **Ekstensi PHP Wajib:** `pdo`, `pdo_mysql`, `gd`, `fileinfo`, `mbstring`, `json`, `openssl`, `curl`.

> **Catatan versi PHP:** `composer.json` menetapkan `php >= 8.2` dan `config.platform.php = 8.2.28`, sehingga `composer.lock` kompatibel baik dengan PHP 8.2 lokal maupun PHP 8.3 pada Ubuntu 24.04 LTS.

## 2. Daftar Environment Variable

Konfigurasi rahasia **WAJIB diletakkan di luar document root**, yaitu di `/etc/kabar-kampus/app.env` (hak akses `root:www-data`, mode `640`) dan dirujuk oleh pool PHP-FPM lewat `env[KABAR_ENV_FILE] = /etc/kabar-kampus/app.env`.

| Variabel | Wajib | Nilai / Contoh | Keterangan |
|---|---|---|---|
| `APP_MODE` | Ya | `local` atau `aws` | Mode `aws` gagal tegas jika konfigurasi tidak lengkap; tidak pernah fallback diam-diam ke lokal. |
| `AWS_REGION` | Ya (`aws`) | `us-east-1` | Region bucket S3 dan layanan AWS. |
| `DB_HOST` | Ya | Endpoint RDS / `127.0.0.1` | Mode `aws` menolak `localhost` / `127.0.0.1`. |
| `DB_PORT` | Opsional | `3306` | Default `3306`. |
| `DB_NAME` | Ya | `kabar_kampus` | Nama basis data MySQL. |
| `DB_USER` | Ya | `kabar_app` | Akun aplikasi berizin minimum (`SELECT, INSERT, UPDATE, DELETE`), **bukan** akun master RDS. |
| `DB_PASSWORD` | Ya | *(rahasia)* | Kata sandi akun `kabar_app`. |
| `DB_TIMEZONE_OFFSET` | Opsional | `+07:00` | Offset zona waktu sesi MySQL (WIB). |
| `DB_SSL_CA` | Ya (`aws`) | `/etc/kabar-kampus/rds-us-east-1-bundle.pem` | Bundle CA resmi AWS RDS `us-east-1` untuk verifikasi sertifikat dan hostname TLS. |
| `DB_SSL_VERIFY` | Opsional | `true` | Di mode `aws`, verifikasi sertifikat dan hostname selalu dipaksa aktif (`true`). |
| `S3_BUCKET` | Ya (`aws`) | `kabar-kampus-<unik>` | Nama bucket S3 privat (Block Public Access ON). |
| `S3_PREFIX` | Opsional | `articles/` | Prefix objek yang dipantau trigger Lambda. |
| `S3_PRESIGN_TTL` | Opsional | `180` | Masa berlaku presigned GET URL (`30`–`900` detik). |
| `LOCAL_STORAGE_PATH` | Ya (`local`) | `storage/uploads` | Direktori penyimpanan lokal (di luar `public/`). |
| `APP_LOG_PATH` | Opsional | `/var/log/kabar-kampus/app.log` | Berkas log JSON-lines untuk CloudWatch Agent. |
| `SESSION_COOKIE_SECURE` | Ya | `true` (HTTPS) / `false` (HTTP/tunnel) | Wajib disetel eksplisit di setiap lingkungan. |
| `SESSION_IDLE_SECONDS` | Opsional | `1800` | Timeout idle sesi admin (detik). |
| `SESSION_ABSOLUTE_SECONDS` | Opsional | `28800` | Batas maksimal umur sesi admin (detik). |
| `SESSION_SAVE_PATH` | Opsional | `/var/lib/kabar-kampus/sessions` | Direktori sesi khusus aplikasi (`www-data`, mode `700`). |
| `LOGIN_MAX_ATTEMPTS` | Opsional | `5` | Batas percobaan login gagal dalam jendela waktu. |
| `LOGIN_WINDOW_SECONDS` | Opsional | `900` | Jendela waktu rate-limit login (detik). |
| `TRUSTED_PROXIES` | Opsional | `10.0.1.0/24,127.0.0.1/32` | CIDR proxy yang dipercaya mengirim header `X-Real-IP`. |
| `ADMIN_ALLOWED_CIDRS` | Opsional | `127.0.0.1/32` | Membatasi rute `/admin*` hanya lewat SSH tunnel pada demo HTTP. |
| `MAX_UPLOAD_BYTES` | Opsional | `5242880` | Maksimum ukuran gambar (5 MiB). |
| `MAX_IMAGE_DIMENSION` | Opsional | `4000` | Lebar/tinggi maksimum gambar (piksel). |
| `MAX_IMAGE_PIXELS` | Opsional | `16000000` | Total piksel maksimum (anti *decompression bomb*). |

> **Kredensial AWS:** Mode `aws` menolak kunci AWS dalam berkas konfigurasi. S3Client produksi memakai provider instance profile secara eksplisit melalui IMDSv2, tanpa fallback ke environment, shared credentials, atau IMDSv1. EC2 memakai instance profile yang berisi `LabRole`, biasanya `LabInstanceProfile`.

## 3. Penyiapan RDS MySQL & Koneksi TLS Terverifikasi

1. Pilih **RDS MySQL 8.4** dengan minor yang masih didukung dan tersedia di Learner Lab. Dukungan standar MySQL 8.0 berakhir 31 Juli 2026 sehingga dapat menambah biaya Extended Support; lihat [jadwal resmi AWS](https://docs.aws.amazon.com/AmazonRDS/latest/UserGuide/MySQL.Concepts.VersionMgmt.html). Kompatibilitas migrasi dan aplikasi dengan 8.4 belum diuji; verifikasi sebelum demo. Tempatkan RDS pada **Private Subnet 1 (`10.0.3.0/24`)** dengan DB Subnet Group mencakup `10.0.3.0/24` dan `10.0.4.0/24`, `PubliclyAccessible = No`, serta `SG-Database` hanya membuka TCP `3306` dari `SG-AppServer`.
2. Dari App Server (melalui Bastion SSH), unduh bundle sertifikat CA resmi AWS RDS `us-east-1`:
   ```bash
   sudo mkdir -p /etc/kabar-kampus
   sudo curl -fsSL https://truststore.pki.rds.amazonaws.com/us-east-1/us-east-1-bundle.pem \
     -o /etc/kabar-kampus/rds-us-east-1-bundle.pem
   sudo chown root:www-data /etc/kabar-kampus/rds-us-east-1-bundle.pem
   sudo chmod 644 /etc/kabar-kampus/rds-us-east-1-bundle.pem
   ```
3. Buat database dan user aplikasi berizin minimum (`kabar_app`) menggunakan akun master RDS (lihat template `database/setup_app_user.sql`):
   ```bash
   mysql --ssl-mode=VERIFY_IDENTITY \
     --ssl-ca=/etc/kabar-kampus/rds-us-east-1-bundle.pem \
     -h <RDS_ENDPOINT> -u <RDS_MASTER_USER> -p < database/setup_app_user.sql
   ```
4. Jalankan migrasi tabel menggunakan akun master/migrasi, lalu buat akun admin portal (password dimasukkan interaktif atau via STDIN, tanpa kata sandi bawaan):
   ```bash
   cd /var/www/kabar-kampus
   sudo -u www-data env KABAR_ENV_FILE=/etc/kabar-kampus/app.env \
     MIGRATION_DB_USER=<RDS_MASTER_USER> MIGRATION_DB_PASSWORD='<RDS_MASTER_PASS>' \
     php bin/migrate.php

   sudo -u www-data env KABAR_ENV_FILE=/etc/kabar-kampus/app.env \
     php bin/create-admin.php --username=admin --name="Redaksi Kabar Kampus"

   # Opsional: isi data demonstrasi (berlabel [DATA DEMO])
   sudo -u www-data env KABAR_ENV_FILE=/etc/kabar-kampus/app.env \
     php bin/seed-demo.php

   # Verifikasi koneksi/TLS RDS dan konfigurasi storage; belum menguji I/O S3
   sudo -u www-data env KABAR_ENV_FILE=/etc/kabar-kampus/app.env \
     php bin/health-check.php
   ```
   Pastikan keluaran `DB TLS` menampilkan versi TLS aktif (mis. `TLSv1.2` atau `TLSv1.3`), bukan `non-TLS`. `health-check.php` hanya memeriksa konfigurasi dan database. Buktikan I/O S3 melalui unggah, tampilkan, ganti, dan hapus gambar pada aplikasi sesuai `DEMO_CHECKLIST.md`.

## 4. Penyiapan Bucket S3 Privat, S3 Gateway Endpoint, & Izin Bucket

1. Buat bucket S3 di `us-east-1` dengan:
   - **Block all public access:** `ON` (seluruh 4 opsi aktif).
   - **Object Ownership:** `Bucket owner enforced` (ACL dinonaktifkan).
   - **Default encryption:** `SSE-S3 (AES-256)`.
2. Pastikan **S3 Gateway Endpoint** terpasang ke `RT-Private` (prefix list S3 -> `vpce-...`).
3. **Penting — Mengapa Bucket Policy tidak boleh memblokir `s3:GetObject` secara global berdasarkan `aws:SourceVpce`:**
   - Pada aplikasi ini, unggahan dari App Server memang berjalan melalui **S3 Gateway Endpoint** (`s3:PutObject`, `s3:DeleteObject`).
   - Namun saat pembaca publik membuka portal melalui browser, endpoint `/media/berita/{id}` memverifikasi status `published` lalu menerbitkan **presigned GET URL** berumur singkat (`180` detik). Browser pengguna mengambil gambar langsung dari endpoint S3 menggunakan koneksi internet pengguna (bukan dari dalam VPC!).
   - Selain itu, **AWS Lambda** pada arsitektur ini berjalan **di luar VPC** dan memanggil `HeadObject` (yang memerlukan izin `s3:GetObject`).
   - Oleh karena itu, apabila Anda memasang Bucket Policy `Deny s3:*` dengan syarat `StringNotEquals aws:SourceVpce`, **browser pengguna (presigned URL) dan Lambda akan langsung menerima `403 AccessDenied`**.
   - Gunakan pola aman pada [`deploy/s3/bucket-policy-example.json`](../deploy/s3/bucket-policy-example.json):
     1. `DenyInsecureTransport`: tolak seluruh request non-HTTPS (`aws:SecureTransport == false`).
     2. `DenyPublicAclHeaderOnUpload`: tolak header ACL publik (`public-read`, dll.).
     3. `RestrictWritesToVpcEndpoint`: batasi hanya `s3:PutObject` dan `s3:DeleteObject` pada `articles/*` agar wajib melewati `<VPCE_ID_S3_GATEWAY>`, **tanpa** memblokir `s3:GetObject` (presigned URL browser & `HeadObject` Lambda tetap lancar!).

## 5. Kebutuhan Izin AWS (Prinsip Least Privilege & Catatan `LabRole`)

Pada AWS Academy Learner Lab, pembuatan IAM Role kustom dibatasi sehingga EC2 dan Lambda menggunakan `LabRole`. Untuk dokumentasi keamanan dan replikasi di akun AWS reguler, izin minimum yang dibutuhkan adalah:

- **EC2 App Server Instance Profile:**
  - `s3:PutObject`, `s3:GetObject`, `s3:DeleteObject` pada `arn:aws:s3:::<NAMA_BUCKET>/articles/*`
  - `logs:CreateLogGroup`, `logs:CreateLogStream`, `logs:PutLogEvents`, `logs:DescribeLogStreams`, `logs:PutRetentionPolicy` pada log group `/kabar-kampus/*`
  - `cloudwatch:PutMetricData` (dibatasi namespace `CWAgent`)
- **AWS Lambda Execution Role:** lihat [`lambda/README.md`](../lambda/README.md) (`s3:GetObject` pada `articles/*`, `sns:Publish` pada topik SNS, serta izin CloudWatch Logs dasar).

## 6. Deployment App Server (`Private Subnet 1`)

```bash
sudo apt-get update
sudo apt-get install -y nginx php8.3-fpm php8.3-cli php8.3-mysql php8.3-gd \
  php8.3-mbstring php8.3-xml php8.3-curl php8.3-zip mysql-client unzip curl composer
composer --version

# Salin kode proyek ke /var/www/kabar-kampus (mis. via scp/rsync dari Bastion)
sudo mkdir -p /var/www/kabar-kampus /var/log/kabar-kampus /var/lib/kabar-kampus/sessions
sudo chown -R "$(id -un)":www-data /var/www/kabar-kampus
sudo chown -R www-data:www-data /var/log/kabar-kampus /var/lib/kabar-kampus
sudo chmod 750 /var/log/kabar-kampus
sudo chmod 700 /var/lib/kabar-kampus/sessions
sudo touch /var/log/kabar-kampus/app.log /var/log/kabar-kampus/php-error.log
sudo chown www-data:www-data /var/log/kabar-kampus/app.log /var/log/kabar-kampus/php-error.log
sudo chmod 640 /var/log/kabar-kampus/app.log /var/log/kabar-kampus/php-error.log

# Instal dependensi Composer tanpa dev (memakai composer.lock)
# Jalankan sebagai user deploy yang memiliki folder kode, bukan root/www-data.
cd /var/www/kabar-kampus
composer install --no-dev --optimize-autoloader --no-interaction

# Pasang konfigurasi rahasia di luar document root
sudo install -d -o root -g www-data -m 750 /etc/kabar-kampus
sudo cp deploy/app.env.aws.example /etc/kabar-kampus/app.env
sudo nano /etc/kabar-kampus/app.env   # isi DB_HOST, DB_PASSWORD, S3_BUCKET
sudo chown root:www-data /etc/kabar-kampus/app.env
sudo chmod 640 /etc/kabar-kampus/app.env

# Pasang pool PHP-FPM & Nginx App Server (:8080)
sudo cp deploy/php-fpm/kabar-kampus.conf /etc/php/8.3/fpm/pool.d/kabar-kampus.conf
sudo php-fpm8.3 -t && sudo systemctl reload php8.3-fpm

# Pastikan kedua log dapat ditulis worker PHP tanpa mengosongkan isinya.
sudo -u www-data test -w /var/log/kabar-kampus/app.log
sudo -u www-data test -w /var/log/kabar-kampus/php-error.log

sudo cp deploy/nginx/app-server.conf /etc/nginx/sites-available/kabar-kampus-app.conf
sudo rm -f /etc/nginx/sites-enabled/default
sudo ln -sf /etc/nginx/sites-available/kabar-kampus-app.conf /etc/nginx/sites-enabled/kabar-kampus-app.conf
sudo nginx -t && sudo systemctl reload nginx

# Uji lokal di dalam App Server
curl -i http://127.0.0.1:8080/health
```

## 7. Deployment Web Server / Bastion (`Public Subnet 1`)

```bash
sudo apt-get update
sudo apt-get install -y nginx

sudo cp deploy/nginx/web-server.conf /etc/nginx/sites-available/kabar-kampus-web.conf
sudo sed -i 's/<APP_SERVER_PRIVATE_IP>/10.0.3.10/g' /etc/nginx/sites-available/kabar-kampus-web.conf
sudo rm -f /etc/nginx/sites-enabled/default
sudo ln -sf /etc/nginx/sites-available/kabar-kampus-web.conf /etc/nginx/sites-enabled/kabar-kampus-web.conf
sudo nginx -t && sudo systemctl reload nginx

# Uji reverse proxy
curl -i http://127.0.0.1/health
```

## 8. Kebutuhan HTTPS & Prosedur Akses Admin via SSH Tunnel

Sesuai rancangan Tahap 1, Web Server publik melayani trafik **HTTP port 80** (tanpa ALB/CloudFront/sertifikat domain berbayar). **Kredensial admin nyata tidak boleh dikirim lewat HTTP publik** karena rentan penyadapan (*cleartext sniffing* / MITM).

Oleh karena itu, konfigurasi produksi menerapkan perlindungan dua lapis:
1. `deploy/nginx/web-server.conf` menolak `/admin` dengan HTTP `403` pada port 80 publik.
2. `deploy/app.env.aws.example` menyetel `ADMIN_ALLOWED_CIDRS=127.0.0.1/32` di lapisan PHP.

**Prosedur Akses Panel Admin yang Aman (Tanpa Mengirim Password Lewat HTTP Publik):**

Dari laptop admin (IP yang terdaftar pada `SG-WebServer` & `NACL-Public` port 22):

```bash
ssh -i <kunci.pem> -J ubuntu@<PUBLIC_IP_WEB_SERVER> ubuntu@<PRIVATE_IP_APP_SERVER> -L 8080:127.0.0.1:8080 -N
```

Lalu buka browser lokal di laptop menuju:
- `http://127.0.0.1:8080/admin/login`

Seluruh trafik login, cookie sesi, dan unggahan gambar dari browser ke App Server berjalan terenkripsi di dalam terowongan SSH, sementara pengunjung publik tetap membaca portal berita melalui `http://<PUBLIC_IP_WEB_SERVER>/`.

> **Apabila suatu saat menambahkan HTTPS pada Web Server:** pasang sertifikat TLS (mis. Let's Encrypt pada domain valid), aktifkan redirect HTTP→HTTPS, hapus blok `location ^~ /admin { return 403; }` di `web-server.conf`, ubah `SESSION_COOKIE_SECURE=true`, dan perbarui `ADMIN_ALLOWED_CIDRS` sesuai kebutuhan.

## 9. Catatan Penting NACL untuk Trafik Outbound NAT Gateway

Pada Tabel 4.4 `Laporan_Kemajuan_Tahap1_UAS_KWC.docx`, aturan Inbound `NACL-Public` hanya mencantumkan port `80` (publik), `22` (IP admin), dan `1024-65535`. Karena **NAT Gateway berada di `Public Subnet 1`**, paket keluar dari App Server (`10.0.3.0/24`) menuju internet (port tujuan `443` untuk CloudWatch Agent / apt HTTPS, dan `80`) **memasuki Public Subnet 1 terlebih dahulu** sebelum diterjemahkan NAT Gateway.

Pastikan `NACL-Public` menambahkan aturan Inbound eksplisit:
- **Rule 115 | Inbound | HTTPS (TCP 443) | Source: `10.0.3.0/24` | ALLOW** (agar trafik App Server ke NAT Gateway untuk CloudWatch Agent & `apt` HTTPS tidak diblokir oleh NACL stateless).
- (TCP 80 dari `10.0.3.0/24` sudah tercakup oleh Rule 100 `0.0.0.0/0`, dan trafik balasan ephemeral ke `10.0.3.0/24` tercakup oleh Outbound Rule 130 `1024-65535`).
