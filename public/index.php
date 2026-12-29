<?php

declare(strict_types=1);

// Front controller — public/ is the ONLY web document root.
// Configuration, logs, local uploads, and vendor/ live outside public/.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
date_default_timezone_set('Asia/Jakarta');

require dirname(__DIR__) . '/vendor/autoload.php';

use KabarKampus\App;
use KabarKampus\Config;
use KabarKampus\Http\Request;
use KabarKampus\Http\Response;
use KabarKampus\Support\Logger;

try {
    $config = Config::load();
    $app = new App($config);
    $response = $app->handle(Request::fromGlobals());
    $response->send();
} catch (\Throwable $e) {
    error_log('kabar-kampus boot error: ' . Logger::sanitizeString($e->getMessage()));
    Response::html(
        '<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>Layanan Belum Siap — Kabar Kampus</title><link rel="stylesheet" href="/assets/css/app.css"></head>'
        . '<body><main class="auth-page"><section class="auth-card"><span class="kicker">Kode 503</span>'
        . '<h1>Layanan Belum Siap</h1><p class="auth-sub">Konfigurasi aplikasi belum tersedia atau tidak lengkap. Hubungi administrator sistem.</p>'
        . '</section></main></body></html>',
        503
    )->withHeader('X-Content-Type-Options', 'nosniff')->send();
}
