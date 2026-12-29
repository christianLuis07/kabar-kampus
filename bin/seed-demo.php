#!/usr/bin/env php
<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__) . '/vendor/autoload.php';

use KabarKampus\Config;
use KabarKampus\Database;
use KabarKampus\Repository\ArticleRepository;
use KabarKampus\Repository\CategoryRepository;
use KabarKampus\Service\ImageProcessor;
use KabarKampus\Storage\StorageFactory;
use KabarKampus\Support\Text;

/**
 * Mengisi data demonstrasi (jelas bertanda DATA DEMO) untuk pengujian lokal maupun demo UAS.
 * Idempoten berdasarkan slug kategori dan slug berita.
 */

$opts = getopt('', ['env::', 'skip-images']);
$envFile = is_string($opts['env'] ?? null) ? $opts['env'] : null;
$skipImages = array_key_exists('skip-images', $opts);

function makeDemoBannerJpeg(string $tag, string $headline, array $rgbBg, array $rgbAccent): string
{
    $w = 1200;
    $h = 750;
    $im = imagecreatetruecolor($w, $h);
    $bg = imagecolorallocate($im, $rgbBg[0], $rgbBg[1], $rgbBg[2]);
    $accent = imagecolorallocate($im, $rgbAccent[0], $rgbAccent[1], $rgbAccent[2]);
    $panel = imagecolorallocate($im, 250, 249, 246);
    $ink = imagecolorallocate($im, 20, 25, 35);
    $muted = imagecolorallocate($im, 85, 95, 112);

    imagefilledrectangle($im, 0, 0, $w, $h, $bg);
    imagefilledrectangle($im, 0, 0, $w, 18, $accent);
    imagefilledrectangle($im, 72, 92, $w - 72, $h - 92, $panel);
    imagefilledrectangle($im, 72, 92, 92, $h - 92, $accent);

    // Built-in GD bitmap font (zero external font file dependencies).
    imagestring($im, 5, 130, 145, strtoupper($tag . ' | DATA DEMONSTRASI'), $accent);
    imagestring($im, 5, 130, 210, 'KABAR KAMPUS - PORTAL DEMO UAS KWC', $ink);
    imagestring($im, 4, 130, 275, substr($headline, 0, 72), $ink);
    if (strlen($headline) > 72) {
        imagestring($im, 4, 130, 305, substr($headline, 72, 72), $ink);
    }
    imagestring($im, 3, 130, 560, 'Universitas Nusantara Contoh (Data Fiktif untuk Demonstrasi Arsitektur AWS)', $muted);

    ob_start();
    imagejpeg($im, null, 88);
    $bytes = (string) ob_get_clean();
    imagedestroy($im);
    return $bytes;
}

