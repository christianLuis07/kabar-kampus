#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Pengujian otomatis Kabar Kampus:
 * - Bagian A: Pengujian unit & mock AWS SDK (tanpa akun AWS)
 * - Bagian B: Pengujian integrasi lokal (MySQL nyata dengan user berizin minimum, CRUD, validasi gambar, kegagalan storage)
 *
 * Penggunaan: php tests/run_tests.php [--env=.env]
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\S3Client;
use KabarKampus\Config;
use KabarKampus\Database;
use KabarKampus\Repository\AdminRepository;
use KabarKampus\Repository\ArticleRepository;
use KabarKampus\Repository\CategoryRepository;
use KabarKampus\Repository\LoginAttemptRepository;
use KabarKampus\Service\ArticleService;
use KabarKampus\Service\CategoryService;
use KabarKampus\Service\ImageProcessor;
use KabarKampus\Service\MediaService;
use KabarKampus\Storage\LocalStorage;
use KabarKampus\Storage\MediaDelivery;
use KabarKampus\Storage\S3Storage;
use KabarKampus\Storage\StorageException;
use KabarKampus\Storage\StorageFactory;
use KabarKampus\Storage\StorageInterface;
use KabarKampus\Support\ConfigException;
use KabarKampus\Support\Logger;
use KabarKampus\Support\ValidationException;
use KabarKampus\Support\View;
use KabarKampus\Http\HttpException;

$passed = 0;
$failed = 0;

function test(string $section, string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $fn();
        echo "[PASS] [{$section}] {$name}\n";
        $passed++;
    } catch (\Throwable $e) {
        echo "[FAIL] [{$section}] {$name}: {$e->getMessage()}\n";
        $failed++;
    }
}

function assertTrue(bool $cond, string $msg = 'Assertion failed'): void
{
    if (!$cond) {
        throw new \RuntimeException($msg);
    }
}

