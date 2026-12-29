# AWS Lambda — Validator Metadata Media S3 Kabar Kampus

Fungsi Lambda ini memvalidasi metadata objek gambar yang diunggah ke bucket S3 privat Kabar Kampus pada prefix `articles/`. Setiap objek yang diproses menghasilkan satu baris log JSON terstruktur di CloudWatch Logs dan mengirim ringkasan ke topik Amazon SNS untuk diteruskan ke email admin.

## Lingkup Pemeriksaan

Fungsi ini hanya menjalankan **validasi metadata** lewat `HeadObject` (ditambah pengecekan opsional 16 byte awal melalui `GetObject` Range bila `CHECK_MAGIC_BYTES=true`). Pemeriksaan ini **bukan** pemindaian keamanan isi berkas maupun pemindaian malware. Validasi isi gambar secara penuh — mencakup pemeriksaan magic bytes, dekode gambar, batas dimensi, re-encode dengan GD atau Imagick, penamaan heksadesimal acak, serta hash SHA-256 — dikerjakan oleh App Server sebelum unggah ke S3.

## Runtime dan Alasan Berjalan di Luar VPC

- **Runtime didukung:** `python3.12` dan `python3.13` pada AWS Lambda.
- **Dependensi eksternal:** tidak ada. Kode hanya memakai pustaka standar Python serta `boto3` dan `botocore` bawaan runtime Lambda.
- **Posisi jaringan:** berjalan **di luar VPC** dan **tidak terhubung ke RDS**.

Lambda hanya memanggil API AWS publik (S3, SNS, dan CloudWatch Logs). Menempatkannya di luar VPC menghindari pembuatan ENI yang memperlambat cold start, menghilangkan ketergantungan pada NAT Gateway saat menghubungi SNS atau CloudWatch, serta memisahkan jalur pemantauan media dari basis data RDS sesuai prinsip *least privilege*.

## Variabel Lingkungan

| Variabel | Wajib | Nilai Default | Keterangan |
| --- | --- | --- | --- |
| `SNS_TOPIC_ARN` | Ya | *(kosong)* | ARN topik SNS tujuan notifikasi. Jika kosong atau tidak valid, fungsi langsung melempar `ValueError`. |
| `NOTIFY_ON_VALID` | Tidak | `true` | Jika `false`, objek berstatus `valid` tetap dicatat di log tanpa mengirim SNS. Status `warning` dan `invalid` selalu mengirim SNS. |
| `CHECK_MAGIC_BYTES` | Tidak | `false` | Jika `true`, membaca 16 byte pertama dengan `Range: bytes=0-15` untuk mencocokkan tanda tangan JPEG/PNG terhadap `ContentType`. |
| `ALLOWED_PREFIX` | Tidak | `articles/` | Prefix kunci objek S3 yang diizinkan. |
| `EXPECTED_APP` | Tidak | `kabar-kampus` | Nilai wajib untuk metadata `x-amz-meta-app`. |
| `MAX_BYTES` | Tidak | `5242880` | Ukuran maksimum berkas dalam byte (5 MiB). |
| `MIN_DIMENSION` | Tidak | `50` | Lebar dan tinggi minimum dalam piksel. |
| `MAX_DIMENSION` | Tidak | `4000` | Lebar dan tinggi maksimum dalam piksel. |
| `MAX_PIXELS` | Tidak | `16000000` | Batas maksimum total piksel (`width * height`). |

## Izin IAM Minimum

Di AWS Academy Learner Lab, pembuatan peran IAM kustom dibatasi sehingga fungsi ini memakai `LabRole` bawaan (`arn:aws:iam::<ACCOUNT_ID>:role/LabRole`). Namun untuk dokumentasi keamanan dan penerapan produksi, izin minimum (*least privilege*) yang sebenarnya dibutuhkan fungsi hanyalah sebagai berikut:

