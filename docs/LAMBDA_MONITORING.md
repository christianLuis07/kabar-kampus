# Dokumentasi Lambda dan Monitoring CloudWatch — Kabar Kampus

Dokumen ini menjelaskan arsitektur validasi metadata media berbasis AWS Lambda, pengiriman log dan metrik EC2 dengan Amazon CloudWatch Agent, konfigurasi alarm CPU, serta catatan jaringan dan prosedur verifikasi di AWS Academy Learner Lab (`us-east-1`).

## 1. Alur Arsitektur Lengkap

Arsitektur pemantauan Kabar Kampus terbagi menjadi dua jalur utama yang bermuara ke satu topik Amazon SNS (`kabar-kampus-alerts`) dengan langganan email admin. Semua komponen tetap berada dalam ruang lingkup layanan yang diizinkan tanpa DynamoDB, Redis, VPC untuk Lambda, akses RDS dari Lambda, CloudFront, ALB, maupun Kubernetes.

```mermaid
flowchart LR
    subgraph PrivateSubnet1["Private Subnet 1 (10.0.3.0/24)"]
        AppEC2["App Server EC2<br/>Nginx :8080 + PHP 8.3-FPM<br/>CloudWatch Agent"]
    end

    subgraph PublicSubnet1["Public Subnet 1"]
        NAT["NAT Gateway<br/>(NACL-Public)"]
    end

    S3GW["S3 Gateway Endpoint"]
    S3["Bucket S3 Privat<br/>(prefix: articles/)"]
    Lambda["AWS Lambda<br/>kabar-kampus-s3-validator<br/>(Di Luar VPC, Python 3.12/3.13)"]
    CWLogs["CloudWatch Logs<br/>Retensi 7 Hari"]
    CWMetrics["CloudWatch Metrics<br/>AWS/EC2 & CWAgent"]
    Alarm["CloudWatch Alarm<br/>kabar-kampus-app-cpu-high<br/>(CPUUtilization > 70%)"]
    SNS["Amazon SNS Topic<br/>kabar-kampus-alerts"]
    Email["Email Admin"]

    AppEC2 -->|"Upload gambar ter-encode ulang"| S3GW
    S3GW --> S3
    S3 -->|"Event s3:ObjectCreated:*"| Lambda
    Lambda -->|"Log JSON terstruktur"| CWLogs
    Lambda -->|"Ringkasan validasi"| SNS

    AppEC2 -->|"Log & metrik mem/disk (HTTPS)"| NAT
    NAT --> CWLogs
    NAT --> CWMetrics
    AppEC2 -.->|"Metrik hypervisor CPUUtilization<br/>(tanpa NAT/Agent)"| CWMetrics
    CWMetrics --> Alarm
    Alarm -->|"ALARM / OK"| SNS
    SNS --> Email
```

Ringkasan dua jalur notifikasi:

1. **Jalur Media S3:** `App Server -> S3 Gateway Endpoint -> S3 Bucket Privat (articles/) -> AWS Lambda (di luar VPC) -> CloudWatch Logs + SNS -> Email Admin`.
2. **Jalur Infrastruktur EC2:** `App Server -> CloudWatch Agent (lewat NAT Gateway) -> CloudWatch Logs & Metrics (CWAgent)`, sementara metrik hypervisor `AWS/EC2` `CPUUtilization` memicu `CloudWatch Alarm -> SNS -> Email Admin`.

## 2. Pemisahan Peran: App Server vs AWS Lambda

Validasi keamanan berkas gambar dan validasi metadata S3 dipisahkan secara tegas agar tidak muncul salah paham saat evaluasi keamanan maupun demo UAS.

| Aspek | App Server (PHP 8.3-FPM) | AWS Lambda (`lambda/handler.py`) |
| --- | --- | --- |
| Waktu eksekusi | **Sebelum** objek diunggah ke S3. | **Setelah** objek masuk ke S3 (`ObjectCreated:*`). |
| Jenis pemeriksaan | **Validasi keamanan isi berkas penuh:** cek magic bytes, batas ukuran 5 MiB, dimensi `50..4000` px, batas 16 juta piksel, dekode penuh gambar, re-encode ulang lewat GD/Imagick untuk membuang metadata EXIF atau payload tersembunyi, pembuatan nama acak 32 karakter hex, serta hash SHA-256. | **Validasi metadata saja** lewat `s3.head_object` (pola key, `ContentType`, kecocokan ekstensi, `ContentLength`, metadata `app`, `width`, `height`, `sha256`, `uploaded-by`, `article-id`, dan keberadaan `ServerSideEncryption`). |
| Unduh berkas penuh | Ya, memproses langsung berkas dari unggahan pengguna. | **Tidak pernah.** Jika `CHECK_MAGIC_BYTES=true`, Lambda hanya membaca 16 byte awal (`Range: bytes=0-15`). |
| Pemindaian malware | Mitigasi utama lewat dekode penuh + re-encode + simpan di bucket privat. | **Bukan** pemindai keamanan isi berkas atau malware, bahkan saat `CHECK_MAGIC_BYTES=true`. |
| Akses ke RDS | Ya, menyimpan metadata artikel di RDS MySQL. | **Tidak ada.** Lambda berjalan di luar VPC dan tidak menyentuh RDS. |