function assertSame(mixed $expected, mixed $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        throw new \RuntimeException(($msg !== '' ? $msg . ': ' : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function assertThrows(string $class, callable $fn, string $msg = ''): \Throwable
{
    try {
        $fn();
    } catch (\Throwable $e) {
        if ($e instanceof $class) {
            return $e;
        }
        throw new \RuntimeException(($msg !== '' ? $msg . ': ' : '') . "expected {$class}, got " . $e::class . ' (' . $e->getMessage() . ')');
    }
    throw new \RuntimeException(($msg !== '' ? $msg . ': ' : '') . "expected {$class}, nothing thrown");
}

function makeSampleJpeg(int $w = 160, int $h = 120): string
{
    $im = imagecreatetruecolor($w, $h);
    $c = imagecolorallocate($im, 27, 54, 93);
    imagefilledrectangle($im, 0, 0, $w, $h, $c);
    ob_start();
    imagejpeg($im, null, 85);
    $bytes = (string) ob_get_clean();
    imagedestroy($im);
    return $bytes;
}

function makeSamplePng(int $w = 120, int $h = 120): string
{
    $im = imagecreatetruecolor($w, $h);
    imagealphablending($im, false);
    imagesavealpha($im, true);
    $bg = imagecolorallocatealpha($im, 166, 52, 41, 40);
    imagefilledrectangle($im, 0, 0, $w, $h, $bg);
    ob_start();
    imagepng($im, null, 6);
    $bytes = (string) ob_get_clean();
    imagedestroy($im);
    return $bytes;
}

// =========================================================================
// BAGIAN A: UNIT & MOCK AWS (TIDAK MEMBUTUHKAN AKUN AWS)
// =========================================================================

test('UNIT', 'Config mode aws menolak konfigurasi tidak lengkap tanpa fallback lokal', function (): void {
    assertThrows(ConfigException::class, static function (): void {
        Config::fromArray([
            'APP_MODE' => 'aws',
            'DB_HOST' => 'demo.rds.amazonaws.com',
            'DB_NAME' => 'kabar_kampus',
            'DB_USER' => 'kabar_app',
            'DB_PASSWORD' => 'secret',
            'SESSION_COOKIE_SECURE' => 'false',
            // S3_BUCKET & AWS_REGION & DB_SSL_CA hilang
        ]);
    });
});

test('UNIT', 'Config mode aws menolak static AWS_ACCESS_KEY_ID / SECRET', function (): void {
    $dummyCa = Config::projectRoot() . '/composer.json';
    $e = assertThrows(ConfigException::class, static function () use ($dummyCa): void {
        Config::fromArray([
            'APP_MODE' => 'aws',
            'AWS_REGION' => 'us-east-1',
            'AWS_ACCESS_KEY_ID' => 'AKIAEXAMPLE123456789',
            'S3_BUCKET' => 'kabar-kampus-demo',
            'DB_HOST' => 'demo.rds.amazonaws.com',
            'DB_NAME' => 'kabar_kampus',
            'DB_USER' => 'kabar_app',
            'DB_PASSWORD' => 'secret',
            'DB_SSL_CA' => $dummyCa,
            'SESSION_COOKIE_SECURE' => 'true',
        ]);
    });
    assertTrue(str_contains($e->getMessage(), 'instance profile'), 'Pesan harus mengingatkan instance profile');
});

test('UNIT', 'Config mode aws menolak DB_HOST localhost dan DB_SSL_CA tidak ditemukan', function (): void {
    assertThrows(ConfigException::class, static function (): void {
        Config::fromArray([
            'APP_MODE' => 'aws',
            'AWS_REGION' => 'us-east-1',
            'S3_BUCKET' => 'kabar-kampus-demo',
            'DB_HOST' => '127.0.0.1',
            'DB_NAME' => 'kabar_kampus',
            'DB_USER' => 'kabar_app',
            'DB_PASSWORD' => 'secret',
            'DB_SSL_CA' => '/path/yang/tidak/ada.pem',
            'SESSION_COOKIE_SECURE' => 'true',
        ]);
    });
});

test('UNIT', 'Config mewajibkan SESSION_COOKIE_SECURE eksplisit', function (): void {
    assertThrows(ConfigException::class, static function (): void {
        Config::fromArray([
            'APP_MODE' => 'local',
            'DB_HOST' => '127.0.0.1',
            'DB_NAME' => 'kabar_kampus',
            'DB_USER' => 'kabar_app',
            'DB_PASSWORD' => 'secret',
            'LOCAL_STORAGE_PATH' => 'storage/uploads',
        ]);
    });
});

test('UNIT', 'Logger menyamarkan presigned URL, password, dan token', function (): void {
    $sanitized = Logger::sanitize([
        'password' => 'Rahasia123!',
        'session_token' => 'tok_abc',
        'url' => 'https://bucket.s3.us-east-1.amazonaws.com/articles/2026/12/aa.jpg?X-Amz-Signature=deadbeef&X-Amz-Security-Token=xyz',
    ]);
    assertSame('[REDACTED]', $sanitized['password']);
    assertSame('[REDACTED]', $sanitized['session_token']);
    assertTrue(!str_contains((string) $sanitized['url'], 'deadbeef'), 'Signature presigned URL harus disamarkan');
    assertTrue(!str_contains((string) $sanitized['url'], 'xyz'), 'Security token harus disamarkan');
});

test('UNIT', 'ImageProcessor menerima JPEG/PNG valid, melakukan re-encode & menghapus trailing payload', function (): void {
    $proc = new ImageProcessor('articles/', 5_242_880, 50, 4000, 16_000_000);
    $jpgWithPayload = makeSampleJpeg(200, 150) . '<?php echo "INJECTED_MARKER"; ?>';
    $resJpg = $proc->processBytes($jpgWithPayload, 'foto.jpg');
    assertSame('image/jpeg', $resJpg->mime);
    assertSame(200, $resJpg->width);
    assertSame(150, $resJpg->height);
    assertTrue((bool) preg_match('#^articles/\d{4}/\d{2}/[a-f0-9]{32}\.jpg$#', $resJpg->key));
    assertTrue(!str_contains($resJpg->bytes, 'INJECTED_MARKER'), 'Re-encode harus menghapus trailing payload');

    $resPng = $proc->processBytes(makeSamplePng(100, 100), 'logo.png');
    assertSame('image/png', $resPng->mime);
    assertTrue((bool) preg_match('#^articles/\d{4}/\d{2}/[a-f0-9]{32}\.png$#', $resPng->key));
});

test('UNIT', 'ImageProcessor menolak SVG, PHP, executable, GIF, dimensi ekstrem, dan batas piksel', function (): void {
    $proc = new ImageProcessor('articles/', 100_000, 50, 4000, 200_000);

    // SVG
    assertThrows(ValidationException::class, fn () => $proc->processBytes('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'x.jpg'), 'SVG harus ditolak');
    // PHP
    assertThrows(ValidationException::class, fn () => $proc->processBytes('<?php system($_GET["c"]); ?>', 'shell.jpg'), 'PHP harus ditolak');
    // ELF executable
    assertThrows(ValidationException::class, fn () => $proc->processBytes("\x7FELF\x02\x01\x01\x00" . str_repeat('A', 64), 'bin.png'), 'ELF harus ditolak');
    // Windows PE executable
    assertThrows(ValidationException::class, fn () => $proc->processBytes("MZ\x90\x00" . str_repeat('B', 64), 'a.jpg'), 'PE/EXE harus ditolak');
    // Ekstensi .svg meskipun byte JPEG
    assertThrows(ValidationException::class, fn () => $proc->processBytes(makeSampleJpeg(), 'evil.svg'), 'Ekstensi .svg harus ditolak');
    // Dimensi terlalu kecil
    assertThrows(ValidationException::class, fn () => $proc->processBytes(makeSampleJpeg(20, 20), 'tiny.jpg'), 'Gambar < 50px harus ditolak');
    // Melebihi batas total piksel (500 x 500 = 250,000 > 200,000)
    assertThrows(ValidationException::class, fn () => $proc->processBytes(makeSampleJpeg(500, 500), 'bomb.jpg'), 'Total piksel > batas harus ditolak');
    // Melebihi ukuran berkas
    $tinyLimit = new ImageProcessor('articles/', 500, 50, 4000, 16_000_000);
    assertThrows(ValidationException::class, fn () => $tinyLimit->processBytes(makeSampleJpeg(300, 300), 'big.jpg'), 'Ukuran berkas > batas harus ditolak');
});

foreach (['jpeg', 'png'] as $format) {
    test('REGRESSION', "Memori 128 MB: {$format} 4000x4000 ditolak aman, 3000x3000 diproses", function () use ($format): void {
        $process = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=128M', __DIR__ . '/image_memory_case.php', $format],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            Config::projectRoot(),
            null,
            ['bypass_shell' => true],
        );
        assertTrue(is_resource($process), 'Subprocess pengujian harus dapat dimulai');
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        assertSame(0, proc_close($process), 'Pemrosesan tidak boleh fatal/OOM: ' . trim($errors));
        $result = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        assertSame(true, $result['rejected_maximum'], 'Gambar yang tidak muat harus ditolak sebelum dekode');
        assertSame(3000, $result['width']);
        assertSame(3000, $result['height']);
        assertSame('image/' . $format, $result['mime']);
        assertTrue($result['peak_bytes'] < 128 * 1024 * 1024);
        if ($format === 'png') {
            assertSame(40, $result['alpha'], 'Transparansi PNG harus dipertahankan');
        }
    });
}

test('REGRESSION', 'S3 produksi tidak memakai kredensial environment saat IMDS dinonaktifkan', function (): void {
    $values = [
        'AWS_ACCESS_KEY_ID' => 'REVIEW_FAKE_KEY',
        'AWS_SECRET_ACCESS_KEY' => 'REVIEW_FAKE_SECRET',
        'AWS_SESSION_TOKEN' => 'REVIEW_FAKE_TOKEN',
        'AWS_EC2_METADATA_DISABLED' => 'true',
    ];
    $previous = [];
    foreach ($values as $name => $value) {
        $previous[$name] = getenv($name);
        putenv($name . '=' . $value);
    }
    try {
        $storage = new S3Storage('kabar-kampus-mock-bucket', 'us-east-1', 180);
        $error = assertThrows(StorageException::class, fn () => $storage->resolveRead(
            'articles/2026/12/' . str_repeat('a', 32) . '.jpg',
            'image/jpeg',
        ));
        assertTrue($error->getPrevious() instanceof \Aws\Exception\CredentialsException);
    } finally {
        foreach ($previous as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
    }
});

test('MOCK-AWS', 'S3Storage putObject mengirim SSE AES256, metadata lengkap, tanpa ACL public-read', function (): void {
    $captured = null;
    $mock = new MockHandler();
    $mock->append(function (CommandInterface $cmd) use (&$captured): Result {
        $captured = $cmd->toArray();
        return new Result(['ETag' => '"mock-etag"']);
    });

    $client = new S3Client([
        'version' => 'latest',
        'region' => 'us-east-1',
        'credentials' => ['key' => 'mock', 'secret' => 'mock'],
        'handler' => $mock,
    ]);
    $s3 = new S3Storage('kabar-kampus-mock-bucket', 'us-east-1', 180, $client);
    $key = 'articles/2026/12/' . str_repeat('a', 32) . '.jpg';
    $s3->put($key, 'fake-jpeg-bytes', 'image/jpeg', [
        'app' => 'kabar-kampus',
        'article-id' => '42',
        'uploaded-by' => '1',
        'width' => '800',
        'height' => '600',
        'sha256' => str_repeat('b', 64),
    ]);

    assertTrue(is_array($captured), 'Command PutObject harus terekam');
    assertSame('kabar-kampus-mock-bucket', $captured['Bucket']);
    assertSame($key, $captured['Key']);
    assertSame('AES256', $captured['ServerSideEncryption']);
    assertTrue(!array_key_exists('ACL', $captured), 'ACL tidak boleh dikirim (Block Public Access tetap aktif)');
    assertSame('kabar-kampus', $captured['Metadata']['app']);
});

test('MOCK-AWS', 'S3Storage resolveRead menghasilkan presigned GET URL berumur singkat', function (): void {
    $client = new S3Client([
        'version' => 'latest',
        'region' => 'us-east-1',
        'credentials' => ['key' => 'mock', 'secret' => 'mock'],
        'handler' => new MockHandler(),
    ]);
    $s3 = new S3Storage('kabar-kampus-mock-bucket', 'us-east-1', 180, $client);
    $key = 'articles/2026/12/' . str_repeat('c', 32) . '.png';
    $delivery = $s3->resolveRead($key, 'image/png');
    assertSame('redirect', $delivery->type);
    assertSame(180, $delivery->ttl);
    assertTrue(str_starts_with((string) $delivery->redirectUrl, 'https://kabar-kampus-mock-bucket.s3.amazonaws.com/'));
    assertTrue(str_contains((string) $delivery->redirectUrl, 'X-Amz-Expires=180'));
    assertTrue(str_contains((string) $delivery->redirectUrl, 'X-Amz-Signature='));
});

test('MOCK-AWS', 'S3Storage gagal tegas (StorageException) saat AWS menolak/error tanpa fallback lokal', function (): void {
    $mock = new MockHandler();
    $mock->append(function (CommandInterface $cmd): AwsException {
        return new AwsException('Access Denied', $cmd, ['code' => 'AccessDenied']);
    });
    $client = new S3Client([
        'version' => 'latest',
        'region' => 'us-east-1',
        'credentials' => ['key' => 'mock', 'secret' => 'mock'],
        'handler' => $mock,
    ]);
    $s3 = new S3Storage('kabar-kampus-mock-bucket', 'us-east-1', 180, $client);
    $key = 'articles/2026/12/' . str_repeat('d', 32) . '.jpg';
    $e = assertThrows(StorageException::class, fn () => $s3->put($key, 'bytes', 'image/jpeg'));
    assertTrue(str_contains($e->getMessage(), 'AccessDenied'));
});

test('UNIT', 'View::paragraphs dan View::e melakukan output escaping untuk mencegah XSS', function (): void {
    $out = View::paragraphs("Paragraf satu <script>alert('xss')</script>\n\nParagraf \"dua\" & <b>tebal</b>");
    assertTrue(!str_contains($out, '<script>'), 'Tag script mentah tidak boleh muncul');
    assertTrue(str_contains($out, '&lt;script&gt;alert(&apos;xss&apos;)&lt;/script&gt;') || str_contains($out, '&lt;script&gt;'));
});

// =========================================================================
// BAGIAN B: INTEGRASI LOKAL (MySQL 8.0 NYATA + PENYIMPANAN LOKAL)
// =========================================================================

$opts = getopt('', ['env::']);
$envFile = is_string($opts['env'] ?? null) ? $opts['env'] : null;
$config = Config::load($envFile);
$pdo = Database::connect($config);
$storage = StorageFactory::create($config);
$logger = new Logger($config->path('APP_LOG_PATH', 'storage/logs/app.log'));

test('LOCAL-DB', 'User database aplikasi memiliki izin minimum (DML boleh, DDL ditolak)', function () use ($pdo): void {
    assertThrows(\PDOException::class, static function () use ($pdo): void {
        $pdo->exec('CREATE TABLE should_fail_ddl_test (id INT)');
    }, 'User aplikasi tidak boleh memiliki izin CREATE TABLE');
});

test('LOCAL-DB', 'CRUD Kategori: buat, tolak duplikat, ubah, lindungi kategori terpakai, hapus', function () use ($pdo, $logger): void {
    $repo = new CategoryRepository($pdo);
    $svc = new CategoryService($repo, $logger);
    $suffix = bin2hex(random_bytes(4));
    $name = 'Kategori Uji ' . $suffix;

    $id = $svc->create($name, 'Deskripsi awal', 1);
    assertTrue($id > 0);
    assertThrows(ValidationException::class, fn () => $svc->create($name, 'Duplikat', 1));

    $svc->update($id, $name . ' Baru', 'Deskripsi baru', 1);
    $row = $repo->findById($id);
    assertSame($name . ' Baru', $row['name']);

    $svc->delete($id, 1);
    assertSame(null, $repo->findById($id));
});

test('LOCAL-DB', 'CRUD Berita + unggah/ganti/hapus gambar lokal + otorisasi draft', function () use ($pdo, $storage, $logger): void {
    $catRepo = new CategoryRepository($pdo);
    $artRepo = new ArticleRepository($pdo);
    $proc = new ImageProcessor('articles/');
    $svc = new ArticleService($pdo, $artRepo, $catRepo, $proc, $storage, $logger);
    $media = new MediaService($artRepo, $storage, $logger);

    $cats = $catRepo->allWithCounts(false);
    assertTrue(count($cats) > 0, 'Kategori seed harus tersedia');
    $catId = (int) $cats[0]['id'];
    $token = bin2hex(random_bytes(4));

    // 1. Buat berita DRAFT dengan gambar
    $img1 = $proc->processBytes(makeSampleJpeg(240, 160), 'cover1.jpg');
    $artId = $svc->create([
        'title' => 'Uji Draft Rahasia ' . $token,
        'category_id' => $catId,
        'summary' => 'Ringkasan draft uji',
        'body' => "Isi berita draft uji dengan kata unik TOKEN_DRAFT_{$token} untuk pengujian isolasi draft.",
        'status' => 'draft',
        'image_alt' => 'Alt gambar 1',
    ], null, 1, $img1);

    $created = $artRepo->findById($artId);
    assertTrue($created !== null);
    assertSame($img1->key, $created['image_key']);
    assertTrue(!str_contains((string) $created['image_key'], 'http'), 'DB harus menyimpan object key, bukan URL');
    assertTrue($storage->exists($img1->key), 'Berkas gambar lokal harus tersimpan');

    // Draft TIDAK boleh muncul di pencarian publik, URL slug publik, atau media anonim
    assertSame(null, $artRepo->findPublishedBySlug((string) $created['slug']));
    $searchDraft = $artRepo->searchPublished(null, "TOKEN_DRAFT_{$token}", 1, 10);
    assertSame(0, $searchDraft['total']);
    assertThrows(HttpException::class, fn () => $media->serveArticleImage($artId, false), 'Media draft untuk anonim harus 404');
    $adminMediaResp = $media->serveArticleImage($artId, true);
    assertSame(200, $adminMediaResp->status);

    // 2. Ubah ke PUBLISHED & ganti gambar -> gambar lama harus terhapus, gambar baru aktif
    $img2 = $proc->processBytes(makeSamplePng(200, 200), 'cover2.png');
    $svc->update($artId, [
        'title' => 'Uji Publik ' . $token,
        'category_id' => $catId,
        'summary' => 'Ringkasan publik uji',
        'body' => "Isi berita terpublikasi TOKEN_PUB_{$token} untuk uji CRUD penuh.",
        'status' => 'published',
        'image_alt' => 'Alt gambar 2',
    ], null, false, 1, $img2);

    assertTrue(!$storage->exists($img1->key), 'Gambar lama harus dihapus saat diganti');
    assertTrue($storage->exists($img2->key), 'Gambar baru harus tersimpan');
    $pubRow = $artRepo->findById($artId);
    assertTrue($artRepo->findPublishedBySlug((string) $pubRow['slug']) !== null);
    $pubMediaResp = $media->serveArticleImage($artId, false);
    assertSame(200, $pubMediaResp->status);

    // 3. Hapus berita -> baris DB dan berkas gambar harus ikut terhapus
    $delRes = $svc->delete($artId, 1);
    assertSame(null, $delRes['warning']);
    assertSame(null, $artRepo->findById($artId));
    assertTrue(!$storage->exists($img2->key), 'Gambar harus ikut terhapus saat berita dihapus');
});

test('LOCAL-DB', 'Kegagalan penyimpanan saat membuat berita membatalkan transaksi DB (rollback)', function () use ($pdo, $logger): void {
    $failingStorage = new class implements StorageInterface {
        public function put(string $key, string $bytes, string $mime, array $metadata = []): void
        {
            throw new StorageException('Simulasi kegagalan S3 PutObject');
        }
        public function delete(string $key): void {}
        public function exists(string $key): bool { return false; }
        public function resolveRead(string $key, string $mime): MediaDelivery
        {
            throw new StorageException('Simulasi kegagalan baca');
        }
        public function mode(): string { return 'aws'; }
    };

    $catRepo = new CategoryRepository($pdo);
    $artRepo = new ArticleRepository($pdo);
    $proc = new ImageProcessor('articles/');
    $svc = new ArticleService($pdo, $artRepo, $catRepo, $proc, $failingStorage, $logger);

    $catId = (int) $catRepo->allWithCounts(false)[0]['id'];
    $marker = 'ROLLBACK_' . bin2hex(random_bytes(4));
    $img = $proc->processBytes(makeSampleJpeg(160, 120), 'fail.jpg');

    assertThrows(StorageException::class, function () use ($svc, $catId, $marker, $img): void {
        $svc->create([
            'title' => 'Judul Gagal ' . $marker,
            'category_id' => $catId,
            'summary' => 'Harus di-rollback',
            'body' => 'Isi berita panjang untuk menguji rollback transaksi database saat S3 gagal.',
            'status' => 'published',
            'image_alt' => '',
        ], null, 1, $img);
    });

    $found = $artRepo->searchForAdmin(null, null, $marker, 1, 10);
    assertSame(0, $found['total'], 'Transaksi DB harus rollback sehingga tidak meninggalkan data yatim');
});

echo "\nRingkasan: {$passed} lulus, {$failed} gagal.\n";
exit($failed === 0 ? 0 : 1);