| Layanan | Aksi IAM Minimum | Sumber Daya (Resource) | Tujuan |
| --- | --- | --- | --- |
| Amazon S3 | `s3:GetObject` *(tambahkan `s3:GetObjectVersion` bila versioning aktif)* | `arn:aws:s3:::<BUCKET_NAME>/articles/*` | Memanggil `HeadObject` (dan `GetObject` 16 byte jika `CHECK_MAGIC_BYTES=true`). |
| Amazon SNS | `sns:Publish` | `arn:aws:sns:us-east-1:<ACCOUNT_ID>:<TOPIC_NAME>` | Mengirim ringkasan validasi ke email admin. |
| CloudWatch Logs | `logs:CreateLogGroup`, `logs:CreateLogStream`, `logs:PutLogEvents` | `arn:aws:logs:us-east-1:<ACCOUNT_ID>:log-group:/aws/lambda/<FUNCTION_NAME>:*` | Menulis log JSON terstruktur setiap eksekusi. |

Fungsi tidak memerlukan izin `s3:PutObject`, `s3:DeleteObject`, `ec2:*`, maupun `rds:*`.

## Pengemasan dan Deployment

Ganti `<ACCOUNT_ID>`, `<BUCKET_NAME>`, `<TOPIC_NAME>`, dan `<FUNCTION_NAME>` (contoh: `kabar-kampus-s3-validator`) sesuai lingkungan AWS Learner Lab Anda. Wilayah (*region*) proyek adalah `us-east-1`.

### 1. Membuat Arsip Deployment (`function.zip`)

Pastikan `handler.py` berada tepat di root berkas ZIP.

```bash
# Linux / macOS / WSL
cd lambda
zip -j function.zip handler.py
```

Atau dengan Python di Windows maupun Linux:

```powershell
python -c "import zipfile; z = zipfile.ZipFile('lambda/function.zip', 'w', zipfile.ZIP_DEFLATED); z.write('lambda/handler.py', 'handler.py'); z.close()"
```

### 2. Deployment Lewat AWS CLI

```bash
export AWS_REGION="us-east-1"
export ACCOUNT_ID="<ACCOUNT_ID>"
export BUCKET_NAME="<BUCKET_NAME>"
export FUNCTION_NAME="kabar-kampus-s3-validator"
export SNS_TOPIC_ARN="arn:aws:sns:${AWS_REGION}:${ACCOUNT_ID}:kabar-kampus-alerts"
export LAB_ROLE_ARN="arn:aws:iam::${ACCOUNT_ID}:role/LabRole"

# 1. Buat fungsi Lambda (di luar VPC; gunakan python3.12 atau python3.13)
aws lambda create-function \
  --region "$AWS_REGION" \
  --function-name "$FUNCTION_NAME" \
  --runtime python3.12 \
  --role "$LAB_ROLE_ARN" \
  --handler handler.lambda_handler \
  --zip-file fileb://lambda/function.zip \
  --timeout 15 \
  --memory-size 128 \
  --environment "Variables={SNS_TOPIC_ARN=${SNS_TOPIC_ARN},NOTIFY_ON_VALID=true,CHECK_MAGIC_BYTES=false}"

# 2. Batasi retry asinkron agar efisien dan tidak menumpuk duplikat
aws lambda put-function-event-invoke-config \
  --region "$AWS_REGION" \
  --function-name "$FUNCTION_NAME" \
  --maximum-retry-attempts 1 \
  --maximum-event-age-in-seconds 3600

# 3. Buat log group dan kunci retensi 7 hari untuk hemat kredit Learner Lab
aws logs create-log-group \
  --region "$AWS_REGION" \
  --log-group-name "/aws/lambda/${FUNCTION_NAME}" || true

aws logs put-retention-policy \
  --region "$AWS_REGION" \
  --log-group-name "/aws/lambda/${FUNCTION_NAME}" \
  --retention-in-days 7

# 4. Beri izin S3 untuk memicu Lambda
aws lambda add-permission \
  --region "$AWS_REGION" \
  --function-name "$FUNCTION_NAME" \
  --statement-id "AllowS3InvokeKabarKampus" \
  --action "lambda:InvokeFunction" \
  --principal "s3.amazonaws.com" \
  --source-arn "arn:aws:s3:::${BUCKET_NAME}" \
  --source-account "$ACCOUNT_ID"

# 5. Perbarui <ACCOUNT_ID> di lambda/s3-notification.json lalu pasang ke bucket S3
sed "s/<ACCOUNT_ID>/${ACCOUNT_ID}/g" lambda/s3-notification.json > /tmp/s3-notification-resolved.json
aws s3api put-bucket-notification-configuration \
  --region "$AWS_REGION" \
  --bucket "$BUCKET_NAME" \
  --notification-configuration file:///tmp/s3-notification-resolved.json
```