Aturan status validasi di Lambda:

- `valid`: seluruh aturan metadata terpenuhi dan `ServerSideEncryption` terpasang.
- `warning`: tidak ada pelanggaran berat, tetapi `article-id` kosong/`"0"` (wajar ketika gambar diunggah sebelum artikel baru disimpan) atau header `ServerSideEncryption` tidak ditemukan.
- `invalid`: ada pelanggaran aturan inti, misalnya prefix/pola nama berkas salah, `ContentType` tidak cocok dengan ekstensi, ukuran melampaui 5 MiB, dimensi di luar `50..4000`, total piksel melampaui 16.000.000, metadata `app` bukan `kabar-kampus`, `uploaded-by` bukan bilangan bulat positif, format `sha256` tidak valid, atau 16 byte awal tidak cocok saat `CHECK_MAGIC_BYTES=true`.

## 3. Perilaku Retry dan Analisis Duplikasi Event

Sistem ini dirancang jujur terhadap semantik pengiriman AWS tanpa klaim *exactly-once*:

1. **Pengiriman S3 bersifat *at-least-once*.** Pada kondisi tertentu, S3 dapat mengirim notifikasi event yang sama lebih dari satu kali.
2. **Pemanggilan Lambda bersifat asinkron.** Ketika terjadi galat transien pada S3 (misalnya `SlowDown` atau HTTP 5xx) atau pada `sns.publish`, fungsi tetap memproses sisa record di dalam batch lalu melempar `RuntimeError` (`RetryableProcessingError`) di akhir eksekusi.
3. **Pengulangan berlaku untuk satu payload event penuh.** Saat Lambda mengulang eksekusi asinkron, record yang sebelumnya sudah berhasil di dalam event yang sama akan diproses dan dikirim ke SNS kembali. Untuk mencegah badai retry, konfigurasi asinkron fungsi disarankan memakai `MaximumRetryAttempts=1` dan `MaximumEventAgeInSeconds=3600`.
4. **Tidak ada jaminan *exactly-once*.** Karena proyek sengaja tidak memakai DynamoDB atau penyimpanan status eksternal, log maupun email duplikat **bisa terjadi**. Setiap baris log JSON dan badan email menyertakan `dedupe_id` berupa hash SHA-256 dari `bucket|key|version_id|sequencer` agar operator segera mengenali pesan duplikat.
5. **Penanganan objek hilang dan galat permanen.** Jika `HeadObject` mengembalikan `404`/`NoSuchKey`/`NotFound`, fungsi mencatat event `s3_object_missing` dan berhenti tanpa melempar galat maupun mengirim email SNS. Galat permanen seperti `403 AccessDenied` dicatat sebagai `failed_permanent` tanpa memicu retry berulang.

## 4. Pencegahan Trigger Loop S3

Fungsi `lambda/handler.py` bersifat **hanya baca** terhadap S3 (`HeadObject` dan opsional `GetObject` range 16 byte). Kode tidak pernah memanggil `PutObject` maupun `CopyObject`, sehingga tidak dapat memicu dirinya sendiri.

Jika pengembangan di masa depan menambahkan fitur penulisan objek turunan (seperti thumbnail atau arsip terkompresi), terapkan salah satu aturan wajib berikut agar tidak terjadi *recursive invocation loop*:

- Tulis objek turunan ke **bucket S3 terpisah**, atau
- Tulis ke **prefix berbeda** di luar cakupan filter trigger `articles/` (misalnya `derived/`).

## 5. Kebijakan Retensi Log 7 Hari

Seluruh log group CloudWatch disetel dengan retensi **7 hari** (`retention_in_days: 7`):

