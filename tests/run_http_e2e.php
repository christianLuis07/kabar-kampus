#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Pengujian HTTP End-to-End melalui stack reverse proxy lokal:
 *   Web Nginx (http://127.0.0.1:8088) -> App Nginx (http://127.0.0.1:8089) -> PHP-CGI
 *
 * Menjalankan uji nyata terhadap:
 * - Alur publik lewat reverse proxy + blokir /admin pada HTTP publik
 * - Isolasi draft (URL langsung, pencarian, dan endpoint media)
 * - Autentikasi admin lewat jalur App Server (simulasi SSH tunnel), regenerasi session ID,
 *   cookie HttpOnly & SameSite, pembatasan percobaan login lintas request (429),
 *   proteksi CSRF (403), larangan mutasi via GET (405), unggah gambar valid & penolakan SVG,
 *   serta hapus berita beserta objek gambar.
 *
 * Penggunaan:
 *   php tests/run_http_e2e.php --web=http://127.0.0.1:8088 --app=http://127.0.0.1:8089 --admin-user=admin --admin-pass-env=TEST_ADMIN_PASS
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use KabarKampus\Config;
use KabarKampus\Database;
use KabarKampus\Repository\ArticleRepository;
use KabarKampus\Repository\CategoryRepository;
use KabarKampus\Repository\LoginAttemptRepository;

$opts = getopt('', ['web:', 'app:', 'admin-user:', 'admin-pass-env:', 'env::']);
$webBase = rtrim((string) ($opts['web'] ?? 'http://127.0.0.1:8088'), '/');
$appBase = rtrim((string) ($opts['app'] ?? 'http://127.0.0.1:8089'), '/');
$adminUser = (string) ($opts['admin-user'] ?? 'admin');
$passEnv = (string) ($opts['admin-pass-env'] ?? 'TEST_ADMIN_PASS');
$adminPass = (string) (getenv($passEnv) ?: '');
$envFile = is_string($opts['env'] ?? null) ? $opts['env'] : null;

if ($adminPass === '') {
    fwrite(STDERR, "Environment variable {$passEnv} harus diisi untuk pengujian E2E.\n");
    exit(2);
}

$config = Config::load($envFile);
$pdo = Database::connect($config);
$artRepo = new ArticleRepository($pdo);
$catRepo = new CategoryRepository($pdo);
$attemptRepo = new LoginAttemptRepository($pdo);

$passed = 0;
$failed = 0;

function test(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $fn();
        echo "[PASS] [HTTP-E2E] {$name}\n";
        $passed++;
    } catch (\Throwable $e) {
        echo "[FAIL] [HTTP-E2E] {$name}: {$e->getMessage()}\n";
        $failed++;
    }
}

function assertTrue(bool $cond, string $msg = 'Assertion failed'): void
{
    if (!$cond) {
        throw new \RuntimeException($msg);
    }
}

function assertSame(mixed $exp, mixed $act, string $msg = ''): void
{
    if ($exp !== $act) {
        throw new \RuntimeException(($msg !== '' ? $msg . ': ' : '') . 'expected ' . var_export($exp, true) . ', got ' . var_export($act, true));
    }
}

/**
 * Minimal curl-free HTTP client using PHP stream wrappers (no redirect following so 302/303 is inspected).
 *
 * @param array<string,string> $headers
 * @return array{status:int,headers:array<string,list<string>>,body:string}
 */
function httpReq(string $method, string $url, array $headers = [], ?string $body = null): array
{
    $hdrLines = [];
    foreach ($headers as $k => $v) {
        $hdrLines[] = "{$k}: {$v}";
    }
    $ctx = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $hdrLines),
            'content' => $body ?? '',
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 10,
        ],
    ]);
    $raw = @file_get_contents($url, false, $ctx);
    if ($raw === false) {
        throw new \RuntimeException("Gagal menghubungi {$url}");
    }
    $respHeaders = $http_response_header ?? [];
    $status = 0;
    $parsed = [];
    foreach ($respHeaders as $i => $line) {
        if ($i === 0 && preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
            $status = (int) $m[1];
            continue;
        }
        $pos = strpos($line, ':');
        if ($pos !== false) {
            $k = strtolower(trim(substr($line, 0, $pos)));
            $v = trim(substr($line, $pos + 1));
            $parsed[$k][] = $v;
        }
    }
    return ['status' => $status, 'headers' => $parsed, 'body' => $raw];
}

