# Review pra-AWS — Kabar Kampus

Tanggal pemeriksaan: 28 Desember 2026, WIB.

**Pembaruan setelah revisi Codex:** F1–F7 telah ditangani pada kode dan panduan atas instruksi pengguna. Bagian di bawah mempertahankan temuan serta bukti sebelum perbaikan sebagai riwayat. Status terkini dan batas verifikasi ada pada bagian 0 `HANDOFF_CODEX.md`: 18 pengujian PHP, 23 Lambda mock, dan tujuh HTTP E2E lulus; deployment Linux, RDS 8.4, dan integrasi AWS nyata belum diuji. F6 diselesaikan dengan memperjelas cakupan health check dan memakai alur CRUD/media yang sudah ada untuk uji integrasi.

## Keputusan

Implementasi mengikuti arsitektur pada **diagram di dalam Laporan_Kemajuan_Tahap1_UAS_KWC.docx**. Topologi tidak perlu diganti. Namun, perbaikan di bawah perlu dituntaskan sebelum aplikasi dinyatakan siap untuk deployment dan demo AWS.

Review ini tidak membuat resource AWS dan tidak mengubah kode aplikasi. Pemeriksaan lokal menjalankan MySQL, PHP-CGI, dan Nginx yang sudah tersedia di laptop. Akun admin pengujian dibuat sementara tanpa mengubah password admin yang sudah ada, kemudian dihapus setelah uji HTTP.

## Kesesuaian terhadap laporan kemajuan

| Komponen | Bukti kode/konfigurasi | Penilaian |
|---|---|---|
| EC2 Web/Bastion di Public Subnet 1 | `deploy/nginx/web-server.conf`: reverse proxy ke private IP App Server port 8080 | Sesuai pada tingkat konfigurasi; subnet/SG belum dibuat |
| EC2 App Server di Private Subnet 1 | `deploy/nginx/app-server.conf`, `deploy/php-fpm/kabar-kampus.conf`: Nginx 8080 dan PHP-FPM melalui Unix socket | Sesuai, dengan catatan runtime Linux di bawah |
| Empat subnet dan dua AZ | README dan panduan deployment memakai 10.0.1.0/24, 10.0.2.0/24, 10.0.3.0/24, dan 10.0.4.0/24 | Sesuai rancangan; bukan bukti resource aktif |
| RDS MySQL privat | `src/Database.php`, migrasi SQL, contoh konfigurasi TLS dan user DML | Sesuai fungsi; versi target perlu diperbarui |
| S3 privat melalui Gateway Endpoint | `src/Storage/S3Storage.php`, bucket policy: PutObject/DeleteObject melalui endpoint, presigned GET untuk pembaca | Sesuai desain; rute endpoint belum diuji di AWS |
| Lambda di luar VPC | `lambda/handler.py`: S3 HeadObject, structured log, SNS; tidak mengakses RDS atau menulis S3 | Sesuai; 23 pengujian mock lulus |
| CloudWatch | Konfigurasi Agent dan alarm CPU AWS/EC2 | Sesuai desain; izin berkas log perlu diperbaiki |
| SNS | Lambda publish dan alarm-actions menuju SNS | Sesuai pada kode; subscription/email nyata belum diuji |
| IGW, NAT, SG, NACL | Dijelaskan pada handoff/panduan; ada koreksi inbound TCP 443 NACL-Public untuk NAT | Belum diimplementasikan; merupakan pekerjaan AWS berikutnya |

Enam jenis layanan tetap EC2, RDS, S3, Lambda, CloudWatch, dan SNS. Dua instance EC2 dihitung sebagai satu jenis layanan. Tidak ditemukan penambahan wajib ALB, CloudFront, Auto Scaling, DynamoDB, Redis, atau Kubernetes.

## Temuan yang perlu diperbaiki

### F1 — P1: Target RDS MySQL 8.0 menimbulkan biaya Extended Support

Lokasi: `docs/DEPLOYMENT_LINUX.md:56`, `README.md` tabel versi, dan penyebutan MySQL 8.0 pada handoff.