try {
    $config = Config::load($envFile);
    $pdo = Database::connect($config);
    $catRepo = new CategoryRepository($pdo);
    $artRepo = new ArticleRepository($pdo);
    $storage = $skipImages ? null : StorageFactory::create($config);
    $processor = new ImageProcessor((string) $config->get('S3_PREFIX', 'articles/'));

    $seedCategories = [
        ['name' => 'Akademik', 'description' => 'Kalender kuliah, jadwal ujian, dan kebijakan akademik kampus (data demo).'],
        ['name' => 'Pengumuman', 'description' => 'Pengumuman resmi administrasi, layanan mahasiswa, dan fasilitas (data demo).'],
        ['name' => 'Kemahasiswaan', 'description' => 'Kegiatan UKM, lomba mahasiswa, dan program pengabdian (data demo).'],
        ['name' => 'Beasiswa', 'description' => 'Informasi pendaftaran beasiswa internal dan mitra pendidikan (data demo).'],
        ['name' => 'Teknologi & Riset', 'description' => 'Publikasi laboratorium, seminar keamanan siber, dan proyek riset (data demo).'],
    ];

    $catIds = [];
    foreach ($seedCategories as $c) {
        $slug = Text::slugify($c['name']);
        $found = $catRepo->findBySlug($slug);
        if ($found !== null) {
            $catIds[$slug] = (int) $found['id'];
        } else {
            $catIds[$slug] = $catRepo->create($c['name'], $slug, $c['description']);
            echo "[CAT+] {$c['name']}\n";
        }
    }

    $demoArticles = [
        [
            'cat' => 'pengumuman',
            'status' => 'published',
            'days_ago' => 1,
            'title' => '[DATA DEMO] Jadwal Evaluasi Akhir Semester Ganjil 2026/2027 Universitas Nusantara Contoh',
            'summary' => 'Data demonstrasi: Biro Administrasi Akademik mengumumkan jadwal pelaksanaan UAS, tata tertib ruang ujian, serta batas unggah proyek akhir.',
            'body' => "Catatan: Seluruh informasi pada berita ini adalah data demonstrasi untuk pengujian aplikasi Kabar Kampus pada UAS Keamanan Web dan Cloud.\n\nBiro Administrasi Akademik Universitas Nusantara Contoh menyampaikan bahwa evaluasi akhir semester ganjil diselenggarakan secara bertahap selama dua pekan. Mahasiswa diharapkan memeriksa kartu ujian elektronik dan memastikan seluruh presensi perkuliahan telah terverifikasi di sistem akademik.\n\nUntuk mata kuliah berbasis proyek laboratorium, pengumpulan laporan dilakukan sesuai tenggat masing-masing program studi. Apabila terdapat jadwal yang berbenturan, mahasiswa dapat mengajukan penyesuaian melalui loket layanan akademik paling lambat tiga hari kerja sebelum ujian berlangsung.",
            'image' => ['PENGUMUMAN', 'Jadwal Evaluasi Akhir Semester Ganjil 2026/2027', [27, 54, 93], [166, 52, 41]],
            'alt' => 'Ilustrasi data demonstrasi jadwal evaluasi akhir semester',
        ],
        [
            'cat' => 'teknologi-riset',
            'status' => 'published',
            'days_ago' => 2,
            'title' => '[DATA DEMO] Seminar Terbuka Arsitektur Cloud Berlapis dan Pengamanan Aplikasi Web',
            'summary' => 'Data demonstrasi: Laboratorium Jaringan dan Keamanan menyelenggarakan sesi berbagi praktik segmentasi VPC, reverse proxy, dan penyimpanan objek privat.',
            'body' => "Catatan: Ini merupakan artikel demonstrasi fiktif untuk menguji tampilan detail berita dan fitur pencarian.\n\nLaboratorium Jaringan Komputer mengundang mahasiswa semester lima dan tujuh untuk mengikuti seminar teknis mengenai perancangan jaringan awan tiga lapis. Materi utama mencakup isolasi subnet privat untuk server aplikasi dan basis data, penggunaan reverse proxy di subnet publik, serta pemanfaatan endpoint privat menuju penyimpanan objek.\n\nPeserta juga akan menyaksikan simulasi pencatatan log terpusat dan pengiriman notifikasi insiden otomatis ketika beban prosesor server melampaui ambang batas operasional.",
            'image' => ['TEKNOLOGI & RISET', 'Seminar Arsitektur Cloud Berlapis & Keamanan Web', [24, 68, 62], [27, 54, 93]],
            'alt' => 'Ilustrasi data demonstrasi seminar arsitektur cloud',
        ],
        [
            'cat' => 'akademik',
            'status' => 'published',
            'days_ago' => 3,
            'title' => '[DATA DEMO] Pembukaan Pengisian Rencana Studi Semester Genap Melalui Portal Terpadu',
            'summary' => 'Data demonstrasi: Mahasiswa dapat menyusun jadwal perwalian akademik dan memilih mata kuliah pilihan mulai pekan depan.',
            'body' => "Catatan: Artikel ini adalah data demonstrasi untuk keperluan pengujian fitur portal Kabar Kampus.\n\nPengisian Kartu Rencana Studi (KRS) semester genap dibuka bertahap berdasarkan angkatan guna menjaga kestabilan akses layanan. Sebelum mengisi KRS, mahasiswa wajib berkonsultasi dengan dosen pembimbing akademik terkait mata kuliah prasyarat dan batas satuan kredit semester.\n\nPanduan lengkap mengenai kode mata kuliah pilihan dan jadwal praktikum laboratorium tersedia di papan pengumuman masing-masing fakultas.",
            'image' => ['AKADEMIK', 'Pengisian Rencana Studi Semester Genap Terpadu', [52, 46, 84], [166, 52, 41]],
            'alt' => 'Ilustrasi data demonstrasi pembukaan KRS',
        ],
        [
            'cat' => 'beasiswa',
            'status' => 'published',
            'days_ago' => 4,
            'title' => '[DATA DEMO] Pendaftaran Beasiswa Prestasi Akademik dan Riset Mahasiswa Tahap Kedua',
            'summary' => 'Data demonstrasi: Program bantuan biaya pendidikan dibuka bagi mahasiswa aktif dengan rekam studi konsisten dan proposal proyek inovatif.',
            'body' => "Catatan: Konten ini merupakan contoh data demonstrasi dan bukan pendaftaran beasiswa sebenarnya.\n\nDirektorat Kemahasiswaan membuka kesempatan seleksi beasiswa prestasi tahap kedua untuk mahasiswa program sarjana dan vokasi. Persyaratan meliputi transkrip nilai sementara, surat rekomendasi program studi, serta ringkasan karya ilmiah atau kontribusi proyek terbuka.\n\nSeluruh berkas diserahkan secara daring melalui loket kemahasiswaan sebelum penutupan seleksi akhir bulan ini.",
            'image' => ['BEASISWA', 'Beasiswa Prestasi Akademik dan Riset Mahasiswa', [110, 62, 24], [27, 54, 93]],
            'alt' => 'Ilustrasi data demonstrasi beasiswa prestasi',
        ],
        [
            'cat' => 'kemahasiswaan',
            'status' => 'published',
            'days_ago' => 5,
            'title' => '[DATA DEMO] Pekan Inovasi Mahasiswa dan Pameran Proyek Rekayasa Perangkat Lunak',
            'summary' => 'Data demonstrasi: Dua puluh tim mahasiswa memamerkan prototipe aplikasi layanan publik di aula utama kampus.',
            'body' => "Catatan: Berita ini adalah data demonstrasi fiktif untuk menguji daftar berita dan pagination.\n\nPekan Inovasi Mahasiswa kembali digelar selama tiga hari di gedung serbaguna kampus. Berbagai tim lintas program studi menampilkan solusi teknologi mulai dari sistem informasi perpustakaan, pemantauan kualitas udara ruang kelas, hingga aplikasi edukasi keamanan digital.\n\nPengunjung dari kalangan dosen, mahasiswa, dan masyarakat sekitar dapat mencoba langsung demonstrasi interaktif pada setiap stan peserta.",
            'image' => ['KEMAHASISWAAN', 'Pekan Inovasi dan Pameran Proyek Perangkat Lunak', [42, 74, 96], [166, 52, 41]],
            'alt' => 'Ilustrasi data demonstrasi pekan inovasi mahasiswa',
        ],
        [
            'cat' => 'pengumuman',
            'status' => 'published',
            'days_ago' => 6,
            'title' => '[DATA DEMO] Perpanjangan Jam Layanan Perpustakaan Pusat Menjelang Masa Ujian',
            'summary' => 'Data demonstrasi: Ruang baca lantai dua dan ruang diskusi kelompok buka hingga pukul 21.00 WIB selama masa persiapan UAS.',
            'body' => "Catatan: Artikel ini adalah data demonstrasi untuk pengujian aplikasi Kabar Kampus.\n\nUntuk mendukung kesiapan mahasiswa menghadapi pekan ujian akhir, Perpustakaan Pusat memperpanjang jam operasional ruang baca dan peminjaman mandiri hingga pukul 21.00 WIB pada hari Senin sampai Jumat.\n\nMahasiswa yang ingin menggunakan ruang diskusi kelompok diharapkan mendaftar pada meja layanan lantai dasar agar ketersediaan ruang tetap tertib.",
            'image' => null,
            'alt' => null,
        ],
        [
            'cat' => 'akademik',
            'status' => 'published',
            'days_ago' => 7,
            'title' => '[DATA DEMO] Pemeliharaan Terjadwal Jaringan Wi-Fi Gedung Laboratorium Komputer',
            'summary' => 'Data demonstrasi: Unit Teknologi Informasi menjadwalkan pembaruan perangkat akses nirkabel pada hari Minggu pagi.',
            'body' => "Catatan: Informasi ini merupakan data demonstrasi akademik untuk menguji pagination halaman kedua.\n\nUnit Sistem dan Jaringan Informasi akan melaksanakan pemeliharaan perangkat titik akses nirkabel di Gedung Laboratorium Komputer pada hari Minggu pukul 06.00 hingga 09.00 WIB. Selama jendela pemeliharaan berlangsung, koneksi internet nirkabel di lantai satu hingga tiga akan terputus sementara.\n\nPembaruan ini dilakukan untuk memperkuat isolasi VLAN laboratorium dan memperbarui sertifikat autentikasi jaringan kampus.",
            'image' => null,
            'alt' => null,
        ],
        [
            'cat' => 'teknologi-riset',
            'status' => 'published',
            'days_ago' => 8,
            'title' => '[DATA DEMO] Lokakarya Penulisan Kode Aman: Mencegah SQL Injection dan XSS pada PHP',
            'summary' => 'Data demonstrasi: Mahasiswa mempraktikkan prepared statements PDO, token CSRF, dan output escaping pada aplikasi web native.',
            'body' => "Catatan: Artikel demonstrasi untuk menguji kategori Teknologi & Riset serta tampilan multi-halaman.\n\nDalam lokakarya akhir pekan yang diikuti oleh empat puluh peserta, tim asisten laboratorium membedah pola kerentanan umum pada aplikasi web berbasis PHP. Peserta langsung menguji perbedaan antara kueri string mentah dan prepared statements berparameter, serta mempelajari cara mengamankan sesi admin menggunakan cookie HttpOnly dan regenerasi ID sesi.\n\nMateri latihan terbuka bagi seluruh mahasiswa yang ingin memperdalam keamanan aplikasi web.",
            'image' => ['TEKNOLOGI & RISET', 'Lokakarya Penulisan Kode Aman pada PHP Native', [35, 58, 84], [166, 52, 41]],
            'alt' => 'Ilustrasi data demonstrasi lokakarya kode aman',
        ],
        [
            'cat' => 'kemahasiswaan',
            'status' => 'published',
            'days_ago' => 9,
            'title' => '[DATA DEMO] Rekrutmen Relawan Pendamping Pengenalan Kehidupan Kampus',
            'summary' => 'Data demonstrasi: Panitia membuka pendaftaran relawan mahasiswa lintas fakultas untuk persiapan kegiatan penyambutan mahasiswa baru.',
            'body' => "Catatan: Data demonstrasi fiktif untuk kelengkapan contoh katalog berita.\n\nPanitia pelaksana kegiatan kemahasiswaan mengundang mahasiswa aktif minimal semester tiga untuk bergabung sebagai relawan pendamping. Calon relawan akan mengikuti pembekalan komunikasi efektif, manajemen acara, serta prosedur keselamatan kegiatan kampus.\n\nJadwal wawancara singkat akan diumumkan melalui papan informasi kemahasiswaan setelah pendaftaran ditutup.",
            'image' => null,
            'alt' => null,
        ],
        [
            'cat' => 'beasiswa',
            'status' => 'published',
            'days_ago' => 10,
            'title' => '[DATA DEMO] Sosialisasi Program Pertukaran Pelajar dan Hibah Tugas Akhir',
            'summary' => 'Data demonstrasi: Kantor Urusan Internasional memaparkan syarat bahasa, konversi SKS, dan jadwal seleksi semester mendatang.',
            'body' => "Catatan: Artikel ini adalah data demonstrasi untuk pengujian pencarian dan filter kategori.\n\nKantor Urusan Internasional menyelenggarakan sesi sosialisasi daring dan luring mengenai peluang pertukaran mahasiswa selama satu semester di kampus mitra. Selain itu, disampaikan pula skema hibah dukungan riset tugas akhir bagi mahasiswa tingkat akhir yang mengangkat topik keberlanjutan dan transformasi digital.",
            'image' => null,
            'alt' => null,
        ],
        // 2 Draft demo articles — MUST NOT appear on public pages, search, or public media URL!
        [
            'cat' => 'pengumuman',
            'status' => 'draft',
            'days_ago' => 0,
            'title' => '[DATA DEMO DRAFT] Rancangan Kebijakan Parkir Elektronik Kampus 2027',
            'summary' => 'Draft internal (data demonstrasi) — belum dipublikasikan ke halaman publik.',
            'body' => "Ini adalah naskah DRAFT demonstrasi. Naskah ini tidak boleh tampil pada halaman depan, hasil pencarian publik, filter kategori publik, URL langsung /berita/<slug>, maupun endpoint /media/berita/<id> bagi pengunjung anonim.\n\nKata kunci uji rahasia draft: RAHASIA_DRAFT_KWC_2026.",
            'image' => ['DRAFT INTERNAL', 'Rancangan Kebijakan Parkir Elektronik (DRAFT)', [96, 42, 42], [27, 54, 93]],
            'alt' => 'Ilustrasi draft internal (tidak untuk publik)',
        ],
        [
            'cat' => 'akademik',
            'status' => 'draft',
            'days_ago' => 0,
            'title' => '[DATA DEMO DRAFT] Catatan Revisi Panduan Skripsi Fakultas Teknik',
            'summary' => 'Draft internal (data demonstrasi) — menunggu peninjauan redaksi.',
            'body' => "Naskah draft kedua untuk verifikasi dasbor admin dan otorisasi status draft pada aplikasi Kabar Kampus.",
            'image' => null,
            'alt' => null,
        ],
    ];

    $created = 0;
    foreach ($demoArticles as $item) {
        $slug = Text::slugify($item['title']);
        if ($artRepo->slugExists($slug)) {
            echo "[SKIP] {$slug}\n";
            continue;
        }
        $pubAt = $item['status'] === 'published'
            ? date('Y-m-d H:i:s', time() - ($item['days_ago'] * 86400))
            : null;

        $artId = $artRepo->create([
            'category_id' => $catIds[$item['cat']],
            'author_id' => null,
            'title' => $item['title'],
            'slug' => $slug,
            'summary' => $item['summary'],
            'body' => $item['body'],
            'status' => $item['status'],
            'published_at' => $pubAt,
            'image_key' => null,
            'image_mime' => null,
            'image_width' => null,
            'image_height' => null,
            'image_size' => null,
            'image_alt' => $item['alt'],
        ]);

        if ($storage !== null && is_array($item['image'])) {
            $raw = makeDemoBannerJpeg($item['image'][0], $item['image'][1], $item['image'][2], $item['image'][3]);
            $processed = $processor->processBytes($raw, 'demo.jpg');
            $storage->put($processed->key, $processed->bytes, $processed->mime, [
                'app' => 'kabar-kampus',
                'article-id' => (string) $artId,
                'uploaded-by' => '1',
                'width' => (string) $processed->width,
                'height' => (string) $processed->height,
                'sha256' => $processed->sha256,
            ]);
            $artRepo->updateImage($artId, $processed->key, $processed->mime, $processed->width, $processed->height, $processed->size);
        }

        echo "[ART+] ({$item['status']}) {$slug}\n";
        $created++;
    }

    echo "Seed data demonstrasi selesai. Berita baru ditambahkan: {$created}.\n";
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, 'Seed gagal: ' . $e->getMessage() . "\n");
    exit(1);
}