- `/aws/lambda/kabar-kampus-s3-validator` (melalui `aws logs put-retention-policy`)
- `/kabar-kampus/app` (`/var/log/kabar-kampus/app.log`)
- `/kabar-kampus/nginx-access` (`/var/log/nginx/kabar-kampus-app.access.log`)
- `/kabar-kampus/nginx-error` (`/var/log/nginx/kabar-kampus-app.error.log`)
- `/kabar-kampus/php-fpm` (`/var/log/kabar-kampus/php-error.log`, kesalahan aplikasi PHP dari worker FPM)
- Opsional untuk Web Server: `/kabar-kampus/web-nginx-access` dan `/kabar-kampus/web-nginx-error`

Batas 7 hari menjaga agar data log tidak menumpuk tanpa batas pada akun AWS Academy Learner Lab yang memiliki plafon kredit USD 50, sekaligus cukup untuk kebutuhan investigasi kesalahan dan pembuktian demo UAS.

## 6. Catatan Kritis Jaringan: NAT Gateway vs S3 Gateway Endpoint

Perhatikan perbedaan jalur keluar dari App Server (Private Subnet 1, `10.0.3.0/24`):

- **S3 Gateway Endpoint** di tabel rute Private Subnet 1 **hanya** menjaga trafik menuju layanan Amazon S3. Endpoint ini tidak meneruskan trafik ke CloudWatch Logs maupun CloudWatch Metrics.
- **CloudWatch Agent di App Server** mengirim log dan metrik kustom (`mem_used_percent`, `disk` `used_percent`) ke endpoint HTTPS regional `logs.us-east-1.amazonaws.com` dan `monitoring.us-east-1.amazonaws.com` melalui **NAT Gateway** di Public Subnet 1.
- **Dampak SOP hemat biaya Learner Lab:** jika NAT Gateway dihapus sementara di luar jam kerja atau di luar sesi demo, pengiriman log dan metrik dari CloudWatch Agent di App Server akan **berhenti total** hingga NAT Gateway dibuat ulang. Interface VPC Endpoint untuk CloudWatch sengaja tidak dipakai karena berbiaya per jam dan di luar arsitektur proyek.
- **Komponen yang tetap berjalan tanpa NAT Gateway:**
  1. Metrik hypervisor `AWS/EC2` `CPUUtilization` dan alarm `kabar-kampus-app-cpu-high` (dikumpulkan langsung oleh hypervisor AWS, tidak melewati OS maupun jaringan VPC instance).
  2. Eksekusi Lambda dan pengiriman log Lambda ke CloudWatch Logs serta SNS (karena Lambda berjalan di luar VPC).

## 7. Catatan Kritis NACL-Public (Laporan Kemajuan Tabel 4.4)

Network ACL bersifat **stateless** — setiap arah lalu lintas (*inbound* dan *outbound*) dievaluasi terpisah. Pada **Laporan Kemajuan Tabel 4.4**, aturan `NACL-Public` (yang terpasang pada Public Subnet 1 lokasi NAT Gateway) harus diperiksa ulang sebelum memasang agen atau menguji CloudWatch:

- `NACL-Public` **wajib mengizinkan trafik Inbound TCP port `80` dan `443` dari `10.0.3.0/24`** (CIDR Private Subnet 1 tempat App Server berada).
- Pastikan pula aturan *outbound* `NACL-Public` mengizinkan TCP `80`/`443` ke `0.0.0.0/0` serta port ephemeral (`1024-65535`) untuk paket balik dari internet ke NAT Gateway dan dari NAT Gateway kembali ke `10.0.3.0/24`.

Tanpa aturan *inbound* TCP `80` dan `443` dari `10.0.3.0/24` pada `NACL-Public`, seluruh koneksi keluar dari App Server menuju NAT Gateway — termasuk `apt-get`, unduhan `amazon-cloudwatch-agent.deb`, dan pengiriman log/metrik ke CloudWatch — akan langsung dibuang oleh NACL sebelum sempat diproses NAT Gateway.

## 8. Daftar Periksa Verifikasi dan Demo (Checklist Codex)

Gunakan daftar periksa ini secara berurutan saat menyiapkan dan mendemonstrasikan fitur Lambda serta CloudWatch.

### A. SNS Topic dan Konfirmasi Langganan Email
- [ ] Buat SNS Topic standar `kabar-kampus-alerts` di `us-east-1` dan catat ARN-nya.
- [ ] Tambahkan langganan (*subscription*) bertipe **Email** ke alamat email admin.
- [ ] **Buka kotak masuk (atau folder spam) email admin dan klik tautan *Confirm subscription*.**
- [ ] Pastikan status langganan di konsol SNS sudah berubah dari `Pending confirmation` menjadi **`Confirmed`** sebelum melanjutkan uji coba.