function extractCookie(array $headers, string $name): ?string
{
    foreach ($headers['set-cookie'] ?? [] as $sc) {
        if (preg_match('/^' . preg_quote($name, '/') . '=([^;]+)/', $sc, $m)) {
            return $m[1];
        }
    }
    return null;
}

function extractCsrf(string $html): string
{
    if (!preg_match('/name="_csrf"\s+value="([a-f0-9]+)"/', $html, $m)) {
        throw new \RuntimeException('Token CSRF tidak ditemukan pada HTML.');
    }
    return $m[1];
}

// Find a published article with image and a draft article with image from seeded DB.
$pubList = $artRepo->searchPublished(null, '', 1, 20)['items'];
$pubWithImg = null;
foreach ($pubList as $a) {
    if (!empty($a['image_key'])) {
        $pubWithImg = $a;
        break;
    }
}
$draftList = $artRepo->searchForAdmin('draft', null, '', 1, 10)['items'];
$draftWithImg = null;
foreach ($draftList as $a) {
    if (!empty($a['image_key'])) {
        $draftWithImg = $a;
        break;
    }
}
assertTrue($pubWithImg !== null && $draftWithImg !== null, 'Data seed harus memiliki berita published dan draft bergambar');

// --- 1. Reverse Proxy & Public Portal Tests (via Web Nginx :8088) ---

test('Reverse proxy Web Nginx -> App Nginx melayani beranda, header keamanan, dan aset statis', function () use ($webBase): void {
    $r = httpReq('GET', $webBase . '/');
    assertSame(200, $r['status'], 'GET / harus 200');
    assertTrue(str_contains($r['body'], 'Kabar Kampus'), 'Judul portal harus tampil');
    assertTrue(!str_contains($r['body'], 'RAHASIA_DRAFT_KWC_2026'), 'Konten draft tidak boleh muncul di beranda');
    assertSame('nosniff', $r['headers']['x-content-type-options'][0] ?? '');
    assertSame('DENY', $r['headers']['x-frame-options'][0] ?? '');
    assertTrue(isset($r['headers']['content-security-policy'][0]), 'CSP header harus hadir');

    $css = httpReq('GET', $webBase . '/assets/css/app.css');
    assertSame(200, $css['status'], 'CSS lokal harus 200');

    $health = httpReq('GET', $webBase . '/health');
    assertSame(200, $health['status'], '/health harus 200');
});

test('Web Nginx memblokir berkas tersembunyi (/.env), akses langsung /index.php, dan /admin lewat HTTP publik', function () use ($webBase): void {
    assertSame(404, httpReq('GET', $webBase . '/.env')['status'], '/.env harus 404');
    assertSame(404, httpReq('GET', $webBase . '/index.php')['status'], '/index.php langsung harus 404');
    assertSame(403, httpReq('GET', $webBase . '/admin/login')['status'], '/admin pada Web Nginx HTTP publik harus 403');
});

test('Pagination, pencarian, filter kategori, dan halaman detail publik bekerja lewat reverse proxy', function () use ($webBase, $pubWithImg): void {
    $p2 = httpReq('GET', $webBase . '/?halaman=2');
    assertSame(200, $p2['status']);
    $search = httpReq('GET', $webBase . '/?q=Seminar');
    assertSame(200, $search['status']);
    assertTrue(str_contains($search['body'], 'Seminar Terbuka'), 'Hasil pencarian harus cocok');
    $cat = httpReq('GET', $webBase . '/?kategori=akademik');
    assertSame(200, $cat['status']);
    $detail = httpReq('GET', $webBase . '/berita/' . rawurlencode((string) $pubWithImg['slug']));
    assertSame(200, $detail['status']);
    assertTrue(str_contains($detail['body'], (string) $pubWithImg['title']));
    $img = httpReq('GET', $webBase . '/media/berita/' . (int) $pubWithImg['id']);
    assertSame(200, $img['status'], 'Media berita published harus 200');
    assertSame('image/jpeg', $img['headers']['content-type'][0] ?? '');
});

