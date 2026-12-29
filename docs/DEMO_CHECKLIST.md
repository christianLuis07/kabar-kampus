# Checklist Live Demo UAS — Kabar Kampus

Daftar periksa ini disusun mengikuti skenario pengujian Tahap 5 pada `Laporan_Kemajuan_Tahap1_UAS_KWC.docx` (Tabel 5.1) untuk memastikan seluruh 6 layanan AWS (EC2, RDS, S3, Lambda, CloudWatch, SNS) dan isolasi jaringan terbukti aktif saat penilaian.

## Prasyarat Sebelum Demo Dimulai

- [ ] EC2 Web Server (`Public Subnet 1`), EC2 App Server (`Private Subnet 1`), Amazon RDS MySQL (`Private Subnet 1`), dan **NAT Gateway** dalam status `Running` / `Available`.
- [ ] Langganan email Admin pada topik Amazon SNS berstatus **Confirmed** (sudah klik tautan konfirmasi pada kotak masuk email).
- [ ] `php bin/health-check.php` di App Server menampilkan mode `aws`, TLS database aktif, dan `Konfigurasi dan database OK`. Keluaran `Storage I/O: BELUM DIUJI` berarti unggah/tampil/hapus S3 masih harus dibuktikan lewat alur demo di bawah.
- [ ] SSH tunnel admin aktif dari laptop ke App Server (`ssh -i <key.pem> -J ubuntu@<WEB_IP> ubuntu@<APP_IP> -L 8080:127.0.0.1:8080 -N`).

---

## Alur 1: CRUD → Unggah Gambar → S3 → Lambda → CloudWatch Logs → Email SNS

1. **Akses Publik via Reverse Proxy (Langkah 1–3):**
   - [ ] Buka `http://<WEB_PUBLIC_IP>/` di browser. Pastikan daftar berita tampil, pencarian dan filter kategori bekerja, dan halaman detail `/berita/<slug>` dapat dibuka.
   - [ ] Coba buka `http://<WEB_PUBLIC_IP>/admin/login` → pastikan diblokir `403` pada HTTP publik (bukti tidak mengirim password admin lewat HTTP cleartext).
   - [ ] Coba buka URL langsung berita `draft` atau cari kata kunci draft (`RAHASIA_DRAFT_KWC_2026`) → pastikan `404` / tidak muncul.

2. **Login Admin Aman via SSH Tunnel & CRUD Berita (Langkah 4):**
   - [ ] Buka `http://127.0.0.1:8080/admin/login` di laptop, masuk dengan akun admin.
   - [ ] Tunjukkan Dasbor Redaksi menampilkan hitungan riil dari Amazon RDS (`Berita Dipublikasikan`, `Berita Draft`, `Total Kategori`).
   - [ ] Buka **Kelola Kategori**, tambah kategori uji (mis. `Demo UAS`), verifikasi tersimpan di RDS.
   - [ ] Buka **Kelola Berita → + Tulis Berita Baru**, isi judul/ringkasan/isi (teks biasa), pilih status `published`.

3. **Unggah Gambar → Re-encode App Server → S3 Privat via Gateway Endpoint (Langkah 7):**
   - [ ] Unggah berkas gambar JPEG/PNG valid (`< 5 MB`).
   - [ ] (Opsional uji keamanan) Tunjukkan unggahan berkas `.svg` ditolak langsung oleh App Server dengan pesan validasi yang jelas.
   - [ ] Simpan berita. Pastikan muncul `Object key: articles/2026/12/<32-hex>.jpg` pada halaman edit.
   - [ ] Buka AWS Console → **Amazon S3** → bucket privat: verifikasi objek ada di prefix `articles/...`, **Block Public Access** aktif, tidak ada ACL `public-read`, dan metadata `x-amz-meta-app=kabar-kampus`, `article-id`, `width`, `height`, `sha256` tercatat.
   - [ ] Kembali ke portal publik `http://<WEB_PUBLIC_IP>/`, buka berita baru tadi: gambar tampil melalui `/media/berita/{id}` (HTTP `302` menuju presigned GET URL S3 berumur singkat; `Cache-Control: no-store`).