### B. Deployment dan Pengujian AWS Lambda
- [ ] Kemas `lambda/handler.py` menjadi `function.zip` dan deploy memakai runtime `python3.12` atau `python3.13`, role `LabRole`, **tanpa VPC**.
- [ ] Isi variabel lingkungan `SNS_TOPIC_ARN`, `NOTIFY_ON_VALID=true`, `CHECK_MAGIC_BYTES=false`.
- [ ] Setel `MaximumRetryAttempts=1`, `MaximumEventAgeInSeconds=3600`, dan retensi log `/aws/lambda/kabar-kampus-s3-validator` menjadi **7 hari**.
- [ ] Pasang izin `lambda:InvokeFunction` untuk `s3.amazonaws.com` dan aktifkan bucket notification dari `lambda/s3-notification.json` pada prefix `articles/`.
- [ ] **Uji skenario valid:** unggah gambar lewat aplikasi PHP Kabar Kampus -> pastikan satu baris JSON dengan `"event": "s3_object_validated"` dan `"status": "valid"` muncul di CloudWatch Logs, serta email masuk bersubjek `[Kabar Kampus] Unggahan Media: VALID`.
- [ ] **Uji skenario tidak valid:** unggah berkas uji bermetadata tidak lengkap (misalnya `aws s3 cp` manual ke `s3://<BUCKET>/articles/2026/12/uji-invalid.txt`) atau jalankan test event memakai `lambda/events/s3-put-encoded-key.json` -> pastikan log mencatat `"status": "invalid"` dan email masuk bersubjek `[Kabar Kampus] Unggahan Media: TIDAK VALID`. Hapus objek uji setelah verifikasi selesai.

### C. CloudWatch Agent pada App Server (dan Web Server Opsional)
- [ ] Pastikan NAT Gateway aktif dan `NACL-Public` mengizinkan inbound TCP `80`/`443` dari `10.0.3.0/24`.
- [ ] Pastikan EC2 App Server memakai instance profile yang berisi `LabRole`, biasanya `LabInstanceProfile`; periksa nama dan izin aktual di lab.
- [ ] Salin direktori `deploy/cloudwatch/` ke EC2 App Server lalu jalankan:
  ```bash
  sudo bash deploy/cloudwatch/install-agent-ubuntu.sh
  ```
- [ ] Pastikan status layanan menampilkan `"status": "running"`.
- [ ] Buka **CloudWatch -> Log groups** dan verifikasi keempat log group terbentuk dengan retensi **7 hari** dan menerima entri baru: `/kabar-kampus/app`, `/kabar-kampus/nginx-access`, `/kabar-kampus/nginx-error`, dan `/kabar-kampus/php-fpm`.
- [ ] Buka **CloudWatch -> Metrics -> CWAgent** dan verifikasi metrik `mem_used_percent` serta `disk` `used_percent` untuk dimensi `InstanceId` App Server sudah muncul.
- [ ] *(Opsional)* Jika ingin memantau Nginx Web Server, jalankan `sudo bash deploy/cloudwatch/install-agent-ubuntu.sh --role web` pada EC2 Web Server.

### D. CloudWatch Alarm CPU dan Uji Beban (`stress-ng`)
- [ ] Jalankan skrip pembuatan alarm dari mesin yang memiliki AWS CLI terkonfigurasi:
  ```bash
  APP_INSTANCE_ID="i-xxxxxxxxxxxxxxxxx" \
  SNS_TOPIC_ARN="arn:aws:sns:us-east-1:<ACCOUNT_ID>:kabar-kampus-alerts" \
  bash deploy/cloudwatch/cpu-alarm.sh
  ```
- [ ] Pastikan alarm `kabar-kampus-app-cpu-high` tampil di CloudWatch dengan `Threshold = 70`, `Period = 300`, `EvaluationPeriods = 1`, `AlarmActions` dan `OKActions` mengarah ke SNS topic.
- [ ] Masuk ke EC2 App Server dan jalankan beban CPU terkendali selama 7 menit:
  ```bash
  sudo apt-get update && sudo apt-get install -y stress-ng
  stress-ng --cpu 2 --timeout 420s
  ```
- [ ] Tunggu sekitar 5–6 menit (1 periode Basic Monitoring 300 detik) -> verifikasi status alarm berubah menjadi **`ALARM`** dan email peringatan masuk ke inbox admin.
- [ ] Setelah `stress-ng` selesai, tunggu 1 periode lagi -> verifikasi status alarm kembali **`OK`** dan email pemulihan diterima.