test('Berita draft terisolasi penuh: URL langsung 404, pencarian 0 hasil, media anonim 404', function () use ($webBase, $draftWithImg): void {
    $direct = httpReq('GET', $webBase . '/berita/' . rawurlencode((string) $draftWithImg['slug']));
    assertSame(404, $direct['status'], 'URL langsung berita draft harus 404');

    $search = httpReq('GET', $webBase . '/?q=RAHASIA_DRAFT_KWC_2026');
    assertSame(200, $search['status']);
    assertTrue(!str_contains($search['body'], (string) $draftWithImg['title']), 'Berita draft tidak boleh tampil di pencarian');

    $media = httpReq('GET', $webBase . '/media/berita/' . (int) $draftWithImg['id']);
    assertSame(404, $media['status'], 'Endpoint media berita draft bagi anonim harus 404');
});

// --- 2. Admin Auth, CSRF, Rate Limit, Upload & CRUD Tests (via App Nginx :8089, simulasi SSH tunnel) ---

test('Rute admin memaksa autentikasi; POST tanpa CSRF ditolak 403; GET logout ditolak 405', function () use ($appBase): void {
    $r = httpReq('GET', $appBase . '/admin');
    assertSame(303, $r['status']);
    assertSame('/admin/login', $r['headers']['location'][0] ?? '');

    $unauthPost = httpReq('POST', $appBase . '/admin/berita/simpan', ['Content-Type' => 'application/x-www-form-urlencoded'], 'title=x');
    assertSame(403, $unauthPost['status']);

    $loginPage = httpReq('GET', $appBase . '/admin/login');
    assertSame(200, $loginPage['status']);
    $preSid = extractCookie($loginPage['headers'], 'kk_sid');
    assertTrue($preSid !== null, 'Cookie kk_sid harus diterbitkan');
    $setCookie = $loginPage['headers']['set-cookie'][0] ?? '';
    assertTrue(stripos($setCookie, 'HttpOnly') !== false, 'Cookie harus HttpOnly');
    assertTrue(stripos($setCookie, 'SameSite=Lax') !== false, 'Cookie harus SameSite=Lax');

    $badCsrf = httpReq('POST', $appBase . '/admin/login', [
        'Content-Type' => 'application/x-www-form-urlencoded',
        'Cookie' => 'kk_sid=' . $preSid,
    ], http_build_query(['_csrf' => 'invalid_token', 'username' => 'x', 'password' => 'y']));
    assertSame(403, $badCsrf['status'], 'Login tanpa CSRF valid harus 403');
});

test('Pembatasan percobaan login (rate limit) bekerja antar-request di MySQL lalu mengembalikan 429', function () use ($appBase, $attemptRepo): void {
    $testUser = 'ratelimit_user_' . bin2hex(random_bytes(3));
    $attemptRepo->clearFailuresFor('127.0.0.1', $testUser);

    $page = httpReq('GET', $appBase . '/admin/login');
    $sid = extractCookie($page['headers'], 'kk_sid');
    $csrf = extractCsrf($page['body']);

    for ($i = 1; $i <= 5; $i++) {
        $resp = httpReq('POST', $appBase . '/admin/login', [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Cookie' => 'kk_sid=' . $sid,
        ], http_build_query(['_csrf' => $csrf, 'username' => $testUser, 'password' => 'SalahTerus123']));
        assertSame(401, $resp['status'], "Percobaan gagal ke-{$i} harus 401");
    }

    // Request ke-6 pada sesi baru sekalipun tetap ditolak 429 karena rate limit tersimpan di MySQL!
    $page2 = httpReq('GET', $appBase . '/admin/login');
    $sid2 = extractCookie($page2['headers'], 'kk_sid');
    $csrf2 = extractCsrf($page2['body']);
    $blocked = httpReq('POST', $appBase . '/admin/login', [
        'Content-Type' => 'application/x-www-form-urlencoded',
        'Cookie' => 'kk_sid=' . $sid2,
    ], http_build_query(['_csrf' => $csrf2, 'username' => $testUser, 'password' => 'SalahTerus123']));
    assertSame(429, $blocked['status'], 'Percobaan ke-6 lintas sesi harus diblokir 429');

    $attemptRepo->clearFailuresFor('127.0.0.1', $testUser);
});