Untuk memperbarui kode di kemudian hari:

```bash
aws lambda update-function-code \
  --region "$AWS_REGION" \
  --function-name "$FUNCTION_NAME" \
  --zip-file fileb://lambda/function.zip
```

### 3. Deployment Lewat AWS Console

1. Buka **AWS Lambda** di region `us-east-1`, lalu pilih **Create function** -> **Author from scratch**.
2. Isi **Function name** `kabar-kampus-s3-validator`, pilih **Runtime** `Python 3.12` atau `Python 3.13`, dan pada **Change default execution role** pilih **Use an existing role** -> `LabRole`.
3. Biarkan bagian **Enable VPC** tetap **tidak dicentang**. Klik **Create function**.
4. Pada tab **Code**, unggah `function.zip` (atau salin isi `lambda/handler.py` ke berkas `handler.py`) lalu pastikan **Runtime settings -> Handler** bernilai `handler.lambda_handler`.
5. Pada tab **Configuration**:
   - **General configuration:** set Timeout `15 detik`, Memory `128 MB`.
   - **Environment variables:** tambahkan `SNS_TOPIC_ARN`, `NOTIFY_ON_VALID=true`, dan `CHECK_MAGIC_BYTES=false`.
   - **Asynchronous invocation:** set `Maximum age of event` menjadi `3600` detik dan `Retry attempts` menjadi `1`.
   - **Triggers:** klik **Add trigger** -> pilih **S3**, pilih bucket privat Kabar Kampus, **Event types** `All object create events`, **Prefix** `articles/`, lalu centang pengakuan pencegahan recursive invocation dan simpan.
6. Buka **CloudWatch -> Log groups**, pilih `/aws/lambda/kabar-kampus-s3-validator`, lalu ubah **Retention setting** menjadi `7 days`.

## Pengujian Lokal

Semua unit test memakai `unittest` dan `botocore.stub.Stubber` sehingga berjalan sepenuhnya luring tanpa akses atau kredensial AWS. Jalankan dari root proyek dengan cache Python diarahkan ke drive `D:`:

```powershell
$env:PYTHONPYCACHEPREFIX = "D:\kuliah\Semester 5\Keamanan Web dan Cloud\UAS\kabar-kampus\.cache\pycache"
python -m py_compile lambda/handler.py
python -m unittest discover -s lambda/tests -v
```

Berkas contoh event tersedia di direktori `lambda/events/` untuk uji unit maupun pengujian manual melalui fitur **Test** di konsol Lambda:

- `lambda/events/s3-put-valid.json` — satu event `ObjectCreated:Put` standar dengan pola kunci valid.
- `lambda/events/s3-put-encoded-key.json` — contoh kunci ter-encode URL (`%2F`, `+`, `%20`) dan `versionId`.
- `lambda/events/s3-multi-records.json` — batch 3 record (1 valid, 1 `ObjectRemoved:Delete` yang dilewati, dan 1 `.svg` yang ditandai `invalid`).