4. **S3 Event Trigger → AWS Lambda → CloudWatch Logs → Amazon SNS → Email (Langkah 8, 10, 11, 13):**
   - [ ] Buka AWS Console → **CloudWatch Logs** → `/aws/lambda/<nama-fungsi-lambda>`.
   - [ ] Tunjukkan entri log JSON terstruktur dengan `"event": "s3_object_validated"`, `"status": "valid"`, `key`, `size`, dan `dedupe_id`.
   - [ ] Buka kotak masuk **Email Admin**: tunjukkan email notifikasi otomatis dari Amazon SNS bersubjek `[Kabar Kampus] Unggahan Media: VALID` dengan rincian objek yang baru diunggah.

5. **Update & Hapus Berita Beserta Pembersihan Objek S3:**
   - [ ] Ubah judul atau ganti gambar berita demo di panel admin → verifikasi objek gambar lama terhapus di S3 dan objek baru tercatat.
   - [ ] Hapus berita demo (dan kategori uji `Demo UAS`) → verifikasi baris hilang dari RDS dan objek gambar terhapus dari S3.

---

## Alur 2: CloudWatch Agent Logs & CloudWatch Alarm CPU → SNS → Email

1. **Verifikasi Log Aplikasi & Nginx di CloudWatch (Langkah 9):**
   - [ ] Buka AWS Console → **CloudWatch Logs** → cek log group:
     - `/kabar-kampus/app` (log JSON aktivitas login/CRUD tanpa password/token/presigned URL)
     - `/kabar-kampus/nginx-access` dan `/kabar-kampus/nginx-error`
     - `/kabar-kampus/php-fpm`
   - [ ] Pastikan pengaturan retensi tiap log group adalah **7 hari**.

2. **Simulasi Beban CPU → Alarm → SNS → Email (Langkah 12–13):**
   - [ ] Pastikan alarm `kabar-kampus-app-cpu-high` (`AWS/EC2`, `CPUUtilization > 70%`, `Period=300s`, `EvaluationPeriods=1`) berstatus `OK`.
   - [ ] Jalankan simulasi beban CPU pada EC2 App Server via SSH Bastion:
     ```bash
     stress-ng --cpu 2 --timeout 420s
     ```
   - [ ] Pantau grafik metrik `CPUUtilization` pada AWS Console → **CloudWatch Alarms** hingga status berubah dari `OK` menjadi `In alarm` (sekitar 5–7 menit untuk basic monitoring).
   - [ ] Tunjukkan **Email Admin** menerima notifikasi otomatis dari Amazon SNS untuk alarm `kabar-kampus-app-cpu-high`.
   - [ ] Setelah `stress-ng` selesai, status alarm kembali ke `OK` dan email pemulihan (`OK`) masuk.

---

## Alur 3: Verifikasi Isolasi Keamanan & SOP Penghematan Kredit ($50)

- [ ] **Isolasi Jaringan:** Dari luar VPC (laptop), coba koneksi TCP ke endpoint RDS port `3306` dan Private IP App Server port `8080` → pastikan gagal / timeout.
- [ ] **Setelah Demo Selesai (SOP Penghematan Kredit):**
  - [ ] Hapus **NAT Gateway** dan rilis **Elastic IP** (catatan: penghapusan NAT menghentikan pengiriman CloudWatch Agent dari App Server, sedangkan akses S3 via Gateway Endpoint dan metrik dasar hypervisor EC2 tetap berjalan; lihat `docs/LAMBDA_MONITORING.md`).
  - [ ] Hentikan sementara (**Stop**) instance RDS MySQL dan EC2 bila tidak lagi dibutuhkan.
  - [ ] Ambil tangkapan layar sisa saldo kredit AWS Academy Learner Lab untuk laporan akhir.
