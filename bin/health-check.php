#!/usr/bin/env php
<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__) . '/vendor/autoload.php';

use KabarKampus\Config;
use KabarKampus\Database;
use KabarKampus\Storage\StorageFactory;

$opts = getopt('', ['env::']);
$envFile = is_string($opts['env'] ?? null) ? $opts['env'] : null;

$requiredExt = ['pdo', 'pdo_mysql', 'gd', 'fileinfo', 'mbstring', 'json', 'openssl'];
$missing = array_values(array_filter($requiredExt, static fn (string $ext): bool => !extension_loaded($ext)));
if ($missing !== []) {
    fwrite(STDERR, 'Ekstensi PHP belum aktif: ' . implode(', ', $missing) . "\n");
    exit(1);
}

try {
    $config = Config::load($envFile);
    $pdo = Database::connect($config);
    $ver = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
    $tls = Database::tlsStatus($pdo);
    $storage = StorageFactory::create($config);

    echo "PHP Version : " . PHP_VERSION . "\n";
    echo "APP_MODE    : " . $config->mode() . "\n";
    echo "Storage cfg : " . $storage->mode() . "\n";
    echo "MySQL       : " . $ver . "\n";
    echo "DB TLS      : " . ($tls['version'] !== '' ? ($tls['version'] . ' / ' . $tls['cipher']) : 'non-TLS') . "\n";
    echo "Status      : Konfigurasi dan database OK\n";
    echo "Storage I/O : BELUM DIUJI; verifikasi lewat unggah, tampilkan, dan hapus gambar.\n";
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, 'Health check gagal: ' . $e->getMessage() . "\n");
    exit(1);
}