test('Login valid meregenerasi session ID, mengakses media draft, unggah JPEG, tolak SVG, hapus, dan logout', function () use ($appBase, $adminUser, $adminPass, $draftWithImg, $catRepo, $attemptRepo): void {
    $attemptRepo->clearFailuresFor('127.0.0.1', $adminUser);

    $page = httpReq('GET', $appBase . '/admin/login');
    $preSid = extractCookie($page['headers'], 'kk_sid');
    $csrf = extractCsrf($page['body']);
    assertTrue($preSid !== null);

    $login = httpReq('POST', $appBase . '/admin/login', [
        'Content-Type' => 'application/x-www-form-urlencoded',
        'Cookie' => 'kk_sid=' . $preSid,
    ], http_build_query(['_csrf' => $csrf, 'username' => $adminUser, 'password' => $adminPass]));
    assertSame(303, $login['status'], 'Login valid harus 303');
    assertSame('/admin', $login['headers']['location'][0] ?? '');

    $postSid = extractCookie($login['headers'], 'kk_sid');
    assertTrue($postSid !== null && $postSid !== $preSid, 'Session ID WAJIB berubah setelah login (anti session fixation)');

    // Dasbor & pratinjau media draft oleh admin
    $dash = httpReq('GET', $appBase . '/admin', ['Cookie' => 'kk_sid=' . $postSid]);
    assertSame(200, $dash['status']);
    assertTrue(str_contains($dash['body'], 'Dasbor Redaksi'));
    assertSame('no-store, no-cache, must-revalidate', $dash['headers']['cache-control'][0] ?? '');
    $authedCsrf = extractCsrf($dash['body']);

    $draftImg = httpReq('GET', $appBase . '/media/berita/' . (int) $draftWithImg['id'], ['Cookie' => 'kk_sid=' . $postSid]);
    assertSame(200, $draftImg['status'], 'Admin terautentikasi boleh melihat pratinjau gambar draft');

    // GET tidak boleh logout
    assertSame(405, httpReq('GET', $appBase . '/admin/logout', ['Cookie' => 'kk_sid=' . $postSid])['status']);

    // POST kategori tanpa CSRF -> 403
    $noCsrfCat = httpReq('POST', $appBase . '/admin/kategori/simpan', [
        'Content-Type' => 'application/x-www-form-urlencoded',
        'Cookie' => 'kk_sid=' . $postSid,
    ], http_build_query(['name' => 'Harus Ditolak']));
    assertSame(403, $noCsrfCat['status']);

    // Buat berita multipart dengan JPEG nyata lewat HTTP
    $catId = (int) $catRepo->allWithCounts(false)[0]['id'];
    $im = imagecreatetruecolor(180, 120);
    imagefilledrectangle($im, 0, 0, 180, 120, imagecolorallocate($im, 30, 80, 120));
    ob_start();
    imagejpeg($im, null, 85);
    $jpgBytes = (string) ob_get_clean();
    imagedestroy($im);

    $buildMultipart = static function (array $fields, ?array $file) use (&$boundary): string {
        $boundary = '----KabarKampusTest' . bin2hex(random_bytes(8));
        $body = '';
        foreach ($fields as $k => $v) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$k}\"\r\n\r\n{$v}\r\n";
        }
        if ($file !== null) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$file['field']}\"; filename=\"{$file['name']}\"\r\nContent-Type: {$file['type']}\r\n\r\n{$file['bytes']}\r\n";
        }
        return $body . "--{$boundary}--\r\n";
    };

    // Tolak unggahan SVG lewat HTTP -> 422
    $svgBody = $buildMultipart([
        '_csrf' => $authedCsrf,
        'title' => 'Uji Tolak SVG HTTP',
        'category_id' => (string) $catId,
        'summary' => 'Ringkasan uji',
        'body' => 'Isi berita uji untuk memastikan unggahan SVG ditolak oleh server.',
        'status' => 'draft',
        'image_alt' => '',
    ], ['field' => 'image', 'name' => 'attack.svg', 'type' => 'image/jpeg', 'bytes' => '<svg xmlns="http://www.w3.org/2000/svg"></svg>']);
    $svgResp = httpReq('POST', $appBase . '/admin/berita/simpan', [
        'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
        'Cookie' => 'kk_sid=' . $postSid,
    ], $svgBody);
    assertSame(422, $svgResp['status'], 'Unggahan SVG lewat HTTP harus ditolak (422)');

    // Terima unggahan JPEG valid lewat HTTP -> 303 ke /admin/berita/{id}/edit
    $okBody = $buildMultipart([
        '_csrf' => $authedCsrf,
        'title' => 'Uji E2E Unggah Gambar ' . bin2hex(random_bytes(3)),
        'category_id' => (string) $catId,
        'summary' => 'Ringkasan E2E',
        'body' => 'Isi berita lengkap untuk pengujian end-to-end HTTP multipart upload dan penghapusan.',
        'status' => 'published',
        'image_alt' => 'Gambar E2E',
    ], ['field' => 'image', 'name' => 'campus.jpg', 'type' => 'image/jpeg', 'bytes' => $jpgBytes]);
    $createResp = httpReq('POST', $appBase . '/admin/berita/simpan', [
        'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
        'Cookie' => 'kk_sid=' . $postSid,
    ], $okBody);
    assertSame(303, $createResp['status'], 'Unggah berita + JPEG valid harus 303');
    $loc = $createResp['headers']['location'][0] ?? '';
    assertTrue((bool) preg_match('#^/admin/berita/(\d+)/edit$#', $loc, $m), 'Harus redirect ke edit berita baru');
    $newId = (int) $m[1];

    // Gambar berita baru harus dapat diakses melalui endpoint media
    $newMedia = httpReq('GET', $appBase . '/media/berita/' . $newId);
    assertSame(200, $newMedia['status']);
    assertSame('image/jpeg', $newMedia['headers']['content-type'][0] ?? '');

    // Hapus berita uji via POST + CSRF
    $delResp = httpReq('POST', $appBase . '/admin/berita/' . $newId . '/hapus', [
        'Content-Type' => 'application/x-www-form-urlencoded',
        'Cookie' => 'kk_sid=' . $postSid,
    ], http_build_query(['_csrf' => $authedCsrf]));
    assertSame(303, $delResp['status']);
    assertSame(404, httpReq('GET', $appBase . '/media/berita/' . $newId)['status'], 'Media berita yang dihapus harus 404');

    // Logout via POST + CSRF -> sesi hancur
    $logout = httpReq('POST', $appBase . '/admin/logout', [
        'Content-Type' => 'application/x-www-form-urlencoded',
        'Cookie' => 'kk_sid=' . $postSid,
    ], http_build_query(['_csrf' => $authedCsrf]));
    assertSame(303, $logout['status']);
    $afterLogout = httpReq('GET', $appBase . '/admin', ['Cookie' => 'kk_sid=' . $postSid]);
    assertSame(303, $afterLogout['status'], 'Setelah logout, /admin harus redirect ke login');
    assertSame('/admin/login', $afterLogout['headers']['location'][0] ?? '');
});

echo "\nRingkasan HTTP E2E: {$passed} lulus, {$failed} gagal.\n";
exit($failed === 0 ? 0 : 1);