Dokumentasi menargetkan RDS MySQL 8.0, sedangkan dukungan standar versi mayor itu berakhir pada **31 Juli 2026**, dengan awal harga Extended Support pada **1 Agustus 2026**. Untuk deployment pada akhir Desember 2026/Januari 2027, pemilihan ini berlawanan dengan tujuan hemat kredit.

Perbarui target menjadi MySQL **8.4** dengan minor version yang masih didukung serta tersedia dalam Learner Lab. Uji migrasi, PDO, autentikasi database, CRUD, dan rate limit terhadap versi tersebut. Jika lab membatasi pilihan engine, dokumentasikan opsi aktual dan biaya sebelum membuat RDS. Pemeriksaan ini belum membuktikan izin dan ketersediaan engine pada akun lab.

Sumber: [MySQL on Amazon RDS versions](https://docs.aws.amazon.com/AmazonRDS/latest/UserGuide/MySQL.Concepts.VersionMgmt.html).

### F2 — P2: Gambar yang masih diizinkan menyebabkan kehabisan memori pada batas produksi

Lokasi: `src/Service/ImageProcessor.php:139`, `src/Service/ImageProcessor.php:165`, `deploy/php-fpm/kabar-kampus.conf:30`, dan batas gambar di `deploy/app.env.aws.example:55`.

Reproduksi lokal menggunakan PHP 8.2.28, `memory_limit=128M`, dan JPEG sintetis **4000 x 4000**, hanya **250.688 byte**. Gambar tersebut masih memenuhi batas default 5 MiB, 4000 piksel per sisi, dan 16 juta piksel. Pemrosesan berakhir dengan **exit code 255**, `Allowed memory size ... exhausted` pada `ImageProcessor.php:171`.

Gambar sumber pembentuk sampel sudah dilepas sebelum processor dipanggil; penggunaan memori PHP sebelum pemrosesan sekitar 4 MiB. Dengan demikian, kegagalan bukan akibat membiarkan generator gambar uji tetap memegang kanvas.

Processor mempertahankan kanvas sumber dan tujuan. `imagedestroy($src)` tidak membebaskan objek GD pada PHP 8. Gunakan pelepasan referensi yang benar, kurangi batas piksel/dimensi atau terapkan strategi pemrosesan yang sesuai anggaran memori. Jangan hanya menaikkan memory_limit pada instance 1 GB. Tinjau juga `pm.max_children=8` terhadap konsumsi memori worker yang terukur.

Tambahkan pengujian dalam subprocess dengan batas 128 MB. Hasil yang dapat diterima: gambar berhasil diproses, atau ditolak melalui respons validasi yang jelas; tidak boleh fatal/OOM. Ulangi pada PHP 8.3 Linux karena versi itu merupakan target deployment.

Sumber: [PHP imagedestroy](https://www.php.net/manual/en/function.imagedestroy.php).

### F3 — P2: Penyiapan berkas log dapat membuat log aplikasi tidak terkirim

Lokasi: `deploy/cloudwatch/install-agent-ubuntu.sh:83`, `deploy/php-fpm/kabar-kampus.conf:29`, `deploy/php-fpm/kabar-kampus.conf:38`.

Installer Agent dijalankan sebagai root dan membuat `app.log` dengan `touch`, tetapi tidak mengatur owner/mode berkas tersebut. Jika berkas belum ada, pada pemasangan biasa dengan umask 022 berkas menjadi root:root 0644. Worker PHP berjalan sebagai www-data sehingga tidak dapat menambahkan log. Kepemilikan direktori www-data pada panduan tidak otomatis menjadikan berkas baru milik www-data.

Fallback Logger menuju PHP error_log juga belum andal: pool menunjuk `/var/log/php8.3-fpm.log`, sementara path itu berada di luar daftar open_basedir dan tidak disiapkan sebagai log yang dapat ditulis worker.

Atur owner/mode log secara eksplisit tanpa mengosongkan log lama. Pisahkan log kesalahan aplikasi PHP yang dapat ditulis www-data, misalnya di `/var/log/kabar-kampus/`, dari log master FPM; sesuaikan konfigurasi Agent. Verifikasi dengan menulis log melalui www-data dan satu request PHP-FPM, kemudian pastikan entri yang sama tiba di CloudWatch.

Temuan ini berasal dari telaah konfigurasi Linux; perilaku owner/permission Linux dan pengiriman CloudWatch belum dijalankan di laptop Windows.

### F4 — P2: Larangan kredensial statis belum menegakkan penggunaan instance profile

Lokasi: `src/Config.php:174`, `src/Storage/S3Storage.php:36`.

Validasi hanya menolak AWS_ACCESS_KEY_ID/AWS_SECRET_ACCESS_KEY/AWS_SESSION_TOKEN di berkas konfigurasi aplikasi. S3Client tetap memakai default credential chain yang mendahulukan environment variable dan dapat membaca shared credential files sebelum instance profile.

Reproduksi lokal memakai environment variable palsu khusus subprocess. Config mode aws diterima dan SDK memilih kredensial environment tersebut. Tidak ada kredensial AWS nyata atau request ke AWS yang dipakai dalam reproduksi.

Untuk memenuhi klaim handoff bahwa mode aws wajib menggunakan instance profile, gunakan credential provider instance profile secara eksplisit pada client produksi dan pertahankan injeksi S3Client untuk mock. Tambahkan pengujian environment credential palsu. Jika memilih tetap menggunakan default chain, ubah klaim keamanan dan jelaskan pengendalian environment secara tepat.

Sumber: [Default credential provider chain](https://docs.aws.amazon.com/sdk-for-php/v3/developer-guide/guide_credentials_default_chain.html), [Instance profile provider](https://docs.aws.amazon.com/sdk-for-php/v3/developer-guide/instanceprofile-provider.html).

### F5 — P2: Panduan menyamakan IAM role dan instance profile

Lokasi: `docs/DEPLOYMENT_LINUX.md:7`, `deploy/cloudwatch/install-agent-ubuntu.sh:7`, handoff dan panduan monitoring.

Panduan menyebut IAM Instance Profile bernama LabRole. EC2 memerlukan **instance profile yang berisi role**, sedangkan Lambda menerima ARN role langsung. Pada Learner Lab biasanya pemetaannya `LabInstanceProfile -> LabRole`, tetapi nama dan izin aktual harus diperiksa di akun lab.

Perjelas kedua objek ini di panduan. Jangan mengasumsikan role dan profile memiliki nama yang sama, dan jangan membuat role baru untuk mengatasi pembatasan lab tanpa memeriksa fasilitas bawaannya.

Sumber: [IAM roles for Amazon EC2 — Instance profiles](https://docs.aws.amazon.com/AWSEC2/latest/UserGuide/iam-roles-for-amazon-ec2.html).

### F6 — P2: Health check belum membuktikan akses S3

Lokasi: `bin/health-check.php:26`.

Health check membuat koneksi database dan objek storage, kemudian mencetak Status: OK. Pembuatan S3Client tidak membuktikan pengambilan kredensial, akses bucket, Gateway Endpoint, PutObject, atau GetObject. Panduan tidak boleh menyamakan keluaran ini dengan keberhasilan integrasi S3.

Pisahkan pemeriksaan konfigurasi dari uji integrasi aktif. Sediakan opsi eksplisit untuk menguji objek uji berukuran kecil, memastikan hasil baca, dan membersihkan objek tersebut. Gunakan izin minimum yang benar; jangan menambahkan kebutuhan ListAllMyBuckets atau HeadBucket hanya untuk health check. Perhitungkan bahwa prefix articles/ memicu Lambda/SNS. Jangan menjalankan uji AWS itu otomatis dalam review lokal.

### F7 — P3: Langkah deployment mesin baru belum memasang Composer

Lokasi: `docs/DEPLOYMENT_LINUX.md:120` dan `docs/DEPLOYMENT_LINUX.md:133`.

Daftar prasyarat menyebut Composer, tetapi urutan instalasi App Server tidak memasangnya sebelum `composer install`. Tambahkan langkah pemasangan/verifikasi Composer pada Ubuntu baru dan pastikan pemasangan dependensi menggunakan user deploy yang tepat. Jangan menggunakan asumsi Composer sudah ada karena tersedia pada laptop pengembangan.

## Hasil pemeriksaan ulang

| Pemeriksaan | Hasil aktual review |
|---|---|
| PHP lint di luar vendor, cache, data lokal, dan storage | 53 berkas lulus, 0 galat |
| Validasi JSON Composer/deploy/Lambda | 10 berkas valid |
| Sintaks Python dengan AST tanpa membuat pycache baru | 2 berkas valid |
| Sintaks Bash dengan bash -n | 2 skrip valid |
| composer validate --strict --no-check-publish | Lulus, exit code 0 |
| composer check-platform-reqs --no-dev | Lulus pada PHP lokal, exit code 0 |
| composer audit --locked --no-dev --format=json | Exit code 0; advisories dan abandoned kosong pada waktu pemeriksaan |
| php tests/run_tests.php | 15 lulus, 0 gagal, exit code 0; mencakup 4 kasus integrasi MySQL lokal |
| python -B -m unittest discover -s lambda/tests -v | 23 lulus, exit code 0; seluruh akses AWS memakai mock |
| nginx -t konfigurasi lokal | Lulus, exit code 0 |
| nginx -t template produksi yang telah diadaptasi ke path/FastCGI Windows dalam .local | Lulus, exit code 0; bukan pengujian pool PHP-FPM Linux |
| GET /health melalui Web :8088 dan App :8089 | Keduanya HTTP 200, body ok |
| php tests/run_http_e2e.php dengan admin sementara | 7 lulus, 0 gagal, exit code 0; admin sementara sudah dihapus |
| php bin/health-check.php mode local | Exit code 0, MySQL 8.0.30, DB TLS non-TLS sesuai mode lokal |
| Uji tambahan gambar maksimum dengan memory_limit=128M | **Gagal terkontrol pada subprocess:** exit code 255, kehabisan memori; temuan F2 |
| Uji tambahan credential provider dengan environment palsu | SDK menerima environment credential; temuan F4 |

Sebanyak **45 kasus pada suite yang tersedia lulus**. Angka tersebut tidak mencakup lint dan pemeriksaan tambahan; hasil itu tidak meniadakan kegagalan F2 atau membuktikan integrasi AWS.

## Batas verifikasi

- Belum membuat/mengakses resource AWS, memeriksa izin LabRole, maupun memverifikasi sisa kredit.
- Belum menguji NACL/SG/routing/IGW/NAT/Gateway Endpoint pada VPC nyata.
- Belum menguji RDS MySQL 8.4 dan TLS/hostname verification pada endpoint RDS nyata.
- Belum menguji PHP-FPM Linux dan Unix socket produksi. Stack HTTP lokal menggunakan PHP-CGI Windows.
- Belum menguji Put/Get/Delete S3 nyata, event S3 nyata, CloudWatch Agent di EC2, maupun penerimaan email SNS.
- Tidak mengulang audit visual desktop/mobile dalam review ini. Catatan audit visual Antigravity tetap merupakan laporan pihak pembuat, bukan hasil verifikasi visual Codex.
- composer audit yang bersih hanya menunjukkan tidak adanya advisory yang dikembalikan saat pemeriksaan, bukan jaminan kode bebas kerentanan.

## Instruksi revisi untuk Antigravity

Perbaiki F1 sampai F7 pada kode dan dokumentasi terkait tanpa mengubah topologi empat subnet/dua EC2/enam layanan, tanpa membuat resource AWS, dan tanpa commit/push. Prioritaskan F1 (pilihan versi/biaya), F2 (unggahan pada memori produksi), F3 (log Linux), dan F4 (credential provider). Tambahkan pengujian regresi yang membuktikan perbaikannya; pertahankan suite yang sudah lulus. Perbarui HANDOFF_CODEX.md dengan hasil aktual, versi database yang benar-benar diuji, serta pemeriksaan Linux/AWS yang masih belum dilakukan. Jangan menandai pemeriksaan yang belum dijalankan sebagai lulus.

Setelah revisi, lakukan review ulang sebelum deployment. Arsitektur tetap mengikuti laporan kemajuan; perbaikan versi engine, runtime, izin, dan prosedur ini tidak memerlukan penambahan layanan AWS.
